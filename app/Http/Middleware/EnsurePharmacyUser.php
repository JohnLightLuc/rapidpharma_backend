<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Models\PharmacyUser;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Réserve une route aux membres de pharmacie dont l'accès n'a pas été désactivé par le titulaire. */
class EnsurePharmacyUser
{
    public function handle(Request $request, Closure $next): Response
    {
        $member = $request->user();

        if (! $member instanceof PharmacyUser) {
            throw new ApiException(403, 'wrong_account', 'Cette action est réservée aux pharmacies.');
        }
        if (! $member->active) {
            throw new ApiException(403, 'account_disabled', 'Votre accès a été désactivé par le titulaire de la pharmacie.');
        }

        return $next($request);
    }
}
