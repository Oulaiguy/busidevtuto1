<?php

use App\Domain\Costing\CalculationBlocked;
use App\Domain\Costing\CostingEngine;
use App\Domain\Costing\ExpenseInput;
use App\Domain\Costing\Issue;
use App\Domain\Costing\ItemInput;
use App\Domain\Costing\LargestRemainder;
use App\Enums\AllocationMethod;
use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;

/*
 * Règles de gestion de la section 11 couvertes par le moteur.
 */

function items(): array
{
    return [
        ItemInput::make(1, 'A', 100_000, sellableQuantity: 100, cartonCount: 5, weight: '50', volume: '1.5'),
        ItemInput::make(2, 'B', 300_000, sellableQuantity: 50, cartonCount: 10, weight: '150', volume: '0.5'),
        ItemInput::make(3, 'C', 600_000, sellableQuantity: 30, cartonCount: 15, weight: '300', volume: '1'),
    ];
}

function blockedIssues(callable $fn): array
{
    try {
        $fn();
    } catch (CalculationBlocked $e) {
        return array_map(fn (Issue $i) => $i->code, $e->issues);
    }

    throw new RuntimeException('Le calcul aurait dû être bloqué.');
}

dataset('méthodes de base', [
    'valeur d’achat' => [AllocationMethod::PurchaseValue, [10_000, 30_000, 60_000]],
    'nombre de pièces' => [AllocationMethod::PieceCount, [55_555, 27_778, 16_667]],
    'poids' => [AllocationMethod::Weight, [10_000, 30_000, 60_000]],
    'volume' => [AllocationMethod::Volume, [50_000, 16_667, 33_333]],
    'nombre de cartons' => [AllocationMethod::CartonCount, [16_667, 33_333, 50_000]],
]);

it('répartit selon chaque méthode de base (règle 5)', function (AllocationMethod $method, array $expected) {
    $result = (new CostingEngine)->calculate(items(), [ExpenseInput::make('e', 'Frais', 100_000, $method)]);

    expect([
        $result->allocated('e', 1)->toInt(),
        $result->allocated('e', 2)->toInt(),
        $result->allocated('e', 3)->toInt(),
    ])->toBe($expected);
})->with('méthodes de base');

it('impute directement 100 % sur un seul article', function () {
    $result = (new CostingEngine)->calculate(items(), [
        ExpenseInput::make('e', 'Réparation', 45_000, AllocationMethod::Direct, parameters: [2 => null]),
    ]);

    expect($result->allocated('e', 2)->toInt())->toBe(45_000)
        ->and($result->allocated('e', 1)->toInt())->toBe(0);
});

it('impute directement des montants saisis par article', function () {
    $result = (new CostingEngine)->calculate(items(), [
        ExpenseInput::make('e', 'Certification', 45_000, AllocationMethod::Direct, parameters: [1 => 15_000, 3 => 30_000]),
    ]);

    expect($result->allocated('e', 1)->toInt())->toBe(15_000)
        ->and($result->allocated('e', 3)->toInt())->toBe(30_000);
});

it('bloque une imputation directe dont la somme diffère de la dépense', function () {
    expect(blockedIssues(fn () => (new CostingEngine)->calculate(items(), [
        ExpenseInput::make('e', 'Certification', 45_000, AllocationMethod::Direct, parameters: [1 => 15_000, 3 => 20_000]),
    ])))->toBe([Issue::DIRECT_TOTAL]);
});

it('répartit selon des pourcentages manuels', function () {
    $result = (new CostingEngine)->calculate(items(), [
        ExpenseInput::make('e', 'Transit', 10_001, AllocationMethod::Manual, parameters: [1 => '50', 2 => '25', 3 => '25']),
    ]);

    expect($result->totalAllocated('e')->toInt())->toBe(10_001)
        ->and($result->allocated('e', 1)->toInt())->toBe(5_001);
});

it('exige que les pourcentages manuels totalisent exactement 100 % (règle 13)', function () {
    expect(blockedIssues(fn () => (new CostingEngine)->calculate(items(), [
        ExpenseInput::make('e', 'Transit', 10_000, AllocationMethod::Manual, parameters: [1 => '50', 2 => '49.99']),
    ])))->toBe([Issue::PERCENT_TOTAL]);
});

