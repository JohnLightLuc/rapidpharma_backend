<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Controllers\Controller;
use App\Http\Requests\Pharmacy\AnswerRequest;
use App\Http\Resources\PatientRequestResource;
use App\Models\SearchDispatch;
use App\Services\SearchReplyService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/** Recherches de patients reçues par la pharmacie. */
class PatientRequestController extends Controller
{
    public function __construct(private SearchReplyService $replies) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $tab = $request->validate(['tab' => ['nullable', 'in:pending,answered,ended']])['tab'] ?? 'pending';
        $running = fn (Builder $search) => $search->running();

        $query = $this->dispatches($request);
        match ($tab) {
            'pending' => $query->open()->whereHas('search', $running)->oldest('id'), // les plus urgentes d'abord
            'answered' => $query->where('state', 'answered')->whereHas('search', $running)->latest('id'),
            'ended' => $query->where(fn (Builder $q) => $q->where('state', 'ignored')->orWhereDoesntHave('search', $running))->latest('id'),
        };

        return PatientRequestResource::collection($query->paginate(20)->withQueryString())
            ->additional(['pending_count' => $request->user()->pharmacy->dispatches()->open()->whereHas('search', $running)->count()]);
    }

    public function show(Request $request, int $dispatch): PatientRequestResource
    {
        $dispatch = $this->dispatches($request)->findOrFail($dispatch);
        if ($dispatch->state === 'new' && $dispatch->search->isRunning()) {
            // Condition dans la requête : une réponse envoyée au même instant n'est pas écrasée.
            SearchDispatch::whereKey($dispatch->id)->where('state', 'new')->update(['state' => 'seen', 'seen_at' => now()]);
            $dispatch = $this->dispatches($request)->findOrFail($dispatch->id);
        }

        return new PatientRequestResource($dispatch);
    }

    public function answer(AnswerRequest $request, int $dispatch): PatientRequestResource
    {
        $this->replies->answer($request->user(), $this->dispatches($request)->findOrFail($dispatch), $request->lines());

        return $this->show($request, $dispatch);
    }

    public function ignore(Request $request, int $dispatch): PatientRequestResource
    {
        $this->replies->ignore($request->user(), $this->dispatches($request)->findOrFail($dispatch));

        return $this->show($request, $dispatch);
    }

    private function dispatches(Request $request): HasMany
    {
        $pharmacy = $request->user()->pharmacy;

        return $pharmacy->dispatches()->with(['handler', 'search.code', 'search.organisme', 'search.responses' => fn ($responses) => $responses->where('pharmacy_id', $pharmacy->id), 'search.reservations' => fn ($reservations) => $reservations->where('pharmacy_id', $pharmacy->id)]);
    }
}
