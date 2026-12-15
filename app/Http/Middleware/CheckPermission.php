<?php

namespace App\Http\Middleware;

use App\Support\PermissionRegistry;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckPermission
{
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $user = $request->user();

        if (! $user || ! $user->isApproved()) {
            return EnsureApproved::logoutAndRedirect($request);
        }

        $required = array_values(array_filter(array_map('trim', explode('|', $permission))));
        $allowed = false;
        foreach ($required as $perm) {
            if (PermissionRegistry::allows($user, $perm)) {
                $allowed = true;
                break;
            }
        }

        if (! $allowed) {
            abort(403, 'You do not have permission to access this module.');
        }

        return $next($request);
    }
}
