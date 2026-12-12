<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Admin;
use App\Models\Client;
use App\Models\Organisme;
use App\Models\Pharmacy;
use App\Models\Search;
use App\Notifications\NotificationType;
use App\Support\Geo;
use App\Support\Photo;
use App\Support\SearchSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/** Recherche d'un patient : envoi, relance, arrêt et clôture. */
class SearchService
{
    private const FILES = ['media_path', 'voucher_path'];

    public function __construct(private SearchCodeService $codes, private WalletService $wallet) {}

    /** @param  array<string, UploadedFile>  $photos  media_path et voucher_path */
    public function launch(Client $client, string $code, array $data, array $photos): Search
    {
        $this->closeOverdue($client->searches()->getQuery());
        $this->codes->usable($code, $client); // refus avant de traiter les photos

        $paths = [];
        try {
            foreach ($photos as $column => $photo) {
                $paths[$column] = Photo::store($photo, 'searches');
            }

            return DB::transaction(fn () => $this->create($client, $code, $data + $paths));
        } catch (Throwable $e) {
            Storage::delete(array_values($paths));

            throw $e;
        }
    }

    /** Même demande et même code, après une recherche sans réponse. Les photos passent à la nouvelle recherche. */
    public function relaunch(Search $search, float $radius): Search
    {
        $this->close($search);

        return DB::transaction(function () use ($search, $radius) {
            $this->codes->usable($search->code->code, $search->client, lock: true);
            $search->refresh();
            if (! $search->canRelaunch()) {
                throw new ApiException(409, 'not_relaunchable', 'Cette recherche ne peut pas être relancée. Faites une nouvelle recherche.');
            }

            $copy = Arr::only($search->attributesToArray(), ['mode', 'products', 'lat', 'lng', 'zone_label', 'with_coverage', 'organisme_id', 'coverage_kind', 'voucher_number', ...self::FILES]);
            $new = $this->create($search->client, $search->code->code, $copy + ['voucher_expires_on' => $search->voucher_expires_on, 'radius_km' => $radius]);
            $search->update(['media_path' => null, 'voucher_path' => null, 'media_purged_at' => now()]);

            return $new;
        });
    }

    public function stop(Search $search, string $reason): void
    {
        $this->close($search);

        DB::transaction(function () use ($search, $reason) {
            $this->lock($search);
            if ($search->ended_at || ! in_array($search->status, ['diffusing', 'answered'], true)) {
                throw new ApiException(409, 'search_ended', 'Cette recherche est déjà terminée.', ['status' => $search->status]);
            }
            // Arrêt par le patient : les pharmacies qui n'ont pas répondu ne sont pas pénalisées.
            $search->dispatches()->open()->update(['state' => 'expired']);
            $search->update(['status' => 'stopped', 'stop_reason' => $reason, 'ended_at' => now()]);
        });
        $this->purge($search);
    }

    /** Fin du délai de réponse. Sans aucune réponse, une recherche payée est recréditée, une seule fois (RG-44, RG-45). */
    public function close(Search $search): void
    {
        if ($search->ended_at || $search->closes_at->isFuture()) {
            return;
        }

        DB::transaction(function () use ($search) {
            $this->lock($search);
            if ($search->ended_at) {
                return;
            }

            $silent = $search->dispatches()->open()->pluck('pharmacy_id');
            $search->dispatches()->open()->update(['state' => 'expired']);
            Pharmacy::whereIn('id', $silent)->increment('unanswered_streak'); // RO-25
            $search->ended_at = $search->closes_at;

            if ($search->status === 'diffusing') {
                $search->status = $search->cost > 0 ? 'recredited' : 'no_answer';
                $this->wallet->credit($search->client, $search->cost, 'recredit', $search->ref);
                $search->client->inform(NotificationType::SearchNoAnswer, "Aucune pharmacie n'a répondu", $search->cost > 0 ? "{$search->cost} FCFA ont été recrédités sur votre porte-monnaie." : 'Vous pouvez élargir la zone et relancer.', ['search' => $search->ref]);
            }
            $search->save();
        });
        $this->purge($search);
    }

    public function closeOverdue(Builder $searches): void
    {
        $searches->with(['client', 'code'])->whereNull('ended_at')->where('closes_at', '<=', now())->lazyById()->each(function (Search $search) {
            try {
                $this->close($search);
            } catch (Throwable $e) {
                report($e); // les autres recherches doivent être closes quand même
            }
        });
    }

    /** Supprime l'ordonnance et le bon, sauf si la recherche peut encore être relancée. */
    public function purge(Search $search): void
    {
        $files = array_filter($search->only(self::FILES));
        if (! $files || ! $search->ended_at || $search->canRelaunch()) {
            return;
        }
        Storage::delete(array_values($files)) ?: throw new RuntimeException("Fichiers non supprimés : {$search->ref}.");
        $search->update(['media_path' => null, 'voucher_path' => null, 'media_purged_at' => now()]);
    }

