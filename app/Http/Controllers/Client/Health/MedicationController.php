<?php

namespace App\Http\Controllers\Client\Health;

use App\Http\Resources\Health\MedicationResource;
use App\Models\Medication;
use App\Services\IntakeService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;

/** Rappels de prise. */
class MedicationController extends HealthController
{
    public function options(): JsonResponse
    {
        return response()->json(['data' => ['forms' => config('rapidpharma.health.forms'), 'units' => config('rapidpharma.health.units')]]);
    }

    /** Traitements en cours d'abord, puis les terminés. */
    public function index(Request $request): AnonymousResourceCollection
    {
        $items = $this->items($request)->orderBy('name')->orderBy('id')->get();

        return MedicationResource::collection($items->sortBy(fn (Medication $medication) => $medication->ends_on?->lt(today()) ? 1 : 0)->values());
    }

    /** Prises d'une journée, aujourd'hui par défaut. */
    public function day(Request $request, IntakeService $intakes): JsonResponse
    {
        $date = Carbon::parse($request->validate(['date' => ['nullable', 'date_format:Y-m-d']])['date'] ?? today());

        return response()->json(['data' => $intakes->day($request->user(), $date)]);
    }

    /** « Pris » ou « Ignorer ». */
    public function record(Request $request, int $id, IntakeService $intakes): MedicationResource
    {
        $medication = $this->find($request, $id);
        $data = $request->validate([
            'status' => ['required', 'in:taken,skipped'],
            'scheduled_at' => [$medication->frequency === 'as_needed' ? 'nullable' : 'required', 'date'],
        ], ['scheduled_at.date' => 'Entrez une date et une heure valides.']);
        $intakes->record($medication, $data['status'], isset($data['scheduled_at']) ? Carbon::parse($data['scheduled_at'])->setTimezone(config('app.timezone')) : now());

        return $this->resource($medication->refresh());
    }

    protected function items(Request $request): HasMany
    {
        return $request->user()->medications();
    }

    /** @param  Medication  $item */
    protected function resource(Model $item): MedicationResource
    {
        $item->setRelation('intakes', $item->intakes()->latest('scheduled_at')->limit(30)->get());

        return new MedicationResource($item);
    }

    protected function data(Request $request, ?Model $item): array
    {
        $data = $request->validate($this->productRules() + [
            'frequency' => ['required', 'in:daily,weekdays,interval,as_needed'],
            'weekdays' => ['exclude_unless:frequency,weekdays', 'required', 'array', 'list'],
            'weekdays.*' => ['integer', 'between:1,7', 'distinct'],
            'interval_days' => ['exclude_unless:frequency,interval', 'required', 'integer', 'between:2,365'],
            'times' => ['exclude_if:frequency,as_needed', 'required', 'array', 'list', 'max:12'],
            'times.*' => ['string', 'date_format:H:i', 'distinct'],
            'dose' => ['required', 'integer', 'between:1,999'],
            'stock' => ['nullable', 'integer', 'between:0,9999'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
        ], ['times.*.date_format' => 'Entrez une heure au format HH:MM.', 'ends_on.after_or_equal' => 'La fin doit être après le début.']);

        $sorted = fn (array $list) => collect($list)->sort()->values()->all();

        return [
            'weekdays' => isset($data['weekdays']) ? $sorted(array_map(intval(...), $data['weekdays'])) : null,
            'times' => $sorted($data['times'] ?? []),
        ] + $data + ['dosage' => null, 'dosage_unit' => null, 'interval_days' => null, 'stock' => null, 'ends_on' => null];
    }
}
