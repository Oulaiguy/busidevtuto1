<?php

namespace App\Services\Items;

use App\Enums\CartonMode;
use Illuminate\Validation\Rule;

/**
 * Règles de validation d'une ligne d'article (module 3), partagées entre l'écran,
 * l'import Excel et, plus tard, l'assistant.
 */
final class ItemRules
{
    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'reference' => ['required', 'string', 'max:50'],
            'name' => ['required', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:100'],
            'hs_code' => ['nullable', 'string', 'max:20', 'regex:/^[0-9. ]+$/'],
            'description' => ['nullable', 'string', 'max:2000'],
            'unit_price' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
            'quantity_ordered' => ['required', 'integer', 'min:1'],
            'quantity_received' => ['nullable', 'integer', 'min:0'],
            'quantity_damaged' => ['nullable', 'integer', 'min:0'],
            'weight_mode' => ['required', Rule::in(['unit', 'total'])],
            'weight' => ['nullable', 'numeric', 'gt:0', 'decimal:0,4'],
            'volume_mode' => ['required', Rule::in(['unit', 'total'])],
            'volume' => ['nullable', 'numeric', 'gt:0', 'decimal:0,6'],
            'carton_mode' => ['required', Rule::enum(CartonMode::class)],
            'uniform_carton_count' => ['nullable', 'required_with:uniform_pieces_per_carton', 'integer', 'min:1'],
            'uniform_pieces_per_carton' => ['nullable', 'required_with:uniform_carton_count', 'integer', 'min:1'],
            'cartons' => ['array', 'required_if:carton_mode,variable'],
            'cartons.*' => ['integer', 'min:1'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function attributes(): array
    {
        return [
            'reference' => 'référence',
            'name' => 'désignation',
            'category' => 'catégorie',
            'hs_code' => 'code SH',
            'unit_price' => "prix d'achat unitaire",
            'quantity_ordered' => 'quantité commandée',
            'quantity_received' => 'quantité reçue',
            'quantity_damaged' => 'quantité endommagée',
            'weight' => 'poids',
            'volume' => 'volume',
            'carton_mode' => 'mode de saisie des cartons',
            'uniform_carton_count' => 'nombre de cartons',
            'uniform_pieces_per_carton' => 'pièces par carton',
            'cartons' => 'cartons',
            'cartons.*' => 'nombre de pièces du carton',
        ];
    }

    /**
     * « 20, 18, 25 » ou « 20;18;25 » ou une ligne par carton → [20, 18, 25].
     * Une valeur invalide est conservée pour que la validation la signale.
     *
     * @return list<int|string>
     */
    public static function parseCartonList(?string $value): array
    {
        $parts = preg_split('/[\s,;+]+/', trim((string) $value), -1, PREG_SPLIT_NO_EMPTY);

        return array_map(fn ($p) => ctype_digit($p) ? (int) $p : $p, $parts ?: []);
    }
}
