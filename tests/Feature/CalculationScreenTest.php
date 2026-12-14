<?php

use App\Enums\CalculationStatus;
use App\Enums\ContainerStatus;
use App\Enums\Role;
use App\Models\Container;
use App\Models\User;
use App\Services\Costing\ContainerControl;
use App\Services\Costing\CostCalculationService;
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
    $this->service = app(CostCalculationService::class);
});

test('contrôle : le conteneur de démonstration est prêt', function () {
    $report = app(ContainerControl::class)->check($this->container);

    expect($report['blocking'])->toBe([]);
});

test('contrôle : un poids manquant bloque une répartition au poids', function () {
    $this->container->expenses()->first()->update(['allocation_method' => 'weight']);

    $report = app(ContainerControl::class)->check($this->container->fresh());

    expect($report['blocking'])->not->toBe([]);
});

test('contrôle : un conteneur pas encore réceptionné est signalé', function () {
    $this->container->update(['status' => ContainerStatus::Clearing]);

    $report = app(ContainerControl::class)->check($this->container->fresh());

    expect(implode(' ', $report['warnings']))->toContain('Réceptionné');
});

test('le comptable lance le calcul depuis l’écran et voit les coûts de la section 8', function () {
    $this->actingAs($this->accountant);

    Volt::test('pages.containers.calculation', ['container' => $this->container])
        ->call('calculate')
        ->assertHasNoErrors()
        ->assertSet('version', 1)
        ->assertSee("1\u{202F}579,4990")
        ->assertSee("2\u{202F}183,3436")
        ->assertSee('674,4985')
        ->assertSee('= montant ✓');

    expect($this->container->calculations()->first()->status)->toBe(CalculationStatus::Draft);
});

test('le calcul bloqué affiche une erreur et ne crée rien', function () {
    $this->actingAs($this->accountant);
    $this->container->expenses()->first()->update(['allocation_method' => 'weight']);

    Volt::test('pages.containers.calculation', ['container' => $this->container])
        ->call('calculate')
        ->assertHasErrors('calculation');

    expect($this->container->calculations()->count())->toBe(0);
});

test('validation : le conteneur est verrouillé', function () {
    $this->actingAs($this->accountant);
    $this->service->calculate($this->container, $this->accountant);

    Volt::test('pages.containers.calculation', ['container' => $this->container])
        ->call('validateCalculation')
        ->assertRedirect();

    $container = $this->container->fresh();
    expect($container->status)->toBe(ContainerStatus::Validated)
        ->and($container->isEditable())->toBeFalse()
        ->and($container->validatedCalculation->validated_by)->toBe($this->accountant->id);
});

test('validation refusée si les données ont changé depuis le calcul', function () {
    $draft = $this->service->calculate($this->container, $this->accountant);
    $this->container->expenses()->first()->update(['amount' => '120000']);

    expect($this->service->isUpToDate($draft->fresh()))->toBeFalse();
    $this->service->validate($draft->fresh(), $this->accountant);
})->throws(ValidationException::class);

test('validation refusée si le conteneur n’est pas réceptionné', function () {
    $draft = $this->service->calculate($this->container, $this->accountant);
    $this->container->update(['status' => ContainerStatus::Clearing]);

    $this->service->validate($draft->fresh(), $this->accountant);
})->throws(ValidationException::class);

test('le commercial et le lecteur consultent sans lancer ni valider', function () {
    $this->service->calculate($this->container, $this->admin);

    foreach ([$this->sales, $this->viewer] as $user) {
        $this->actingAs($user);
        $this->get(route('containers.calculation', $this->container))->assertOk()->assertSee("1\u{202F}579");

        Volt::test('pages.containers.calculation', ['container' => $this->container])
            ->call('calculate')->assertForbidden();
        Volt::test('pages.containers.calculation', ['container' => $this->container])
            ->call('validateCalculation')->assertForbidden();
    }
});

test('seul l’administrateur rouvre, avec un motif, et une nouvelle version est créée', function () {
    $v1 = $this->service->calculate($this->container, $this->admin);
    $this->service->validate($v1, $this->admin);

    $this->actingAs($this->accountant);
    Volt::test('pages.containers.calculation', ['container' => $this->container->fresh()])
        ->call('reopen')->assertForbidden();

    $this->actingAs($this->admin);
    Volt::test('pages.containers.calculation', ['container' => $this->container->fresh()])
        ->set('reason', '')
        ->call('reopen')
        ->assertHasErrors('reason');

    Volt::test('pages.containers.calculation', ['container' => $this->container->fresh()])
        ->set('reason', 'Facture de manutention reçue après validation')
        ->call('reopen')
        ->assertRedirect();

    $v1->refresh();
    expect($v1->status)->toBe(CalculationStatus::Superseded)
        ->and($v1->reopen_reason)->toBe('Facture de manutention reçue après validation')
        ->and($this->container->fresh()->status)->toBe(ContainerStatus::Received);

    // Nouvelle dépense, nouveau calcul : version 2, la version 1 reste lisible.
    $this->container->expenses()->first()->update(['amount' => '150000']);
    $v2 = $this->service->calculate($this->container->fresh(), $this->admin);
    expect($v2->version)->toBe(2);

    Volt::test('pages.containers.calculation', ['container' => $this->container->fresh()])
        ->set('version', 1)
        ->assertSee('Version 1 · ')
        ->assertSee("1\u{202F}579,4990")
        ->assertSee('Facture de manutention reçue après validation');

    Volt::test('pages.containers.calculation', ['container' => $this->container->fresh()])
        ->set('version', 2)
        ->assertSee('vs v1');
});
