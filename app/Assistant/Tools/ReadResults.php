<?php

namespace App\Assistant\Tools;

use App\Assistant\Tool;
use App\Assistant\ToolContext;
use App\Enums\CartonMode;
use App\Enums\Permission;
use App\Support\Format;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

final class ReadResults extends Tool
{
    use CalculationLookup;
    use ContainerParam;

    public function name(): string
    {
        return 'lire_resultats';
    }

    public function description(): string
    {
        return 'Coût de revient calculé par le moteur : par article (achat, frais, coût total, coût par pièce et par carton) et totaux du conteneur, avec la version de calcul à citer. Option : détail de la répartition de chaque dépense.';
    }

    public function permission(): ?Permission
    {
        return Permission::ViewReports;
    }

    protected function properties(): array
    {
        return [
            ...$this->containerProperty(),
            'version' => ['type' => 'integer', 'description' => 'Version du calcul (par défaut : la version validée, sinon le brouillon).'],
            'article' => ['type' => 'string', 'description' => 'Limiter à un article (référence ou mot de la désignation).'],
            'detail_repartition' => ['type' => 'boolean', 'description' => 'Inclure la part de chaque dépense attribuée à chaque article.'],
        ];
    }

    public function run(array $input, ToolContext $context): array
    {
        $c = $context->container($this->string($input, 'conteneur'));
        $calc = $this->calculation($c, $input['version'] ?? null);
        $filter = mb_strtolower((string) $this->string($input, 'article'));

        $landed = $calc->landedCosts()->with(['item.product', 'item.cartons'])->get()
            ->filter(fn ($l) => $filter === ''
                || str_contains(mb_strtolower($l->item->product->name), $filter)
                || mb_strtolower($l->item->product->reference) === $filter);

        $allocations = ($input['detail_repartition'] ?? false)
            ? $calc->allocations()->with('expense')->get()->groupBy('container_item_id')
            : collect();

        return [
            'source' => $this->source($calc),
            'totaux' => [
                'achats' => Format::xof($calc->total_purchase_xof),
                'frais' => Format::xof($calc->total_charges_xof),
                'cout_total' => Format::xof($calc->total_cost_xof),
            ],
            'articles' => $landed->map(function ($l) use ($allocations) {
                $item = $l->item;
                $unit = $l->sellable_quantity > 0 ? BigDecimal::of($l->unit_cost) : null;
                $pieces = $item->carton_mode === CartonMode::Uniform ? $item->uniform_pieces_per_carton : null;

                return array_filter([
                    'reference' => $item->product->reference,
                    'designation' => $item->product->name,
                    'achat' => Format::xof($l->purchase_xof),
                    'frais_attribues' => Format::xof($l->charges_xof),
                    'cout_total' => Format::xof($l->total_cost_xof),
                    'pieces_vendables' => $l->sellable_quantity,
                    'cout_unitaire' => $unit ? Format::number($unit, 4).' F' : 'non calculable (aucune pièce vendable)',
                    'cout_unitaire_arrondi' => $unit ? Format::xof($unit) : null,
                    'cout_par_carton' => $unit && $pieces ? Format::xof($unit->multipliedBy($pieces)->toScale(0, RoundingMode::HalfUp))." (carton de {$pieces})" : null,
                    'repartition' => isset($allocations[$item->id])
                        ? $allocations[$item->id]->map(fn ($a) => $a->expense->label.' ('.$a->method->label().') : '.Format::xof($a->amount_xof))->all()
                        : null,
                ]);
            })->values()->all(),
            'ecran' => $context->url('containers.calculation', ['container' => $c, 'version' => $calc->version]),
        ];
    }
}
