<?php

namespace App\Providers;

use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\EnsureApproved;
use App\Http\Middleware\EnsureDeveloper;
use App\Models\Shared\User;
use App\Support\PermissionRegistry;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        Paginator::defaultView('vendor.livewire.tailwind');

        Livewire::addPersistentMiddleware([
            EnsureApproved::class,
            CheckPermission::class,
            EnsureAdmin::class,
            EnsureDeveloper::class,
        ]);

        // NEW-32: Defense-in-depth DoS clamp across all paginated/limited Livewire components.
        $clampPaginationBounds = static function (object $component): void {
            if (property_exists($component, 'perPage') && is_int($component->perPage)) {
                if ($component->perPage <= 0) {
                    $component->perPage = 15;
                } elseif ($component->perPage > 200) {
                    $component->perPage = 200;
                }
            }
            if (property_exists($component, 'productLimit') && is_int($component->productLimit)) {
                if ($component->productLimit <= 0) {
                    $component->productLimit = 40;
                } elseif ($component->productLimit > 200) {
                    $component->productLimit = 200;
                }
            }
        };

        Livewire::listen('hydrate', $clampPaginationBounds);
        Livewire::listen('mount', static fn (object $component) => static fn () => $clampPaginationBounds($component));
        Livewire::listen('update', static fn (object $component) => static fn () => $clampPaginationBounds($component));

        Gate::define('admin', fn (User $user): bool => PermissionRegistry::isAdmin($user));
        Gate::define('super-admin', fn (User $user): bool => PermissionRegistry::isSuperAdmin($user));
        Gate::define('view-profit', fn (User $user): bool => PermissionRegistry::canViewProfit($user));
        Gate::define('view-activity-log', fn (User $user): bool => PermissionRegistry::canViewActivityLog($user));

        foreach (PermissionRegistry::allKeys() as $key) {
            Gate::define("perm.{$key}", fn (User $user): bool => PermissionRegistry::allows($user, $key));
        }
    }
}
