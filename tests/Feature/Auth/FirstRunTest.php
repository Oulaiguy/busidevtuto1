<?php

use App\Enums\Role;
use App\Models\User;
use Livewire\Volt\Volt;

test('sans aucun compte, la connexion renvoie vers la création de l’administrateur', function () {
    $this->get('/login')->assertRedirect('/register');
    $this->get('/register')->assertOk()->assertSee('Créer le compte administrateur');
});

test('le premier compte créé est l’administrateur', function () {
    Volt::test('pages.auth.register')
        ->set('name', 'Awa Koné')
        ->set('email', 'awa@example.com')
        ->set('password', 'password')
        ->set('password_confirmation', 'password')
        ->call('register')
        ->assertRedirect(route('dashboard', absolute: false));

    $this->assertAuthenticated();
    expect(User::sole()->hasRole(Role::Admin->value))->toBeTrue();
});

test('il n’y a pas d’inscription libre une fois un compte créé', function () {
    User::factory()->create();

    $this->get('/register')->assertRedirect('/login');
});

test('la création d’un second administrateur par l’écran initial est refusée', function () {
    $component = Volt::test('pages.auth.register');

    // Un compte est créé entre l'ouverture de l'écran et sa validation.
    User::factory()->create();

    $component
        ->set('name', 'Intrus')
        ->set('email', 'intrus@example.com')
        ->set('password', 'password')
        ->set('password_confirmation', 'password')
        ->call('register')
        ->assertHasErrors('email');

    expect(User::count())->toBe(1);
});
