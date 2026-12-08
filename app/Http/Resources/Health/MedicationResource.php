<?php

namespace App\Http\Resources\Health;

use App\Models\Medication;
use App\Models\MedicationIntake;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Rappel de prise ; l'historique n'est joint que dans le détail.
 *
 * @mixin Medication
 */
class MedicationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $runsOut = $this->runsOutOn();

        return [
            ...$this->only('id', 'name', 'form', 'dosage', 'dosage_unit', 'frequency', 'weekdays', 'interval_days', 'times', 'dose', 'stock'),
            'photo_url' => $this->photoUrl(),
            'starts_on' => $this->starts_on->toDateString(),
            'ends_on' => $this->ends_on?->toDateString(),
            'ended' => (bool) $this->ends_on?->lt(today()),
            'runs_out_on' => $runsOut?->toDateString(),
            'low_stock' => (bool) $runsOut?->lte(today()->addDays(config('rapidpharma.health.low_stock_days'))),
            'history' => $this->whenLoaded('intakes', fn () => $this->intakes->map(fn (MedicationIntake $intake) => ['scheduled_at' => $intake->scheduled_at->toIso8601String(), 'status' => $intake->status])),
        ];
    }
}
