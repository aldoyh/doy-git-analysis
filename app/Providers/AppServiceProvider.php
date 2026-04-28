<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Database will be initialized by commands when needed
    }

    public function register(): void
    {
        //
    }
}