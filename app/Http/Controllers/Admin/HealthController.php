<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\CabinetItem;
use App\Models\Client;
use App\Models\Medication;
use App\Models\MedicationIntake;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Usage de l'espace santé (module `sante`). Chiffres agrégés et anonymes seulement (RG-110) :
 * ni patient, ni nom de produit, et rien tant qu'un groupe compte trop peu de patients.
 */
class HealthController extends Controller
{
    private const DAYS = 30;

    public function __invoke(Request $request): JsonResponse
    {
        $month = $request->validate(['month' => ['nullable', 'date_format:Y-m']], ['month.date_format' => 'Entrez un mois au format AAAA-MM.'])['month'] ?? now()->format('Y-m');

        return response()->json(['data' => [
            'min_patients' => config('rapidpharma.health.min_patients'),
            'subscribers' => Client::withService('rappels')->count(),
            'reminders' => $this->reminders(),
            'intakes' => $this->intakes(),
            'appointments' => $this->appointments($month),
            'cabinet' => $this->cabinet(),
        ]]);
    }

    /** Rappels en cours aujourd'hui. */
    private function reminders(): array
    {
        $query = $this->scheduled()->whereDate('starts_on', '<=', today())->where(fn (Builder $q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', today()));

        return $this->group($query->distinct()->count('client_id'), fn () => ['active' => (clone $query)->count()]);
    }

    /** Prises prévues des 30 derniers jours, sans aujourd'hui. Une prise ni notée ni ignorée est manquée. */
    private function intakes(): array
    {
        $from = today()->subDays(self::DAYS);
        $totals = ['taken' => 0, 'skipped' => 0, 'missed' => 0];
        $patients = [];

        $this->scheduled()->whereDate('starts_on', '<', today())->where(fn (Builder $q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', $from))
            ->with(['intakes' => fn ($q) => $q->where('scheduled_at', '>=', $from)->where('scheduled_at', '<', today())])
            ->lazyById()->each(function (Medication $medication) use ($from, &$totals, &$patients) {
                $done = $medication->intakes->groupBy(fn (MedicationIntake $intake) => $intake->scheduled_at->toDateString());
                for ($day = $from->copy(); $day->lt(today()); $day->addDay()) {
                    $noted = $done->get($day->toDateString(), collect());
                    $due = count(array_filter($medication->slots($day), fn ($slot) => $slot->gte($medication->created_at)));
                    $taken = $noted->where('status', 'taken')->count();
                    $totals['taken'] += $taken;
                    $totals['skipped'] += $noted->count() - $taken;
                    $totals['missed'] += max(0, $due - $noted->count()); // par jour : les heures ont pu changer depuis
                    if ($due || $noted->isNotEmpty()) {
                        $patients[$medication->client_id] = true;
                    }
                }
            });
        $total = array_sum($totals);
        // Heure où le plus de prises sont prévues (heures des rappels en cours).
        $hours = [];
        $this->scheduled()->whereDate('starts_on', '<=', today())->where(fn (Builder $q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', today()))
            ->pluck('times')->each(function (array $times) use (&$hours) {
                foreach ($times as $time) {
                    $h = (int) substr($time, 0, 2);
                    $hours[$h] = ($hours[$h] ?? 0) + 1;
                }
            });
        arsort($hours);

        return ['days' => self::DAYS] + $this->group(count($patients), fn () => $totals + ['total' => $total, 'adherence' => $total ? (int) round($totals['taken'] / $total * 100) : null, 'peak_hour' => array_key_first($hours)]);
    }

    /** Rendez-vous prévus dans le mois. L'application ne sait pas si le patient s'y est rendu. */
    private function appointments(string $month): array
    {
        $from = Carbon::createFromFormat('!Y-m', $month);
        $query = Appointment::where('scheduled_at', '>=', $from)->where('scheduled_at', '<', $from->copy()->addMonth());

        return ['month' => $month] + $this->group((clone $query)->distinct()->count('client_id'), fn () => [
            'total' => (clone $query)->count(),
            'upcoming' => (clone $query)->whereNull('cancelled_at')->where('scheduled_at', '>=', now())->count(),
            'past' => (clone $query)->whereNull('cancelled_at')->where('scheduled_at', '<', now())->count(),
            'cancelled' => (clone $query)->whereNotNull('cancelled_at')->count(),
            // Rendez-vous passés : honorés ou manqués, selon ce que le patient a indiqué.
            'attended' => (clone $query)->whereNull('cancelled_at')->where('attended', true)->count(),
            'missed' => (clone $query)->whereNull('cancelled_at')->where('attended', false)->count(),
            // Part des rappels de la veille déjà dus qui ont bien été envoyés.
            'reminder_due' => $due = (clone $query)->whereNull('cancelled_at')->whereNotNull('remind_at')->where('remind_at', '<=', now())->count(),
            'reminder_sent' => $due ? (clone $query)->whereNull('cancelled_at')->whereNotNull('remind_at')->where('remind_at', '<=', now())->whereNotNull('reminded_at')->count() : 0,
        ]);
    }

    /** Produits suivis aujourd'hui, par date de péremption. */
    private function cabinet(): array
    {
        $query = CabinetItem::whereHas('client', fn (Builder $client) => $client->withService('boite_pharmacie'));
        $between = fn (int $after, int $until) => (clone $query)->whereDate('expires_on', '>=', today()->addDays($after))->whereDate('expires_on', '<=', today()->addDays($until))->count();

        return $this->group((clone $query)->distinct()->count('client_id'), fn () => [
            'items' => (clone $query)->count(),
            'expired' => (clone $query)->whereDate('expires_on', '<', today())->count(),
            'within_30_days' => $between(0, 30),
            'within_90_days' => $between(31, 90),
            'valid' => (clone $query)->whereDate('expires_on', '>', today()->addDays(90))->count(),
            'no_date' => (clone $query)->whereNull('expires_on')->count(),
            'alerted_this_month' => (clone $query)->where('alerted_at', '>=', today()->startOfMonth())->count(),
        ]);
    }

    /** Traitements à heures fixes des patients dont l'abonnement comprend les rappels. */
    private function scheduled(): Builder
    {
        return Medication::where('frequency', '!=', 'as_needed')->whereHas('client', fn (Builder $client) => $client->withService('rappels'));
    }

    /** En dessous du seuil, un chiffre pourrait désigner quelqu'un : `patients` et `figures` valent null. */
    private function group(int $patients, callable $figures): array
    {
        $masked = $patients > 0 && $patients < config('rapidpharma.health.min_patients');

        return ['masked' => $masked, 'patients' => $masked ? null : $patients, 'figures' => $masked ? null : $figures()];
    }
}
