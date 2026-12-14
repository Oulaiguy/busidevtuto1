<?php

namespace App\Domain\Costing;

use App\Enums\AllocationMethod;
use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;

/**
 * Moteur de calcul du coût de revient (module 5).
 *
 * Service PHP déterministe, sans base de données ni IA : les mêmes entrées
 * donnent toujours le même résultat, au franc près.
 */
final class CostingEngine
{
    public const UNIT_COST_SCALE = 4;

    /**
     * @param  list<ItemInput>  $items
     * @param  list<ExpenseInput>  $expenses
     *
     * @throws CalculationBlocked
     */
    public function calculate(array $items, array $expenses): CalculationResult
    {
        $itemsById = [];
        foreach ($items as $item) {
            $itemsById[$item->id] = $item;
        }

        $issues = [];
        if ($itemsById === []) {
            $issues[] = new Issue(Issue::NO_ITEMS, "Le conteneur n'a aucun article.");
        }

        $allocations = [];
        $nonIncorporable = [];

        foreach ($expenses as $expense) {
            if (! $expense->incorporable) {
                $nonIncorporable[] = $expense->id;

                continue;
            }

            if ($itemsById === []) {
                continue;
            }

            $amount = $this->wholeFrancs($expense, $issues);
            if ($amount === null) {
                continue;
            }

            $expenseAllocations = match ($expense->method) {
                AllocationMethod::Direct => $this->direct($expense, $amount, $itemsById, $issues),
                AllocationMethod::Manual => $this->manual($expense, $amount, $itemsById, $issues),
                AllocationMethod::Combined => $this->combined($expense, $amount, $itemsById, $issues),
                default => $this->byBasis($expense, $amount, $itemsById, $issues),
            };

            array_push($allocations, ...$expenseAllocations);
        }

        // Charges par article.
        $charges = array_fill_keys(array_keys($itemsById), BigInteger::zero());
        foreach ($allocations as $allocation) {
            $charges[$allocation->itemId] = $charges[$allocation->itemId]->plus($allocation->amount);
        }

        // Règle 12 : un article sans pièce vendable ne peut pas porter de charges.
        foreach ($itemsById as $id => $item) {
            if ($item->sellableQuantity <= 0 && $charges[$id]->isPositive()) {
                $issues[] = new Issue(
                    Issue::NOT_SELLABLE,
                    "« {$item->label} » n'a aucune pièce vendable mais reçoit des charges.",
                    itemIds: [$id],
                );
            }
        }

        if ($issues !== []) {
            throw new CalculationBlocked($issues);
        }

        $landedCosts = [];
        foreach ($itemsById as $id => $item) {
            $total = $item->purchaseXof->plus($charges[$id]);
            $landedCosts[$id] = new LandedCost(
                itemId: $id,
                label: $item->label,
                purchaseXof: $item->purchaseXof,
                chargesXof: $charges[$id],
                totalCostXof: $total,
                sellableQuantity: $item->sellableQuantity,
                unitCost: $item->sellableQuantity > 0
                    ? $total->dividedBy($item->sellableQuantity, self::UNIT_COST_SCALE, RoundingMode::HalfUp)
                    : null,
            );
        }

        ['inputs' => $inputs, 'hash' => $hash] = self::fingerprint($items, $expenses);

        return new CalculationResult(
            allocations: $allocations,
            landedCosts: $landedCosts,
            nonIncorporableExpenseIds: $nonIncorporable,
            inputs: $inputs,
            inputsHash: $hash,
        );
    }

    /**
     * Entrées normalisées et leur empreinte SHA-256 : deux jeux d'entrées identiques
     * ont la même empreinte. Sert à savoir si un calcul est encore à jour.
     *
     * @param  list<ItemInput>  $items
     * @param  list<ExpenseInput>  $expenses
     * @return array{inputs: array<string, mixed>, hash: string}
     */
    public static function fingerprint(array $items, array $expenses): array
    {
        $inputs = [
            'items' => array_map(fn (ItemInput $i) => $i->toArray(), $items),
            'expenses' => array_map(fn (ExpenseInput $e) => $e->toArray(), $expenses),
        ];

        return [
            'inputs' => $inputs,
            'hash' => hash('sha256', json_encode($inputs, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)),
        ];
    }

