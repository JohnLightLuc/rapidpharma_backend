<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Models\Pharmacy;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Après `pharmacy`. Exige une pharmacie validée et, selon le paramètre :
 * right = tout membre, right:agr = ce droit (config/rights.php), right:titulaire = le titulaire seul.
 */
class EnsurePharmacyRight
{
    public function handle(Request $request, Closure $next, ?string $right = null): Response
    {
        $member = $request->user();

        if (! in_array($member->pharmacy->status, Pharmacy::VALIDATED, true)) {
            throw new ApiException(403, 'pharmacy_not_validated', "Votre pharmacie n'est pas encore validée par RapidPharma.", ['status' => $member->pharmacy->status]);
        }
        if ($right === 'titulaire' && ! $member->isTitulaire()) {
            throw new ApiException(403, 'titulaire_only', 'Seul le titulaire peut effectuer cette action.');
        }
        if ($right && ! $member->hasRight($right)) {
            throw new ApiException(403, 'right_missing', 'Le titulaire ne vous a pas donné ce droit.', ['right' => $right]);
        }

        return $next($request);
    }
}
