<?php

namespace App\Services\History;

use App\Enums\CalculationStatus;
use App\Models\Container;
use App\Models\CostCalculation;
use App\Models\Product;
use App\Services\Pricing\PriceGrid;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;

/**
 * Historique et comparaison (module 8) : chiffres par pièce d'un calcul, rapprochés
 * d'un conteneur à l'autre par la référence article. Seuls les calculs validés
 * font l'historique ; un brouillon peut être comparé, signalé comme provisoire.
 */
final class History
{
    public function __construct(private readonly PriceGrid $grid) {}

    /** Conteneurs ayant un calcul validé, du plus ancien au plus récent. */
    public function validatedContainers(): Collection
    {
        return Container::with(['validatedCalculation.validator', 'supplier'])
            ->whereHas('calculations', fn ($q) => $q->where('status', CalculationStatus::Validated))
            ->orderBy('arrived_at')->orderBy('id')
            ->get();
    }

    /**
     * Chiffres par pièce de chaque article vendable d'un calcul, indexés par référence.
     *
     * @return array<string, array<string, mixed>>
     */
    public function figures(CostCalculation $calculation): array
    {
        $customs = $calculation->allocations()
            ->whereHas('expense.category', fn ($q) => $q->where('code', 'customs'))
            ->get()->groupBy('container_item_id')
            ->map(fn ($g) => $g->reduce(fn ($s, $a) => $s->plus($a->amount_xof), BigDecimal::zero()));

        // Prix : la grille enregistrée du calcul si elle existe, sinon les prix calculés avec les marges actuelles.
        $saved = $calculation->sellingPrices()->with('tier')->get()->groupBy('container_item_id');
        $live = collect($saved->isEmpty() ? $this->grid->build($calculation) : [])->keyBy('item_id');
        $tiers = $this->grid->tiers()->keyBy('id');

        $items = [];
        foreach ($calculation->landedCosts()->with('item.product', 'item.container')->get() as $l) {
            if ($l->sellable_quantity === 0) {
                continue;
            }
            $qty = $l->sellable_quantity;
            $cost = BigDecimal::of($l->unit_cost);

            $prices = [];
            if ($saved->has($l->container_item_id)) {
                foreach ($saved[$l->container_item_id] as $p) {
                    $prices[$p->tier->code] = BigDecimal::of($p->rounded_price ?? $p->theoretical_price);
                }
            } elseif ($live->has($l->container_item_id)) {
                foreach ($live[$l->container_item_id]['cells'] as $tierId => $cell) {
                    $prices[$tiers[$tierId]->code] = $cell['price'];
                }
            }

            $items[$l->item->product->reference] = [
                'reference' => $l->item->product->reference,
                'name' => $l->item->product->name,
                'currency' => $l->item->container->currency,
                'unit_price' => BigDecimal::of($l->item->unit_price),
                'purchase' => BigDecimal::of($l->purchase_xof)->dividedBy($qty, 2, RoundingMode::HalfUp),
                'customs' => ($customs[$l->container_item_id] ?? BigDecimal::zero())->dividedBy($qty, 2, RoundingMode::HalfUp),
                'charges' => BigDecimal::of($l->charges_xof)->dividedBy($qty, 2, RoundingMode::HalfUp),
                'unit_cost' => $cost,
                'prices' => $prices,
                'margins' => array_map(fn (BigDecimal $p) => $cost->isZero() ? null : $p->minus($cost)->dividedBy($cost, 4, RoundingMode::HalfUp), $prices),
                'prices_saved' => $saved->has($l->container_item_id),
            ];
        }

        return $items;
    }

    /**
     * Compare deux calculs article par article. « evolution » = variation du coût unitaire.
     *
     * @return array{rows: list<array<string, mixed>>, rising: list<string>, only_in: array{0: list<string>, 1: list<string>}}
     */
    public function compare(CostCalculation $older, CostCalculation $newer): array
    {
        $a = $this->figures($older);
        $b = $this->figures($newer);

        $rows = [];
        $rising = [];
        foreach ($a as $ref => $x) {
            if (! isset($b[$ref])) {
                continue;
            }
            $y = $b[$ref];
            $evolution = $x['unit_cost']->isZero() ? null
                : $y['unit_cost']->minus($x['unit_cost'])->dividedBy($x['unit_cost'], 4, RoundingMode::HalfUp);
            if ($evolution?->isPositive()) {
                $rising[] = $y['name'];
            }
            $rows[] = ['reference' => $ref, 'name' => $y['name'], 'old' => $x, 'new' => $y, 'evolution' => $evolution];
        }
        usort($rows, fn ($r, $s) => ($s['evolution'] ?? BigDecimal::zero())->compareTo($r['evolution'] ?? BigDecimal::zero()));

        return [
            'rows' => $rows,
            'rising' => $rising,
            'only_in' => [
                array_values(array_map(fn ($x) => $x['reference'].' — '.$x['name'], array_diff_key($a, $b))),
                array_values(array_map(fn ($y) => $y['reference'].' — '.$y['name'], array_diff_key($b, $a))),
            ],
        ];
    }

    /**
     * Historique d'un article : une ligne par conteneur validé qui le contient.
     *
     * @return list<array<string, mixed>>
     */
    public function productHistory(Product $product): array
    {
        $lines = [];
        $previous = null;
        foreach ($this->validatedContainers() as $container) {
            if (! $container->items()->where('product_id', $product->id)->exists()) {
                continue;
            }
            $f = $this->figures($container->validatedCalculation)[$product->reference] ?? null;
            if (! $f) {
                continue;
            }
            $lines[] = [
                'container' => $container,
                'calculation' => $container->validatedCalculation,
                ...$f,
                'evolution' => $previous && ! $previous['unit_cost']->isZero()
                    ? $f['unit_cost']->minus($previous['unit_cost'])->dividedBy($previous['unit_cost'], 4, RoundingMode::HalfUp)
                    : null,
            ];
            $previous = $f;
        }

        return $lines;
    }

    /** Articles présents dans au moins un conteneur validé. */
    public function products(): Collection
    {
        return Product::whereHas('containerItems.container.calculations', fn ($q) => $q->where('status', CalculationStatus::Validated))
            ->orderBy('reference')->get();
    }
}