    /**
     * Valeur de la base d'un article pour une méthode, ou null si elle manque.
     */
    public static function basisOf(ItemInput $item, AllocationMethod $method): ?BigDecimal
    {
        return match ($method) {
            AllocationMethod::PurchaseValue => $item->purchaseXof,
            AllocationMethod::PieceCount => BigDecimal::of($item->sellableQuantity),
            AllocationMethod::CartonCount => BigDecimal::of($item->cartonCount),
            AllocationMethod::Weight => $item->weight,
            AllocationMethod::Volume => $item->volume,
            default => throw new \LogicException("{$method->value} n'est pas une base de répartition."),
        };
    }

    /**
     * @param  list<Issue>  $issues
     */
    private function wholeFrancs(ExpenseInput $expense, array &$issues): ?BigInteger
    {
        $amount = $expense->amountXof->strippedOfTrailingZeros();

        if ($amount->getScale() > 0 || $amount->isNegative()) {
            $issues[] = new Issue(
                Issue::NOT_WHOLE_FRANCS,
                "Le montant XOF de « {$expense->label} » doit être un nombre entier positif de francs.",
                $expense->id,
            );

            return null;
        }

        return $amount->toBigInteger();
    }

    /**
     * Valeur de la base pour chaque article ; null si une base manque ou si le total est nul.
     *
     * @param  array<int|string, ItemInput>  $itemsById
     * @param  list<Issue>  $issues
     * @return array<int|string, BigDecimal>|null
     */
    private function basisValues(ExpenseInput $expense, AllocationMethod $method, array $itemsById, array &$issues): ?array
    {
        $values = [];
        $missing = [];

        foreach ($itemsById as $id => $item) {
            $value = self::basisOf($item, $method);
            if ($value === null) {
                $missing[] = $id;

                continue;
            }
            $values[$id] = $value;
        }

        if ($missing !== []) {
            $labels = implode(', ', array_map(fn ($id) => $itemsById[$id]->label, $missing));
            $issues[] = new Issue(
                Issue::MISSING_BASIS,
                "« {$expense->label} » est répartie selon « {$method->label()} », qui manque pour : {$labels}.",
                $expense->id,
                $missing,
            );

            return null;
        }

        $sum = array_reduce($values, fn (BigDecimal $c, BigDecimal $v) => $c->plus($v), BigDecimal::zero());
        if ($sum->isZero()) {
            $issues[] = new Issue(
                Issue::ZERO_BASIS_TOTAL,
                "« {$expense->label} » : le total de la base « {$method->label()} » est nul.",
                $expense->id,
            );

            return null;
        }

        return $values;
    }

    /**
     * @param  array<int|string, ItemInput>  $itemsById
     * @param  list<Issue>  $issues
     * @return list<Allocation>
     */
    private function byBasis(ExpenseInput $expense, BigInteger $amount, array $itemsById, array &$issues): array
    {
        $values = $this->basisValues($expense, $expense->method, $itemsById, $issues);
        if ($values === null) {
            return [];
        }

        return $this->distribute($expense, $amount, $values);
    }

    /**
     * @param  array<int|string, ItemInput>  $itemsById
     * @param  list<Issue>  $issues
     * @return list<Allocation>
     */
    private function manual(ExpenseInput $expense, BigInteger $amount, array $itemsById, array &$issues): array
    {
        if (! $this->checkItemKeys($expense, $itemsById, $issues)) {
            return [];
        }

        $percents = [];
        foreach ($expense->parameters as $id => $percent) {
            if ($percent === null || $percent->isNegative()) {
                $issues[] = new Issue(Issue::INVALID_PARAMETER, "« {$expense->label} » : pourcentage invalide pour « {$itemsById[$id]->label} ».", $expense->id, [$id]);

                return [];
            }
            $percents[$id] = $percent;
        }

        if (! $this->totalIsHundred($percents)) {
            $issues[] = new Issue(Issue::PERCENT_TOTAL, "« {$expense->label} » : les pourcentages manuels doivent totaliser exactement 100 %.", $expense->id);

            return [];
        }

        return $this->distribute($expense, $amount, $percents);
    }

