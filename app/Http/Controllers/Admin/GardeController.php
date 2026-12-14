<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\GardePlanningService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Planning des gardes par mois (AAAA-MM). Brouillon, puis publié : visible dans les applications (RG-101). */
class GardeController extends Controller
{
    public function __construct(private GardePlanningService $plannings) {}

    public function show(string $month): JsonResponse
    {
        return response()->json(['data' => $this->plannings->describe($month)]);
    }

    public function save(Request $request, string $month): JsonResponse
    {
        $data = $request->validate([
            'weeks' => ['required', 'array'],
            'weeks.*' => ['present', 'array'],
            'weeks.*.*' => ['string', 'max:20'],
            'reason' => ['nullable', 'string', 'max:200'],
        ], ['weeks.required' => 'Indiquez au moins une semaine.']);
        $this->plannings->save($request->user(), $month, $data['weeks'], $data['reason'] ?? null);

        return $this->show($month);
    }

    public function publish(Request $request, string $month): JsonResponse
    {
        $this->plannings->publish($request->user(), $month);

        return $this->show($month);
    }
}
