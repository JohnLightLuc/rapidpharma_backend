<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Client;
use App\Models\PharmacyUser;
use App\Models\SearchCode;
use App\Notifications\NotificationType;
use App\Support\Phone;
use App\Support\SearchSettings;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Codes remis par les pharmacies (RO-30 à RO-35) et vérifiés avant une recherche. */
class SearchCodeService
{
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // sans 0/O ni 1/I

    /** Sans patient : code montré au comptoir. Avec un patient : code envoyé dans son application, utilisable par lui seul. */
    public function issue(PharmacyUser $member, ?Client $client = null): SearchCode
    {
        $member->pharmacy->ensureActive();

        return DB::transaction(function () use ($member, $client) {
            $code = SearchCode::create([
                'code' => $this->draw(),
                'pharmacy_id' => $member->pharmacy_id,
                'channel' => $client ? 'notification' : 'comptoir',
                'client_id' => $client?->id,
                'issued_by' => $member->id,
                'issued_at' => now(),
                'expires_at' => now()->addHours((int) SearchSettings::get('code_validity_hours')),
            ])->refresh();
            $member->log($client ? 'Code envoyé par notification' : 'Code remis au comptoir', target: $client ? "{$code->code} → {$client->public_id}" : $code->code);
            $client?->inform(NotificationType::SearchCode, 'Votre code de recherche', "{$member->pharmacy->name} vous a remis le code {$code->code}.", ['code' => $code->code, 'expires_at' => $code->expires_at->toIso8601String()]);

            return $code;
        });
    }

    /** Patient retrouvé par son téléphone ou son identifiant RP-48213. */
    public function findClient(string $query): Client
    {
        $query = strtoupper(trim($query));
        [$column, $value] = preg_match('/^RP-?(\d{5,})$/', $query, $m) ? ['public_id', "RP-{$m[1]}"] : ['phone', Phone::normalize($query)];

        return Client::where($column, $value)->where('status', 'active')->whereNull('anonymized_at')->first()
            ?? throw new ApiException(404, 'client_not_found', 'Aucun compte RapidPharma trouvé. Vérifiez la saisie ou remettez le code au comptoir.');
    }

    /** Code utilisable par ce patient. $lock : à réserver à une transaction. */
    public function usable(string $value, Client $client, bool $lock = false): SearchCode
    {
        $code = SearchCode::where('code', self::normalize($value))->when($lock, fn ($query) => $query->lockForUpdate())->first();

        // Même réponse pour un code inconnu et pour celui d'un autre patient.
        if (! $code || ($code->client_id !== null && $code->client_id !== $client->id)) {
            throw new ApiException(422, 'code_invalid', "Ce code n'est pas reconnu. Vérifiez la saisie.");
        }
        if ($code->used_at) {
            throw new ApiException(422, 'code_used', 'Ce code a déjà servi. Demandez-en un nouveau à votre pharmacien.');
        }
        if ($code->expires_at->isPast()) {
            throw new ApiException(422, 'code_expired', "Ce code n'est plus valable. Demandez-en un nouveau à votre pharmacien.");
        }

        return $code;
    }

    /** « k7p42q » et « K7P 42Q » désignent le même code. */
    public static function normalize(string $value): string
    {
        $raw = preg_replace('/[^A-Z0-9]/', '', strtoupper($value));

        return substr($raw, 0, 3).' '.substr($raw, 3);
    }

    private function draw(): string
    {
        for ($try = 0; $try < 20; $try++) {
            $raw = '';
            for ($i = 0; $i < 6; $i++) {
                $raw .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
            $code = self::normalize($raw);
            if (! SearchCode::where('code', $code)->exists()) {
                return $code;
            }
        }

        throw new RuntimeException('Aucun code de recherche libre.');
    }
}
