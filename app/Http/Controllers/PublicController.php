<?php

namespace App\Http\Controllers;

use App\Models\CollectionBox;
use App\Models\GardePlanning;
use App\Models\Pharmacy;
use App\Support\CompanySettings;
use App\Support\Geo;
use App\Support\Plans;
use App\Support\ReservationSettings;
use App\Support\SearchSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/** Données publiques de la landing page et des applications : tarifs, pharmacies de garde, box de collecte, entreprise. Aucune donnée personnelle. */
class PublicController extends Controller
{
    private const MAX = 20;

    private const POSITION = [
        'lat' => ['bail', 'nullable', 'required_with:lng', 'numeric', 'between:4,11'],
        'lng' => ['bail', 'nullable', 'required_with:lat', 'numeric', 'between:-9,-2'],
        'q' => ['nullable', 'string', 'max:80'],
    ];

    private const MESSAGES = ['lat.between' => "La position doit se trouver en Côte d'Ivoire.", 'lng.between' => "La position doit se trouver en Côte d'Ivoire."];

    /** Coordonnées de l'entreprise, liens des stores et des textes légaux, version des CGU en vigueur. */
    public function company(): JsonResponse
    {
        return response()->json(['data' => CompanySettings::public()]);
    }

    /** Tarifs en vigueur, tels que le back office les a réglés. */
    public function pricing(): JsonResponse
    {
        $reservation = ReservationSettings::all();
        $labels = config('rapidpharma.plan_services');

        return response()->json(['data' => [
            'search_price' => SearchSettings::price(),
            'reservation' => [
                'enabled' => (bool) $reservation['enabled'],
                'fee' => $reservation['fee'],
                'pharmacy_share' => $reservation['pharmacy_share'],
                'hold_hours' => $reservation['hold_hours'],
            ],
            'plans' => collect(Plans::available())->map(fn (array $plan, string $key) => [
                'key' => $key,
                'label' => $plan['label'],
                'price' => $plan['price'],
                'months' => $plan['months'],
                'services' => array_map(fn (string $service) => $labels[$service] ?? $service, $plan['services']),
            ])->values(),
        ]]);
    }

    /** Pharmacies de garde en ce moment : les plus proches si la position est donnée, sinon par commune. */
    public function garde(Request $request): JsonResponse
    {
        $data = $request->validate(self::POSITION, self::MESSAGES);
        $pharmacies = $this->located($data, Pharmacy::with('currentGarde')->where('status', 'active')
            ->whereHas('gardeShifts', fn (Builder $shifts) => $shifts->current()), fn (Pharmacy $pharmacy) => $pharmacy);
        $planning = GardePlanning::where('month', now()->format('Y-m'))->where('status', 'published')->first();

        return response()->json([
            'data' => $pharmacies->map(fn (array $found) => $this->pharmacy($found['item'], $found['km']) + ['garde_until' => $found['item']->currentGarde?->ends_at->toIso8601String()])->values(),
            'published_at' => $planning?->published_at?->toIso8601String(),
        ]);
    }

    /** Box de collecte en service, les plus proches d'abord. Le QR code n'est pas donné : il est sur la box. */
    public function boxes(Request $request): JsonResponse
    {
        $data = $request->validate(self::POSITION, self::MESSAGES);
        $boxes = $this->located($data, CollectionBox::with('pharmacy')->where('status', 'active')
            ->whereHas('pharmacy', fn (Builder $pharmacy) => $pharmacy->where('status', 'active')), fn (CollectionBox $box) => $box->pharmacy);

        return response()->json(['data' => $boxes->map(fn (array $found) => [
            'code' => $found['item']->code,
            'full' => $found['item']->fill >= $found['item']->capacity,
            'description' => $found['item']->description,
            'pharmacy' => $this->pharmacy($found['item']->pharmacy, $found['km']),
        ])->values()]);
    }

    /**
     * Filtre par texte (nom, commune, quartier), puis trie par distance si la position est connue.
     *
     * @return Collection<int, array{item: mixed, km: float|null}>
     */
    private function located(array $data, Builder $query, callable $pharmacyOf): Collection
    {
        if ($q = $data['q'] ?? null) {
            $words = preg_split('/[\s,]+/u', $q, -1, PREG_SPLIT_NO_EMPTY);
            $match = function (Builder $pharmacy) use ($words) {
                foreach ($words as $word) {
                    $pharmacy->whereAny(['name', 'ville', 'commune', 'quartier', 'address', 'landmark'], 'like', '%'.addcslashes($word, '%_\\').'%');
                }
            };
            $query->getModel() instanceof Pharmacy ? $match($query) : $query->whereHas('pharmacy', $match);
        }

        $found = $query->get()->map(function ($item) use ($data, $pharmacyOf) {
            $pharmacy = $pharmacyOf($item);
            $km = isset($data['lat']) && $pharmacy->lat !== null && $pharmacy->lng !== null
                ? round(Geo::distance((float) $data['lat'], (float) $data['lng'], (float) $pharmacy->lat, (float) $pharmacy->lng), 1)
                : null;

            return ['item' => $item, 'km' => $km, 'sort' => [$km ?? INF, $pharmacy->commune ?? $pharmacy->ville, $pharmacy->name]];
        });

        return $found->sortBy([fn ($a, $b) => $a['sort'] <=> $b['sort']])->take(self::MAX)->values();
    }

    private function pharmacy(Pharmacy $pharmacy, ?float $km): array
    {
        $located = $pharmacy->lat !== null && $pharmacy->lng !== null;

        return [
            'name' => $pharmacy->name,
            'ville' => $pharmacy->ville,
            'commune' => $pharmacy->commune,
            'quartier' => $pharmacy->quartier,
            'address' => $pharmacy->address,
            'landmark' => $pharmacy->landmark,
            'phone' => $pharmacy->phone,
            'lat' => $located ? (float) $pharmacy->lat : null,
            'lng' => $located ? (float) $pharmacy->lng : null,
            'distance_km' => $km,
        ];
    }
}