    /** Fichiers gardés pour une relance qui n'a pas eu lieu avant la fin du code. */
    public function purgeLeftovers(): void
    {
        Search::with('code')->whereNotNull('ended_at')->where(fn ($query) => $query->whereNotNull('media_path')->orWhereNotNull('voucher_path'))->lazyById()->each(function (Search $search) {
            try {
                $this->purge($search);
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    private function create(Client $client, string $code, array $data): Search
    {
        $code = $this->codes->usable($code, $client, lock: true); // verrou : un seul envoi à la fois par code
        if ($running = $code->searches()->whereNull('ended_at')->first()) {
            throw new ApiException(409, 'search_running', 'Une recherche est déjà en cours avec ce code.', ['search' => $running->ref]);
        }

        $targets = $this->targets($data, $code->pharmacy_id);
        if ($targets->isEmpty()) {
            throw new ApiException(422, 'no_pharmacy', "Aucune pharmacie disponible dans cette zone. Élargissez la zone ; rien n'a été débité.", ['radius_max' => SearchSettings::get('radius_max')]);
        }

        $search = $client->searches()->create($data + [
            'ref' => $this->ref(),
            'search_code_id' => $code->id,
            'cost' => $client->searchCost(),
            'closes_at' => now()->addMinutes((int) SearchSettings::get('response_timeout')),
        ])->refresh();
        $this->wallet->debit($client, $search->cost, 'search', $search->ref);
        $dispatches = $search->dispatches()->createMany($targets->map(fn (float $km, int $id) => ['pharmacy_id' => $id, 'distance_km' => round($km, 1)])->values());
        $code->update(['client_id' => $client->id]); // une relance ne peut venir que du même patient
        $this->announce($search, $dispatches);

        return $search;
    }

    /** Prévient chaque pharmacie sollicitée. Le contenu de la demande, qui touche à la santé, n'est pas repris. */
    private function announce(Search $search, Collection $dispatches): void
    {
        $deadline = $search->closes_at->timezone(config('app.timezone'))->format('H:i');
        $pharmacies = Pharmacy::whereKey($dispatches->pluck('pharmacy_id'))->get()->keyBy('id');
        foreach ($dispatches as $dispatch) {
            $distance = $dispatch->distance_km < 1 ? 'à moins d\'1 km' : 'à '.str_replace('.', ',', (string) $dispatch->distance_km).' km';
            $pharmacies[$dispatch->pharmacy_id]?->informTeam('reply', NotificationType::RequestNew, 'Nouvelle requête',
                "Un patient {$distance} attend votre réponse avant {$deadline}.", ['request' => $dispatch->id, 'search' => $search->ref]);
        }
    }

    /**
     * Pharmacies actives et disponibles dans le rayon, sans celle qui a remis le code ; avec une prise en charge,
     * seulement celles qui acceptent l'organisme.
     *
     * @return Collection<int, float> distance en km par pharmacie
     */
    private function targets(array $data, int $issuer): Collection
    {
        [$lat, $lng, $radius] = [(float) $data['lat'], (float) $data['lng'], (float) $data['radius_km']];
        $dLat = $radius / 111;
        $dLng = $radius / (111 * cos(deg2rad($lat)));

        return Pharmacy::where('status', 'active')->where('available', true)->whereKeyNot($issuer)
            ->whereBetween('lat', [$lat - $dLat, $lat + $dLat])->whereBetween('lng', [$lng - $dLng, $lng + $dLng])
            ->when($data['organisme_id'] ?? null, fn ($query, $id) => $query->whereHas('organismes', fn ($organismes) => $organismes->whereKey($id)->whereIn('status', Organisme::LISTED)))
            ->get(['id', 'lat', 'lng'])
            ->mapWithKeys(fn (Pharmacy $pharmacy) => [$pharmacy->id => Geo::distance($lat, $lng, (float) $pharmacy->lat, (float) $pharmacy->lng)])
            ->filter(fn (float $km) => $km <= $radius);
    }

    /**
     * Recrédit décidé par le support : recherche payée et terminée dont toutes les réponses sont négatives.
     * Sans aucune réponse, il est déjà automatique : appeler close() avant, hors transaction, pour qu'il reste acquis.
     * À appeler dans une transaction.
     */
    public function recreditByAdmin(Search $search, Admin $by, array $meta = []): void
    {
        $this->lock($search);
        $refusal = match (true) {
            $search->status === 'recredited' => 'Cette recherche a déjà été recréditée.',
            $search->cost === 0 => "Cette recherche n'a rien coûté au patient.",
            ! $search->ended_at => 'Cette recherche est encore en cours.',
            $search->status !== 'answered' || $search->responses()->where('kind', '!=', 'none')->exists() => 'Une pharmacie a proposé des produits, ou le patient a arrêté la recherche : recrédit impossible.',
            default => null,
        };
        if ($refusal) {
            throw new ApiException(409, 'recredit_refused', $refusal, ['search_status' => $search->status]);
        }
        $this->wallet->credit($search->client, $search->cost, 'recredit', $search->ref, $by);
        $search->update(['status' => 'recredited']);
        $by->audit('Recrédit recherche', $search->ref, ['amount' => $search->cost] + $meta);
    }

    /** Relit la recherche en la verrouillant (une pharmacie a pu répondre entre-temps). À réserver à une transaction. */
    public function lock(Search $search): void
    {
        $search->setRawAttributes(Search::lockForUpdate()->findOrFail($search->id)->getAttributes(), true);
    }

    private function ref(): string
    {
        for ($try = 0; $try < 20; $try++) {
            $ref = 'RQ-'.now()->format('ymd').'-'.random_int(10000, 99999);
            if (! Search::where('ref', $ref)->exists()) {
                return $ref;
            }
        }

        throw new RuntimeException('Aucune référence de recherche libre.');
    }
}
