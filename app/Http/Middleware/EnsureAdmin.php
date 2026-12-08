<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Models\Admin;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Réserve une route aux administrateurs actifs et, si un module est donné, à ceux dont le rôle y a accès. */
class EnsureAdmin
{
    public function handle(Request $request, Closure $next, ?string $module = null, string $level = 'r'): Response
    {
        $admin = $request->user();

        if (! $admin instanceof Admin) {
            throw new ApiException(403, 'wrong_account', 'Cette action est réservée aux administrateurs.');
        }
        if ($admin->status !== 'active') {
            throw new ApiException(403, 'account_disabled', 'Votre compte administrateur est désactivé.');
        }
        if ($module && ! ($level === 'w' ? $admin->canWrite($module) : $admin->canRead($module))) {
            throw new ApiException(403, 'role_forbidden', 'Votre rôle ne permet pas cette action.');
        }

        return $next($request);
    }
}
