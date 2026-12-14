<?php

namespace App\Assistant\Tools;

use App\Assistant\ToolError;
use App\Enums\CartonMode;
use App\Models\Container;
use App\Models\ContainerItem;
use App\Support\Numbers;

/** Conversion des paramètres d'article de l'assistant vers le format de saisie de l'application. */
trait ItemInput
{
    protected function quantityProperties(): array
    {
        return [
            'quantite_recue' => ['type' => 'integer', 'minimum' => 0],
            'endommagees' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Pièces endommagées (non vendables).'],
            'cartons' => [
                'type' => 'object',
                'description' => 'Cartons identiques : nombre de cartons et pièces par carton.',
                'properties' => ['nombre' => ['type' => 'integer', 'minimum' => 1], 'pieces_par_carton' => ['type' => 'integer', 'minimum' => 1]],
                'required' => ['nombre', 'pieces_par_carton'],
            ],
            'cartons_variables' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1], 'description' => 'Cartons de tailles différentes : pièces de chaque carton, ex. [20, 18, 25].'],
        ];
    }

    /** @return array<string, mixed> */
    protected function cartonData(array $input): array
    {
        if (! empty($input['cartons_variables'])) {
            return ['carton_mode' => CartonMode::Variable->value, 'cartons' => array_map('intval', $input['cartons_variables']), 'uniform_carton_count' => null, 'uniform_pieces_per_carton' => null];
        }
        if (! empty($input['cartons'])) {
            return ['carton_mode' => CartonMode::Uniform->value, 'cartons' => [], 'uniform_carton_count' => (int) ($input['cartons']['nombre'] ?? 0), 'uniform_pieces_per_carton' => (int) ($input['cartons']['pieces_par_carton'] ?? 0)];
        }

        return [];
    }

    protected function findItem(Container $container, ?string $reference): ContainerItem
    {
        $reference = mb_strtolower(trim((string) $reference));
        $item = $container->items()->with('product')->get()->first(fn ($i) => mb_strtolower($i->product->reference) === $reference)
            ?? $container->items()->with('product')->get()->first(fn ($i) => $reference !== '' && str_contains(mb_strtolower($i->product->name), $reference));

        return $item ?? throw new ToolError("Article « {$reference} » introuvable dans {$container->internal_reference}.");
    }

    protected function cartonLabel(array $data): string
    {
        return ($data['carton_mode'] ?? null) === CartonMode::Variable->value
            ? count($data['cartons']).' cartons variables ('.implode(', ', $data['cartons']).' pièces)'
            : (($data['uniform_carton_count'] ?? null) ? "{$data['uniform_carton_count']} cartons de {$data['uniform_pieces_per_carton']} pièces" : 'aucun');
    }

    protected function number(mixed $value): ?string
    {
        $n = Numbers::normalize($value);

        return $n === null ? null : (string) $n;
    }
}
