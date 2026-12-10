<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Controllers\Controller;
use App\Services\PharmacyStatsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ActivityController extends Controller
{
    public function __construct(private PharmacyStatsService $stats) {}

    /** Écran d'accueil. */
    public function dashboard(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->stats->dashboard($request->user())]);
    }

    /** Écran « Activité de la pharmacie ». */
    public function show(Request $request): JsonResponse
    {
        $period = $request->validate(['period' => ['sometimes', Rule::in(PharmacyStatsService::PERIODS)]])['period'] ?? 'week';

        return response()->json(['data' => $this->stats->activity($request->user()->pharmacy, $period)]);
    }
}
