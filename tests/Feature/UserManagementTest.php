<?php

use App\Enums\Role;
use App\Models\User;
use App\Services\Users\UserManager;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->admin = User::factory()->create()->assignRole(Role::Admin->value);
});

test('seul l’administrateur accède à l’écran Utilisateurs', function (Role $role, int $status) {
    $user = $role === Role::Admin ? $this->admin : User::factory()->create()->assignRole($role->value);

    $this->actingAs($user)->get('/users')->assertStatus($status);
})->with([
    'administrateur' => [Role::Admin, 200],
    'comptable' => [Role::Accountant, 403],
    'commercial' => [Role::Sales, 403],
    'lecteur' => [Role::Viewer, 403],
]);

test('le menu Utilisateurs n’apparaît que pour l’administrateur', function () {
    $this->actingAs($this->admin)->get('/dashboard')->assertSee('Utilisateurs');

    $viewer = User::factory()->create()->assignRole(Role::Viewer->value);
    $this->actingAs($viewer)->get('/dashboard')->assertDontSee('Utilisateurs');
});

test('l’administrateur crée un compte avec un rôle', function () {
    $this->actingAs($this->admin);

    Volt::test('pages.users.index')
        ->call('create')
        ->set('name', 'Koffi Yao')
        ->set('email', 'koffi@example.com')
        ->set('role', Role::Sales->value)
        ->set('password', 'provisoire123')
        ->call('save')
        ->assertHasNoErrors();

    $user = User::where('email', 'koffi@example.com')->sole();
    expect($user->hasRole(Role::Sales->value))->toBeTrue()
        ->and($user->is_active)->toBeTrue();
});

test('un non-administrateur ne peut pas appeler les actions de l’écran', function () {
    $accountant = User::factory()->create()->assignRole(Role::Accountant->value);
    $this->actingAs($accountant);

    Volt::test('pages.users.index')->call('create')->assertForbidden();
});

test('l’administrateur change le rôle et désactive un compte', function () {
    $user = User::factory()->create()->assignRole(Role::Accountant->value);
    $this->actingAs($this->admin);

    Volt::test('pages.users.index')
        ->call('edit', $user->id)
        ->assertSet('role', Role::Accountant->value)
        ->set('role', Role::Viewer->value)
        ->set('is_active', false)
        ->call('save')
        ->assertHasNoErrors();

    $user->refresh();
    expect($user->hasRole(Role::Viewer->value))->toBeTrue()
        ->and($user->hasRole(Role::Accountant->value))->toBeFalse()
        ->and($user->is_active)->toBeFalse();
});

test('un administrateur ne peut ni se désactiver ni changer son propre rôle', function () {
    $manager = app(UserManager::class);

    expect(fn () => $manager->update($this->admin, $this->admin, ['is_active' => false]))
        ->toThrow(ValidationException::class)
        ->and(fn () => $manager->update($this->admin, $this->admin, ['role' => Role::Viewer->value]))
        ->toThrow(ValidationException::class);
});

test('il reste toujours au moins un administrateur actif', function () {
    $second = User::factory()->create()->assignRole(Role::Admin->value);
    $manager = app(UserManager::class);

    // Avec deux administrateurs, on peut en rétrograder un.
    $manager->update($this->admin, $second, ['role' => Role::Accountant->value]);
    expect($second->fresh()->hasRole(Role::Admin->value))->toBeFalse();

    // Le dernier administrateur actif ne peut pas être rétrogradé, même par un autre compte.
    $third = User::factory()->create()->assignRole(Role::Admin->value);
    $manager->update($third, $this->admin, ['is_active' => false]);
    expect(fn () => $manager->update($this->admin, $third, ['role' => Role::Sales->value]))
        ->toThrow(ValidationException::class);
});

test('les changements de rôle sont tracés dans le journal', function () {
    $user = User::factory()->create()->assignRole(Role::Accountant->value);

    app(UserManager::class)->update($this->admin, $user, ['role' => Role::Sales->value]);

    $log = Activity::where('description', 'Rôle modifié')->sole();
    expect($log->causer_id)->toBe($this->admin->id)
        ->and($log->properties['old'])->toBe('accountant')
        ->and($log->properties['new'])->toBe('sales');
});

test('le tableau de bord affiche le rôle et les indicateurs', function () {
    $this->actingAs($this->admin)->get('/dashboard')
        ->assertOk()
        ->assertSee('Administrateur')
        ->assertSee('Coût total des importations')
        ->assertSee('Conteneurs sans calcul validé');
});
