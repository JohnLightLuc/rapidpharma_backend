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
        return (new SearchCodeResource($this->codes->issue($request->user(), proposed: $this->proposed($request))))->response()->setStatusCode(201);
    }

    /** Code à montrer avant la remise : « Nouveau code » en tire un autre, rien n'est réservé. */
    public function draft(): JsonResponse
    {
        return response()->json(['data' => ['code' => $this->codes->draft()]]);
    }

    /** Identité à vérifier avant l'envoi : prénom, initiale et fin du numéro seulement (RO-33). */
    public function lookup(Request $request): JsonResponse
    {
        $client = $this->codes->findClient($this->query($request));

        return response()->json(['data' => [
            'id' => $client->public_id,
            'name' => $client->prenoms.' '.Str::upper(Str::substr($client->nom, 0, 1)).'.',
            'phone' => $client->maskedPhone(),
        ]]);
    }

    /** Le code arrive dans l'application du patient. */
    public function send(Request $request): JsonResponse
    {
        $client = $this->codes->findClient($this->query($request));

        return (new SearchCodeResource($this->codes->issue($request->user(), $client, $this->proposed($request))))->response()->setStatusCode(201);
    }

    /** Le code affiché ; s'il a été pris entre-temps, un autre est tiré et renvoyé. */
    private function proposed(Request $request): ?string
    {
        return $request->validate(['code' => ['nullable', 'string', 'max:10']])['code'] ?? null;
    }

    private function query(Request $request): string
    {
        return $request->validate(['client' => ['required', 'string', 'max:30']])['client'];
    }
}
