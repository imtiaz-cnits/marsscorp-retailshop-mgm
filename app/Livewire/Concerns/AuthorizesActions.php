<?php

namespace App\Livewire\Concerns;

use App\Models\Shared\User;
use Illuminate\Support\Facades\Auth;

trait AuthorizesActions
{
    protected function authorizeApproved(): User
    {
        $user = Auth::user();
        if (! $user instanceof User || ! $user->isApproved()) {
            abort(403, 'Account is not authenticated or approved.');
        }

        return $user;
    }

    protected function authorizePermission(string ...$permissions): User
    {
        $user = $this->authorizeApproved();

        foreach ($permissions as $permission) {
            if ($user->canAccess($permission)) {
                return $user;
            }
        }

        abort(403, 'You do not have permission to perform this action.');
    }

    protected function authorizeAllPermissions(string ...$permissions): User
    {
        $user = $this->authorizeApproved();

        foreach ($permissions as $permission) {
            if (! $user->canAccess($permission)) {
                abort(403, 'You do not have permission to perform this action.');
            }
        }

        return $user;
    }

    protected function authorizeAdmin(): User
    {
        $user = $this->authorizeApproved();
        if (! $user->isAdmin()) {
            abort(403, 'Administrator access required.');
        }

        return $user;
    }

    protected function authorizeDeveloper(): User
    {
        $user = $this->authorizeApproved();
        if (! $user->isDeveloper()) {
            abort(403, 'Developer access required.');
        }

        return $user;
    }
}
