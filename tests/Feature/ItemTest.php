<?php

use App\Enums\CartonMode;
use App\Enums\ContainerStatus;
use App\Enums\Role;
use App\Models\Container;
use App\Models\ContainerItem;
use App\Models\Product;
use App\Models\User;
use App\Services\Items\ItemService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Volt\Volt;

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
    $this->accountant = User::factory()->create()->assignRole(Role::Accountant->value);
    $this->viewer = User::factory()->create()->assignRole(Role::Viewer->value);
    $this->container = Container::create([
        'number' => 'MSKU1234567', 'internal_reference' => 'CONT-ITEMS',
        'currency' => 'EUR', 'exchange_rate' => '655.957', 'status' => ContainerStatus::Preparing,
    ]);
    $this->items = app(ItemService::class);
});

function itemData(array $overrides = []): array
{
    return [
        'reference' => 'LED-001', 'name' => 'Ampoule LED', 'category' => 'Électricité', 'hs_code' => '8539.50',
        'unit_price' => '1.83', 'quantity_ordered' => '1000', 'quantity_received' => '1000', 'quantity_damaged' => '0',
        'weight_mode' => 'unit', 'weight' => '0.05', 'volume_mode' => 'total', 'volume' => '0.4',
        'carton_mode' => 'uniform', 'uniform_carton_count' => '50', 'uniform_pieces_per_carton' => '20', 'cartons' => [],
        ...$overrides,
    ];
}

function itemsPage(Container $container): Testable
{
    return Volt::test('pages.containers.items', ['container' => $container]);
}

test('mode quantité identique : 100 cartons de 20 = 2 000 pièces', function () {
    $item = $this->items->create($this->container, itemData([
        'quantity_ordered' => '2000', 'quantity_received' => '2000',
        'uniform_carton_count' => '100', 'uniform_pieces_per_carton' => '20',
    ]));

    expect($item->carton_mode)->toBe(CartonMode::Uniform)
        ->and($item->cartonCount())->toBe(100)
        ->and($item->piecesInCartons())->toBe(2000)
        ->and($item->cartonDiscrepancy())->toBe(0);
});

test('mode quantité variable : 20, 18, 25, 15 et 22 = 100 pièces', function () {
    $item = $this->items->create($this->container, itemData([
        'quantity_ordered' => '100', 'quantity_received' => '100',
        'carton_mode' => 'variable', 'cartons' => [20, 18, 25, 15, 22],
    ]));

    expect($item->carton_mode)->toBe(CartonMode::Variable)
        ->and($item->cartons()->pluck('pieces')->all())->toBe([20, 18, 25, 15, 22])
        ->and($item->cartonCount())->toBe(5)
        ->and($item->piecesInCartons())->toBe(100)
        ->and($item->uniform_carton_count)->toBeNull();
});

test('un écart entre cartons et quantité reçue est signalé', function () {
    $item = $this->items->create($this->container, itemData(['quantity_received' => '990']));

    expect($item->cartonDiscrepancy())->toBe(10);

    $this->actingAs($this->viewer);
    itemsPage($this->container)->assertSee('Écart : +10 pièce(s) / reçue');
});

test('passer du mode variable au mode identique supprime les cartons détaillés', function () {
    $item = $this->items->create($this->container, itemData(['carton_mode' => 'variable', 'cartons' => [500, 500]]));
    $item = $this->items->update($item, itemData());

    expect($item->cartons()->count())->toBe(0)->and($item->cartonCount())->toBe(50);
});

test('poids et volume : unitaires ou totaux', function () {
    $item = $this->items->create($this->container, itemData());

    expect($item->unit_weight)->toBe('0.0500')->and($item->total_weight)->toBeNull()
        ->and($item->total_volume)->toBe('0.400000')->and($item->unit_volume)->toBeNull()
        ->and((string) $item->totalWeight())->toBe('50.0000')
        ->and((string) $item->totalVolume())->toBe('0.400000');
});

test('le prix d’achat XOF suit la quantité commandée et le taux du conteneur', function () {
    $item = $this->items->create($this->container, itemData());

    // 1,83 € × 1 000 × 655,957
    expect((string) $item->purchaseXof())->toBe('1200401.31');
});

test('l’article rejoint le catalogue, réutilisé d’un conteneur à l’autre', function () {
    $this->items->create($this->container, itemData());
    $other = Container::create(['number' => 'X', 'internal_reference' => 'CONT-2', 'currency' => 'XOF', 'exchange_rate' => '1', 'status' => ContainerStatus::Preparing]);
    $this->items->create($other, itemData(['unit_price' => '1200']));

    expect(Product::count())->toBe(1)
        ->and(Product::first()->containerItems()->count())->toBe(2)
        ->and(Product::first()->category->name)->toBe('Électricité');
});

