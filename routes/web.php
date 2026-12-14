<?php

use App\Enums\Permission;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\ReportController;
use App\Services\Items\ItemImporter;
use Illuminate\Support\Facades\Route;
use Livewire\Volt\Volt;

Route::redirect('/', '/dashboard');

Route::middleware('auth')->group(function () {
    Volt::route('dashboard', 'pages.dashboard')->name('dashboard');

    Route::view('profile', 'profile')->name('profile');

    Route::get('containers/items-template', function (ItemImporter $importer) {
        return response()->download($importer->template(), 'modele-articles-aci.xlsx')->deleteFileAfterSend();
    })->middleware('can:create,App\\Models\\Container')->name('containers.items-template');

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
    Volt::route('containers/{container}/items', 'pages.containers.items')->name('containers.items');
    Volt::route('containers/{container}/expenses', 'pages.containers.expenses')->name('containers.expenses');
    Volt::route('containers/{container}/calculation', 'pages.containers.calculation')->name('containers.calculation');
    Volt::route('containers/{container}/prices', 'pages.containers.prices')->name('containers.prices');
    Volt::route('containers/{container}/reports', 'pages.containers.reports')->name('containers.reports');
    Route::get('containers/{container}/reports/{report}.{format}', [ReportController::class, 'show'])
        ->whereIn('format', ['html', 'pdf', 'xlsx'])
        ->name('containers.report');
    Volt::route('history', 'pages.history.index')->middleware('can:reports.view')->name('history.index');
    Volt::route('pricing', 'pages.pricing.index')->middleware('can:reports.view')->name('pricing.index');

    Route::get('documents/{document}', [DocumentController::class, 'show'])->name('documents.show');

    Volt::route('users', 'pages.users.index')
        ->middleware('can:'.Permission::ManageUsersAndSettings->value)
        ->name('users.index');
});

require __DIR__.'/auth.php';