    /**
     * @param  array<int|string, ItemInput>  $itemsById
     * @param  list<Issue>  $issues
     * @return list<Allocation>
     */
    private function direct(ExpenseInput $expense, BigInteger $amount, array $itemsById, array &$issues): array
    {
        if (! $this->checkItemKeys($expense, $itemsById, $issues)) {
            return [];
        }

        $params = $expense->parameters;

        // Un seul article sans montant : 100 % sur cet article.
        if (count($params) === 1 && reset($params) === null) {
            $params = [array_key_first($params) => BigDecimal::of($amount)];
        }

        $sum = BigDecimal::zero();
        foreach ($params as $id => $value) {
            $value = $value?->strippedOfTrailingZeros();
            if ($value === null || $value->isNegative() || $value->getScale() > 0) {
                $issues[] = new Issue(Issue::INVALID_PARAMETER, "« {$expense->label} » : le montant imputé à « {$itemsById[$id]->label} » doit être un nombre entier positif de francs.", $expense->id, [$id]);

                return [];
            }
            $sum = $sum->plus($value);
        }

        if (! $sum->isEqualTo($amount)) {
            $issues[] = new Issue(Issue::DIRECT_TOTAL, "« {$expense->label} » : les montants imputés ({$sum} F) doivent égaler le montant de la dépense ({$amount} F).", $expense->id);

            return [];
        }

        $allocations = [];
        foreach ($params as $id => $value) {
            $allocations[] = new Allocation(
                expenseId: $expense->id,
                itemId: $id,
                method: AllocationMethod::Direct,
                basis: $value->toBigRational(),
                exactShare: $value->toBigRational(),
                amount: $value->toBigInteger(),
            );
        }

        return $allocations;
    }

    /**
     * Méthode combinée : part exacte = Σ pondération × (base de l'article / total de la base).
     *
     * @param  array<int|string, ItemInput>  $itemsById
     * @param  list<Issue>  $issues
     * @return list<Allocation>
     */
    private function combined(ExpenseInput $expense, BigInteger $amount, array $itemsById, array &$issues): array
    {
        $weights = [];
        foreach ($expense->parameters as $methodValue => $weight) {
            $method = AllocationMethod::tryFrom((string) $methodValue);
            if ($method === null || ! $method->isBasis() || $weight === null || $weight->isNegative()) {
                $issues[] = new Issue(Issue::INVALID_PARAMETER, "« {$expense->label} » : pondération invalide ({$methodValue}).", $expense->id);

                return [];
            }
            $weights[$method->value] = $weight;
        }

        if ($weights === [] || ! $this->totalIsHundred($weights)) {
            $issues[] = new Issue(Issue::PERCENT_TOTAL, "« {$expense->label} » : les pondérations de la méthode combinée doivent totaliser exactement 100 %.", $expense->id);

            return [];
        }

        $shares = array_fill_keys(array_keys($itemsById), BigRational::zero());
        $ok = true;

        foreach ($weights as $methodValue => $weight) {
            $values = $this->basisValues($expense, AllocationMethod::from($methodValue), $itemsById, $issues);
            if ($values === null) {
                $ok = false;

                continue;
            }

            $sum = array_reduce($values, fn (BigDecimal $c, BigDecimal $v) => $c->plus($v), BigDecimal::zero());
            foreach ($values as $id => $value) {
                $shares[$id] = $shares[$id]->plus(
                    $weight->toBigRational()->multipliedBy($value)->dividedBy($sum)->dividedBy(100)
                );
            }
        }

        return $ok ? $this->distribute($expense, $amount, $shares) : [];
    }

    /**
     * @param  array<int|string, BigDecimal|BigRational>  $weights
     * @return list<Allocation>
     */
    private function distribute(ExpenseInput $expense, BigInteger $amount, array $weights): array
    {
        $parts = LargestRemainder::allocate($amount, $weights);

        $allocations = [];
        foreach ($parts as $id => $part) {
            $allocations[] = new Allocation(
                expenseId: $expense->id,
                itemId: $id,
                method: $expense->method,
                basis: $weights[$id]->toBigRational(),
                exactShare: $part['exact'],
                amount: $part['amount'],
            );
        }

        return $allocations;
    }

    /**
     * @param  array<int|string, ItemInput>  $itemsById
     * @param  list<Issue>  $issues
     */
    private function checkItemKeys(ExpenseInput $expense, array $itemsById, array &$issues): bool
    {
        if ($expense->parameters === []) {
            $issues[] = new Issue(Issue::INVALID_PARAMETER, "« {$expense->label} » : aucun article n'est indiqué pour la méthode « {$expense->method->label()} ».", $expense->id);

            return false;
        }

        $unknown = array_values(array_diff(array_keys($expense->parameters), array_keys($itemsById)));
        if ($unknown !== []) {
            $issues[] = new Issue(Issue::UNKNOWN_ITEM, "« {$expense->label} » vise des articles absents du conteneur.", $expense->id, $unknown);

            return false;
        }

        return true;
    }

    /**
     * @param  array<int|string, BigDecimal>  $values
     */
    private function totalIsHundred(array $values): bool
    {
        $sum = array_reduce($values, fn (BigDecimal $c, BigDecimal $v) => $c->plus($v), BigDecimal::zero());

        return $sum->isEqualTo(100);
    }
}
