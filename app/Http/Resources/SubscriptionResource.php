<?php

namespace App\Http\Resources;

use App\Models\Subscription;
use App\Support\Plans;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Subscription */
class SubscriptionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $plan = Plans::all()[$this->plan];

        return [
            'id' => $this->id,
            'plan' => $this->plan,
            'label' => $plan['label'],
            'services' => $plan['services'],
            'state' => $this->state(),
            'price' => $this->price,
            'starts_at' => $this->starts_at->toDateString(),
            'ends_at' => $this->ends_at->toDateString(),
            'payment' => $this->whenLoaded('payment', fn () => $this->payment ? ['ref' => $this->payment->ref, 'method' => $this->payment->method, 'paid_at' => $this->payment->paid_at?->toIso8601String()] : null),
        ];
    }
}
