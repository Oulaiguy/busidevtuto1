<?php

namespace App\Domain\Pricing;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use InvalidArgumentException;

/**
 * Calculs de prix de vente (module 6). Les marges sont des fractions : 0.10 = 10 %.
 */
final class PriceCalculator
{
    public const PRICE_SCALE = 2;

    public const ALLOWED_STEPS = [5, 25, 50, 100];

    /**
     * Prix théorique = coût × (1 + marge sur coût), arrondi au centime.
     */
    public function theoreticalPrice(BigDecimal|string $unitCost, BigDecimal|string $margin): BigDecimal
    {
        return BigDecimal::of($unitCost)
            ->multipliedBy(BigDecimal::one()->plus($margin))
            ->toScale(self::PRICE_SCALE, RoundingMode::HalfUp);
    }

    /**
     * Prix arrondi commercial au multiple de $step : au-dessus (par défaut) ou au plus proche.
     */
    public function roundedPrice(BigDecimal|string $price, int $step, bool $upward = true): BigDecimal
    {
        if (! in_array($step, self::ALLOWED_STEPS, true)) {
            throw new InvalidArgumentException('Pas d\'arrondi autorisé : '.implode(', ', self::ALLOWED_STEPS).' F.');
        }

        $units = BigDecimal::of($price)->dividedBy($step, 0, $upward ? RoundingMode::Ceiling : RoundingMode::HalfUp);

        return $units->multipliedBy($step)->toScale(self::PRICE_SCALE);
    }

    /** Marge sur coût = (prix − coût) / coût. */
    public function marginOnCost(BigDecimal|string $price, BigDecimal|string $unitCost): BigDecimal
    {
        $cost = BigDecimal::of($unitCost);

        return BigDecimal::of($price)->minus($cost)->dividedBy($cost, 4, RoundingMode::HalfUp);
    }

    /** Taux de marque = (prix − coût) / prix. */
    public function markupRate(BigDecimal|string $price, BigDecimal|string $unitCost): BigDecimal
    {
        $price = BigDecimal::of($price);

        return $price->minus($unitCost)->dividedBy($price, 4, RoundingMode::HalfUp);
    }

    /** Un prix inférieur au coût de revient doit être signalé et confirmé (règle 16). */
    public function isBelowCost(BigDecimal|string $price, BigDecimal|string $unitCost): bool
    {
        return BigDecimal::of($price)->isLessThan($unitCost);
    }
}
