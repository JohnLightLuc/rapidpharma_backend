<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\ApiException;
use App\Http\Controllers\Concerns\ShowsBox;
use App\Http\Controllers\Controller;
use App\Http\Resources\BoxResource;
use App\Models\CollectionBox;
use App\Models\Pharmacy;
use App\Services\BoxService;
use App\Support\Photo;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Str;

class BoxController extends Controller
{
    use ShowsBox;

    /** Toutes les box, pour la liste et la carte ; les plus remplies d'abord. */
    public function index(): AnonymousResourceCollection
    {
        $boxes = CollectionBox::with('pharmacy')->orderBy('code')->get()->sortByDesc(fn (CollectionBox $box) => $box->fillPercent())->values();

        return BoxResource::collection($boxes)->additional(['counts' => [
            'total' => $boxes->count(),
            'active' => $boxes->where('status', 'active')->count(),
            'to_empty' => $boxes->filter(fn (CollectionBox $box) => $box->needsEmptying())->count(),
        ]]);
    }

    public function show(CollectionBox $box): BoxResource
    {
        return $this->boxDetail($box);
    }

    public function deposits(CollectionBox $box): AnonymousResourceCollection
    {
        return $this->boxDeposits($box);
    }

    public function collections(CollectionBox $box): JsonResponse
    {
        return $this->boxCollections($box);
    }

    /** Le code et le QR code viennent de la pharmacie : OFF-0141 → BX-0141 (RG-82). */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'pharmacy' => ['required', 'string', 'max:12'],
            'description' => ['required', 'string', 'min:10', 'max:500'],
            'capacity' => ['nullable', 'integer', 'between:1,1000'],
        ]);
        $pharmacy = Pharmacy::where('code', $data['pharmacy'])->where('status', 'active')->first()
            ?? throw new ApiException(422, 'pharmacy_unavailable', "Cette pharmacie n'existe pas ou n'est pas active.");
        $code = 'BX-'.Str::after($pharmacy->code, '-');

        try {
            $box = $pharmacy->box()->create([
                'code' => $code,
                'qr_payload' => "RAPIDPHARMA-BOX-{$code}",
                'capacity' => $data['capacity'] ?? config('rapidpharma.box.capacity'),
                'description' => $data['description'],
                'installed_at' => now(),
            ])->refresh();
        } catch (UniqueConstraintViolationException) {
            throw new ApiException(409, 'box_exists', 'Cette pharmacie a déjà une box.');
        }
        $request->user()->audit('Box créée', $code, ['pharmacy' => $pharmacy->code]);

        return $this->boxDetail($box)->response()->setStatusCode(201);
    }

    public function update(Request $request, CollectionBox $box): BoxResource
    {
        $box->fill($request->validate([
            'status' => ['sometimes', 'required', 'in:active,inactive'],
            'description' => ['sometimes', 'required', 'string', 'min:10', 'max:500'],
            'capacity' => ['sometimes', 'required', 'integer', 'between:1,1000'],
        ]));
        if ($changes = $box->getDirty()) {
            $box->save();
            $request->user()->audit('Box modifiée', $box->code, $changes);
        }

        return $this->boxDetail($box);
    }

    public function photo(Request $request, CollectionBox $box): BoxResource
    {
        $request->validate(['photo' => ['bail', 'required', ...Photo::RULES]]);
        $box->replacePhoto($request->file('photo'), 'boxes');
        $request->user()->audit('Photo de la box modifiée', $box->code);

        return $this->boxDetail($box);
    }

    public function collect(Request $request, CollectionBox $box, BoxService $boxes): BoxResource
    {
        $boxes->collect($box, $request->user());

        return $this->boxDetail($box);
    }
}
