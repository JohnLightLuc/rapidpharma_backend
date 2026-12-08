<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Client;
use App\Models\Medication;
use App\Models\MedicationIntake;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/** Prises de médicaments. Seules les prises traitées sont en base ; les autres se calculent depuis le rappel. */
class IntakeService
{
    /** @return array{date: string, taken: int, total: int, intakes: list<array>, as_needed: list<array>} */
    public function day(Client $client, CarbonInterface $date): array
    {
        $medications = $client->medications()->with(['intakes' => fn ($intakes) => $intakes->whereDate('scheduled_at', $date)])->orderBy('id')->get();
        $rows = [];
        foreach ($medications as $medication) {
            // Une prise déjà notée reste affichée même si les heures du rappel ont changé depuis.
            $done = $medication->intakes->keyBy(fn (MedicationIntake $intake) => $intake->scheduled_at->getTimestamp());
            $at = $done->map->scheduled_at->all();
            foreach ($medication->slots($date) as $slot) {
                $at[$slot->getTimestamp()] ??= $slot;
            }
            foreach ($at as $time => $slot) {
                $rows[] = $this->summary($medication) + [
                    'scheduled_at' => $slot->toIso8601String(),
                    'status' => $done->get($time)?->status ?? ($slot->lt(today()) ? 'missed' : 'pending'),
                ];
            }
        }
        usort($rows, fn (array $a, array $b) => [$a['scheduled_at'], $a['medication_id']] <=> [$b['scheduled_at'], $b['medication_id']]);
        $current = $medications->filter(fn (Medication $medication) => $medication->frequency === 'as_needed' && $date->gte($medication->starts_on) && (! $medication->ends_on || $date->lte($medication->ends_on)));

        return [
            'date' => $date->toDateString(),
            'taken' => count(array_filter($rows, fn (array $row) => $row['status'] === 'taken')),
            'total' => count($rows),
            'intakes' => $rows,
            'as_needed' => $current->map($this->summary(...))->values()->all(),
        ];
    }

    /** Une prise notée deux fois ne compte qu'une fois ; changer d'avis corrige aussi le stock. */
    public function record(Medication $medication, string $status, CarbonInterface $at): void
    {
        if ($medication->frequency === 'as_needed') {
            $at = $at->copy()->startOfMinute(); // deux appuis de suite : une seule prise
            $valid = $at->lte(now()) && $at->gte($medication->starts_on);
        } else {
            $valid = $at->lte(today()->endOfDay()) && (collect($medication->slots($at))->contains(fn (CarbonInterface $slot) => $slot->equalTo($at)) || $medication->intakes()->where('scheduled_at', $at)->exists());
        }
        if (! $valid) {
            throw new ApiException(422, 'intake_invalid', "Cette prise n'est pas prévue, ou pas encore.");
        }

        DB::transaction(function () use ($medication, $status, $at) {
            $medication = Medication::lockForUpdate()->findOrFail($medication->id);
            $intake = $medication->intakes()->firstOrNew(['scheduled_at' => $at]);
            $before = $intake->exists && $intake->status === 'taken' ? 1 : 0;
            $after = $status === 'taken' ? 1 : 0;
            $intake->fill(['status' => $status])->save();
            if ($medication->stock !== null && $before !== $after) {
                $medication->update(['stock' => max(0, $medication->stock + ($before - $after) * $medication->dose)]);
            }
        });
    }

    private function summary(Medication $medication): array
    {
        return ['medication_id' => $medication->id, ...$medication->only('name', 'form', 'dosage', 'dosage_unit', 'dose', 'stock')];
    }
}
