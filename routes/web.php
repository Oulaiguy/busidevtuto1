<?php

use App\Enums\Permission;
use Illuminate\Support\Facades\Route;
use Livewire\Volt\Volt;

Route::redirect('/', '/dashboard');

Route::middleware('auth')->group(function () {
    Volt::route('dashboard', 'pages.dashboard')->name('dashboard');

    Route::view('profile', 'profile')->name('profile');

    Volt::route('users', 'pages.users.index')
        ->middleware('can:'.Permission::ManageUsersAndSettings->value)
        ->name('users.index');
});

require __DIR__.'/auth.php';
