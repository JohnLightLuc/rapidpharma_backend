<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Controllers\Concerns\ShowsBox;
use App\Http\Controllers\Controller;
use App\Http\Resources\BoxResource;
use App\Models\CollectionBox;
use App\Services\BoxService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/** Box de la pharmacie (RO-60 à RO-64) ; sa création et son activation relèvent du back office. */
class BoxController extends Controller
{
    use ShowsBox;

    /** `data` vaut null si la pharmacie n'a pas de box. */
    public function show(Request $request): BoxResource|JsonResponse
    {
        $box = $request->user()->pharmacy->box;

        return $box ? $this->boxDetail($box) : response()->json(['data' => null]);
    }

    public function deposits(Request $request): AnonymousResourceCollection
    {
        return $this->boxDeposits($this->box($request));
    }

    public function collections(Request $request): JsonResponse
    {
        return $this->boxCollections($this->box($request));
    }

    public function collect(Request $request, BoxService $boxes): BoxResource
    {
        $box = $this->box($request);
        $boxes->collect($box, $request->user());

        return $this->boxDetail($box);
    }

    private function box(Request $request): CollectionBox
    {
        return $request->user()->pharmacy->box()->firstOrFail();
    }
}
