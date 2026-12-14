<?php

use App\Domain\Pricing\PriceCalculator;

it('applique la marge sur coût (exemple du module 6 : 1 900 F + 10 % = 2 090 F)', function () {
    expect((string) (new PriceCalculator)->theoreticalPrice('1900', '0.10'))->toBe('2090.00');
});

it('calcule la marge sur coût et le taux de marque', function () {
    $p = new PriceCalculator;

    expect((string) $p->marginOnCost('2090', '1900'))->toBe('0.1000')
        ->and((string) $p->markupRate('2090', '1900'))->toBe('0.0909');
});

it('propose un prix arrondi aux pas autorisés', function (int $step, string $up, string $nearest) {
    $p = new PriceCalculator;

    expect((string) $p->roundedPrice('1974.37', $step))->toBe($up)
        ->and((string) $p->roundedPrice('1974.37', $step, upward: false))->toBe($nearest);
})->with([
    [5, '1975.00', '1975.00'],
    [25, '1975.00', '1975.00'],
    [50, '2000.00', '1950.00'],
    [100, '2000.00', '2000.00'],
]);

it('refuse un pas d’arrondi non prévu', function () {
    (new PriceCalculator)->roundedPrice('1974.37', 10);
})->throws(InvalidArgumentException::class);

it('signale un prix inférieur au coût de revient (règle 16)', function () {
    $p = new PriceCalculator;

    expect($p->isBelowCost('1500', '1579.4990'))->toBeTrue()
        ->and($p->isBelowCost('1579.50', '1579.4990'))->toBeFalse();
});
