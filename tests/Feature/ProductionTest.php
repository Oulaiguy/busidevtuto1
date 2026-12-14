<?php

use App\Enums\Role;
use App\Models\User;
use App\Providers\AppServiceProvider;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\URL;

afterEach(function () {
    app()->detectEnvironment(fn () => 'testing');
    URL::forceHttps(false);
});

test('les pages portent les en-têtes de sécurité ; HSTS seulement en HTTPS', function () {
    $this->seed(DemoSeeder::class);
    $user = User::role(Role::Viewer->value)->firstOrFail();

    $this->actingAs($user)->get(route('dashboard'))
        ->assertOk()
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
        ->assertHeaderMissing('Strict-Transport-Security');

    $this->actingAs($user)->get('https://localhost/dashboard')
        ->assertHeader('Strict-Transport-Security', 'max-age=31536000');
});

test('aci:verifier signale les points bloquants hors production', function () {
    $this->artisan('aci:verifier')
        ->expectsOutputToContain('Environnement « production »')
        ->expectsOutputToContain('APP_DEBUG=true')
        ->expectsOutputToContain('point(s) bloquant(s)')
        ->assertExitCode(1);
});

test('aci:verifier : configuration de production, mais la base doit être MySQL', function () {
    $this->seed();
    app()->detectEnvironment(fn () => 'production');
    config(['app.debug' => false, 'app.url' => 'https://aci.exemple.com', 'session.secure' => true]);

    $this->artisan('aci:verifier')
        ->expectsOutputToContain('✓ Environnement « production »')
        ->expectsOutputToContain('✓ Adresse en HTTPS')
        ->expectsOutputToContain('✗ Base de données joignable (sqlite)')
        ->expectsOutputToContain('✓ Rôles et droits installés')
        ->expectsOutputToContain('! Administrateur actif')
        ->expectsOutputToContain('1 point(s) bloquant(s)')
        ->assertExitCode(1);
});

test('en production avec une adresse HTTPS, les liens sont générés en HTTPS', function () {
    app()->detectEnvironment(fn () => 'production');
    config(['app.url' => 'https://aci.exemple.com']);
    (new AppServiceProvider(app()))->boot();

    expect(route('login'))->toStartWith('https://');
});
