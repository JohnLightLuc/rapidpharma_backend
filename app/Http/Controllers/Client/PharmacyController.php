<?php

namespace App\Http\Controllers\Client;

use App\Http\Controllers\Controller;
use App\Http\Resources\PharmacyCardResource;
use App\Models\GardePlanning;
use App\Models\Organisme;
use App\Models\Pharmacy;
use App\Support\Geo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Pagination\LengthAwarePaginator;

/** Annuaire gratuit des pharmacies. */
class PharmacyController extends Controller
{
    private const POSITION = [
        'lat' => ['bail', 'nullable', 'required_with:lng,radius_km', 'numeric', 'between:4,11'],
        'lng' => ['bail', 'nullable', 'required_with:lat', 'numeric', 'between:-9,-2'],
    ];

    private const MESSAGES = [
        'lat.between' => "La position doit se trouver en Côte d'Ivoire.",
        'lng.between' => "La position doit se trouver en Côte d'Ivoire.",
    ];

    /** Par distance si la position est connue, sinon par nom. */
    public function index(Request $request): AnonymousResourceCollection
    {
        $data = $request->validate(self::POSITION + [
            'radius_km' => ['nullable', 'numeric', 'min:0.5', 'max:50'],
            'q' => ['nullable', 'string', 'max:80'],
            'garde' => ['nullable', 'boolean'],
            'organismes' => ['nullable', 'array', 'max:20'],
            'organismes.*' => ['integer'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ], self::MESSAGES);

        $found = Pharmacy::where('status', 'active')
            ->when($data['garde'] ?? false, fn (Builder $query) => $query->whereHas('gardeShifts', fn (Builder $shifts) => $shifts->current()))
            ->when($data['organismes'] ?? null, fn (Builder $query, array $ids) => $query->whereHas('organismes', fn (Builder $organismes) => $organismes->whereKey($ids)->whereIn('status', Organisme::LISTED)))
            ->when($data['q'] ?? null, function (Builder $query, string $q) {
                foreach (preg_split('/[\s,]+/u', $q, -1, PREG_SPLIT_NO_EMPTY) as $word) {
                    $query->whereAny(['name', 'ville', 'commune', 'quartier', 'address', 'landmark'], 'like', '%'.addcslashes($word, '%_\\').'%');
                }
            })
            ->orderBy('name')->orderBy('id')->get(['id', 'lat', 'lng']);

        if (isset($data['lat'])) {
            $km = fn (Pharmacy $pharmacy) => $pharmacy->lat === null || $pharmacy->lng === null ? INF : Geo::distance((float) $data['lat'], (float) $data['lng'], (float) $pharmacy->lat, (float) $pharmacy->lng);
            $found = $found->when($data['radius_km'] ?? null, fn ($list, $radius) => $list->filter(fn (Pharmacy $pharmacy) => $km($pharmacy) <= $radius))->sortBy($km);
        }

        $page = (int) ($data['page'] ?? 1);
        $size = (int) ($data['per_page'] ?? 30);
        $ids = $found->modelKeys();
        $shown = array_slice($ids, ($page - 1) * $size, $size);
        $order = array_flip($shown);
        $items = Pharmacy::with($this->relations())->findMany($shown)->sortBy(fn (Pharmacy $pharmacy) => $order[$pharmacy->id])->values();
        $planning = GardePlanning::where('month', now()->format('Y-m'))->where('status', 'published')->first();

        return PharmacyCardResource::collection((new LengthAwarePaginator($items, count($ids), $size, $page, ['path' => $request->url()]))->withQueryString())
            ->additional(['garde_planning' => ['month' => now()->format('Y-m'), 'published_at' => $planning?->published_at?->toIso8601String()]]);
    }

    public function show(Request $request, string $code): PharmacyCardResource
    {
        $request->validate(self::POSITION, self::MESSAGES);

        return new PharmacyCardResource(Pharmacy::with($this->relations())->where('status', 'active')->where('code', $code)->firstOrFail());
    }

    private function relations(): array
    {
        return ['currentGarde', 'organismes' => fn ($organismes) => $organismes->whereIn('status', Organisme::LISTED)->orderBy('name')];
    }
}
