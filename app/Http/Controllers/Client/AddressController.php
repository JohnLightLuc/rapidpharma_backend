<?php

namespace App\Http\Controllers\Client;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Resources\AddressResource;
use App\Models\Client;
use App\Models\ClientAddress;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

/** Adresses du patient. Dès qu'il y en a une, il y a exactement une adresse par défaut. Chaque route renvoie la liste à jour. */
class AddressController extends Controller
{
    private const MAX = 20;

    public function index(Request $request): AnonymousResourceCollection
    {
        return AddressResource::collection($request->user()->addresses()->orderByDesc('is_default')->orderBy('id')->get());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->data($request);
        $this->change($request, function (Client $client) use ($data) {
            if ($client->addresses()->count() >= self::MAX) {
                throw new ApiException(409, 'too_many_addresses', 'Vous avez atteint '.self::MAX.' adresses. Supprimez-en une.');
            }
            $address = $client->addresses()->create(['is_default' => false] + $data);

            return $data['is_default'] ? $address : null;
        });

        return $this->index($request)->response()->setStatusCode(201);
    }

    /** Remplace toute l'adresse : une position non renvoyée est effacée, elle ne correspond peut-être plus. */
    public function update(Request $request, int $address): AnonymousResourceCollection
    {
        $data = $this->data($request);
        $this->change($request, function (Client $client) use ($address, $data) {
            $address = $client->addresses()->findOrFail($address);
            $address->update($data);

            return $data['is_default'] ? $address : null;
        }, not: $data['is_default'] ? null : $address);

        return $this->index($request);
    }

    public function makeDefault(Request $request, int $address): AnonymousResourceCollection
    {
        $this->change($request, fn (Client $client) => $client->addresses()->findOrFail($address));

        return $this->index($request);
    }

    public function destroy(Request $request, int $address): AnonymousResourceCollection
    {
        $this->change($request, function (Client $client) use ($address) {
            $client->addresses()->findOrFail($address)->delete();
        });

        return $this->index($request);
    }

    /**
     * Applique la modification, puis rétablit une seule adresse par défaut : celle renvoyée par $write, sinon l'actuelle,
     * sinon le domicile, sinon la première. $not n'est choisie qu'en dernier recours.
     */
    private function change(Request $request, callable $write, ?int $not = null): void
    {
        DB::transaction(function () use ($request, $write, $not) {
            $client = Client::lockForUpdate()->findOrFail($request->user()->id);
            $chosen = $write($client);
            $chosen ??= $client->addresses()->orderBy('id')->get()
                ->sortBy(fn (ClientAddress $address) => [$address->id === $not, ! $address->is_default, $address->type !== 'domicile', $address->id])->first();
            if ($chosen) {
                $client->addresses()->whereKeyNot($chosen->id)->update(['is_default' => false]);
                $client->addresses()->whereKey($chosen->id)->update(['is_default' => true]);
            }
        });
    }

    private function data(Request $request): array
    {
        $data = $request->validate([
            'type' => ['required', 'in:domicile,travail,autre'],
            'label' => ['exclude_unless:type,autre', 'required', 'string', 'max:60'],
            'line' => ['required', 'string', 'max:200'],
            'commune' => ['required', 'string', 'max:80'],
            'info' => ['nullable', 'string', 'max:200'],
            'lat' => ['bail', 'nullable', 'required_with:lng', 'numeric', 'between:4,11'],
            'lng' => ['bail', 'nullable', 'required_with:lat', 'numeric', 'between:-9,-2'],
            'is_default' => ['nullable', 'boolean'],
        ], ['lat.between' => "La position doit se trouver en Côte d'Ivoire.", 'lng.between' => "La position doit se trouver en Côte d'Ivoire."]);

        return ['is_default' => (bool) ($data['is_default'] ?? false)] + $data + ['label' => null, 'info' => null, 'lat' => null, 'lng' => null];
    }
}
