<?php

namespace App\Models;

use App\Models\Concerns\HasPhoto;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Medication extends Model
{
    use HasPhoto;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'weekdays' => 'array',
            'times' => 'array',
            'starts_on' => 'date',
            'ends_on' => 'date',
        ];
    }

    /** @return list<CarbonImmutable> prises prévues ce jour-là ; aucune pour un médicament pris si besoin */
    public function slots(CarbonInterface $date): array
    {
        $day = CarbonImmutable::parse($date)->startOfDay();
        if ($day->lt($this->starts_on) || ($this->ends_on && $day->gt($this->ends_on))) {
            return [];
        }
        $due = match ($this->frequency) {
            'daily' => true,
            'weekdays' => in_array($day->dayOfWeekIso, $this->weekdays, true),
            'interval' => (int) $this->starts_on->diffInDays($day) % $this->interval_days === 0,
            'as_needed' => false,
        };

        return $due ? array_map(fn (string $time) => $day->setTimeFromTimeString($time), $this->times) : [];
    }

    /** Premier jour où le stock ne suffira plus ; null s'il suffit jusqu'à la fin, ou pour les 60 prochains jours. */
    public function runsOutOn(): ?CarbonImmutable
    {
        if ($this->stock === null || $this->frequency === 'as_needed') {
            return null;
        }

        $left = $this->stock;
        $today = CarbonImmutable::today();
        $done = $this->intakes()->whereDate('scheduled_at', $today)->get()->map(fn (MedicationIntake $intake) => $intake->scheduled_at->getTimestamp())->all();
        for ($i = 0; $i < 60; $i++) {
            foreach ($this->slots($today->addDays($i)) as $slot) {
                if (in_array($slot->getTimestamp(), $done, true)) {
                    continue;
                }
                if (($left -= $this->dose) < 0) {
                    return $slot->startOfDay();
                }
            }
        }

        return null;
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function intakes(): HasMany
    {
        return $this->hasMany(MedicationIntake::class);
    }
}
