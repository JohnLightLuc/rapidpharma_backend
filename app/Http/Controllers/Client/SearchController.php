<?php

namespace App\Http\Controllers\Client;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Client\SearchRequest;
use App\Http\Resources\SearchResource;
use App\Models\Product;
use App\Models\Search;
use App\Services\ReservationService;
use App\Services\SearchCodeService;
use App\Services\SearchService;
use App\Support\SearchSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class SearchController extends Controller
{
    private const SUMMARY = ['code.pharmacy', 'organisme', 'reservations.pharmacy', 'review'];

    public function __construct(private SearchService $searches, private ReservationService $reservations) {}

    /** Écran « Code de recherche », avec ce qu'il faut pour préparer le récapitulatif. */
    public function checkCode(Request $request, SearchCodeService $codes): JsonResponse
    {
        $client = $request->user();
        $code = $codes->usable($request->validate(['code' => ['required', 'string', 'max:10']])['code'], $client);

        return response()->json(['data' => [
            'code' => $code->code,
            'pharmacy' => $code->pharmacy->only('name', 'commune'),
            'expires_at' => $code->expires_at->toIso8601String(),
            'cost' => $client->searchCost(),
            'wallet' => $client->wallet,
            'radius_default' => SearchSettings::get('radius_default'),
            'radius_max' => SearchSettings::get('radius_max'),
        ]]);
    }

    /** Suggestions ; un nom absent du catalogue peut quand même être recherché. */
    public function products(Request $request): JsonResponse
    {
        $q = $request->validate(['q' => ['required', 'string', 'min:2', 'max:60']])['q'];

        return response()->json(['data' => Product::where('active', true)->whereLike('name', '%'.addcslashes($q, '%_\\').'%')->orderBy('name')->limit(8)->get(['name', 'form'])]);
    }

    public function index(Request $request): AnonymousResourceCollection
    {
        $tab = $request->validate(['tab' => ['nullable', 'in:waiting,answered,ended']])['tab'] ?? null;
        $this->searches->closeOverdue($request->user()->searches()->getQuery());
        $this->reservations->expireOverdue($request->user()->reservations()->getQuery());

        $query = $request->user()->searches()->with(self::SUMMARY)->withCount(['dispatches', 'responses'])->latest('id');
        match ($tab) {
            'waiting' => $query->whereNull('ended_at')->where('status', 'diffusing'),
            'answered' => $query->whereNull('ended_at')->where('status', '!=', 'diffusing'),
            'ended' => $query->whereNotNull('ended_at'),
            null => $query,
        };

        return SearchResource::collection($query->paginate(20)->withQueryString());
    }

    public function store(SearchRequest $request): JsonResponse
    {
        $search = $this->searches->launch($request->user(), $request->validated('code'), $request->searchData(), $request->photos());

        return $this->detail($search)->response()->setStatusCode(201);
    }

    public function show(Request $request, string $ref): SearchResource
    {
        $search = $this->find($request, $ref);
        $this->searches->close($search);
        $this->reservations->expireOverdue($search->reservations()->getQuery());

        return $this->detail($search->refresh());
    }

    public function relaunch(Request $request, string $ref): JsonResponse
    {
        $search = $this->find($request, $ref);
        $radius = $request->validate(['radius_km' => ['nullable', 'numeric', 'min:0.5', 'max:'.SearchSettings::get('radius_max')]])['radius_km'] ?? $search->radius_km;

        return $this->detail($this->searches->relaunch($search, (float) $radius))->response()->setStatusCode(201);
    }

    public function stop(Request $request, string $ref): SearchResource
    {
        $reason = $request->validate(['reason' => ['required', 'in:satisfait,non_satisfait,erreur']])['reason'];
        $search = $this->find($request, $ref);
        $this->searches->stop($search, $reason);

        return $this->detail($search);
    }

    /** « Avez-vous trouvé vos produits ? » */
    public function feedback(Request $request, string $ref): SearchResource
    {
        $found = (bool) $request->validate(['found' => ['required', 'boolean']])['found'];
        $search = $this->find($request, $ref);
        if (! $search->responses()->exists()) {
            throw new ApiException(409, 'no_response', "Aucune pharmacie n'a répondu à cette recherche.");
        }
        $search->update(['products_found' => $found]);

        return $this->detail($search);
    }

    private function find(Request $request, string $ref): Search
    {
        return $request->user()->searches()->where('ref', $ref)->firstOrFail();
    }

    private function detail(Search $search): SearchResource
    {
        return new SearchResource($search->load([...self::SUMMARY, 'dispatches', 'responses.pharmacy'])->loadCount(['dispatches', 'responses']));
    }
}
