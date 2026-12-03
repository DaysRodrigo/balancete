<?php

namespace App\Providers;

use App\Ai\Categorizer;
use App\Ai\Embedder;
use App\Ai\PrismCategorizer;
use App\Ai\PrismEmbedder;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(Embedder::class, PrismEmbedder::class);
        $this->app->bind(Categorizer::class, PrismCategorizer::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
