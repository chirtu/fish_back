<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Snippe\Snippe;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(Snippe::class, function (): Snippe {
            $key = config('services.snippe.key');
            abort_unless(is_string($key) && $key !== '', 503, 'Payment is not configured.');

            return (new Snippe($key))
                ->setBaseUrl(rtrim(config('services.snippe.url'), '/').'/v1')
                ->setTimeout(12);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::define('access-admin-dashboard', fn (User $user): bool => $user->isAdmin());

        config(['livewire.class_namespace' => 'App\\Http\\Livewire']);
    }
}
