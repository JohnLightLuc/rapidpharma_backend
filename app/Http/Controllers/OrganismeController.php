<?php

namespace App\Http\Controllers;

use App\Http\Resources\OrganismeResource;
use App\Models\Organisme;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/** Assurances, mutuelles et bons : liste commune aux patients et aux pharmacies. */
class OrganismeController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        return OrganismeResource::collection(Organisme::whereIn('status', Organisme::LISTED)->orderBy('name')->get());
    }

    /** Un patient ajoute un organisme absent de la liste ; il est aussitôt ajouté à ses assurances. */
    public function storeForClient(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'min:2', 'max:120']]);
        $organisme = Organisme::findOrDeclare($data['name'], 'assurance', $request->user());
        $request->user()->organismes()->syncWithoutDetaching([$organisme->id]);

        return (new OrganismeResource($organisme))->response()->setStatusCode($organisme->wasRecentlyCreated ? 201 : 200);
    }
}
