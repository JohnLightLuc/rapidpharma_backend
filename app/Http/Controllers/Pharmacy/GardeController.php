<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Controllers\Controller;
use App\Models\GardePlanning;
use App\Models\GardeShift;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** Calendrier de garde, en lecture seule : seuls les plannings publiés par RapidPharma sont visibles (RG-101, RO-90). */
class GardeController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $month = $request->validate(['month' => ['nullable', 'date_format:Y-m']], ['month.date_format' => 'Entrez un mois au format AAAA-MM.'])['month'] ?? now()->format('Y-m');
        $start = Carbon::createFromFormat('!Y-m', $month);

        $shifts = fn () => $request->user()->pharmacy->gardeShifts()->whereRelation('planning', 'status', 'published')->orderBy('starts_at');
        $format = fn (?GardeShift $shift) => $shift ? ['starts_at' => $shift->starts_at->toIso8601String(), 'ends_at' => $shift->ends_at->toIso8601String()] : null;

        return response()->json(['data' => [
            'month' => $month,
            'published_at' => GardePlanning::where('month', $month)->where('status', 'published')->first()?->published_at?->toIso8601String(),
            'current' => $format($shifts()->where('starts_at', '<=', now())->where('ends_at', '>', now())->first()),
            'next' => $format($shifts()->where('starts_at', '>', now())->first()),
            // Une garde à cheval sur deux mois apparaît dans les deux.
            'shifts' => $shifts()->where('starts_at', '<', $start->copy()->addMonth())->where('ends_at', '>', $start)->get()->map($format),
        ]]);
    }
}
