<?php

use App\Enums\Role;
use App\Models\Container;
use App\Models\PricingRule;
use App\Models\PricingTier;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Services\Costing\CostCalculationService;
use App\Services\Pricing\PriceGrid;
use App\Services\Pricing\PricingService;
use Database\Seeders\DemoSeeder;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;

beforeEach(function () {
    $this->seed(DemoSeeder::class);
    $this->container = Container::where('internal_reference', 'DEMO-001')->firstOrFail();
    $this->admin = User::role(Role::Admin->value)->firstOrFail();
    $this->accountant = User::role(Role::Accountant->value)->firstOrFail();
    $this->sales = User::role(Role::Sales->value)->firstOrFail();
    $this->viewer = User::role(Role::Viewer->value)->firstOrFail();
    $this->calc = app(CostCalculationService::class)->calculate($this->container, $this->admin);
    $this->grid = app(PriceGrid::class);
    $this->tier = fn (string $code) => PricingTier::where('code', $code)->firstOrFail();
});

function gridPrices(array $rows, string $key = 'theoretical'): array
{
    $tiers = PricingTier::orderBy('position')->pluck('code', 'id');
    $out = [];
    foreach ($rows as $row) {
        foreach ($row['cells'] as $tierId => $cell) {
            $out[$row['label']][$tiers[$tierId]] = (string) $cell[$key];
        }
    }

    return $out;
}

test('prix théoriques de la section 8.3', function () {
    $rows = $this->grid->build($this->calc);

    expect(gridPrices($rows))->toBe([
        'Ampoule LED' => ['wholesale' => '1737.45', 'semi_wholesale' => '1816.42', 'retail' => '1974.37'],
        'Multiprise' => ['wholesale' => '2401.68', 'semi_wholesale' => '2510.85', 'retail' => '2729.18'],
        'Interrupteur' => ['wholesale' => '741.95', 'semi_wholesale' => '775.67', 'retail' => '843.12'],
    ]);
});

test('arrondi à 25 F supérieurs : l’ampoule détaillant à 1 975 F, le théorique conservé', function () {
    Setting::put('pricing.rounding_step', 25);
    Setting::put('pricing.rounding_upward', true);
    $rows = $this->grid->build($this->calc);
    $cell = $rows[0]['cells'][($this->tier)('retail')->id];

    expect((string) $cell['rounded'])->toBe('1975.00')
        ->and((string) $cell['theoretical'])->toBe('1974.37')
        ->and((string) $cell['price'])->toBe('1975.00');
});

test('sans arrondi, le prix retenu est le prix théorique', function () {
    Setting::put('pricing.rounding_step', 0);
    $cell = $this->grid->build($this->calc)[0]['cells'][($this->tier)('retail')->id];

    expect($cell['rounded'])->toBeNull()->and((string) $cell['price'])->toBe('1974.37');
});

test('marge : article, sinon catégorie, sinon niveau', function () {
    $retail = ($this->tier)('retail');
    $led = Product::where('name', 'Ampoule LED')->firstOrFail();
    $service = app(PricingService::class);
    Setting::put('pricing.rounding_step', 0);

    expect($this->grid->marginFor($retail->fresh('rules'), $led))->toBe(['0.2500', 'tier']);

    if ($led->product_category_id) {
        $service->setRule($retail, null, $led->product_category_id, '0.30');
        expect($this->grid->marginFor($retail->fresh('rules'), $led))->toBe(['0.3000', 'category']);
    }

    $service->setRule($retail, $led->id, null, '0.20');
    expect($this->grid->marginFor($retail->fresh('rules'), $led))->toBe(['0.2000', 'product']);

    $service->setRule($retail, $led->id, null, null);
    expect(PricingRule::where('product_id', $led->id)->exists())->toBeFalse();
});

test('scénarios : chiffre d’affaires et bénéfice prévisionnels', function () {
    Setting::put('pricing.rounding_step', 0);
    $rows = $this->grid->build($this->calc);
    $wholesale = ($this->tier)('wholesale')->id;

    $s = $this->grid->scenario($rows, [$wholesale => '1'], $this->calc->total_cost_xof);

    // 1000 × 1737,45 + 390 × 2401,68 + 2000 × 741,95
    expect((string) $s['revenue'])->toBe('4158005')
        ->and((string) $s['cost'])->toBe('3780000')
        ->and((string) $s['profit'])->toBe('378005');
});