test('un article ne figure qu’une fois par conteneur', function () {
    $this->items->create($this->container, itemData());

    expect(fn () => $this->items->create($this->container, itemData()))->toThrow(ValidationException::class);
});

test('un article supprimé peut être ajouté à nouveau', function () {
    $item = $this->items->create($this->container, itemData());
    $this->items->delete($item);

    expect(ContainerItem::withTrashed()->find($item->id)->trashed())->toBeTrue();

    $this->items->create($this->container, itemData());
    expect($this->container->items()->count())->toBe(1);
});

test('la quantité endommagée ne peut pas dépasser la quantité reçue', function () {
    expect(fn () => $this->items->create($this->container, itemData(['quantity_received' => '10', 'quantity_damaged' => '11'])))
        ->toThrow(ValidationException::class);
});

test('la quantité vendable vaut reçue − endommagée', function () {
    $item = $this->items->create($this->container, itemData(['quantity_ordered' => '400', 'quantity_received' => '400', 'quantity_damaged' => '10']));

    expect($item->sellableQuantity())->toBe(390);
});

test('conteneur réceptionné : seules les quantités reçues, endommagées et les cartons changent', function () {
    $item = $this->items->create($this->container, itemData());
    $this->container->update(['status' => ContainerStatus::Received]);
    $item->refresh();

    $item = $this->items->update($item, itemData([
        'unit_price' => '99', 'name' => 'Nom changé',
        'quantity_received' => '995', 'quantity_damaged' => '5',
        'carton_mode' => 'variable', 'cartons' => [500, 495],
    ]));

    expect($item->unit_price)->toBe('1.83')
        ->and($item->product->name)->toBe('Ampoule LED')
        ->and($item->quantity_received)->toBe(995)
        ->and($item->quantity_damaged)->toBe(5)
        ->and($item->cartonCount())->toBe(2);

    expect(fn () => $this->items->create($this->container, itemData(['reference' => 'NEW-1'])))->toThrow(ValidationException::class)
        ->and(fn () => $this->items->delete($item))->toThrow(ValidationException::class);
});

test('conteneur validé : aucune modification', function () {
    $item = $this->items->create($this->container, itemData());
    $this->container->update(['status' => ContainerStatus::Validated]);

    expect(fn () => $this->items->update($item->fresh(), itemData(['quantity_damaged' => '1'])))->toThrow(ValidationException::class);
});

test('écran : le comptable ajoute un article en mode variable, saisi à la française', function () {
    $this->actingAs($this->accountant);

    itemsPage($this->container)
        ->call('create')
        ->set('product.reference', 'MPR-001')
        ->set('product.name', 'Multiprise')
        ->set('form.unit_price', '2,44')
        ->set('form.quantity_ordered', '1 000')
        ->set('form.carton_mode', 'variable')
        ->set('cartonList', "500\n300, 200")
        ->assertSee('3 carton(s)')
        ->call('save')
        ->assertHasNoErrors();

    $item = $this->container->items()->sole();
    expect($item->unit_price)->toBe('2.44')
        ->and($item->quantity_ordered)->toBe(1000)
        ->and($item->cartons()->pluck('pieces')->all())->toBe([500, 300, 200]);
});

test('écran : les erreurs s’affichent sous les champs', function () {
    $this->actingAs($this->accountant);

    itemsPage($this->container)
        ->call('create')
        ->set('product.reference', 'X')
        ->set('form.unit_price', 'abc')
        ->set('form.carton_mode', 'variable')
        ->call('save')
        ->assertHasErrors(['product.name', 'form.unit_price', 'form.quantity_ordered', 'cartonList']);
});

test('écran : une référence connue reprend la fiche du catalogue', function () {
    Product::create(['reference' => 'INT-001', 'name' => 'Interrupteur', 'hs_code' => '8536.50']);
    $this->actingAs($this->accountant);

    itemsPage($this->container)
        ->call('create')
        ->set('form.unit_price', '0,76')
        ->set('product.reference', 'INT-001')
        ->assertSet('product.name', 'Interrupteur')
        ->assertSet('product.hs_code', '8536.50')
        ->assertSet('form.unit_price', '0,76');
});

test('écran : le lecteur voit les articles mais ne peut rien modifier', function () {
    $this->items->create($this->container, itemData());
    $this->actingAs($this->viewer);

    itemsPage($this->container)
        ->assertSee('Ampoule LED')
        ->assertDontSee('Ajouter un article')
        ->call('create')->assertForbidden();
});
