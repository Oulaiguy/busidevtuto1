<?php

namespace App\Services\Containers;

use App\Models\Setting;
use App\Support\Countries;
use Illuminate\Validation\Rule;

/**
 * Règles de validation de la fiche conteneur, partagées entre l'écran et l'assistant.
 */
final class ContainerRules
{
    /**
     * @return array<string, mixed>
     */
    public static function rules(?int $ignoreId = null): array
    {
        return [
            'number' => ['required', 'string', 'max:20'],
            'internal_reference' => ['required', 'string', 'max:50', Rule::unique('containers', 'internal_reference')->ignore($ignoreId)],
            'supplier_id' => ['nullable', 'integer', Rule::exists('suppliers', 'id')->whereNull('deleted_at')],
            'origin_country' => ['nullable', 'string', Rule::in(Countries::codes())],
            'ordered_at' => ['nullable', 'date'],
            'arrived_at' => ['nullable', 'date', 'after_or_equal:ordered_at'],
            'received_at' => ['nullable', 'date', 'after_or_equal:arrived_at'],
            'currency' => ['required', 'string', Rule::in(self::currencies())],
            'exchange_rate' => ['required_unless:currency,XOF', 'nullable', 'numeric', 'gt:0', 'decimal:0,6'],
            'exchange_rate_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function attributes(): array
    {
        return [
            'number' => 'numéro du conteneur',
            'internal_reference' => 'référence interne',
            'supplier_id' => 'fournisseur',
            'origin_country' => "pays d'origine",
            'ordered_at' => 'date de commande',
            'arrived_at' => "date d'arrivée",
            'received_at' => 'date de réception',
            'currency' => "devise d'achat",
            'exchange_rate' => 'taux de change',
            'exchange_rate_date' => 'date du taux',
            'notes' => 'observations',
        ];
    }

    /** @return list<string> */
    public static function currencies(): array
    {
        return Setting::get('currency.accepted', ['XOF', 'EUR', 'USD', 'CNY']);
    }
}
