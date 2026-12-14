<?php

use App\Enums\ContainerStatus;
use App\Enums\Role;
use App\Models\Container;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Containers\ContainerService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Volt\Volt;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
    $this->admin = User::factory()->create()->assignRole(Role::Admin->value);
    $this->accountant = User::factory()->create()->assignRole(Role::Accountant->value);
    $this->sales = User::factory()->create()->assignRole(Role::Sales->value);
    $this->viewer = User::factory()->create()->assignRole(Role::Viewer->value);
});

function makeContainer(array $attributes = []): Container
{
    return Container::create([
        'number' => 'MSKU1234567',
        'internal_reference' => 'CONT-'.uniqid(),
        'currency' => 'XOF',
        'exchange_rate' => '1',
        'status' => ContainerStatus::Preparing,
        ...$attributes,
    ]);
}

function containerForm(): Testable
{
    return Volt::test('pages.containers.form')
        ->set('number', 'msku 765 4321')
        ->set('internal_reference', 'CONT-2026-010');
}

test('tous les rôles consultent la liste des conteneurs', function (string $who) {
    makeContainer(['internal_reference' => 'CONT-VISIBLE']);

    $this->actingAs($this->{$who})->get('/containers')->assertOk()->assertSee('CONT-VISIBLE');
})->with(['admin', 'accountant', 'sales', 'viewer']);

test('seuls l’administrateur et le comptable créent un conteneur', function (string $who, int $status) {
    $this->actingAs($this->{$who})->get('/containers/create')->assertStatus($status);
})->with([
    ['admin', 200],
    ['accountant', 200],
    ['sales', 403],
    ['viewer', 403],
]);

test('le comptable crée un conteneur en XOF', function () {
    $this->actingAs($this->accountant);

    containerForm()->call('save')->assertHasNoErrors()->assertRedirect();

    $container = Container::where('internal_reference', 'CONT-2026-010')->sole();
    expect($container->number)->toBe('MSKU7654321')
        ->and($container->status)->toBe(ContainerStatus::Preparing)
        ->and($container->exchange_rate)->toBe('1.000000')
        ->and($container->created_by)->toBe($this->accountant->id);
});

test('une devise étrangère exige un taux, saisi avec une virgule', function () {
    $this->actingAs($this->accountant);

    containerForm()->set('currency', 'EUR')->set('exchange_rate', '')->call('save')
        ->assertHasErrors('exchange_rate');

    containerForm()->set('currency', 'EUR')->set('exchange_rate', '655,957')->set('exchange_rate_date', '2026-12-01')
        ->call('save')->assertHasNoErrors();

    $container = Container::where('internal_reference', 'CONT-2026-010')->sole();
    expect($container->currency)->toBe('EUR')
        ->and($container->exchange_rate)->toBe('655.957000')
        ->and($container->exchange_rate_date->toDateString())->toBe('2026-12-01');
});

test('la référence interne est unique et les dates sont cohérentes', function () {
    makeContainer(['internal_reference' => 'CONT-2026-010']);
    $this->actingAs($this->accountant);

    containerForm()->call('save')->assertHasErrors('internal_reference');

    containerForm()->set('internal_reference', 'CONT-2026-011')
        ->set('ordered_at', '2026-11-10')->set('arrived_at', '2026-11-01')
        ->call('save')->assertHasErrors('arrived_at');
});

test('une référence interne est proposée à la création', function () {
    makeContainer(['internal_reference' => 'CONT-'.now()->year.'-007']);
    $this->actingAs($this->accountant);

    Volt::test('pages.containers.form')->assertSet('internal_reference', 'CONT-'.now()->year.'-008');
});

test('un fournisseur peut être créé depuis la fiche et donne son pays par défaut', function () {
    $this->actingAs($this->accountant);

    $component = containerForm()
        ->set('addingSupplier', true)
        ->set('supplier_name', 'Ningbo Lighting Co.')
        ->set('supplier_country', 'CN')
        ->call('saveSupplier')
        ->assertHasNoErrors();

    $supplier = Supplier::where('name', 'Ningbo Lighting Co.')->sole();
    $component->assertSet('supplier_id', (string) $supplier->id)->assertSet('origin_country', 'CN');
});

