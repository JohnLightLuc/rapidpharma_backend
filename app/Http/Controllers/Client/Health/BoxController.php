<?php

namespace App\Http\Controllers\Client\Health;

use App\Http\Controllers\Concerns\ReadsPosition;
use App\Http\Controllers\Controller;
use App\Models\CollectionBox;
use App\Services\BoxService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Dépôt des produits périmés ou bientôt périmés de la boîte à pharmacie. */
class BoxController extends Controller
{
    use ReadsPosition;

    public function __construct(private BoxService $boxes) {}

    /** Près de la position envoyée, sinon de l'adresse par défaut. */
    public function nearest(Request $request): JsonResponse
    {
        [$lat, $lng, $address] = $this->position($request);
        [$box, $km] = $this->boxes->nearest($lat, $lng);

        return response()->json(['data' => $this->summary($box) + ['distance_km' => round($km, 1), 'from' => $address?->only('type', 'label', 'line', 'commune')]]);
    }

    public function scan(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->summary($this->boxes->scan($this->qr($request)))]);
    }

    /** « J'ai déposé le produit ». */
    public function deposit(Request $request): JsonResponse
    {
        $qr = $this->qr($request);
        $ids = $request->validate(['items' => ['required', 'array', 'list', 'max:50'], 'items.*' => ['integer', 'distinct']])['items'];
        $deposit = $this->boxes->deposit($request->user(), $qr, $ids);

        return response()->json(['data' => [
            'id' => $deposit->id,
            'box' => $this->summary($deposit->box),
            'products' => $deposit->items->pluck('product'),
            'deposited_at' => $deposit->scanned_at->toIso8601String(),
        ]], 201);
    }

    private function qr(Request $request): string
    {
        return $request->validate(['qr' => ['required', 'string', 'max:60']])['qr'];
    }

    private function summary(CollectionBox $box): array
    {
        return [
            'code' => $box->code,
            'description' => $box->description,
            'photo_url' => $box->photoUrl(),
            'pharmacy' => [
                ...$box->pharmacy->only('code', 'name', 'commune', 'quartier', 'address', 'landmark', 'phone'),
                'lat' => (float) $box->pharmacy->lat,
                'lng' => (float) $box->pharmacy->lng,
            ],
        ];
    }
}
