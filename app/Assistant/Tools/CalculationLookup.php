<?php

namespace App\Assistant\Tools;

use App\Assistant\ToolError;
use App\Enums\CalculationStatus;
use App\Models\Container;
use App\Models\CostCalculation;

/** Choix de la version de calcul à citer : celle demandée, sinon la validée, sinon le brouillon. */
trait CalculationLookup
{
    protected function calculation(Container $container, mixed $version = null): CostCalculation
    {
        $query = $container->calculations();

        $calculation = $version
            ? $query->where('version', (int) $version)->first()
            : ($container->validatedCalculation ?? $query->where('status', CalculationStatus::Draft)->first());

        if (! $calculation) {
            throw new ToolError($version
                ? "La version {$version} n'existe pas pour {$container->internal_reference}."
                : "Aucun coût de revient n'est calculé pour {$container->internal_reference}. Proposez de contrôler le conteneur puis de lancer le calcul.");
        }

        return $calculation;
    }

    /** Source à citer avec tout chiffre. */
    protected function source(CostCalculation $calculation): array
    {
        return array_filter([
            'conteneur' => $calculation->container->internal_reference,
            'version' => $calculation->version,
            'statut' => $calculation->status->label(),
            'calcule_le' => $calculation->created_at->format('d/m/Y H:i'),
            'valide_par' => $calculation->validator?->name,
            'valide_le' => $calculation->validated_at?->format('d/m/Y H:i'),
            'avertissement' => $calculation->status === CalculationStatus::Draft
                ? 'Calcul non validé : résultats provisoires.'
                : ($calculation->status === CalculationStatus::Superseded ? 'Version remplacée : ce ne sont plus les chiffres en vigueur.' : null),
        ]);
    }
}
