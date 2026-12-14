<?php

namespace App\Providers;

use App\Assistant\ClaudeModel;
use App\Assistant\LanguageModel;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(LanguageModel::class, fn () => new ClaudeModel(
            config('services.anthropic.key'),
            config('services.anthropic.model'),
            config('services.anthropic.effort'),
            config('services.anthropic.timeout'),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
