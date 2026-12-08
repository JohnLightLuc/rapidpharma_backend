<?php

namespace App\Http\Controllers\Client\Health;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\CollectionBox;
use App\Services\BoxService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Dépôt des produits périmés ou bientôt périmés de la boîte à pharmacie. */
class BoxController extends Controller
{
    public function __construct(private BoxService $boxes) {}

    /** Près de la position envoyée, sinon de l'adresse par défaut. */
    public function nearest(Request $request): JsonResponse
    {
        $outside = "La position doit se trouver en Côte d'Ivoire.";
        $position = $request->validate([
            'lat' => ['bail', 'nullable', 'required_with:lng', 'numeric', 'between:4,11'],
            'lng' => ['bail', 'nullable', 'required_with:lat', 'numeric', 'between:-9,-2'],
        ], ['lat.between' => $outside, 'lng.between' => $outside]);
        $address = null;
        if (! isset($position['lat'])) {
            $address = $request->user()->addresses()->where('is_default', true)->whereNotNull('lat')->whereNotNull('lng')->first()
                ?? throw new ApiException(422, 'position_missing', 'Ajoutez la position de votre domicile pour trouver la box la plus proche.');
            $position = $address->only('lat', 'lng');
        }
        [$box, $km] = $this->boxes->nearest((float) $position['lat'], (float) $position['lng']);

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
