<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Client;
use App\Models\ClientDataExport;
use App\Models\ConversationMessage;
use App\Notifications\NotificationType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use ZipArchive;

/** « Mes données » : ce que le patient a confié à RapidPharma, son export et la suppression de son compte. */
class ClientDataService
{
    /** Durée de téléchargement d'un export prêt. */
    public const EXPORT_DAYS = 7;

    /** Un nouvel export par jour au plus. */
    private const EXPORT_EVERY_HOURS = 24;

    /** Colonnes internes jamais exportées. */
    private const HIDDEN = ['id', 'client_id', 'pharmacy_id', 'pharmacy_user_id', 'search_id', 'search_code_id', 'search_response_id', 'reservation_id', 'payment_id', 'organisme_id', 'article_id', 'conversation_id', 'collection_box_id', 'box_deposit_id', 'medication_id', 'admin_id', 'picked_by', 'closed_by', 'requester_id', 'assigned_to', 'unread_client', 'unread_pharmacy', 'fee_pharmacy', 'fee_platform', 'provider_ref', 'media_path', 'voucher_path', 'photo_path', 'attachment_path', 'answer_seconds', 'alerted_at', 'reminded_at'];

    /** Lignes de l'écran « Mes données ». */
    public function summary(Client $client): array
    {
        return [
            'profile' => array_keys(array_filter(['nom' => true, 'telephone' => true, 'email' => (bool) $client->email, 'date_naissance' => (bool) $client->birth_date, 'groupe_sanguin' => (bool) $client->blood_group, 'photo' => (bool) $client->avatar_path])),
            'addresses' => $client->addresses()->count(),
            'searches' => $client->searches()->whereNotNull('ended_at')->count(),
            'reservations' => $client->reservations()->count(),
            'conversations' => $client->conversations()->count(),
            'medications' => $client->medications()->count(),
            'appointments' => $client->appointments()->count(),
            'cabinet' => $client->cabinetItems()->count(),
            'wallet' => $client->wallet,
            'export' => $client->dataExports()->latest('id')->first(),
        ];
    }

    /** Renvoie l'export en cours ou récent plutôt que d'en préparer un autre. */
    public function requestExport(Client $client): ClientDataExport
    {
        return DB::transaction(function () use ($client) {
            Client::whereKey($client->id)->lockForUpdate()->first(); // une seule demande à la fois
            $recent = $client->dataExports()->where(fn ($query) => $query->where('status', 'pending')
                ->orWhere(fn ($ready) => $ready->where('status', 'ready')->where('expires_at', '>', now())->where('created_at', '>', now()->subHours(self::EXPORT_EVERY_HOURS))))
                ->latest('id')->first();

            return $recent ?? $client->dataExports()->create([])->refresh();
        });
    }

    /** Prépare les exports demandés ; lancé chaque minute par data:exports. */
    public function buildPending(): void
    {
        ClientDataExport::where('status', 'pending')->lazyById()->each(function (ClientDataExport $export) {
            try {
                $this->build($export);
            } catch (Throwable $e) {
                report($e);
                $this->fail($export);
            }
        });
    }

    public function build(ClientDataExport $export): void
    {
        $client = $export->client()->first();
        if (! $client || $client->anonymized_at || $export->status !== 'pending') {
            return;
        }

        $path = "exports/{$client->id}/".Str::uuid().'.zip';
        $temp = tempnam(sys_get_temp_dir(), 'rp-export');
        try {
            $this->writeArchive($client, $temp);
            $stream = fopen($temp, 'r');
            Storage::put($path, $stream) ?: throw new RuntimeException("Export non enregistré : {$export->id}.");
            if (is_resource($stream)) {
                fclose($stream);
            }
        } finally {
            @unlink($temp);
        }

        $kept = DB::transaction(function () use ($export, $path) {
            $current = ClientDataExport::lockForUpdate()->find($export->id);
            if (! $current || $current->status !== 'pending') {
                return false; // compte supprimé pendant la préparation
            }
            $current->update(['status' => 'ready', 'path' => $path, 'ready_at' => now(), 'expires_at' => now()->addDays(self::EXPORT_DAYS)]);

            return true;
        });
        if (! $kept) {
            Storage::delete($path);

            return;
        }
        $client->inform(NotificationType::DataExportReady, 'Vos données sont prêtes', 'Téléchargez-les depuis « Mes données » dans les '.self::EXPORT_DAYS.' jours.', ['export' => $export->id], "data.export_ready.{$export->id}");
    }

