<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Controllers\Controller;
use App\Http\Resources\SearchCodeResource;
use App\Services\SearchCodeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Str;

class CodeController extends Controller
{
    public function __construct(private SearchCodeService $codes) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        return SearchCodeResource::collection($request->user()->pharmacy->searchCodes()->with('issuer')->latest('id')->paginate(15));
    }

    /** Au comptoir : code à montrer ou à dicter. */
    public function store(Request $request): JsonResponse
    {
        return (new SearchCodeResource($this->codes->issue($request->user())))->response()->setStatusCode(201);
    }

    /** Identité à vérifier avant l'envoi : prénom, initiale et fin du numéro seulement (RO-33). */
    public function lookup(Request $request): JsonResponse
    {
        $client = $this->codes->findClient($this->query($request));

        return response()->json(['data' => [
            'id' => $client->public_id,
            'name' => $client->prenoms.' '.Str::upper(Str::substr($client->nom, 0, 1)).'.',
            'phone' => Str::substr($client->phone, 0, 2).' •• •• •• '.Str::substr($client->phone, -2),
        ]]);
    }

    /** Le code arrive dans l'application du patient. */
    public function send(Request $request): JsonResponse
    {
        $client = $this->codes->findClient($this->query($request));

        return (new SearchCodeResource($this->codes->issue($request->user(), $client)))->response()->setStatusCode(201);
    }

    private function query(Request $request): string
    {
        return $request->validate(['client' => ['required', 'string', 'max:30']])['client'];
    }
}