it('combine plusieurs bases selon leurs pondérations', function () {
    // 50 % valeur + 50 % poids : les deux bases donnent ici 10/30/60 %.
    $result = (new CostingEngine)->calculate(items(), [
        ExpenseInput::make('e', 'Fret', 100_000, AllocationMethod::Combined, parameters: ['purchase_value' => 50, 'weight' => 50]),
    ]);
    expect([$result->allocated('e', 1)->toInt(), $result->allocated('e', 2)->toInt(), $result->allocated('e', 3)->toInt()])
        ->toBe([10_000, 30_000, 60_000]);

    // 50 % valeur (10/30/60) + 50 % volume (50/16,67/33,33).
    $result = (new CostingEngine)->calculate(items(), [
        ExpenseInput::make('e', 'Fret', 100_000, AllocationMethod::Combined, parameters: ['purchase_value' => 50, 'volume' => 50]),
    ]);
    expect([$result->allocated('e', 1)->toInt(), $result->allocated('e', 2)->toInt(), $result->allocated('e', 3)->toInt()])
        ->toBe([30_000, 23_333, 46_667]);
});

it('exige que les pondérations combinées totalisent 100 % (règle 13)', function () {
    expect(blockedIssues(fn () => (new CostingEngine)->calculate(items(), [
        ExpenseInput::make('e', 'Fret', 100_000, AllocationMethod::Combined, parameters: ['purchase_value' => 60, 'weight' => 50]),
    ])))->toBe([Issue::PERCENT_TOTAL]);
});

it('refuse une méthode non élémentaire dans une combinaison', function () {
    expect(blockedIssues(fn () => (new CostingEngine)->calculate(items(), [
        ExpenseInput::make('e', 'Fret', 100_000, AllocationMethod::Combined, parameters: ['manual' => 100]),
    ])))->toBe([Issue::INVALID_PARAMETER]);
});

it('répartit chaque dépense au franc près, quels que soient les montants (règle 6)', function () {
    mt_srand(20261214);
    foreach (range(1, 200) as $_) {
        $amount = mt_rand(1, 50_000_000);
        $items = [];
        foreach (range(1, mt_rand(1, 12)) as $i) {
            $items[] = ItemInput::make($i, "Article $i", mt_rand(1, 9_000_000), mt_rand(1, 5000), mt_rand(1, 300), (string) mt_rand(1, 99999), (string) mt_rand(1, 99999));
        }
        $methods = [AllocationMethod::PurchaseValue, AllocationMethod::PieceCount, AllocationMethod::Weight, AllocationMethod::Volume, AllocationMethod::CartonCount];
        $method = $methods[array_rand($methods)];

        $result = (new CostingEngine)->calculate($items, [ExpenseInput::make('e', 'Frais', $amount, $method)]);

        expect($result->totalAllocated('e')->toInt())->toBe($amount);
    }
});

it('départage les restes égaux de façon déterministe', function () {
    $parts = LargestRemainder::allocate(BigInteger::of(100), ['a' => BigDecimal::one(), 'b' => BigDecimal::one(), 'c' => BigDecimal::one()]);

    expect(array_map(fn ($p) => $p['amount']->toInt(), $parts))->toBe(['a' => 34, 'b' => 33, 'c' => 33]);
});

it('exclut les dépenses non incorporables du coût de revient (règle 7)', function () {
    $result = (new CostingEngine)->calculate(items(), [
        ExpenseInput::make('douane', 'Douane', 100_000, AllocationMethod::PurchaseValue),
        ExpenseInput::make('tva', 'TVA déductible', 180_000, AllocationMethod::PurchaseValue, incorporable: false),
    ]);

    expect($result->totalCharges()->toInt())->toBe(100_000)
        ->and($result->nonIncorporableExpenseIds)->toBe(['tva'])
        ->and($result->totalAllocated('tva')->toInt())->toBe(0);
});

it('calcule le coût unitaire sur la quantité vendable (règle 9)', function () {
    // 400 reçues, 10 endommagées → 390 vendables.
    $result = (new CostingEngine)->calculate(
        [ItemInput::make(1, 'Multiprise', 640_000, sellableQuantity: 390, cartonCount: 40)],
        [ExpenseInput::make('e', 'Douane', 211_504, AllocationMethod::PurchaseValue)],
    );

    expect((string) $result->landedCost(1)->unitCost)->toBe('2183.3436');
});

