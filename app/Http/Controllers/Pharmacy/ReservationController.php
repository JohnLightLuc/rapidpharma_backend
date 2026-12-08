<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Controllers\Controller;
use App\Http\Resources\PharmacyReservationResource;
use App\Models\Reservation;
use App\Services\ReservationService;
use App\Support\ReservationSettings;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/** Mises de côté. */
class ReservationController extends Controller
{
    public function __construct(private ReservationService $reservations) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $tab = $request->validate(['tab' => ['nullable', 'in:to_confirm,to_pickup,picked,expired']])['tab'] ?? 'to_confirm';
        $pharmacy = $request->user()->pharmacy;
        $this->reservations->expireOverdue($pharmacy->reservations()->getQuery());

        $query = $pharmacy->reservations()->with(PharmacyReservationResource::WITH)->whereIn('status', $tab === 'expired' ? ['expired', 'refused'] : [$tab]);
        in_array($tab, Reservation::ACTIVE, true) ? $query->orderBy('expires_at')->orderBy('id') : $query->latest('id'); // les plus urgentes d'abord
        $counts = $pharmacy->reservations()->toBase()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        return PharmacyReservationResource::collection($query->paginate(20)->withQueryString())->additional([
            'enabled' => ReservationSettings::all()['enabled'],
            'counts' => [
                'to_confirm' => (int) $counts->get('to_confirm', 0),
                'to_pickup' => (int) $counts->get('to_pickup', 0),
                'picked' => (int) $counts->get('picked', 0),
                'expired' => $counts->get('expired', 0) + $counts->get('refused', 0),
            ],
        ]);
    }

    public function show(Request $request, int $reservation): PharmacyReservationResource
    {
        $reservation = $this->find($request, $reservation);
        $this->reservations->expire($reservation);

        return $this->detail($reservation);
    }

    public function confirm(Request $request, int $reservation): PharmacyReservationResource
    {
        $reservation = $this->find($request, $reservation);
        $this->reservations->confirm($request->user(), $reservation);

        return $this->detail($reservation);
    }

    public function refuse(Request $request, int $reservation): PharmacyReservationResource
    {
        $reason = $request->validate(['reason' => ['required', 'string', 'max:200']])['reason'];
        $reservation = $this->find($request, $reservation);
        $this->reservations->refuse($request->user(), $reservation, $reason);

        return $this->detail($reservation);
    }

    /** Vérifie le code saisi ou scanné avant l'encaissement. */
    public function lookup(Request $request): PharmacyReservationResource
    {
        return $this->detail($this->reservations->findForPickup($request->user(), $request->validate(['code' => ['required', 'string', 'max:40']])['code']));
    }

    public function pickup(Request $request): PharmacyReservationResource
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:40'],
            'counter_payment' => ['required', 'in:especes,orange_money,wave,mtn_momo,assurance_complement'],
            'prescription_checked' => ['accepted'],
        ], ['prescription_checked.accepted' => "Vérifiez l'ordonnance originale avant la remise."]);

        return $this->detail($this->reservations->pickup($request->user(), $data['code'], $data['counter_payment']));
    }

    private function find(Request $request, int $id): Reservation
    {
        return $request->user()->pharmacy->reservations()->findOrFail($id);
    }

    private function detail(Reservation $reservation): PharmacyReservationResource
    {
        return new PharmacyReservationResource($reservation->load(PharmacyReservationResource::WITH));
    }
}
