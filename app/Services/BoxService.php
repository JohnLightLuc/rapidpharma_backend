<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Admin;
use App\Models\BoxDeposit;
use App\Models\CabinetItem;
use App\Models\Client;
use App\Models\CollectionBox;
use App\Models\PharmacyUser;
use App\Notifications\NotificationType;
use App\Support\Geo;
use Illuminate\Support\Facades\DB;

/** Box de collecte des médicaments périmés (RG-80 à RG-87). */
class BoxService
{
    /** @return array{0: CollectionBox, 1: float} box active et non pleine la plus proche, et sa distance en km */
    public function nearest(float $lat, float $lng): array
    {
        $distance = fn (CollectionBox $box) => Geo::distance($lat, $lng, (float) $box->pharmacy->lat, (float) $box->pharmacy->lng);
        $box = CollectionBox::with('pharmacy')->where('status', 'active')->whereColumn('fill', '<', 'capacity')
            ->whereHas('pharmacy', fn ($pharmacy) => $pharmacy->where('status', 'active')->whereNotNull('lat')->whereNotNull('lng'))
            ->get()->sortBy($distance)->first() ?? throw new ApiException(404, 'no_box', "Aucune box de collecte n'est disponible pour l'instant.");

        return [$box, $distance($box)];
    }

    /** Box désignée par son QR code. */
    public function scan(string $qr): CollectionBox
    {
        $box = CollectionBox::with('pharmacy')->where('qr_payload', strtoupper(trim($qr)))->first()
            ?? throw new ApiException(404, 'box_unknown', "Ce QR code n'est pas celui d'une box RapidPharma.");
        $this->ensureOpen($box);

        return $box;
    }

    /**
     * Les produits quittent la boîte à pharmacie du patient. Une box pleine les accepte : le patient est déjà devant.
     *
     * @param  list<int>  $ids  produits de la boîte à pharmacie
     */
    public function deposit(Client $client, string $qr, array $ids): BoxDeposit
    {
        $box = $this->scan($qr);

        return DB::transaction(function () use ($client, $box, $ids) {
            $box = CollectionBox::with('pharmacy')->lockForUpdate()->findOrFail($box->id);
            $this->ensureOpen($box);
            $items = $client->cabinetItems()->whereKey($ids)->lockForUpdate()->get();
            if ($items->count() !== count($ids)) {
                throw new ApiException(409, 'items_missing', 'Un de ces produits a déjà été déposé ou supprimé.');
            }
            if ($valid = $items->first(fn (CabinetItem $item) => $item->state() === 'ok')) {
                throw new ApiException(422, 'item_not_expired', "{$valid->name} n'est ni périmé ni bientôt périmé.", ['item' => $valid->id]);
            }

            $deposit = $box->deposits()->create(['client_id' => $client->id, 'scanned_at' => now()]);
            $deposit->items()->createMany($items->map(fn (CabinetItem $item) => [
                'product' => trim("{$item->name} {$item->dosage} {$item->dosage_unit}"),
                'quantity' => (string) $item->quantity,
                'state' => $item->state(),
                'expiry_date' => $item->expires_on,
            ]));
            $wasNearFull = $box->needsEmptying();
            $wasFull = $box->isFull();
            $box->increment('fill', $items->count());
            $items->each->delete();
            $this->informDeposit($box, $deposit, $items->count(), $wasNearFull, $wasFull);

            return $deposit->load('items')->setRelation('box', $box);
        });
    }

    /** La box a été vidée : niveau à 0 et collecte historisée (RG-86). */
    public function collect(CollectionBox $box, PharmacyUser|Admin $by): void
    {
        DB::transaction(function () use ($box, $by) {
            $box->setRawAttributes(CollectionBox::lockForUpdate()->findOrFail($box->id)->getAttributes(), true);
            if ($box->fill === 0) {
                throw new ApiException(409, 'box_empty', 'Cette box est déjà vide.');
            }
            $box->collections()->create(['items' => $box->fill, 'collected_by_type' => $by->getMorphClass(), 'collected_by_id' => $by->id, 'collected_at' => now()]);
            $by instanceof Admin ? $by->audit('Box collectée', $box->code, ['items' => $box->fill]) : $by->log('Box collectée', target: $box->code);
            $items = $box->fill;
            $box->update(['fill' => 0, 'last_collected_at' => now()]);
            $box->pharmacy->informTeam('box', NotificationType::BoxCollected, 'Box vidée',
                ($by instanceof Admin ? 'RapidPharma' : $by->name)." a vidé la box {$box->code} ({$items} produit".($items > 1 ? 's' : '').').',
                ['box' => $box->code, 'items' => $items], except: $by instanceof PharmacyUser ? $by : null);
        });
    }

    /** Prévient l'équipe du dépôt, et une seule fois quand le dépôt fait passer la box au seuil d'alerte ou pleine. */
    private function informDeposit(CollectionBox $box, BoxDeposit $deposit, int $count, bool $wasNearFull, bool $wasFull): void
    {
        $team = $box->pharmacy;
        $percent = $box->fillPercent();
        $data = ['box' => $box->code, 'fill_percent' => $percent];

        $team->informTeam('box', NotificationType::BoxDeposit, 'Nouveau dépôt dans la box',
            "Un patient a déposé {$count} produit".($count > 1 ? 's' : '').' périmé'.($count > 1 ? 's' : '').". Box remplie à {$percent} %.",
            $data + ['deposit' => $deposit->id, 'items' => $count]);

        if ($box->isFull() && ! $wasFull) {
            $team->informTeam('box', NotificationType::BoxFull, 'Box pleine',
                "La box {$box->code} n'est plus proposée aux patients. Videz-la, puis marquez-la comme vidée.", $data);
        } elseif ($box->needsEmptying() && ! $wasNearFull) {
            $team->informTeam('box', NotificationType::BoxNearFull, 'Box presque pleine',
                "La box {$box->code} est remplie à {$percent} %. Pensez à la vider et à remettre les médicaments à votre grossiste.", $data);
        }
    }

    private function ensureOpen(CollectionBox $box): void
    {
        if ($box->status !== 'active' || $box->pharmacy->status !== 'active') {
            throw new ApiException(409, 'box_inactive', "Cette box n'accepte plus de dépôts. Choisissez-en une autre.");
        }
    }
}
