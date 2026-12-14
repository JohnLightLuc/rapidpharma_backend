<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Pharmacy;
use App\Models\PharmacyUser;
use App\Models\Search;
use App\Models\SearchDispatch;
use App\Notifications\NotificationType;
use App\Support\Journal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Traitement d'une requête par une pharmacie (RO-21 à RO-25). */
class SearchReplyService
{
    /** @param  list<array{n: string, q: int, available: bool, unit_price: ?int, equivalent: ?string}>  $lines */
    public function answer(PharmacyUser $member, SearchDispatch $dispatch, array $lines): void
    {
        $this->handle($member, $dispatch, 'answered', function (Search $search) use ($member, $dispatch, $lines) {
            $lines = $this->complete($search, $lines);
            $available = array_filter($lines, fn (array $line) => $line['available']);
            $kind = match (true) {
                $available === [] => 'none',
                count($available) === count($lines) => 'all',
                default => 'partial',
            };

            $response = $search->responses()->create([
                'pharmacy_id' => $dispatch->pharmacy_id,
                'pharmacy_user_id' => $member->id,
                'kind' => $kind,
                'lines' => $lines,
                'total' => array_sum(array_map(fn (array $line) => $line['q'] * $line['unit_price'], $available)),
                'answer_seconds' => (int) $dispatch->created_at->diffInSeconds(now()),
            ]);
            if ($search->status === 'diffusing') {
                $search->update(['status' => 'answered']);
                $search->code->update(['used_at' => now()]); // dès la première réponse, le code ne sert plus
            }
            $member->pharmacy->update(['unanswered_streak' => 0]);
            $member->log('Réponse envoyée', target: $search->ref, details: '« '.Journal::ANSWERS[$kind].' » · '.Journal::answer($search, $response));
            if ($kind !== 'none') {
                $search->client->inform(NotificationType::SearchAnswered, $kind === 'all' ? 'Vos produits sont disponibles' : 'Une partie de vos produits est disponible', "{$member->pharmacy->name} a répondu à votre recherche.", ['search' => $search->ref]);
            }
        });
    }

    public function ignore(PharmacyUser $member, SearchDispatch $dispatch): void
    {
        $this->handle($member, $dispatch, 'ignored', function (Search $search) use ($member) {
            Pharmacy::missedRequests([$member->pharmacy_id]);
            $member->log('Requête ignorée', target: $search->ref, details: 'Requête '.$search->code->code.' · '.Journal::products($search->products ?? []));
        });
    }

    private function handle(PharmacyUser $member, SearchDispatch $dispatch, string $state, callable $write): void
    {
        $member->pharmacy->ensureActive();

        DB::transaction(function () use ($member, $dispatch, $state, $write) {
            $search = Search::lockForUpdate()->findOrFail($dispatch->search_id);
            $dispatch->refresh();
            if (in_array($dispatch->state, ['answered', 'ignored'], true)) {
                throw new ApiException(409, 'request_handled', 'Cette requête a déjà été traitée par votre équipe.', ['state' => $dispatch->state]);
            }
            if (! $search->isRunning()) {
                throw new ApiException(409, 'request_closed', "Cette requête n'attend plus de réponse.");
            }
            $write($search);
            $dispatch->update(['state' => $state, 'handled_by' => $member->id]);
        });
        $dispatch->unsetRelations();
    }

    /** Recherche par nom : la réponse porte sur tous les produits demandés ; ceux qui manquent sont indisponibles. */
    private function complete(Search $search, array $lines): array
    {
        if ($search->mode !== 'liste') {
            return $lines;
        }

        $sent = collect($lines)->keyBy(fn (array $line) => Str::lower($line['n']));
        $asked = collect($search->products)->keyBy(fn (array $product) => Str::lower($product['n']));
        if ($unknown = $sent->diffKeys($asked)->first()) {
            throw ValidationException::withMessages(['lines' => "« {$unknown['n']} » ne fait pas partie de la demande. Proposez-le comme équivalent."]);
        }

        return $asked->map(fn (array $product, string $key) => ['n' => $product['n']] + ($sent[$key] ?? ['q' => $product['q'], 'available' => false, 'unit_price' => null, 'equivalent' => null]))->values()->all();
    }
}
