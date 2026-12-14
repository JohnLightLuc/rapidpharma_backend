<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Controllers\Controller;
use App\Http\Requests\Pharmacy\ProfileRequest;
use App\Http\Resources\PharmacyProfileResource;
use App\Models\Organisme;
use App\Models\PharmacyUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Profil visible des patients. Consultable par toute l'équipe, modifiable avec le droit « Profil & garde ». */
class ProfileController extends Controller
{
    public function show(Request $request): PharmacyProfileResource
    {
        return new PharmacyProfileResource($request->user()->pharmacy);
    }

    public function update(ProfileRequest $request): PharmacyProfileResource
    {
        $pharmacy = $request->user()->pharmacy;
        $pharmacy->fill($request->validated());
        if ($pharmacy->isDirty()) {
            $pharmacy->save();
            $request->user()->log('Profil modifié');
        }

        return $this->show($request);
    }

    /** Indisponible : la pharmacie ne reçoit plus de nouvelles requêtes (RO-15). */
    public function availability(Request $request): JsonResponse
    {
        $available = (bool) $request->validate(['available' => ['required', 'boolean']])['available'];
        $pharmacy = $request->user()->pharmacy;
        if ($pharmacy->available !== $available) {
            $pharmacy->update(['available' => $available]);
            $request->user()->log($available ? 'Pharmacie disponible' : 'Pharmacie indisponible');
        }

        return response()->json(['data' => ['available' => $available]]);
    }

    public function addOrganisme(Request $request, int $organisme): PharmacyProfileResource
    {
        $this->attach($request->user(), Organisme::whereIn('status', Organisme::LISTED)->findOrFail($organisme));

        return $this->show($request);
    }

    /** Un organisme absent de la liste commune la rejoint aussitôt (RO-81 à RO-83). */
    public function declareOrganisme(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'type' => ['nullable', 'in:assurance,mutuelle,gestionnaire,bon'],
        ]);
        $organisme = Organisme::findOrDeclare($data['name'], $data['type'] ?? 'assurance', $request->user()->pharmacy);
        $this->attach($request->user(), $organisme);

        return $this->show($request)->response()->setStatusCode($organisme->wasRecentlyCreated ? 201 : 200);
    }

    public function removeOrganisme(Request $request, int $organisme): PharmacyProfileResource
    {
        $member = $request->user();
        $organisme = $member->pharmacy->organismes()->findOrFail($organisme);
        DB::transaction(function () use ($member, $organisme) {
            $member->pharmacy->organismes()->detach($organisme->id);
            $this->stamp($member, 'Prise en charge retirée', $organisme);
        });

        return $this->show($request);
    }

    /** Confirmation demandée chaque trimestre. */
    public function confirmOrganismes(Request $request): PharmacyProfileResource
    {
        $request->user()->pharmacy->update(['organismes_confirmed_at' => now()]);
        $request->user()->log('Prises en charge confirmées');

        return $this->show($request);
    }

    private function attach(PharmacyUser $member, Organisme $organisme): void
    {
        DB::transaction(function () use ($member, $organisme) {
            if ($member->pharmacy->organismes()->syncWithoutDetaching([$organisme->id])['attached']) {
                $this->stamp($member, 'Prise en charge ajoutée', $organisme);
            }
        });
    }

    private function stamp(PharmacyUser $member, string $action, Organisme $organisme): void
    {
        $member->pharmacy->update(['organismes_updated_at' => now(), 'organismes_updated_by' => $member->id]);
        $member->log($action, target: $organisme->name, details: ($action === 'Prise en charge ajoutée' ? 'Ajout de ' : 'Retrait de ').$organisme->name);
    }
}
