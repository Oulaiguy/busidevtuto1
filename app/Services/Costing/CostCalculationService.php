<?php

namespace App\Services\Costing;

use App\Domain\Costing\CalculationBlocked;
use App\Domain\Costing\CalculationResult;
use App\Domain\Costing\CostingEngine;
use App\Enums\CalculationStatus;
use App\Enums\ContainerStatus;
use App\Models\Container;
use App\Models\CostCalculation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Cycle de vie des versions de calcul : calcul (brouillon), validation, réouverture.
 */
final class CostCalculationService
{
    public function __construct(
        private readonly CostingEngine $engine,
        private readonly ContainerCostingInputs $inputs,
    ) {}

    /**
     * Calcule le conteneur et enregistre le résultat comme brouillon.
     * Un brouillon précédent est remplacé ; une version validée ne l'est jamais.
     *
     * @throws CalculationBlocked
     */
    public function calculate(Container $container, ?User $user = null): CostCalculation
    {
        if (! $container->isEditable()) {
            throw new LogicException("Le conteneur est verrouillé ({$container->status->label()}) : rouvrez le calcul d'abord.");
        }

        ['items' => $items, 'expenses' => $expenses] = $this->inputs->build($container);
        $result = $this->engine->calculate($items, $expenses);

        return DB::transaction(function () use ($container, $user, $result) {
            $draft = $container->calculations()->where('status', CalculationStatus::Draft)->first();
            $draft?->delete();

            $calculation = $container->calculations()->create([
                'version' => $draft?->version ?? ((int) $container->calculations()->max('version') + 1),
                'status' => CalculationStatus::Draft,
                'inputs_hash' => $result->inputsHash,
                'inputs_snapshot' => $result->inputs,
                'total_purchase_xof' => (string) $result->totalPurchase(),
                'total_charges_xof' => (string) $result->totalCharges(),
                'total_cost_xof' => (string) $result->totalCost(),
                'calculated_by' => $user?->id,
            ]);

            $this->store($calculation, $result);

            return $calculation;
        });
    }

    /**
     * Le calcul a-t-il été fait sur les données actuelles du conteneur ?
     * (Un article ou une dépense modifié depuis change l'empreinte des entrées.)
     */
    public function isUpToDate(CostCalculation $calculation): bool
    {
        ['items' => $items, 'expenses' => $expenses] = $this->inputs->build($calculation->container->fresh());

        return CostingEngine::fingerprint($items, $expenses)['hash'] === $calculation->inputs_hash;
    }

    /**
     * Valide un brouillon : la version et le conteneur sont verrouillés.
     *
     * Conditions : conteneur réceptionné (les quantités vendables sont connues)
     * et brouillon calculé sur les données actuelles.
     */
    public function validate(CostCalculation $calculation, User $user): CostCalculation
    {
        if ($calculation->status !== CalculationStatus::Draft) {
            throw new LogicException('Seul un brouillon peut être validé.');
        }

        $container = $calculation->container;
        if ($container->status !== ContainerStatus::Received) {
            throw ValidationException::withMessages([
                'calculation' => "Le conteneur doit être « Réceptionné » pour valider un calcul : les quantités reçues et endommagées doivent être saisies (statut actuel : {$container->status->label()}).",
            ]);
        }
        if (! $this->isUpToDate($calculation)) {
            throw ValidationException::withMessages([
                'calculation' => 'Les articles ou les dépenses ont changé depuis ce calcul : relancez le calcul avant de le valider.',
            ]);
        }

        return DB::transaction(function () use ($calculation, $user) {
            $calculation->update([
                'status' => CalculationStatus::Validated,
                'validated_by' => $user->id,
                'validated_at' => now(),
            ]);

            $calculation->container->update(['status' => ContainerStatus::Validated]);

            activity('finance')->performedOn($calculation)->causedBy($user)
                ->log("Calcul version {$calculation->version} validé");

            return $calculation;
        });
    }

    /**
     * Rouvre un conteneur validé : l'ancienne version devient « remplacée » et reste
     * consultable ; le prochain calcul créera une nouvelle version.
     */
    public function reopen(Container $container, User $user, string $reason): void
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'Indiquez le motif de la réouverture.']);
        }

        // Rechargé : une instance périmée ne verrait pas le statut « Calcul validé » à défaire.
        $container->refresh();
        $validated = $container->validatedCalculation;
        if ($validated === null) {
            throw new LogicException("Ce conteneur n'a pas de calcul validé.");
        }

        DB::transaction(function () use ($container, $validated, $user, $reason) {
            $validated->update(['status' => CalculationStatus::Superseded, 'reopen_reason' => trim($reason)]);
            $container->update(['status' => ContainerStatus::Received]);

            activity('finance')->performedOn($validated)->causedBy($user)
                ->withProperties(['reason' => $reason])
                ->log("Calcul version {$validated->version} rouvert");
        });
    }

    private function store(CostCalculation $calculation, CalculationResult $result): void
    {
        foreach ($result->allocations as $allocation) {
            $calculation->allocations()->create([
                'expense_id' => $allocation->expenseId,
                'container_item_id' => $allocation->itemId,
                'method' => $allocation->method,
                'basis_value' => (string) $allocation->basisDecimal(),
                'exact_share' => (string) $allocation->exactShareDecimal(),
                'amount_xof' => (string) $allocation->amount,
            ]);
        }

        foreach ($result->landedCosts as $landed) {
            $calculation->landedCosts()->create([
                'container_item_id' => $landed->itemId,
                'purchase_xof' => (string) $landed->purchaseXof,
                'charges_xof' => (string) $landed->chargesXof,
                'total_cost_xof' => (string) $landed->totalCostXof,
                'sellable_quantity' => $landed->sellableQuantity,
                'unit_cost' => (string) ($landed->unitCost ?? '0'),
            ]);
        }
    }
}
