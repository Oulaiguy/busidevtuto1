<?php

namespace App\Services\Pricing;

use App\Domain\Pricing\PriceCalculator;
use App\Enums\CartonMode;
use App\Models\CostCalculation;
use App\Models\PricingTier;
use App\Models\Setting;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Grille tarifaire d'un calcul (module 6) et rentabilité prévisionnelle (module 7).
 *
 * Le prix théorique est toujours calculé et conservé ; le prix retenu est le prix
 * arrondi quand un pas d'arrondi est choisi, sinon le prix théorique.
 */
final class PriceGrid
{
    public function __construct(private readonly PriceCalculator $prices) {}

    /** @return Collection<int, PricingTier> */
    public function tiers(): Collection
    {
        return PricingTier::with('rules')->orderBy('position')->get();
    }

    /** @return array{step: ?int, upward: bool} */
    public function rounding(): array
    {
        $step = Setting::get('pricing.rounding_step');

        return [
            'step' => in_array((int) $step, PriceCalculator::ALLOWED_STEPS, true) ? (int) $step : null,
            'upward' => (bool) Setting::get('pricing.rounding_upward', true),
        ];
    }

    /**
     * Lignes de la grille : une par article vendable, avec un prix par niveau.
     *
     * @return list<array<string, mixed>>
     */
    public function build(CostCalculation $calculation, ?Collection $tiers = null, ?array $rounding = null): array
    {
        $tiers ??= $this->tiers();
        $rounding ??= $this->rounding();

        $landed = $calculation->landedCosts()->with(['item.product.category'])->get();
        $rows = [];

        foreach ($landed as $l) {
            if ($l->sellable_quantity === 0) {
                continue;
            }
            $item = $l->item;
            $product = $item->product;
            $cost = BigDecimal::of($l->unit_cost);
            $qty = $l->sellable_quantity;
            $piecesPerCarton = $item->carton_mode === CartonMode::Uniform ? (int) $item->uniform_pieces_per_carton : null;

            $cells = [];
            foreach ($tiers as $tier) {
                [$margin, $source] = $this->marginFor($tier, $product);
                $theoretical = $this->prices->theoreticalPrice($cost, $margin);
                $rounded = $rounding['step'] ? $this->prices->roundedPrice($theoretical, $rounding['step'], $rounding['upward']) : null;
                $price = $rounded ?? $theoretical;
                $unitMargin = $price->minus($cost);

                $cells[$tier->id] = [
                    'margin' => BigDecimal::of($margin),
                    'source' => $source,
                    'theoretical' => $theoretical,
                    'rounded' => $rounded,
                    'price' => $price,
                    'unit_margin' => $unitMargin,
                    'margin_on_cost' => $this->prices->marginOnCost($price, $cost),
                    'markup' => $price->isZero() ? null : $this->prices->markupRate($price, $cost),
                    'below_cost' => $this->prices->isBelowCost($price, $cost),
                    'carton_price' => $tier->threshold_unit === 'carton' && $piecesPerCarton ? $price->multipliedBy($piecesPerCarton) : null,
                    'revenue' => $price->multipliedBy($qty),
                    'profit' => $unitMargin->multipliedBy($qty),
                ];
            }

            $rows[] = [
                'item_id' => $item->id,
                'product_id' => $product->id,
                'reference' => $product->reference,
                'label' => $product->name,
                'category' => $product->category?->name,
                'sellable' => $qty,
                'pieces_per_carton' => $piecesPerCarton,
                'purchase_unit' => BigDecimal::of($l->purchase_xof)->dividedBy($qty, 2, RoundingMode::HalfUp),
                'charges_unit' => BigDecimal::of($l->charges_xof)->dividedBy($qty, 2, RoundingMode::HalfUp),
                'cost' => $cost,
                'cells' => $cells,
            ];
        }

        return $rows;
    }

    /**
     * Marge applicable et son origine : article, catégorie ou niveau.
     *
     * @return array{0: string, 1: 'product'|'category'|'tier'}
     */
    public function marginFor(PricingTier $tier, $product): array
    {
        if ($rule = $tier->rules->firstWhere('product_id', $product->id)) {
            return [$rule->margin, 'product'];
        }
        if ($product->product_category_id
            && $rule = $tier->rules->where('product_id', null)->firstWhere('product_category_id', $product->product_category_id)) {
            return [$rule->margin, 'category'];
        }

        return [$tier->default_margin, 'tier'];
    }

    /**
     * Rentabilité prévisionnelle pour une répartition des ventes entre niveaux.
     *
     * @param  array<int, BigDecimal|string>  $shares  part de chaque niveau (fractions, total 1)
     * @return array{revenue: BigDecimal, cost: BigDecimal, profit: BigDecimal, margin_rate: ?BigDecimal, margin_on_cost: ?BigDecimal}
     */
    public function scenario(array $rows, array $shares, BigDecimal|string $totalCost): array
    {
        $revenue = BigDecimal::zero();
        foreach ($rows as $row) {
            foreach ($shares as $tierId => $share) {
                $revenue = $revenue->plus($row['cells'][$tierId]['revenue']->multipliedBy($share));
            }
        }
        $revenue = $revenue->toScale(0, RoundingMode::HalfUp);
        $cost = BigDecimal::of($totalCost)->toScale(0, RoundingMode::HalfUp);
        $profit = $revenue->minus($cost);

        return [
            'revenue' => $revenue,
            'cost' => $cost,
            'profit' => $profit,
            'margin_rate' => $revenue->isZero() ? null : $profit->dividedBy($revenue, 4, RoundingMode::HalfUp),
            'margin_on_cost' => $cost->isZero() ? null : $profit->dividedBy($cost, 4, RoundingMode::HalfUp),
        ];
    }

    /**
     * Grille enregistrée du calcul : date et écart avec les prix calculés ; null si jamais enregistrée.
     *
     * @return array{at: Carbon, changed: bool}|null
     */
    public function savedState(CostCalculation $calculation, array $rows): ?array
    {
        $saved = $calculation->sellingPrices()->get();
        if ($saved->isEmpty()) {
            return null;
        }
        $changed = false;
        foreach ($rows as $row) {
            foreach ($row['cells'] as $tierId => $cell) {
                $s = $saved->first(fn ($p) => $p->container_item_id === $row['item_id'] && $p->pricing_tier_id === $tierId);
                if (! $s || ! BigDecimal::of($s->rounded_price ?? $s->theoretical_price)->isEqualTo($cell['price'])) {
                    $changed = true;
                }
            }
        }

        return ['at' => $saved->max('updated_at'), 'changed' => $changed];
    }

    /** Les cellules dont le prix retenu est inférieur au coût de revient. */
    public function belowCost(array $rows): array
    {
        $found = [];
        foreach ($rows as $row) {
            foreach ($row['cells'] as $tierId => $cell) {
                if ($cell['below_cost']) {
                    $found[] = ['item_id' => $row['item_id'], 'label' => $row['label'], 'tier_id' => $tierId];
                }
            }
        }

        return $found;
    }
}
