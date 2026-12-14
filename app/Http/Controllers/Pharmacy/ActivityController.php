<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Controllers\Controller;
use App\Models\PharmacyActivity;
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

    /** Journal des actions de l'équipe, filtrable par membre et par catégorie (RG-11). */
    public function journal(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'member' => ['nullable', 'integer'],
            'category' => ['nullable', Rule::in(array_keys(PharmacyActivity::FILTERS))],
        ]);
        $page = PharmacyActivity::where('pharmacy_id', $request->user()->pharmacy_id)
            ->when($filters['member'] ?? null, fn ($query, int $member) => $query->where('pharmacy_user_id', $member))
            ->when($filters['category'] ?? null, fn ($query, string $category) => $query->where('category', $category))
            ->with('user')->latest('created_at')->latest('id')->paginate(20);

        return response()->json([
            'data' => $page->getCollection()->map(fn (PharmacyActivity $line) => [
                'id' => $line->id,
                'action' => $line->action,
                'category' => $line->category,
                'target' => $line->target,
                'details' => $line->details,
                'device' => $line->device,
                'member' => $line->user ? ['id' => $line->user->id, 'name' => $line->user->name] : null,
                'at' => $line->created_at->toIso8601String(),
            ]),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            'filters' => PharmacyActivity::FILTERS,
        ]);
    }
}
