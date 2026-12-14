<?php

namespace App\Http\Resources\Health;

use App\Models\Appointment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Appointment */
class AppointmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            ...$this->only('id', 'type', 'reason', 'facility', 'doctor', 'location', 'contact'),
            'state' => $this->state(),
            'scheduled_at' => $this->scheduled_at->toIso8601String(),
            'remind_before' => $this->remind_at ? (array_search((int) $this->remind_at->diffInHours($this->scheduled_at), Appointment::REMINDERS, true) ?: null) : null,
            'remind_at' => $this->remind_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'attended' => $this->attended, // null : non indiqué
        ];
    }
}
