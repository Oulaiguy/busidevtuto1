<?php

namespace App\Assistant\Tools;

use App\Assistant\Tool;
use App\Assistant\ToolContext;
use App\Enums\Permission;
use App\Models\ExpenseCategory;
use App\Support\Format;
use Brick\Math\BigDecimal;

final class ListExpenses extends Tool
{
    use ContainerParam;

    public function name(): string
    {
        return 'lister_depenses';
    }

    public function description(): string
    {
        return 'Dépenses d\'un conteneur (montant d\'origine, taux, montant en F CFA, méthode de répartition), leur total et les catégories pour lesquelles aucune dépense n\'est saisie.';
    }

    public function permission(): ?Permission
    {
        return Permission::ViewReports;
    }

    protected function properties(): array
    {
        return $this->containerProperty();
    }

    public function run(array $input, ToolContext $context): array
    {
        $c = $context->container($this->string($input, 'conteneur'));
        $expenses = $c->expenses()->with('category')->get();
        $total = $expenses->where('is_incorporable', true)->reduce(fn ($s, $e) => $s->plus($e->amount_xof), BigDecimal::zero());

        return [
            'conteneur' => $c->internal_reference,
            'depenses' => $expenses->map(fn ($e) => array_filter([
                'categorie' => $e->category->name,
                'libelle' => $e->label,
                'montant' => Format::number($e->amount, 2).' '.$e->currency,
                'taux' => $e->currency === 'XOF' ? null : Format::rate($e->exchange_rate),
                'montant_xof' => Format::xof($e->amount_xof),
                'incorporable' => $e->is_incorporable ? 'oui' : 'non (exclue du coût de revient)',
                'methode' => $e->allocation_method->label(),
                'beneficiaire' => $e->beneficiary,
                'facture' => $e->invoice_reference,
            ]))->all(),
            'total_incorporable' => Format::xof($total),
            'categories_sans_depense' => ExpenseCategory::orderBy('position')
                ->whereNotIn('id', $expenses->pluck('expense_category_id'))->pluck('name')->all(),
            'ecran' => $context->url('containers.expenses', $c),
        ];
    }
}