it('bloque le calcul si une base manque et liste les articles concernés (règle 11)', function () {
    $items = items();
    $items[1] = ItemInput::make(2, 'B', 300_000, 50, 10, weight: null);

    try {
        (new CostingEngine)->calculate($items, [ExpenseInput::make('e', 'Fret', 100_000, AllocationMethod::Weight)]);
        $this->fail('Le calcul aurait dû être bloqué.');
    } catch (CalculationBlocked $e) {
        expect($e->issues)->toHaveCount(1)
            ->and($e->issues[0]->code)->toBe(Issue::MISSING_BASIS)
            ->and($e->issues[0]->itemIds)->toBe([2])
            ->and($e->getMessage())->toContain('B');
    }
});

it('ne bloque pas une base manquante si aucune dépense ne l’utilise', function () {
    $items = [ItemInput::make(1, 'A', 1000, 10, 1, weight: null)];

    $result = (new CostingEngine)->calculate($items, [ExpenseInput::make('e', 'Douane', 100, AllocationMethod::PurchaseValue)]);

    expect($result->totalCharges()->toInt())->toBe(100);
});

it('bloque si un article sans pièce vendable reçoit des charges (règle 12)', function () {
    $items = [
        ItemInput::make(1, 'A', 1000, sellableQuantity: 10, cartonCount: 1),
        ItemInput::make(2, 'Tout cassé', 1000, sellableQuantity: 0, cartonCount: 1),
    ];

    expect(blockedIssues(fn () => (new CostingEngine)->calculate($items, [
        ExpenseInput::make('e', 'Douane', 1000, AllocationMethod::PurchaseValue),
    ])))->toBe([Issue::NOT_SELLABLE]);
});

it('refuse un montant XOF qui n’est pas un nombre entier de francs', function () {
    expect(blockedIssues(fn () => (new CostingEngine)->calculate(items(), [
        ExpenseInput::make('e', 'Douane', '1000.50', AllocationMethod::PurchaseValue),
    ])))->toBe([Issue::NOT_WHOLE_FRANCS]);
});

it('liste toutes les anomalies en une fois', function () {
    $items = [ItemInput::make(1, 'A', 1000, 10, 1, weight: null, volume: null)];

    expect(blockedIssues(fn () => (new CostingEngine)->calculate($items, [
        ExpenseInput::make('a', 'Fret', 1000, AllocationMethod::Weight),
        ExpenseInput::make('b', 'Assurance', 1000, AllocationMethod::Volume),
    ])))->toBe([Issue::MISSING_BASIS, Issue::MISSING_BASIS]);
});

it('est reproductible : mêmes entrées, même résultat et même empreinte (règle 15)', function () {
    $engine = new CostingEngine;
    $expenses = [
        ExpenseInput::make('a', 'Fret', 1_234_567, AllocationMethod::Volume),
        ExpenseInput::make('b', 'Douane', 987_654, AllocationMethod::Combined, parameters: ['purchase_value' => '70', 'piece_count' => '30']),
    ];

    $first = $engine->calculate(items(), $expenses);
    $second = $engine->calculate(items(), $expenses);

    expect($second->inputsHash)->toBe($first->inputsHash)
        ->and(array_map(fn ($a) => (string) $a->amount, $second->allocations))
        ->toBe(array_map(fn ($a) => (string) $a->amount, $first->allocations));

    $changed = $engine->calculate(items(), [ExpenseInput::make('a', 'Fret', 1_234_568, AllocationMethod::Volume)]);
    expect($changed->inputsHash)->not->toBe($first->inputsHash);
});

it('calcule le coût d’un carton à partir du coût unitaire', function () {
    $result = (new CostingEngine)->calculate(
        [ItemInput::make(1, 'Ampoule LED', 1_200_000, 1000, 50)],
        [ExpenseInput::make('e', 'Frais', 379_499, AllocationMethod::PurchaseValue)],
    );

    expect((string) $result->landedCost(1)->cartonCost(20))->toBe('31589.9800')
        ->and((string) $result->landedCost(1)->cartonCost(18))->toBe('28430.9820');
});
