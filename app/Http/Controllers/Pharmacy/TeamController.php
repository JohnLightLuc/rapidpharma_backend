<?php

namespace App\Http\Controllers\Pharmacy;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Pharmacy\MemberRequest;
use App\Http\Resources\TeamMemberResource;
use App\Models\PharmacyUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/** Consultation avec le droit « Équipe » ; modification par le titulaire seul. */
class TeamController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $members = $request->user()->pharmacy->users()->orderByRaw("role = 'titulaire' desc")->orderBy('name')->get();

        return TeamMemberResource::collection($members)->additional([
            'rights' => collect(config('rights'))->map(fn (array $right, string $key) => ['key' => $key, 'label' => $right[0]])->values(),
            'job_titles' => config('rapidpharma.job_titles'),
        ]);
    }

    /** Le nouveau membre se connecte ensuite avec son numéro, sur le web et sur mobile. */
    public function store(MemberRequest $request): JsonResponse
    {
        $member = DB::transaction(function () use ($request) {
            $member = $request->user()->pharmacy->users()->create($request->validated() + ['role' => 'assistant'])->refresh();
            $request->user()->log('Membre ajouté', target: $member->name);

            return $member;
        });

        return (new TeamMemberResource($member))->response()->setStatusCode(201);
    }

    public function update(MemberRequest $request, int $member): TeamMemberResource
    {
        $member = $this->assistant($request, $member);

        DB::transaction(function () use ($request, $member) {
            $before = $member->grantedRights();
            $member->fill($request->validated());
            $actions = array_keys(array_filter([
                'Membre modifié' => $member->isDirty(['name', 'phone', 'email', 'job_title']),
                'Droits modifiés' => $member->isDirty('rights'),
                $member->active ? 'Membre réactivé' : 'Membre désactivé' => $member->isDirty('active'),
            ]));
            // Un identifiant remplacé a pu appartenir à quelqu'un d'autre : ses accès et ses codes sont fermés.
            $replaced = array_filter(['phone', 'email'], fn (string $field) => $member->isDirty($field) && $member->getOriginal($field) !== null);
            $member->save();
            if ($replaced) {
                $member->revokeAccess();
            }
            foreach ($actions as $action) {
                $request->user()->log($action, target: $member->name, details: $action === 'Droits modifiés' ? $this->rightsChange($before, $member->grantedRights()) : null);
            }
        });

        return new TeamMemberResource($member);
    }

    /** « ajout de Activité · retrait de Retraits » */
    private function rightsChange(array $before, array $after): string
    {
        $label = fn (array $keys) => implode(', ', array_map(fn (string $key) => config("rights.{$key}.0", $key), $keys));

        return implode(' · ', array_filter([
            array_diff($after, $before) ? 'ajout de '.$label(array_values(array_diff($after, $before))) : null,
            array_diff($before, $after) ? 'retrait de '.$label(array_values(array_diff($before, $after))) : null,
        ]));
    }

    /** Son nom reste dans l'historique ; son numéro peut servir dans une autre pharmacie. */
    public function destroy(Request $request, int $member): Response
    {
        $member = $this->assistant($request, $member);

        DB::transaction(function () use ($request, $member) {
            $member->revokeAccess();
            $member->pushDevices()->delete();
            $member->update(['phone' => null, 'email' => null, 'active' => false]);
            $member->delete();
            $request->user()->log('Membre retiré', target: $member->name);
        });

        return response()->noContent();
    }

    private function assistant(Request $request, int $id): PharmacyUser
    {
        $member = $request->user()->pharmacy->users()->findOrFail($id);
        if ($member->isTitulaire()) {
            throw new ApiException(422, 'titulaire_locked', 'Le compte du titulaire ne peut être ni modifié ni retiré ici.');
        }

        return $member;
    }
}
