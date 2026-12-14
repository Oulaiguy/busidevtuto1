<?php

use App\Enums\Permission;
use Illuminate\Support\Facades\Route;
use Livewire\Volt\Volt;

Route::redirect('/', '/dashboard');

Route::middleware('auth')->group(function () {
    Volt::route('dashboard', 'pages.dashboard')->name('dashboard');

    Route::view('profile', 'profile')->name('profile');

    Volt::route('containers', 'pages.containers.index')
        ->middleware('can:viewAny,App\\Models\\Container')
        ->name('containers.index');
    Volt::route('containers/create', 'pages.containers.form')
        ->middleware('can:create,App\\Models\\Container')
        ->name('containers.create');
    // Pour les routes avec {container}, le droit est vérifié dans mount() du composant :
    // sur une route Volt, le middleware « can » s'exécute avant la résolution du modèle.
    Volt::route('containers/{container}', 'pages.containers.show')->name('containers.show');
    Volt::route('containers/{container}/edit', 'pages.containers.form')->name('containers.edit');

    Volt::route('users', 'pages.users.index')
        ->middleware('can:'.Permission::ManageUsersAndSettings->value)
        ->name('users.index');
});

require __DIR__.'/auth.php';
