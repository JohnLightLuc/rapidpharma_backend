<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Resources\AdminPharmacyResource;
use App\Models\Pharmacy;
use App\Models\PharmacyActivity;
use App\Notifications\NotificationType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Pharmacies validées : liste, fiche, journal de l'équipe et suspension. Les dossiers en cours sont dans applications. */
class PharmacyController extends Controller
{
    /** Statuts visibles ici ; `removed` = retirée du réseau. */
    private const LISTED = ['active', 'inactive', 'suspended', 'removed'];

    public function index(Request $request): AnonymousResourceCollection
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(self::LISTED)],
            'commune' => ['nullable', 'string', 'max:100'],
        ]);
        $like = isset($data['q']) ? '%'.addcslashes($data['q'], '%_\\').'%' : null;

        $page = Pharmacy::with('box', 'currentGarde')
            ->whereIn('status', isset($data['status']) ? [$data['status']] : self::LISTED)
            ->when($like, fn ($q) => $q->whereAny(['name', 'code', 'commune', 'quartier'], 'like', $like))
            ->when($data['commune'] ?? null, fn ($q, $c) => $q->where('commune', $c))
            ->orderBy('name')->paginate(25)->withQueryString();

        return AdminPharmacyResource::collection($page)->additional([
            'counts' => collect(self::LISTED)->mapWithKeys(fn ($s) => [$s => 0])
                ->merge(Pharmacy::whereIn('status', self::LISTED)->groupBy('status')->selectRaw('status, count(*) as n')->pluck('n', 'status')),
        ]);
    }

    public function show(Pharmacy $pharmacy): AdminPharmacyResource
    {
        $this->ensureListed($pharmacy);
        $pharmacy->load(['box', 'currentGarde', 'organismes', 'users' => fn ($q) => $q->orderByRaw("role = 'titulaire' desc")->orderBy('name')]);

        $since = now()->subDays(30);
        $received = $pharmacy->dispatches()->where('created_at', '>=', $since)->count();
        $responses = $pharmacy->responses()->where('created_at', '>=', $since);

        return (new AdminPharmacyResource($pharmacy))->additional(['stats' => [
            'period_days' => 30,
            'requests' => $received,
            'responses' => (clone $responses)->count(),
            'answer_rate' => $received ? (int) round((clone $responses)->count() / $received * 100) : null,
            'avg_answer_seconds' => (int) (clone $responses)->avg('answer_seconds') ?: null,
            'reservations_picked' => $pharmacy->reservations()->where('status', 'picked')->where('created_at', '>=', $since)->count(),
            'rating' => ($avg = $pharmacy->reviews()->avg('rating')) ? round((float) $avg, 1) : null,
            'reviews' => $pharmacy->reviews()->count(),
        ]]);
    }

    /** Journal des actions de l'équipe de la pharmacie (RG-08), le plus récent d'abord. */
    public function activity(Request $request, Pharmacy $pharmacy): JsonResponse
    {
        $this->ensureListed($pharmacy);
        $q = $request->validate(['q' => ['nullable', 'string', 'max:100']])['q'] ?? null;

        $page = $pharmacy->activities()->with('user')
            ->when($q, fn ($query) => $query->whereAny(['action', 'target'], 'like', '%'.addcslashes($q, '%_\\').'%'))
            ->latest('id')->paginate(50)->withQueryString();

        return response()->json([
            'data' => $page->getCollection()->map(fn (PharmacyActivity $a) => [
                'id' => $a->id,
                'member' => $a->user?->name,
                'action' => $a->action,
                'target' => $a->target,
                'device' => $a->device,
                'created_at' => $a->created_at->toIso8601String(),
            ]),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    /** Suspendre, réactiver ou retirer du réseau. Le motif est montré à la pharmacie. */
    public function status(Request $request, Pharmacy $pharmacy): AdminPharmacyResource
    {
        $this->ensureListed($pharmacy);
        $data = $request->validate([
            'status' => ['required', 'in:active,suspended,removed'],
            'reason' => ['required_unless:status,active', 'nullable', 'string', 'max:500'],
        ], ['reason.required_unless' => 'Indiquez le motif, il sera montré à la pharmacie.']);

        DB::transaction(function () use ($request, $pharmacy, $data) {
            $pharmacy->refresh();
            if ($pharmacy->status === 'removed') {
                throw new ApiException(409, 'pharmacy_removed', 'Cette pharmacie a été retirée du réseau : elle doit refaire une inscription.');
            }
            if ($pharmacy->status === $data['status']) {
                throw new ApiException(409, 'same_status', 'La pharmacie a déjà ce statut.');
            }

            $active = $data['status'] === 'active';
            $pharmacy->update([
                'status' => $data['status'],
                'review_note' => $active ? null : $data['reason'],
                'unanswered_streak' => $active ? 0 : $pharmacy->unanswered_streak,
                'available' => $active ? $pharmacy->available : false,
            ]);
            if ($data['status'] === 'removed') {
                // Les gardes à venir sont retirées ; celles passées restent dans l'historique.
                $pharmacy->gardeShifts()->where('starts_at', '>', now())->delete();
            }

            $request->user()->audit(['active' => 'Pharmacie réactivée', 'suspended' => 'Pharmacie suspendue', 'removed' => 'Pharmacie retirée'][$data['status']], $pharmacy->code, array_filter(['reason' => $data['reason'] ?? null]));
            $pharmacy->titulaireAccount?->inform(
                NotificationType::PharmacyStatus,
                $active ? 'Pharmacie réactivée' : ($data['status'] === 'suspended' ? 'Pharmacie suspendue' : 'Pharmacie retirée du réseau'),
                $active ? 'Votre pharmacie reçoit de nouveau les requêtes des patients.' : 'Motif : '.$data['reason'],
                ['status' => $data['status']],
            );
        });

        return $this->show($pharmacy->refresh());
    }

    private function ensureListed(Pharmacy $pharmacy): void
    {
        if (! in_array($pharmacy->status, self::LISTED, true)) {
            abort(404, 'Élément introuvable.');
        }
    }
}
