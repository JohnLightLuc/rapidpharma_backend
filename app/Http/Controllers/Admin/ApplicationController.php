<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Pharmacy\ApplicationRequest;
use App\Http\Resources\AdminApplicationResource;
use App\Models\Pharmacy;
use App\Services\PharmacyReviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ApplicationController extends Controller
{
    private const STATUSES = ['pending', 'more', 'rejected', 'active'];

    /** Les plus anciens dossiers d'abord : ils attendent depuis plus longtemps. */
    public function index(Request $request): AnonymousResourceCollection
    {
        $data = $request->validate(['status' => ['nullable', 'in:'.implode(',', self::STATUSES)], 'q' => ['nullable', 'string', 'max:100']]);
        $counts = Pharmacy::toBase()->whereIn('status', self::STATUSES)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return AdminApplicationResource::collection(
            Pharmacy::where('status', $data['status'] ?? 'pending')
                ->when($data['q'] ?? null, fn ($query, $q) => $query->whereAny(['name', 'code', 'agrement', 'titulaire', 'commune'], 'like', '%'.addcslashes($q, '%_\\').'%'))
                ->orderBy('id')->paginate(20)->withQueryString()
        )->additional(['counts' => collect(self::STATUSES)->mapWithKeys(fn ($status) => [$status => (int) ($counts[$status] ?? 0)])]);
    }

    public function show(Pharmacy $pharmacy): AdminApplicationResource
    {
        return new AdminApplicationResource($pharmacy->load(['documents', 'titulaireAccount']));
    }

    public function check(Request $request, Pharmacy $pharmacy, string $type, PharmacyReviewService $reviews): AdminApplicationResource
    {
        abort_unless(in_array($type, ApplicationRequest::DOCUMENTS, true), 404);
        $data = $request->validate(['check' => ['required', 'in:pending,ok,ko'], 'note' => ['nullable', 'string', 'max:300']]);
        $reviews->check($request->user(), $pharmacy, $type, $data['check'], $data['note'] ?? null);

        return $this->show($pharmacy);
    }

    public function decide(Request $request, Pharmacy $pharmacy, PharmacyReviewService $reviews): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', 'in:approve,more,reject'],
            'reason' => ['required_unless:decision,approve', 'nullable', 'string', 'max:500'],
        ]);
        $notified = $reviews->decide($request->user(), $pharmacy, $data['decision'], $data['reason'] ?? null);

        return $this->show($pharmacy)->additional(['notified' => $notified])->response();
    }
}
