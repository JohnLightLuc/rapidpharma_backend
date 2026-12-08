<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Models\Client;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Réserve une route aux patients dont le compte est actif. */
class EnsureClient
{
    public function handle(Request $request, Closure $next): Response
    {
        $client = $request->user();

        if (! $client instanceof Client) {
            throw new ApiException(403, 'wrong_account', 'Cette action est réservée aux patients.');
        }
        $client->ensureActive();

        return $next($request);
    }
}