test('la modification d’un taux de change est tracée (section 3)', function () {
    $container = makeContainer(['currency' => 'EUR', 'exchange_rate' => '655.957']);
    $this->actingAs($this->accountant);

    Volt::test('pages.containers.form', ['container' => $container])
        ->assertSet('exchange_rate', '655.957')
        ->set('exchange_rate', '656.1')
        ->call('save')
        ->assertHasNoErrors();

    $log = Activity::where('subject_type', Container::class)->where('event', 'updated')->latest('id')->first();
    expect($log->causer_id)->toBe($this->accountant->id)
        ->and($log->properties['old']['exchange_rate'])->toBe('655.957000')
        ->and($log->properties['attributes']['exchange_rate'])->toBe('656.100000');
});

test('le changement de statut renseigne les dates d’arrivée et de réception', function () {
    $container = makeContainer();
    $service = app(ContainerService::class);

    $service->changeStatus($container, ContainerStatus::Clearing);
    expect($container->fresh()->arrived_at->isToday())->toBeTrue()
        ->and($container->fresh()->received_at)->toBeNull();

    $service->changeStatus($container, ContainerStatus::Received);
    expect($container->fresh()->received_at->isToday())->toBeTrue();
});

test('« Calcul validé » et « Archivé » ne se choisissent pas directement', function (ContainerStatus $status) {
    expect(fn () => app(ContainerService::class)->changeStatus(makeContainer(), $status))
        ->toThrow(ValidationException::class);
})->with([ContainerStatus::Validated, ContainerStatus::Archived]);

test('un conteneur validé est verrouillé', function () {
    $container = makeContainer(['status' => ContainerStatus::Validated]);

    $this->actingAs($this->admin)->get("/containers/{$container->id}/edit")->assertForbidden();

    expect(fn () => app(ContainerService::class)->update($container, ['number' => 'X', 'internal_reference' => 'Y', 'currency' => 'XOF']))
        ->toThrow(ValidationException::class);
});

test('seul l’administrateur archive, et l’archivage met en lecture seule', function () {
    $container = makeContainer(['status' => ContainerStatus::Received]);

    $this->actingAs($this->accountant);
    Volt::test('pages.containers.show', ['container' => $container])->call('archive')->assertForbidden();

    $this->actingAs($this->admin);
    Volt::test('pages.containers.show', ['container' => $container])->call('archive')->assertHasNoErrors();

    $container->refresh();
    expect($container->status)->toBe(ContainerStatus::Archived)
        ->and($container->status_before_archive)->toBe(ContainerStatus::Received)
        ->and($this->admin->can('update', $container))->toBeFalse();

    Volt::test('pages.containers.show', ['container' => $container])->call('unarchive');
    expect($container->fresh()->status)->toBe(ContainerStatus::Received);

    expect(Activity::where('description', 'Conteneur archivé')->sole()->causer_id)->toBe($this->admin->id);
});

test('les conteneurs archivés sont masqués de la liste par défaut', function () {
    makeContainer(['internal_reference' => 'CONT-ACTIF']);
    makeContainer(['internal_reference' => 'CONT-ARCHIVE', 'status' => ContainerStatus::Archived]);
    $this->actingAs($this->viewer);

    Volt::test('pages.containers.index')->assertSee('CONT-ACTIF')->assertDontSee('CONT-ARCHIVE')
        ->set('status', 'all')->assertSee('CONT-ARCHIVE')
        ->set('status', '')->set('search', 'ACTIF')->assertSee('CONT-ACTIF');
});

test('la fiche affiche les informations et masque les actions selon le rôle', function () {
    $container = makeContainer(['internal_reference' => 'CONT-FICHE', 'currency' => 'EUR', 'exchange_rate' => '655.957', 'origin_country' => 'CN']);

    $this->actingAs($this->viewer)->get("/containers/{$container->id}")
        ->assertOk()
        ->assertSee('CONT-FICHE')
        ->assertSee('Chine')
        ->assertSee('655,957 F')
        ->assertDontSee('Changer le statut')
        ->assertDontSee('Archiver');

    $this->actingAs($this->admin)->get("/containers/{$container->id}")
        ->assertSee('Changer le statut')
        ->assertSee('Archiver');
});
