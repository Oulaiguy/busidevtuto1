<?php

namespace App\Domain\Costing;

use App\Enums\AllocationMethod;
use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;

/**
 * Part d'une dépense attribuée à une ligne d'article.
 */
final readonly class Allocation
{
    public function __construct(
        public int|string $expenseId,
        public int|string $itemId,
        public AllocationMethod $method,
        public BigRational $basis,
        public BigRational $exactShare,
        public BigInteger $amount,
    ) {}

    public function exactShareDecimal(int $scale = 6): BigDecimal
    {
        return $this->exactShare->toScale($scale, RoundingMode::HalfUp);
    }

    public function basisDecimal(int $scale = 6): BigDecimal
    {
        return $this->basis->toScale($scale, RoundingMode::HalfUp);
    }
}
