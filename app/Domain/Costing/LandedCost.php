<?php

namespace App\Domain\Costing;

use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;

/**
 * Coût de revient d'une ligne d'article.
 */
final readonly class LandedCost
{
    public function __construct(
        public int|string $itemId,
        public string $label,
        public BigDecimal $purchaseXof,
        public BigInteger $chargesXof,
        public BigDecimal $totalCostXof,
        public int $sellableQuantity,
        /** Coût unitaire avec 4 décimales (null si aucune pièce vendable). */
        public ?BigDecimal $unitCost,
    ) {}

    /** Coût unitaire affiché, arrondi au franc. */
    public function displayedUnitCost(): ?BigInteger
    {
        return $this->unitCost?->toScale(0, RoundingMode::HalfUp)->toBigInteger();
    }

    /** Coût d'un carton contenant $pieces pièces, 4 décimales. */
    public function cartonCost(int $pieces): ?BigDecimal
    {
        return $this->unitCost?->multipliedBy($pieces)->toScale(4, RoundingMode::HalfUp);
    }
}
