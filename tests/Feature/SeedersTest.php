<?php

use App\Enums\Permission;
use App\Enums\Role;
use App\Models\ExpenseCategory;
use App\Models\PricingTier;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;

beforeEach(fn () => $this->seed(DatabaseSeeder::class));

it('crée les 8 catégories de dépenses, sans catégorie « Achat »', function () {
    expect(ExpenseCategory::count())->toBe(8)
        ->and(ExpenseCategory::where('name', 'Achat')->exists())->toBeFalse()
        ->and(ExpenseCategory::where('code', 'transport')->first()->default_method->value)->toBe('volume');
});

it('crée les trois niveaux de clientèle avec leurs marges indicatives', function () {
    expect(PricingTier::orderBy('position')->pluck('default_margin', 'name')->all())->toBe([
        'Grossiste' => '0.1000',
        'Semi-grossiste' => '0.1500',
        'Détaillant' => '0.2500',
    ]);
});

it('applique la matrice de permissions de la section 3', function (Role $role, array $allowed) {
    $user = User::factory()->create();
    $user->assignRole($role->value);

    foreach (Permission::cases() as $permission) {
        expect($user->can($permission->value))
            ->toBe(in_array($permission, $allowed, true), "{$role->value} / {$permission->value}");
    }
})->with([
    'administrateur' => [Role::Admin, Permission::cases()],
    'comptable' => [Role::Accountant, Role::Accountant->permissions()],
    'commercial' => [Role::Sales, [Permission::ManagePricing, Permission::ViewReports, Permission::Export, Permission::UseAssistant]],
    'lecteur' => [Role::Viewer, [Permission::ViewReports, Permission::Export, Permission::UseAssistantReadOnly]],
]);

it('ne donne à un Lecteur aucun droit de modification', function () {
    $user = User::factory()->create();
    $user->assignRole(Role::Viewer->value);

    foreach ([Permission::ManageContainers, Permission::ManageExpenses, Permission::RunCalculations,
        Permission::ValidateCalculations, Permission::ManagePricing, Permission::UseAssistant] as $permission) {
        expect($user->can($permission->value))->toBeFalse();
    }
});

it('réserve la réouverture et l’archivage à l’administrateur', function () {
    $accountant = User::factory()->create()->assignRole(Role::Accountant->value);

    expect($accountant->can(Permission::ReopenCalculations->value))->toBeFalse()
        ->and($accountant->can(Permission::ArchiveContainers->value))->toBeFalse()
        ->and($accountant->can(Permission::ValidateCalculations->value))->toBeTrue();
});
