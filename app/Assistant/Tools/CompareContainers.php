<?php

namespace App\Assistant\Tools;

use App\Assistant\Tool;
use App\Assistant\ToolContext;
use App\Assistant\ToolError;
use App\Enums\CalculationStatus;
use App\Enums\Permission;
use App\Models\Container;
use App\Models\CostCalculation;
use App\Support\Format;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

final class CompareContainers extends Tool
{
    use CalculationLookup;

    public function name(): string
    {
        return 'comparer_conteneurs';
    }

    public function description(): string
    {
        return 'Compare deux conteneurs article par article (rapprochement par référence) : prix d\'achat, droits de douane par pièce, coût unitaire et leur évolution ; signale les articles dont le coût augmente. Par défaut : les deux derniers conteneurs ayant un calcul validé.';
    }

    public function permission(): ?Permission
    {
        return Permission::ViewReports;
    }

    protected function properties(): array
    {
        return ['conteneurs' => [
            'type' => 'array',
            'items' => ['type' => 'string'],
            'description' => 'Deux références de conteneur, le plus ancien d\'abord. Facultatif.',
        ]];
    }

    public function run(array $input, ToolContext $context): array
    {
        $refs = array_values(array_filter((array) ($input['conteneurs'] ?? [])));
        if (count($refs) === 2) {
            $pair = [$context->container($refs[0]), $context->container($refs[1])];
        } elseif ($refs === []) {
            $pair = Container::whereHas('calculations', fn ($q) => $q->where('status', CalculationStatus::Validated))
                ->orderByDesc('arrived_at')->orderByDesc('id')->limit(2)->get()->reverse()->values()->all();
            if (count($pair) < 2) {
                throw new ToolError('Il faut au moins deux conteneurs avec un calcul validé, ou indiquer deux références.');
            }
            $pair = array_map(fn ($c) => $context->container($c->internal_reference), $pair);
        } else {
            throw new ToolError('Indiquez exactement deux conteneurs, ou aucun pour comparer les deux derniers.');
        }

        [$a, $b] = array_map(fn ($c) => $this->figures($this->calculation($c)), $pair);

        $lines = [];
        $rising = [];
        foreach (array_unique([...array_keys($a['items']), ...array_keys($b['items'])]) as $ref) {
            $x = $a['items'][$ref] ?? null;
            $y = $b['items'][$ref] ?? null;
            if (! $x || ! $y) {
                $lines[] = ['reference' => $ref, 'designation' => ($x ?? $y)['name'], 'remarque' => 'présent dans un seul conteneur ('.($x ? $pair[0] : $pair[1])->internal_reference.')'];

                continue;
            }
            $evolution = $x['unit']->isZero() ? null : $y['unit']->minus($x['unit'])->dividedBy($x['unit'], 4, RoundingMode::HalfUp);
            if ($evolution?->isPositive()) {
                $rising[] = $y['name'];
            }
            $lines[] = array_filter([
                'reference' => $ref,
                'designation' => $y['name'],
                'prix_achat' => $x['price'].' → '.$y['price'],
                'achat_par_piece' => Format::number($x['purchase'], 2).' F → '.Format::number($y['purchase'], 2).' F',
                'douane_par_piece' => Format::number($x['customs'], 2).' F → '.Format::number($y['customs'], 2).' F',
                'cout_unitaire' => Format::number($x['unit'], 4).' F → '.Format::number($y['unit'], 4).' F',
                'evolution_cout' => $evolution ? ($evolution->isPositive() ? '+' : '').Format::percent($evolution, 1) : null,
            ]);
        }

        return [
            'sources' => [$this->source($a['calc']), $this->source($b['calc'])],
            'articles' => $lines,
            'articles_en_hausse' => $rising,
            'totaux' => [
                $pair[0]->internal_reference => Format::xof($a['calc']->total_cost_xof),
                $pair[1]->internal_reference => Format::xof($b['calc']->total_cost_xof),
            ],
        ];
    }

    /** @return array{calc: CostCalculation, items: array<string, array<string, mixed>>} */
    private function figures(CostCalculation $calc): array
    {
        $customs = $calc->allocations()
            ->whereHas('expense.category', fn ($q) => $q->where('code', 'customs'))
            ->get()->groupBy('container_item_id')
            ->map(fn ($g) => $g->reduce(fn ($s, $a) => $s->plus($a->amount_xof), BigDecimal::zero()));

        $items = [];
        foreach ($calc->landedCosts()->with('item.product', 'item.container')->get() as $l) {
            if ($l->sellable_quantity === 0) {
                continue;
            }
            $qty = $l->sellable_quantity;
            $items[$l->item->product->reference] = [
                'name' => $l->item->product->name,
                'price' => Format::number($l->item->unit_price, 2).' '.$l->item->container->currency,
                'purchase' => BigDecimal::of($l->purchase_xof)->dividedBy($qty, 2, RoundingMode::HalfUp),
                'customs' => ($customs[$l->container_item_id] ?? BigDecimal::zero())->dividedBy($qty, 2, RoundingMode::HalfUp),
                'unit' => BigDecimal::of($l->unit_cost),
            ];
        }

        return ['calc' => $calc, 'items' => $items];
    }
}
