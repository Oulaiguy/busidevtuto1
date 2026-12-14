<?php

namespace App\Services\Pricing;

use App\Enums\CalculationStatus;
use App\Models\CostCalculation;
use App\Models\PricingRule;
use App\Models\PricingTier;
use App\Models\Setting;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Enregistrement des marges, des niveaux, de l'arrondi et des grilles tarifaires.
 */
final class PricingService
{
    /** Marge sur coût admise : de −90 % à +1 000 %. */
    public const MIN_MARGIN = '-0.9';

    public const MAX_MARGIN = '10';

    public function __construct(private readonly PriceGrid $grid) {}

    /**
     * Enregistre la grille d'un calcul validé (remplace la précédente).
     * Un prix inférieur au coût exige une confirmation explicite (règle 16).
     */
    public function saveGrid(CostCalculation $calculation, User $user, bool $confirmBelowCost = false): int
    {
        if ($calculation->status !== CalculationStatus::Validated) {
            throw ValidationException::withMessages([
                'grid' => 'La grille ne peut être enregistrée que sur un calcul validé.',
            ]);
        }

        $tiers = $this->grid->tiers();
        $rounding = $this->grid->rounding();
        $rows = $this->grid->build($calculation, $tiers, $rounding);
        $below = $this->grid->belowCost($rows);

        if ($below && ! $confirmBelowCost) {
            throw ValidationException::withMessages([
                'confirm_below_cost' => count($below).' prix sont inférieurs au coût de revient : confirmez pour enregistrer.',
            ]);
        }

        DB::transaction(function () use ($calculation, $rows, $rounding, $user, $below) {
            $calculation->sellingPrices()->delete();

            foreach ($rows as $row) {
                foreach ($row['cells'] as $tierId => $cell) {
                    $calculation->sellingPrices()->create([
                        'container_item_id' => $row['item_id'],
                        'pricing_tier_id' => $tierId,
                        'margin' => (string) $cell['margin'],
                        'theoretical_price' => (string) $cell['theoretical'],
                        'rounded_price' => $cell['rounded'] ? (string) $cell['rounded'] : null,
                        'rounding_step' => $rounding['step'],
                        'below_cost_confirmed' => $cell['below_cost'],
                    ]);
                }
            }

            activity('finance')->performedOn($calculation)->causedBy($user)
                ->withProperties(['below_cost' => count($below), 'rounding' => $rounding])
                ->log("Grille tarifaire enregistrée (version {$calculation->version})");
        });

        return count($rows);
    }

    /**
     * Fixe (ou retire, avec null) la marge d'un niveau pour un article ou une catégorie.
     */
    public function setRule(PricingTier $tier, ?int $productId, ?int $categoryId, ?string $margin): void
    {
        if (($productId === null) === ($categoryId === null)) {
            throw new \InvalidArgumentException('Une marge spécifique vise un article ou une catégorie.');
        }

        $match = ['pricing_tier_id' => $tier->id, 'product_id' => $productId, 'product_category_id' => $productId ? null : $categoryId];

        if ($margin === null) {
            PricingRule::where($match)->get()->each->delete();

            return;
        }

        $this->checkMargin($margin, 'margin');
        $rule = PricingRule::firstOrNew($match);
        $rule->margin = $margin;
        $rule->save();
    }

    public function updateTier(PricingTier $tier, array $data): void
    {
        $this->checkMargin($data['default_margin'], 'default_margin');
        if ($data['max_quantity'] !== null && $data['max_quantity'] < $data['min_quantity']) {
            throw ValidationException::withMessages(['max_quantity' => 'Le maximum doit être supérieur ou égal au minimum.']);
        }

        $tier->update($data);
    }

    public function setRounding(?int $step, bool $upward): void
    {
        Setting::put('pricing.rounding_step', $step ?? 0); // 0 : pas d'arrondi
        Setting::put('pricing.rounding_upward', $upward);
        activity('finance')->causedBy(auth()->user())
            ->withProperties(['step' => $step, 'upward' => $upward])
            ->log('Arrondi des prix modifié');
    }

    private function checkMargin(string $margin, string $key): void
    {
        $value = BigDecimal::of($margin);
        if ($value->isLessThan(self::MIN_MARGIN) || $value->isGreaterThan(self::MAX_MARGIN)) {
            throw ValidationException::withMessages([$key => 'La marge doit être comprise entre −90 % et 1 000 %.']);
        }
    }
}