    /** Supprime les fichiers des exports arrivés à échéance. */
    public function pruneExpired(): void
    {
        ClientDataExport::where('expires_at', '<=', now())->lazyById()->each(function (ClientDataExport $export) {
            if ($export->path) {
                Storage::delete($export->path);
            }
            $export->delete();
        });
    }

    /**
     * Santé, adresses, discussions et fichiers effacés ; le reste reste attaché à une fiche anonyme,
     * car paiements, recherches et réservations comptent dans l'historique des pharmacies et la comptabilité.
     * Le solde du porte-monnaie est perdu : il reste inscrit sur la fiche anonyme.
     */
    public function delete(Client $client): void
    {
        $files = DB::transaction(function () use ($client) {
            $client->setRawAttributes(Client::lockForUpdate()->findOrFail($client->id)->getAttributes(), true);
            if ($client->anonymized_at) {
                return [];
            }
            if ($client->searches()->whereNull('ended_at')->exists()) {
                throw new ApiException(409, 'search_running', 'Une recherche est en cours. Arrêtez-la ou attendez sa fin avant de supprimer votre compte.');
            }
            if ($client->reservations()->whereIn('status', ['to_confirm', 'to_pickup'])->exists()) {
                throw new ApiException(409, 'reservation_running', 'Une réservation est en cours. Attendez son retrait ou son expiration avant de supprimer votre compte.');
            }
            if ($client->payments()->where('purpose', 'recharge')->where('status', 'pending')->exists()) {
                throw new ApiException(409, 'recharge_running', 'Une recharge est en cours. Attendez sa confirmation, 30 minutes au plus, avant de supprimer votre compte.');
            }

            $conversations = $client->conversations()->pluck('id');
            $searches = $client->searches()->where(fn ($query) => $query->whereNotNull('media_path')->orWhereNotNull('voucher_path'));
            $files = array_merge(
                [$client->avatar_path],
                $client->medications()->pluck('photo_path')->all(),
                $client->cabinetItems()->pluck('photo_path')->all(),
                ConversationMessage::whereIn('conversation_id', $conversations)->pluck('attachment_path')->all(),
                $searches->pluck('media_path')->all(),
                $searches->pluck('voucher_path')->all(),
                $client->dataExports()->pluck('path')->all(),
            );

            // Santé et données personnelles
            $client->medications()->delete(); // et les prises, en cascade
            $client->appointments()->delete();
            $client->cabinetItems()->delete();
            $client->addresses()->delete();
            $client->organismes()->detach();
            $client->dataExports()->delete();
            ConversationMessage::whereIn('conversation_id', $conversations)->delete();
            $client->conversations()->delete();
            $client->notifications()->delete();
            $client->pushDevices()->delete();
            $client->tokens()->delete();

            // Historique gardé, sans ce qui permet de retrouver la personne
            $client->searches()->update(['media_path' => null, 'voucher_path' => null, 'voucher_number' => null, 'zone_label' => null]);
            $client->searches()->lazyById()->each(fn ($search) => $search->update(['lat' => round($search->lat, 2), 'lng' => round($search->lng, 2)])); // environ 1 km
            $client->payments()->update(['phone' => null]);
            $client->subscriptions()->where('status', 'active')->update(['status' => 'cancelled']);
            $client->tickets()->whereNot('status', 'closed')->get()->each(function ($ticket) {
                $ticket->messages()->create(['kind' => 'system', 'body' => 'Le patient a supprimé son compte.']);
                $ticket->update(['status' => 'closed', 'close_reason' => 'Sans suite', 'closed_at' => now()]);
            });

            $client->update([
                'phone' => "supprime-{$client->id}", // libère le numéro pour un nouveau compte
                'nom' => 'supprimé',
                'prenoms' => 'Compte',
                'email' => null,
                'birth_date' => null,
                'blood_group' => null,
                'avatar_path' => null,
                'notify_searches' => false,
                'notify_health' => false,
                'notify_subscription' => false,
                'last_login_at' => null,
                'anonymized_at' => now(),
            ]);

            return array_values(array_filter($files));
        });

        Storage::delete($files);
    }

    private function fail(ClientDataExport $export): void
    {
        $failed = ClientDataExport::whereKey($export->id)->where('status', 'pending')->update(['status' => 'failed']);
        if ($failed && $client = $export->client()->first()) {
            $client->inform(NotificationType::DataExportFailed, "L'export de vos données a échoué", 'Vous pouvez relancer la demande depuis « Mes données ».', ['export' => $export->id], "data.export_failed.{$export->id}");
        }
    }

