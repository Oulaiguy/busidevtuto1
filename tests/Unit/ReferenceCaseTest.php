<?php

use App\Domain\Costing\CostingEngine;
use App\Domain\Costing\ExpenseInput;
use App\Domain\Costing\ItemInput;
use App\Domain\Pricing\PriceCalculator;
use App\Enums\AllocationMethod;

/*
 * Cas de test de référence : section 8 du cahier des charges v1.1.
 * Le moteur doit retrouver exactement ces montants.
 */

function referenceItems(): array
{
    return [
        ItemInput::make('led', 'Ampoule LED', 1_200_000, sellableQuantity: 1000, cartonCount: 50),
        ItemInput::make('multi', 'Multiprise', 640_000, sellableQuantity: 390, cartonCount: 40),
        ItemInput::make('inter', 'Interrupteur', 1_000_000, sellableQuantity: 2000, cartonCount: 40),
    ];
}

function referenceExpenses(): array
{
    return [
        ExpenseInput::make('douane', 'Douane', 710_000, AllocationMethod::PurchaseValue),
        ExpenseInput::make('dechargement', 'Déchargement', 130_000, AllocationMethod::CartonCount),
        ExpenseInput::make('divers', 'Divers', 100_000, AllocationMethod::PieceCount),
    ];
}

it('retrouve la répartition de la section 8.2 au franc près', function () {
    $result = (new CostingEngine)->calculate(referenceItems(), referenceExpenses());

    $expected = [
        'led' => ['douane' => 300_000, 'dechargement' => 50_000, 'divers' => 29_499],
        'multi' => ['douane' => 160_000, 'dechargement' => 40_000, 'divers' => 11_504],
        'inter' => ['douane' => 250_000, 'dechargement' => 40_000, 'divers' => 58_997],
    ];

    foreach ($expected as $item => $byExpense) {
        foreach ($byExpense as $expense => $amount) {
            expect((string) $result->allocated($expense, $item))->toBe((string) $amount, "$expense / $item");
        }
    }
});

it('retrouve les coûts totaux et unitaires de la section 8.2', function () {
    $result = (new CostingEngine)->calculate(referenceItems(), referenceExpenses());

    expect((string) $result->landedCost('led')->totalCostXof)->toBe('1579499')
        ->and((string) $result->landedCost('led')->unitCost)->toBe('1579.4990')
        ->and((string) $result->landedCost('multi')->totalCostXof)->toBe('851504')
        ->and((string) $result->landedCost('multi')->unitCost)->toBe('2183.3436')
        ->and((string) $result->landedCost('inter')->totalCostXof)->toBe('1348997')
        ->and((string) $result->landedCost('inter')->unitCost)->toBe('674.4985')
        ->and((string) $result->totalCost())->toBe('3780000')
        ->and((string) $result->totalCharges())->toBe('940000');
});

it('donne le franc restant des frais divers à l’Ampoule LED (plus fort reste 0,525)', function () {
    $result = (new CostingEngine)->calculate(referenceItems(), referenceExpenses());

    $divers = array_values(array_filter($result->allocations, fn ($a) => $a->expenseId === 'divers'));
    $exact = array_map(fn ($a) => (string) $a->exactShareDecimal(3), $divers);

    expect($exact)->toBe(['29498.525', '11504.425', '58997.050']);
});

it('affiche les coûts unitaires arrondis au franc', function () {
    $result = (new CostingEngine)->calculate(referenceItems(), referenceExpenses());

    expect((string) $result->landedCost('led')->displayedUnitCost())->toBe('1579')
        ->and((string) $result->landedCost('multi')->displayedUnitCost())->toBe('2183')
        ->and((string) $result->landedCost('inter')->displayedUnitCost())->toBe('674');
});

it('retrouve les prix de vente théoriques de la section 8.3', function () {
    $result = (new CostingEngine)->calculate(referenceItems(), referenceExpenses());
    $prices = new PriceCalculator;

    $expected = [
        'led' => ['1737.45', '1816.42', '1974.37'],
        'multi' => ['2401.68', '2510.85', '2729.18'],
        'inter' => ['741.95', '775.67', '843.12'],
    ];

    foreach ($expected as $item => [$wholesale, $semi, $retail]) {
        $cost = $result->landedCost($item)->unitCost;
        expect((string) $prices->theoreticalPrice($cost, '0.10'))->toBe($wholesale)
            ->and((string) $prices->theoreticalPrice($cost, '0.15'))->toBe($semi)
            ->and((string) $prices->theoreticalPrice($cost, '0.25'))->toBe($retail);
    }
});

it('arrondit le prix détaillant de l’Ampoule LED à 1 975 F (25 F supérieurs)', function () {
    expect((string) (new PriceCalculator)->roundedPrice('1974.37', 25))->toBe('1975.00');
});
