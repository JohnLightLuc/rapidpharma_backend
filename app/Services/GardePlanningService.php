<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\GardePlanning;
use App\Models\GardeShift;
use App\Models\Pharmacy;
use App\Notifications\NotificationType;
use App\Support\SearchSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Planning mensuel des gardes. Une semaine de garde va du samedi 8 h au samedi suivant 8 h ;
 * un mois contient les semaines qui commencent un de ses samedis.
 */
class GardePlanningService
{
    /** Samedis du mois, à 8 h. */
    public function weeks(string $month): Collection
    {
        $first = Carbon::createFromFormat('!Y-m', $month)->setTime(8, 0);
        $saturday = $first->isSaturday() ? $first : $first->copy()->next(Carbon::SATURDAY)->setTime(8, 0);

        return collect(range(0, 4))->map(fn ($i) => $saturday->copy()->addWeeks($i))->filter(fn (Carbon $d) => $d->format('Y-m') === $month)->values();
    }

    public function describe(string $month): array
    {
        $planning = GardePlanning::where('month', $month)->first();
        $shifts = $planning ? $planning->shifts()->with('pharmacy:id,code,name,commune,quartier,phone,status,unanswered_streak')->get()->groupBy(fn (GardeShift $s) => $s->starts_at->toDateString()) : collect();

        return [
            'month' => $month,
            'status' => $planning?->status,
            'published_at' => $planning?->published_at?->toIso8601String(),
            'weeks' => $this->weeks($month)->map(fn (Carbon $start) => [
                'starts_at' => $start->toIso8601String(),
                'ends_at' => $start->copy()->addWeek()->toIso8601String(),
                'started' => $start->isPast(),
                'ended' => $start->copy()->addWeek()->isPast(),
                'pharmacies' => ($shifts[$start->toDateString()] ?? collect())->map(fn (GardeShift $s) => [...$s->pharmacy->only('code', 'name', 'commune', 'quartier', 'phone', 'status'), 'stale' => $s->pharmacy->status !== 'active' || $s->pharmacy->unanswered_streak >= SearchSettings::get('unanswered_alert_after')])->sortBy('name')->values(),
            ]),
            // Modifications d'un planning publié, les plus récentes d'abord.
            'changes' => $planning?->status === 'published' ? AuditLog::where('action', 'Garde modifiée')->where('target', $month)->latest()->latest('id')->limit(20)->get()
                ->map(fn (AuditLog $log) => ['at' => $log->created_at->toIso8601String(), ...array_intersect_key($log->meta ?? [], array_flip(['week', 'added', 'removed', 'reason']))])->values() : [],
        ];
    }

