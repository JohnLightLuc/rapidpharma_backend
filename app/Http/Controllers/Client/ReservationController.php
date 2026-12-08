<?php

namespace App\Http\Controllers\Client;

use App\Http\Controllers\Controller;
use App\Http\Resources\ReservationResource;
use App\Models\Reservation;
use App\Services\ReservationService;
use App\Support\ReservationSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ReservationController extends Controller
{
    public function __construct(private ReservationService $reservations) {}

    /** Écran « Réserver mes produits » : c'est ici que le patient voit les prix. */
    public function quote(Request $request, string $ref, int $response): JsonResponse
    {
        $client = $request->user();
        $search = $client->searches()->where('ref', $ref)->firstOrFail();
        $response = $search->responses()->findOrFail($response);
        $this->reservations->expireOverdue($search->reservations()->getQuery());
        $this->reservations->ensureReservable($search->refresh(), $response);
        ['fee' => $fee, 'pharmacy_share' => $share, 'hold_hours' => $hours] = ReservationSettings::all();

        return response()->json(['data' => [
            'response_id' => $response->id,
            'pharmacy' => $response->pharmacy->only('code', 'name', 'commune', 'quartier'),
            'items' => $response->items(),
            'missing' => collect($response->lines)->where('available', false)->pluck('n')->values(),
            'total_counter' => $response->total,
            'fee' => $fee,
            'pharmacy_share' => $share,
            'hold_hours' => $hours,
            'expires_at' => now()->addHours($hours)->toIso8601String(),
            'wallet' => $client->wallet,
        ]]);
    }

    public function store(Request $request, string $ref): JsonResponse
    {
        $data = $request->validate(['response_id' => ['required', 'integer'], 'method' => ['required', 'in:wallet']]);
        $search = $request->user()->searches()->where('ref', $ref)->firstOrFail();
        $reservation = $this->reservations->reserve($request->user(), $search, $search->responses()->findOrFail($data['response_id']));

        return $this->detail($reservation)->response()->setStatusCode(201);
    }

    public function index(Request $request): AnonymousResourceCollection
    {
        $tab = $request->validate(['tab' => ['nullable', 'in:active,picked']])['tab'] ?? null;
        $this->reservations->expireOverdue($request->user()->reservations()->getQuery());
        $query = $request->user()->reservations()->with(ReservationResource::WITH)->latest('id');
        match ($tab) {
            'active' => $query->whereIn('status', Reservation::ACTIVE),
            'picked' => $query->where('status', 'picked'),
            null => $query,
        };

        return ReservationResource::collection($query->paginate(20)->withQueryString())
            ->additional(['active_count' => $request->user()->reservations()->whereIn('status', Reservation::ACTIVE)->count()]);
    }

    public function show(Request $request, int $reservation): ReservationResource
    {
        $reservation = $request->user()->reservations()->findOrFail($reservation);
        $this->reservations->expire($reservation);

        return $this->detail($reservation);
    }

    private function detail(Reservation $reservation): ReservationResource
    {
        return new ReservationResource($reservation->load(ReservationResource::WITH));
    }
}
