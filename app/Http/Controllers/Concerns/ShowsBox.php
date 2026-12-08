<?php

namespace App\Http\Controllers\Concerns;

use App\Http\Resources\BoxDepositResource;
use App\Http\Resources\BoxResource;
use App\Models\BoxCollection;
use App\Models\CollectionBox;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/** Vues d'une box communes à la pharmacie et au back office. */
trait ShowsBox
{
    private function boxDetail(CollectionBox $box): BoxResource
    {
        return new BoxResource($box->load('pharmacy')->loadCount(['deposits' => fn ($deposits) => $deposits->when($box->last_collected_at, fn ($query, $date) => $query->where('scanned_at', '>', $date))]));
    }

    private function boxDeposits(CollectionBox $box): AnonymousResourceCollection
    {
        return BoxDepositResource::collection($box->deposits()->with(['client', 'items'])->latest('id')->paginate(15));
    }

    private function boxCollections(CollectionBox $box): JsonResponse
    {
        return response()->json($box->collections()->with('collector')->latest('id')->paginate(15)->through(fn (BoxCollection $collection) => [
            'id' => $collection->id,
            'items' => $collection->items,
            'by' => $collection->collected_by_type === 'admin' ? 'RapidPharma' : $collection->collector?->name,
            'collected_at' => $collection->collected_at->toIso8601String(),
        ]));
    }
}
