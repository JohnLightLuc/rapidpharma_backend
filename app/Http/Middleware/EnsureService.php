<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Models\Client;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Réserve une route aux abonnés dont la formule comprend le service : service:rappels. */
class EnsureService
{
    public function handle(Request $request, Closure $next, string $service): Response
    {
        if (! Client::whereKey($request->user()->getKey())->withService($service)->exists()) {
            throw new ApiException(403, 'subscription_required', $service === 'discussions' ? 'Ce service est réservé aux abonnés.' : "Ce service est inclus dans l'abonnement annuel.", ['service' => $service]);
        }

        return $next($request);
    }
}
