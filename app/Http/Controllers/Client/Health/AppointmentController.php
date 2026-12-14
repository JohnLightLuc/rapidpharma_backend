<?php

namespace App\Http\Controllers\Client\Health;

use App\Exceptions\ApiException;
use App\Http\Resources\Health\AppointmentResource;
use App\Models\Appointment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AppointmentController extends HealthController
{
    /** À venir (le plus proche d'abord), passés, puis annulés. */
    public function index(Request $request): AnonymousResourceCollection
    {
        $tab = $request->validate(['tab' => ['nullable', 'in:upcoming,past,cancelled']])['tab'] ?? null;
        $groups = $this->items($request)->orderBy('scheduled_at')->get()->groupBy(fn (Appointment $appointment) => $appointment->state());
        $lists = [
            'upcoming' => $groups->get('upcoming', collect()),
            'past' => $groups->get('past', collect())->reverse(),
            'cancelled' => $groups->get('cancelled', collect())->reverse(),
        ];

        return AppointmentResource::collection($tab ? $lists[$tab]->values() : collect($lists)->flatten(1))
            ->additional(['counts' => array_map(fn ($list) => $list->count(), $lists)]);
    }

    public function cancel(Request $request, int $id): AppointmentResource
    {
        return $this->change($request, $id, 'upcoming', ['cancelled_at' => now()]);
    }

    public function restore(Request $request, int $id): AppointmentResource
    {
        return $this->change($request, $id, 'cancelled', ['cancelled_at' => null]);
    }

    /** Une fois l'heure passée, le patient indique s'il s'est rendu au rendez-vous (ou retire sa réponse avec null). */
    public function attendance(Request $request, int $id): AppointmentResource
    {
        $attended = $request->validate(['attended' => ['present', 'nullable', 'boolean']])['attended'];
        $appointment = $this->find($request, $id);
        if ($appointment->state() !== 'past') {
            throw new ApiException(409, 'appointment_unchanged', 'Indiquez votre présence une fois l’heure du rendez-vous passée.', ['state' => $appointment->state()]);
        }
        $appointment->update(['attended' => $attended === null ? null : (bool) $attended]);

        return $this->resource($appointment);
    }

    private function change(Request $request, int $id, string $from, array $data): AppointmentResource
    {
        $appointment = $this->find($request, $id);
        if ($appointment->state() !== $from || $appointment->scheduled_at->isPast()) {
            throw new ApiException(409, 'appointment_unchanged', 'Ce rendez-vous ne peut plus être modifié ainsi.', ['state' => $appointment->state()]);
        }
        $appointment->update($data);

        return $this->resource($appointment);
    }

    protected function items(Request $request): HasMany
    {
        return $request->user()->appointments();
    }

    protected function resource(Model $item): AppointmentResource
    {
        return new AppointmentResource($item);
    }

    /** @param  ?Appointment  $item */
    protected function data(Request $request, ?Model $item): array
    {
        $data = $request->validate([
            'type' => ['required', 'in:consultation,retrait_examen,vaccination'],
            'reason' => ['required', 'string', 'max:160'],
            'facility' => ['nullable', 'string', 'max:160'],
            'doctor' => ['nullable', 'string', 'max:120'],
            'location' => ['nullable', 'string', 'max:160'],
            'contact' => ['nullable', 'string', 'max:30'],
            'scheduled_at' => ['bail', 'required', 'date'],
            'remind_before' => ['nullable', Rule::in(array_keys(Appointment::REMINDERS))],
        ], ['scheduled_at.date' => 'Entrez une date et une heure valides.']);

        $at = Carbon::parse($data['scheduled_at'])->setTimezone(config('app.timezone'));
        $moved = ! $item?->scheduled_at->equalTo($at);
        if ($moved && $at->isPast()) {
            throw ValidationException::withMessages(['scheduled_at' => 'Choisissez une date à venir.']);
        }
        $remind = isset($data['remind_before']) ? $at->copy()->subHours(Appointment::REMINDERS[$data['remind_before']]) : null;
        $same = $item && ($remind ? $item->remind_at?->equalTo($remind) : $item->remind_at === null);
        unset($data['remind_before']);

        return ['scheduled_at' => $at, 'remind_at' => $remind] + $data + ['facility' => null, 'doctor' => null, 'location' => null, 'contact' => null]
            // Heure du rappel déjà passée à l'enregistrement : le patient vient de saisir le rendez-vous, pas de rappel.
            + ($same ? [] : ['reminded_at' => $remind?->isPast() ? now() : null]);
    }
}
