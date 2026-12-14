<?php

namespace App\Domain\Costing;

use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;

/**
 * Résultat complet d'un calcul, avec l'empreinte de ses entrées.
 */
final readonly class CalculationResult
{
    /**
     * @param  list<Allocation>  $allocations
     * @param  array<int|string, LandedCost>  $landedCosts  indexé par identifiant de ligne
     * @param  list<int|string>  $nonIncorporableExpenseIds
     * @param  array<string, mixed>  $inputs  Entrées normalisées (pour reproduire le calcul)
     */
    public function __construct(
        public array $allocations,
        public array $landedCosts,
        public array $nonIncorporableExpenseIds,
        public array $inputs,
        public string $inputsHash,
    ) {}

    public function landedCost(int|string $itemId): LandedCost
    {
        return $this->landedCosts[$itemId];
    }

    /** Montant attribué à un article pour une dépense. */
    public function allocated(int|string $expenseId, int|string $itemId): BigInteger
    {
        foreach ($this->allocations as $allocation) {
            if ($allocation->expenseId === $expenseId && $allocation->itemId === $itemId) {
                return $allocation->amount;
            }
        }

        return BigInteger::zero();
    }

    /** Somme répartie pour une dépense. */
    public function totalAllocated(int|string $expenseId): BigInteger
    {
        $sum = BigInteger::zero();
        foreach ($this->allocations as $allocation) {
            if ($allocation->expenseId === $expenseId) {
                $sum = $sum->plus($allocation->amount);
            }
        }

        return $sum;
    }

    public function totalPurchase(): BigDecimal
    {
        return array_reduce($this->landedCosts, fn (BigDecimal $c, LandedCost $l) => $c->plus($l->purchaseXof), BigDecimal::zero());
    }

    public function totalCharges(): BigInteger
    {
        return array_reduce($this->landedCosts, fn (BigInteger $c, LandedCost $l) => $c->plus($l->chargesXof), BigInteger::zero());
    }

    public function totalCost(): BigDecimal
    {
        return array_reduce($this->landedCosts, fn (BigDecimal $c, LandedCost $l) => $c->plus($l->totalCostXof), BigDecimal::zero());
    }
}
