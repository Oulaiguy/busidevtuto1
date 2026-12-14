<?php

use App\Domain\Costing\CalculationBlocked;
use App\Enums\AllocationMethod;
use App\Enums\CalculationStatus;
use App\Enums\ContainerStatus;
use App\Enums\Role;
use App\Models\Container;
use App\Models\ContainerItem;
use App\Models\CostCalculation;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\User;
use App\Services\Costing\CostCalculationService;
use Database\Seeders\DemoSeeder;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    $this->seed(DemoSeeder::class);
    $this->container = Container::where('internal_reference', 'DEMO-001')->firstOrFail();
    $this->admin = User::role(Role::Admin->value)->firstOrFail();
    $this->service = app(CostCalculationService::class);
});

function unitCosts(CostCalculation $calculation): array
{
    return $calculation->landedCosts()->with('item.product')->get()
        ->mapWithKeys(fn ($l) => [$l->item->product->name => $l->unit_cost])->all();
}

it('retrouve le cas de la section 8 depuis la base de données', function () {
    $calculation = $this->service->calculate($this->container, $this->admin);

    expect(unitCosts($calculation))->toBe([
        'Ampoule LED' => '1579.4990',
        'Multiprise' => '2183.3436',
        'Interrupteur' => '674.4985',
    ])
        ->and($calculation->total_cost_xof)->toBe('3780000.00')
        ->and($calculation->total_charges_xof)->toBe('940000.00')
        ->and($calculation->version)->toBe(1)
        ->and($calculation->status)->toBe(CalculationStatus::Draft);
});

it('enregistre chaque répartition au franc près (règle 6)', function () {
    $calculation = $this->service->calculate($this->container, $this->admin);

    foreach ($this->container->expenses as $expense) {
        expect($calculation->allocations()->where('expense_id', $expense->id)->sum('amount_xof'))
            ->toEqual($expense->amount_xof);
    }
});

it('conserve les entrées et leur empreinte pour reproduire le calcul (règle 15)', function () {
    $first = $this->service->calculate($this->container, $this->admin);
    $hash = $first->inputs_hash;
    $second = $this->service->calculate($this->container->fresh(), $this->admin);

    expect($second->inputs_hash)->toBe($hash)
        ->and($second->version)->toBe(1)
        ->and(CostCalculation::count())->toBe(1)
        ->and($second->inputs_snapshot['expenses'])->toHaveCount(3);
});

it('convertit les dépenses en XOF en gardant montant, devise, taux et date (règle 8)', function () {
    $expense = $this->container->expenses()->create([
        'expense_category_id' => ExpenseCategory::where('code', 'transport')->value('id'),
        'label' => 'Fret',
        'amount' => '1234.56',
        'currency' => 'EUR',
        'exchange_rate' => '655.957',
        'exchange_rate_date' => '2026-12-01',
        'allocation_method' => AllocationMethod::CartonCount,
    ]);

    expect($expense->fresh())
        ->amount->toBe('1234.56')
        ->currency->toBe('EUR')
        ->exchange_rate->toBe('655.957000')
        ->exchange_rate_date->toDateString()->toBe('2026-12-01')
        ->amount_xof->toBe('809818.00');
});

it('calcule le prix d’achat sur la quantité commandée, au taux du conteneur (règle 10)', function () {
    $this->container->update(['currency' => 'EUR', 'exchange_rate' => '655.957']);
    $item = $this->container->items()->first();

    expect((string) $item->fresh()->purchaseXof())->toBe('787148400.00');
});

it('verrouille un calcul validé (règle 14)', function () {
    $calculation = $this->service->calculate($this->container, $this->admin);
    $this->service->validate($calculation, $this->admin);

    expect($this->container->fresh()->status)->toBe(ContainerStatus::Validated)
        ->and(fn () => $calculation->fresh()->update(['total_cost_xof' => '1']))->toThrow(LogicException::class)
        ->and(fn () => $calculation->fresh()->delete())->toThrow(LogicException::class)
        ->and(fn () => $this->service->calculate($this->container->fresh(), $this->admin))->toThrow(LogicException::class);
});

it('crée une nouvelle version après réouverture et garde l’ancienne', function () {
    $v1 = $this->service->calculate($this->container, $this->admin);
    $this->service->validate($v1, $this->admin);

    // Une dépense arrive après la validation.
    $this->service->reopen($this->container->fresh(), $this->admin, 'Facture de manutention reçue en retard');
    $this->container->refresh()->expenses()->create([
        'expense_category_id' => ExpenseCategory::where('code', 'handling')->value('id'),
        'label' => 'Manutention',
        'amount' => 26_000,
        'allocation_method' => AllocationMethod::CartonCount,
    ]);

    $v2 = $this->service->calculate($this->container->fresh(), $this->admin);

    expect($v1->fresh()->status)->toBe(CalculationStatus::Superseded)
        ->and(unitCosts($v1->fresh())['Ampoule LED'])->toBe('1579.4990')
        ->and($v2->version)->toBe(2)
        ->and($v2->total_cost_xof)->toBe('3806000.00')
        ->and(Activity::where('description', 'like', '%rouvert%')->first()->properties['reason'])
        ->toBe('Facture de manutention reçue en retard');
});

it('bloque le calcul si un poids manque et nomme l’article (règle 11)', function () {
    $this->container->expenses()->create([
        'expense_category_id' => ExpenseCategory::where('code', 'transport')->value('id'),
        'label' => 'Fret',
        'amount' => 500_000,
        'allocation_method' => AllocationMethod::Weight,
    ]);

    expect(fn () => $this->service->calculate($this->container->fresh(), $this->admin))
        ->toThrow(CalculationBlocked::class, 'Ampoule LED, Multiprise, Interrupteur');

    expect(CostCalculation::count())->toBe(0);
});

it('utilise l’imputation directe enregistrée en base', function () {
    $item = $this->container->items()->first();
    $expense = $this->container->expenses()->create([
        'expense_category_id' => ExpenseCategory::where('code', 'misc')->value('id'),
        'label' => 'Certification ampoules',
        'amount' => 50_000,
        'allocation_method' => AllocationMethod::Direct,
    ]);
    $expense->allocationInputs()->create(['container_item_id' => $item->id, 'value' => null]);

    $calculation = $this->service->calculate($this->container->fresh(), $this->admin);

    expect(unitCosts($calculation)['Ampoule LED'])->toBe('1629.4990');
});

it('signale un écart entre cartons et quantité reçue', function () {
    /** @var ContainerItem $item */
    $item = $this->container->items()->first();
    expect($item->cartonDiscrepancy())->toBe(0);

    $item->update(['carton_mode' => 'variable']);
    foreach ([20, 18, 25, 15, 22] as $n => $pieces) {
        $item->cartons()->create(['number' => $n + 1, 'pieces' => $pieces]);
    }

    $item = $item->fresh();
    expect($item->piecesInCartons())->toBe(100)
        ->and($item->cartonCount())->toBe(5)
        ->and($item->cartonDiscrepancy())->toBe(-900);
});

it('trace les modifications de données financières (règle 19)', function () {
    $expense = Expense::first();
    $this->actingAs($this->admin);
    $expense->update(['amount' => 720_000]);

    $log = Activity::where('subject_type', Expense::class)->where('event', 'updated')->latest('id')->first();

    expect($log->causer_id)->toBe($this->admin->id)
        ->and($log->properties['old']['amount'])->toBe('710000.00')
        ->and($log->properties['attributes']['amount'])->toBe('720000.00');
});
