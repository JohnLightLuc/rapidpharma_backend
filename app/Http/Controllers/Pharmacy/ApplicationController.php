<?php

namespace App\Http\Controllers\Pharmacy;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Pharmacy\ApplicationRequest;
use App\Http\Resources\PharmacyApplicationResource;
use App\Services\PharmacyApplicationService;
use Illuminate\Http\Request;

class ApplicationController extends Controller
{
    public function show(Request $request): PharmacyApplicationResource
    {
        return new PharmacyApplicationResource($request->user()->pharmacy()->with('documents')->sole());
    }

    /** Réponse à une demande de complément : le dossier repart en vérification. */
    public function update(ApplicationRequest $request, PharmacyApplicationService $applications): PharmacyApplicationResource
    {
        $member = $request->user();
        if (! $member->isTitulaire()) {
            throw new ApiException(403, 'titulaire_only', 'Seul le titulaire peut compléter le dossier.');
        }
        if ($request->validated() === []) {
            throw new ApiException(422, 'nothing_sent', 'Corrigez au moins une information ou une pièce.');
        }

        $safe = $request->safe();
        $applications->complete(
            $member,
            $request->pharmacyData(),
            $safe->has('titulaire_email') ? ['email' => $safe['titulaire_email']] : [],
            $safe->only(ApplicationRequest::DOCUMENTS),
            $member->currentAccessToken()->name ?? 'mobile',
        );

        return $this->show($request);
    }
}
