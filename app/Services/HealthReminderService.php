<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\CabinetItem;
use App\Models\Medication;
use App\Notifications\NotificationType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Ramsey\Uuid\Uuid;
use Throwable;

/** Rappels de l'espace santé, pour les abonnés concernés qui ne les ont pas désactivés. */
class HealthReminderService
{
    private const LATE = 10; // minutes : rattrape un passage manqué de la tâche planifiée

    private const ALERT_HOUR = 8; // pas d'alerte de péremption la nuit

    public function run(): void
    {
        $this->each($this->medications(), $this->medication(...));
        $this->each($this->for(Appointment::query(), 'rendez_vous')->whereNull('reminded_at')->where('remind_at', '<=', now())->whereNull('cancelled_at')->where('scheduled_at', '>', now()), $this->appointment(...));
        if (now()->hour >= self::ALERT_HOUR) {
            $this->each($this->for(CabinetItem::query(), 'boite_pharmacie')->whereNull('alerted_at')->whereDate('alert_on', '<=', today()), $this->cabinetItem(...));
        }
    }

    private function medications(): Builder
    {
        $minutes = array_map(fn (int $ago) => now()->subMinutes($ago)->format('H:i'), range(0, self::LATE));

        return $this->for(Medication::query(), 'rappels')->where('frequency', '!=', 'as_needed')
            ->whereDate('starts_on', '<=', today())->where(fn (Builder $query) => $query->whereNull('ends_on')->orWhereDate('ends_on', '>=', today()->subDay()))
            ->where(function (Builder $query) use ($minutes) {
                foreach ($minutes as $minute) {
                    $query->orWhereJsonContains('times', $minute);
                }
            });
    }

    private function medication(Medication $medication): void
    {
        $from = now()->subMinutes(self::LATE)->startOfMinute();
        $days = $from->isSameDay(now()) ? [now()] : [$from, now()];
        foreach (array_merge(...array_map($medication->slots(...), $days)) as $slot) {
            if ($slot->lt($from) || $slot->isFuture() || $slot->lt($medication->updated_at->startOfMinute()) || $medication->intakes()->where('scheduled_at', $slot)->exists()) {
                continue;
            }
            $medication->client->inform(NotificationType::HealthIntake, "C'est l'heure de votre prise", trim("{$medication->name} {$medication->dosage} {$medication->dosage_unit}").' à '.$slot->format('H:i').'.',
                ['medication' => $medication->id, 'scheduled_at' => $slot->toIso8601String()],
                id: Uuid::uuid5(Uuid::NAMESPACE_URL, "intake:{$medication->id}:{$slot->getTimestamp()}")->toString());
        }
    }

    private function appointment(Appointment $appointment): void
    {
        $appointment->client->inform(NotificationType::HealthAppointment, 'Rendez-vous à venir', "{$appointment->reason}, le ".$appointment->scheduled_at->format('d/m/Y à H:i').'.', ['appointment' => $appointment->id]);
        $appointment->update(['reminded_at' => now()]);
    }

    private function cabinetItem(CabinetItem $item): void
    {
        [$title, $body] = $item->state() === 'expired'
            ? ['Produit périmé', "{$item->name} est périmé. Rapportez-le à votre pharmacie."]
            : ['Péremption proche', "{$item->name} expire le ".$item->expires_on->format('d/m/Y').'.'];
        $item->client->inform(NotificationType::HealthExpiry, $title, $body, ['cabinet_item' => $item->id]);
        $item->update(['alerted_at' => now()]);
    }

    private function for(Builder $query, string $service): Builder
    {
        return $query->with('client')->whereHas('client', fn (Builder $client) => $client->remindable($service));
    }

    private function each(Builder $query, callable $remind): void
    {
        $query->lazyById()->each(function (Model $item) use ($remind) {
            try {
                $remind($item);
            } catch (Throwable $e) {
                report($e); // les autres patients doivent être prévenus quand même
            }
        });
    }
}