    private function writeArchive(Client $client, string $temp): void
    {
        $zip = new ZipArchive;
        if ($zip->open($temp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Archive impossible à créer.');
        }

        $attach = function (?string $path, string $name) use ($zip): ?string {
            if (! $path || ! Storage::exists($path)) {
                return null;
            }
            $entry = 'fichiers/'.$name.'.'.pathinfo($path, PATHINFO_EXTENSION);
            $zip->addFromString($entry, Storage::get($path));

            return $entry;
        };

        $data = [
            'exporte_le' => now()->toIso8601String(),
            'profil' => [
                ...$client->only('public_id', 'phone', 'nom', 'prenoms', 'email', 'blood_group', 'wallet', 'notify_searches', 'notify_health', 'notify_subscription'),
                'birth_date' => $client->birth_date?->toDateString(),
                'photo' => $attach($client->avatar_path, 'profil'),
                'inscrit_le' => $client->created_at->toIso8601String(),
                'conditions_acceptees_le' => $client->terms_accepted_at?->toIso8601String(),
                'assurances' => $client->organismes()->pluck('name')->all(),
            ],
            'adresses' => $this->rows($client->addresses()->get()),
            'recherches' => $this->rows($client->searches()->with('responses.pharmacy:id,name')->get(), fn ($search) => [
                'reponses' => $search->responses->map(fn ($response) => ['pharmacie' => $response->pharmacy?->name] + $this->row($response))->all(),
            ]),
            'reservations' => $this->rows($client->reservations()->with('pharmacy:id,name')->get(), fn ($reservation) => ['pharmacie' => $reservation->pharmacy->name]),
            'avis' => $this->rows($client->reviews()->with('pharmacy:id,name')->get(), fn ($review) => ['pharmacie' => $review->pharmacy?->name]),
            'paiements' => $this->rows($client->payments()->get()),
            'porte_monnaie' => $this->rows($client->walletTransactions()->get()),
            'abonnements' => $this->rows($client->subscriptions()->get()),
            'discussions' => $this->rows($client->conversations()->with(['pharmacy:id,name', 'messages'])->get(), fn ($conversation) => [
                'pharmacie' => $conversation->pharmacy->name,
                'messages' => $conversation->messages->map(fn ($message) => $this->row($message) + ['fichier' => $attach($message->attachment_path, "discussion-{$conversation->id}-{$message->id}")])->all(),
            ]),
            'conseils_aimes' => $client->likedArticles()->pluck('title')->all(),
            'traitements' => $this->rows($client->medications()->with('intakes')->get(), fn ($medication) => [
                'photo' => $attach($medication->photo_path, "traitement-{$medication->id}"),
                'prises' => $medication->intakes->map(fn ($intake) => $this->row($intake))->all(),
            ]),
            'rendez_vous' => $this->rows($client->appointments()->get()),
            'boite_a_pharmacie' => $this->rows($client->cabinetItems()->get(), fn ($item) => ['photo' => $attach($item->photo_path, "boite-{$item->id}")]),
            'depots_en_box' => $this->rows($client->boxDeposits()->with(['box', 'items'])->get(), fn ($deposit) => [
                'box' => $deposit->box?->code,
                'produits' => $deposit->items->map(fn ($item) => $this->row($item))->all(),
            ]),
            'support' => $this->rows($client->tickets()->with(['messages' => fn ($messages) => $messages->whereIn('kind', ['requester', 'admin', 'system'])])->get(), fn ($ticket) => [
                'messages' => $ticket->messages->map(fn ($message) => $this->row($message))->all(),
            ]),
        ];

        $zip->addFromString('donnees.json', json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $zip->addFromString('LISEZMOI.txt', "Données de votre compte RapidPharma {$client->public_id}, exportées le ".now()->format('d/m/Y à H:i')." (heure d'Abidjan).\n\ndonnees.json : toutes vos données, par rubrique.\nfichiers/ : votre photo de profil, les photos de vos traitements et de votre boîte à pharmacie, et les fichiers de vos discussions.\n\nLes ordonnances envoyées pour une recherche sont supprimées après chaque recherche : elles ne figurent pas ici.\n");
        $zip->close() ?: throw new RuntimeException('Archive impossible à écrire.');
    }

    /** @param  iterable<Model>  $models */
    private function rows(iterable $models, ?callable $extra = null): array
    {
        return collect($models)->map(fn (Model $model) => $this->row($model) + ($extra ? $extra($model) : []))->values()->all();
    }

    private function row(Model $model): array
    {
        return Arr::except($model->attributesToArray(), self::HIDDEN);
    }
}
