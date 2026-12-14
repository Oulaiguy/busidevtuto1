<?php

namespace App\Services\Costing;

use App\Domain\Costing\CalculationBlocked;
use App\Domain\Costing\CostingEngine;
use App\Enums\ContainerStatus;
use App\Models\Container;
use App\Models\ContainerItem;
use App\Models\ExpenseCategory;

/**
 * Contrôle d'un conteneur avant calcul (étape 5 du workflow, spécialité « Contrôleur »).
 *
 * - Anomalies bloquantes : le moteur refuserait le calcul.
 * - Points d'attention : le calcul est possible, mais un résultat pourrait être faux.
 */
final class ContainerControl
{
    public function __construct(
        private readonly CostingEngine $engine,
        private readonly ContainerCostingInputs $inputs,
    ) {}

    /**
     * @return array{blocking: list<string>, warnings: list<string>}
     */
    public function check(Container $container): array
    {
        $container->load(['items.product', 'items.cartons', 'expenses.allocationInputs', 'expenses.category']);
        $container->items->each(fn (ContainerItem $i) => $i->setRelation('container', $container));

        $blocking = [];
        $warnings = [];

        if ($container->items->isEmpty()) {
            $blocking[] = "Aucun article n'est enregistré.";
        } else {
            ['items' => $items, 'expenses' => $expenses] = $this->inputs->build($container);
            try {
                $this->engine->calculate($items, $expenses);
            } catch (CalculationBlocked $e) {
                foreach ($e->issues as $issue) {
                    $blocking[] = $issue->message;
                }
            }
        }

        // Réception.
        if (! in_array($container->status, [ContainerStatus::Received, ContainerStatus::Validated, ContainerStatus::Archived], true)) {
            $warnings[] = "Le conteneur n'est pas encore « Réceptionné » : le calcul utilisera les quantités commandées pour les articles sans quantité reçue. La validation demande le statut « Réceptionné ».";
        }
        $notReceived = $container->items->whereNull('quantity_received');
        if ($notReceived->isNotEmpty()) {
            $warnings[] = 'Quantité reçue non saisie pour : '.$this->names($notReceived).'.';
        }

        // Cartons.
        foreach ($container->items as $item) {
            if ($item->cartonCount() === 0) {
                $warnings[] = "« {$item->product->name} » n'a aucun carton enregistré.";
            } elseif (($gap = $item->cartonDiscrepancy()) !== 0) {
                $warnings[] = "« {$item->product->name} » : les cartons totalisent ".$item->piecesInCartons().' pièces pour '.($item->quantity_received ?? $item->quantity_ordered).' reçues (écart '.($gap > 0 ? '+' : '').$gap.').';
            }
            if ($item->sellableQuantity() === 0) {
                $warnings[] = "« {$item->product->name} » n'a aucune pièce vendable : son coût unitaire ne peut pas être calculé.";
            }
        }

        // Dépenses.
        if ($container->expenses->isEmpty()) {
            $warnings[] = "Aucune dépense n'est enregistrée : le coût de revient sera égal au prix d'achat.";
        } else {
            $missing = ExpenseCategory::orderBy('position')
                ->whereNotIn('id', $container->expenses->pluck('expense_category_id'))
                ->pluck('name');
            if ($missing->isNotEmpty()) {
                $warnings[] = 'Aucune dépense pour : '.$missing->implode(', ').'. Vérifiez qu\'il n\'en manque pas.';
            }
        }

        $foreignWithoutDate = $container->expenses->filter(fn ($e) => $e->currency !== 'XOF' && $e->exchange_rate_date === null);
        if ($container->currency !== 'XOF' && $container->exchange_rate_date === null) {
            $warnings[] = 'La date du taux de change du conteneur n\'est pas renseignée.';
        }
        if ($foreignWithoutDate->isNotEmpty()) {
            $warnings[] = 'Date du taux manquante pour : '.$foreignWithoutDate->pluck('label')->implode(', ').'.';
        }

        return ['blocking' => array_values(array_unique($blocking)), 'warnings' => $warnings];
    }

    private function names($items): string
    {
        return $items->map(fn ($i) => $i->product->name)->implode(', ');
    }
}