test('la grille s’enregistre seulement sur un calcul validé', function () {
    app(PricingService::class)->saveGrid($this->calc, $this->admin);
})->throws(ValidationException::class);

test('un prix sous le coût doit être confirmé (règle 16)', function () {
    app(CostCalculationService::class)->validate($this->calc, $this->admin);
    $service = app(PricingService::class);
    $led = Product::where('name', 'Ampoule LED')->firstOrFail();
    $service->setRule(($this->tier)('wholesale'), $led->id, null, '-0.05');

    expect(fn () => $service->saveGrid($this->calc->fresh(), $this->admin))->toThrow(ValidationException::class);

    expect($service->saveGrid($this->calc->fresh(), $this->admin, true))->toBe(3)
        ->and($this->calc->sellingPrices()->count())->toBe(9)
        ->and($this->calc->sellingPrices()->where('below_cost_confirmed', true)->count())->toBe(1);
});

test('une marge hors limites est refusée', function () {
    app(PricingService::class)->setRule(($this->tier)('retail'), Product::first()->id, null, '-0.95');
})->throws(ValidationException::class);

test('écran : le commercial modifie la marge d’un article et enregistre la grille', function () {
    app(CostCalculationService::class)->validate($this->calc, $this->admin);
    Setting::put('pricing.rounding_step', 0);
    $this->actingAs($this->sales);
    $item = $this->container->items()->whereHas('product', fn ($q) => $q->where('name', 'Ampoule LED'))->firstOrFail();
    $retail = ($this->tier)('retail');

    Volt::test('pages.containers.prices', ['container' => $this->container])
        ->assertSee("1\u{202F}974,37")
        ->call('editMargin', $item->id, $retail->id)
        ->assertSet('marginInput', '25,00')
        ->set('marginInput', '30')
        ->call('saveMargin')
        ->assertHasNoErrors()
        ->assertSee("2\u{202F}053,35") // 1579,4990 × 1,30
        ->call('saveGrid')
        ->assertHasNoErrors()
        ->assertSee('Grille tarifaire enregistrée');

    expect($this->calc->sellingPrices()->where('container_item_id', $item->id)->where('pricing_tier_id', $retail->id)->value('theoretical_price'))
        ->toBe('2053.35');
});

test('écran : scénario personnalisé dont le total doit faire 100 %', function () {
    $this->actingAs($this->accountant);
    $ids = PricingTier::orderBy('position')->pluck('id')->all();

    Volt::test('pages.containers.prices', ['container' => $this->container])
        ->assertSee('Répartition personnalisée (60')
        ->set("shares.{$ids[0]}", '50')
        ->call('$refresh')
        ->assertSee('il doit faire 100')
        ->assertSee('estimation');
});

test('le lecteur consulte la grille sans pouvoir la modifier', function () {
    $this->actingAs($this->viewer);
    $this->get(route('containers.prices', $this->container))->assertOk()->assertSee('Grille tarifaire');
    $this->get(route('pricing.index'))->assertOk();

    $item = $this->container->items()->first();
    Volt::test('pages.containers.prices', ['container' => $this->container])
        ->call('editMargin', $item->id, ($this->tier)('retail')->id)
        ->assertForbidden();
    Volt::test('pages.pricing.index')->call('saveRounding')->assertForbidden();
});

test('paramètres : niveaux, arrondi et marge par catégorie', function () {
    $this->actingAs($this->accountant);
    $wholesale = ($this->tier)('wholesale');

    Volt::test('pages.pricing.index')
        ->set("tiers.{$wholesale->id}.default_margin", '12,5')
        ->set("tiers.{$wholesale->id}.min_quantity", '20')
        ->call('saveTiers')
        ->assertHasNoErrors()
        ->set('rounding_step', '50')
        ->set('rounding_upward', false)
        ->call('saveRounding')
        ->assertHasNoErrors();

    expect($wholesale->fresh()->default_margin)->toBe('0.1250')
        ->and($wholesale->fresh()->min_quantity)->toBe(20)
        ->and(Setting::get('pricing.rounding_step'))->toBe(50)
        ->and(Setting::get('pricing.rounding_upward'))->toBeFalse();

    Volt::test('pages.pricing.index')
        ->set("tiers.{$wholesale->id}.max_quantity", '5')
        ->call('saveTiers')
        ->assertHasErrors("tiers.{$wholesale->id}.max_quantity");
});
