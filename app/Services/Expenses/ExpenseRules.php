<?php

namespace App\Services\Expenses;

use App\Enums\AllocationMethod;
use App\Services\Containers\ContainerRules;
use Illuminate\Validation\Rule;

/**
 * Règles de validation d'une dépense (module 4).
 */
final class ExpenseRules
{
    public const ATTACHMENT_MIMES = 'pdf,jpg,jpeg,png,webp';

    public const ATTACHMENT_MAX_KB = 10240;

    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'expense_category_id' => ['required', 'integer', Rule::exists('expense_categories', 'id')],
            'label' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
            'currency' => ['required', 'string', Rule::in(ContainerRules::currencies())],
            // Règle 8 : pour une devise étrangère, le taux et sa date sont obligatoires.
            'exchange_rate' => ['required_unless:currency,XOF', 'nullable', 'numeric', 'gt:0', 'decimal:0,6'],
            'exchange_rate_date' => ['required_unless:currency,XOF', 'nullable', 'date'],
            'incurred_at' => ['nullable', 'date'],
            'beneficiary' => ['nullable', 'string', 'max:255'],
            'invoice_reference' => ['nullable', 'string', 'max:100'],
            'is_incorporable' => ['boolean'],
            'allocation_method' => ['required', Rule::enum(AllocationMethod::class)],
            'parameters' => ['array'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function attributes(): array
    {
        return [
            'expense_category_id' => 'catégorie',
            'label' => 'désignation',
            'amount' => 'montant',
            'currency' => 'devise',
            'exchange_rate' => 'taux de change',
            'exchange_rate_date' => 'date du taux',
            'incurred_at' => 'date de la dépense',
            'beneficiary' => 'bénéficiaire',
            'invoice_reference' => 'référence de facture',
            'allocation_method' => 'méthode de répartition',
            'attachment' => 'justificatif',
        ];
    }
}
