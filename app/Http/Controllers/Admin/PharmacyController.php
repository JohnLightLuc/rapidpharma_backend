<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Resources\AdminPharmacyResource;
use App\Models\Pharmacy;
use App\Models\PharmacyActivity;
use App\Models\SearchDispatch;
use App\Models\SearchResponse;
use App\Notifications\NotificationType;
use App\Sms\SmsSender;
use App\Support\SearchSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Throwable;

/** Pharmacies validées : liste, fiche, journal de l'équipe et suspension. Les dossiers en cours sont dans applications. */
class PharmacyController extends Controller
{
    /** Statuts visibles ici ; `removed` = retirée du réseau. */
    private const LISTED = ['active', 'inactive', 'suspended', 'removed'];

    public function index(Request $request): AnonymousResourceCollection
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            // stale : active mais plusieurs requêtes de suite sans réponse (à relancer) ; active exclut alors ces pharmacies.
            'status' => ['nullable', Rule::in([...self::LISTED, 'stale'])],
            'commune' => ['nullable', 'string', 'max:100'],
        ]);
        $like = isset($data['q']) ? '%'.addcslashes($data['q'], '%_\\').'%' : null;
        $threshold = SearchSettings::get('unanswered_alert_after');
        $status = $data['status'] ?? null;

        $page = Pharmacy::with('box', 'currentGarde', 'titulaireAccount:id,pharmacy_id,phone')
            ->withCount(['searchCodes', 'dispatches', 'responses'])->withAvg('responses', 'answer_seconds')
            ->whereIn('status', match ($status) {
                null => self::LISTED, 'stale' => ['active'], default => [$status]
            })
            ->when($status === 'stale', fn ($q) => $q->where('unanswered_streak', '>=', $threshold))
            ->when($status === 'active', fn ($q) => $q->where('unanswered_streak', '<', $threshold))
            ->when($like, fn ($q) => $q->whereAny(['name', 'code', 'commune', 'quartier'], 'like', $like))
            ->when($data['commune'] ?? null, fn ($q, $c) => $q->where('commune', $c))
            ->orderBy('name')->paginate(25)->withQueryString();

        $since = now()->subDays(30);
        $received = SearchDispatch::where('created_at', '>=', $since)->whereHas('pharmacy', fn ($q) => $q->whereIn('status', self::LISTED))->count();
        $answered = SearchResponse::where('created_at', '>=', $since)->whereHas('pharmacy', fn ($q) => $q->whereIn('status', self::LISTED));
        $times = (clone $answered)->orderBy('answer_seconds')->pluck('answer_seconds');

        return AdminPharmacyResource::collection($page)->additional([
            'counts' => collect(self::LISTED)->mapWithKeys(fn ($s) => [$s => 0])
                ->merge(Pharmacy::whereIn('status', self::LISTED)->groupBy('status')->selectRaw('status, count(*) as n')->pluck('n', 'status'))
                ->pipe(function ($counts) use ($threshold) {
                    $stale = Pharmacy::where('status', 'active')->where('unanswered_streak', '>=', $threshold)->count();

                    return $counts->put('active', $counts['active'] - $stale)->put('stale', $stale);
                }),
            // Sur 30 jours, toutes pharmacies du réseau confondues.
            'summary' => [
                'answer_rate' => $received ? (int) round(min((clone $answered)->count(), $received) / $received * 100) : null,
                'median_answer_seconds' => $times->isEmpty() ? null : (int) $times[intdiv($times->count(), 2)],
                'inactive_after' => $threshold,
            ],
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
            'inactive_after' => SearchSettings::get('unanswered_alert_after'),
            'codes' => $pharmacy->searchCodes()->where('issued_at', '>=', $since)->count(),
            'codes_prev' => $pharmacy->searchCodes()->whereBetween('issued_at', [$since->copy()->subDays(30), $since])->count(),
            'median_answer_seconds' => ($times = (clone $responses)->orderBy('answer_seconds')->pluck('answer_seconds'))->isEmpty() ? null : (int) $times[intdiv($times->count(), 2)],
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
    /** Relance d'une officine qui laisse des requêtes sans réponse : SMS et notification au titulaire, une fois par 12 h. */
    public function remind(Request $request, Pharmacy $pharmacy): JsonResponse
    {
        $this->ensureListed($pharmacy);
        if ($pharmacy->status !== 'active') {
            throw new ApiException(409, 'pharmacy_not_active', 'Seule une pharmacie active peut être relancée.');
        }
        if (! Cache::add("pharmacy-reminder:{$pharmacy->id}", now()->toIso8601String(), now()->addHours(12))) {
            throw new ApiException(409, 'already_reminded', 'Cette pharmacie a déjà été relancée il y a moins de 12 heures.');
        }

        $text = "{$pharmacy->unanswered_streak} requêtes de patients sont restées sans réponse. Pensez à répondre, même pour dire que vous n'avez pas le produit.";
        $pharmacy->titulaireAccount?->inform(NotificationType::PharmacyStatus, 'Des patients attendent vos réponses', $text, ['status' => $pharmacy->status]);
        $sms = false;
        try {
            if ($phone = $pharmacy->titulaireAccount()->value('phone')) {
                app(SmsSender::class)->send($phone, "RapidPharma : {$text}");
                $sms = true;
            }
        } catch (Throwable $e) {
            report($e);
        }
        $request->user()->audit('Relance officine', $pharmacy->code, ['unanswered_streak' => $pharmacy->unanswered_streak]);

        return response()->json(['data' => ['sms_sent' => $sms]]);
    }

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
