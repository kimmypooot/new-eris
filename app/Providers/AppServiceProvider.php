<?php

namespace App\Providers;

use App\Enums\UserRole;
use App\Models\User;
use App\Support\Features;
use App\Support\Modules;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(Features::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Deleting a whole eligibility's records is for administrators only.
        Gate::define('purge-spels', fn (User $user) => $user->role === UserRole::Admin);
        Gate::define('use-module', fn (User $user, string $module) => Modules::allows($user->role, $module));
    }
}