    /**
     * Remplace les pharmacies de garde des semaines données. Une semaine déjà commencée d'un planning publié ne change plus.
     *
     * Avec un motif, une semaine commencée mais pas finie peut encore changer : remplacement en cours de mois.
     *
     * @param  array<string, list<string>>  $weeks  date du samedi (AAAA-MM-JJ) => codes des pharmacies
     */
    public function save(Admin $admin, string $month, array $weeks, ?string $reason = null): void
    {
        $starts = $this->weeks($month)->keyBy(fn (Carbon $d) => $d->toDateString());
        if ($unknown = array_diff(array_keys($weeks), $starts->keys()->all())) {
            throw new ApiException(422, 'week_unknown', 'Une semaine de garde commence un samedi de ce mois.', ['weeks' => array_values($unknown)]);
        }
        $codes = collect($weeks)->flatten()->unique();
        $pharmacies = Pharmacy::whereIn('code', $codes)->where('status', 'active')->pluck('id', 'code');
        if ($missing = $codes->diff($pharmacies->keys())->values()->all()) {
            throw new ApiException(422, 'pharmacy_not_active', 'Seules les pharmacies actives peuvent être de garde.', ['pharmacies' => $missing]);
        }

        [$added, $removed] = DB::transaction(function () use ($admin, $month, $weeks, $starts, $pharmacies, $reason) {
            $planning = GardePlanning::firstOrCreate(['month' => $month]);
            $planning = GardePlanning::whereKey($planning->id)->lockForUpdate()->first();
            $added = collect();
            $removed = collect();

            foreach ($weeks as $date => $list) {
                $start = $starts[$date];
                $wanted = collect($list)->unique()->map(fn ($code) => $pharmacies[$code]);
                $current = $planning->shifts()->where('starts_at', $start)->pluck('pharmacy_id');
                if ($wanted->sort()->values()->all() === $current->sort()->values()->all()) {
                    continue;
                }
                if ($planning->status === 'published' && $start->isPast() && ($reason === null || $start->copy()->addWeek()->isPast())) {
                    throw new ApiException(409, 'week_started', $reason === null
                        ? 'Cette semaine de garde a commencé : indiquez un motif pour la modifier.'
                        : 'Cette semaine de garde est terminée : elle ne peut plus être modifiée.', ['week' => $date]);
                }
                $dropped = $planning->shifts()->where('starts_at', $start)->whereNotIn('pharmacy_id', $wanted)->get();
                $removed->push(...$dropped);
                $planning->shifts()->whereKey($dropped->modelKeys())->delete();
                $new = collect();
                foreach ($wanted->diff($current) as $id) {
                    $new->push($planning->shifts()->create(['pharmacy_id' => $id, 'starts_at' => $start, 'ends_at' => $start->copy()->addWeek()]));
                }
                $added->push(...$new);
                if ($planning->status === 'published') {
                    $names = fn (Collection $list) => Pharmacy::whereKey($list->pluck('pharmacy_id'))->orderBy('name')->pluck('name')->all();
                    $admin->audit('Garde modifiée', $month, array_filter(['week' => $date, 'added' => $names($new), 'removed' => $names($dropped), 'reason' => $reason]));
                }
            }
            if ($planning->status !== 'published') {
                $admin->audit('Garde enregistrée', $month);
            }

            return $planning->status === 'published' ? [$added, $removed] : [collect(), collect()];
        });

        $this->inform($added);
        $this->informRemoved($removed);
    }

    public function publish(Admin $admin, string $month): void
    {
        $shifts = DB::transaction(function () use ($admin, $month) {
            $planning = GardePlanning::where('month', $month)->lockForUpdate()->first();
            if (! $planning || ! $planning->shifts()->exists()) {
                throw new ApiException(422, 'planning_empty', 'Ajoutez au moins une pharmacie de garde avant de publier.');
            }
            if ($planning->status === 'published') {
                throw new ApiException(409, 'already_published', 'Ce planning est déjà publié.');
            }
            $planning->update(['status' => 'published', 'published_at' => now()]);
            $admin->audit('Garde publiée', $month);

            return $planning->shifts()->get();
        });

        $this->inform($shifts);
    }

    /** Prévient chaque pharmacie des gardes qu'on lui retire d'un planning publié (une notification par pharmacie). */
    private function informRemoved(Collection $shifts): void
    {
        $shifts->groupBy('pharmacy_id')->each(function (Collection $list, $pharmacyId) {
            $dates = $list->sortBy('starts_at')->map(fn (GardeShift $s) => $s->starts_at->locale('fr')->isoFormat('D MMMM'))->implode(', ');
            Pharmacy::find($pharmacyId)?->titulaireAccount?->inform(
                NotificationType::GardeRemoved,
                'Garde annulée',
                "Votre pharmacie n'est plus de garde la semaine du samedi {$dates}.",
                ['starts_at' => $list->pluck('starts_at')->map->toIso8601String()->values()->all()],
            );
        });
    }

    /** Prévient chaque pharmacie de ses gardes (une notification par pharmacie). */
    private function inform(Collection $shifts): void
    {
        $shifts->groupBy('pharmacy_id')->each(function (Collection $list, $pharmacyId) {
            $dates = $list->sortBy('starts_at')->map(fn (GardeShift $s) => $s->starts_at->locale('fr')->isoFormat('D MMMM'))->implode(', ');
            Pharmacy::find($pharmacyId)?->titulaireAccount?->inform(
                NotificationType::GardePlanned,
                'Planning de garde publié',
                "Votre pharmacie est de garde la semaine du samedi {$dates}, de 8 h à 8 h.",
                ['starts_at' => $list->pluck('starts_at')->map->toIso8601String()->values()->all()],
            );
        });
    }
}
