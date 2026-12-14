<?php

namespace App\Http\Resources;

use App\Models\BoxDeposit;
use App\Models\BoxDepositItem;
use App\Models\PharmacyUser;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Dépôt dans une box. La pharmacie voit le numéro masqué du patient ; le back office, rien qui le désigne (RG-110).
 *
 * @mixin BoxDeposit
 */
class BoxDepositResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'patient' => $this->when($request->user() instanceof PharmacyUser, fn () => $this->client->maskedPhone()),
            // Back office : repère stable des dépôts d'un même patient dans cette box, sans rien qui le désigne (RG-110).
            'depositor' => $this->unless($request->user() instanceof PharmacyUser, fn () => strtoupper(substr(hash_hmac('sha256', $this->collection_box_id.':'.$this->client_id, (string) config('app.key')), 0, 5))),
            'deposited_at' => $this->scanned_at->toIso8601String(),
            'items' => $this->items->map(fn (BoxDepositItem $item) => [...$item->only('product', 'quantity', 'state'), 'expires_on' => $item->expiry_date?->toDateString()]),
        ];
    }
}
