<?php

namespace App\Http\Controllers\Client\Health;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Support\Photo;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/** Commun aux trois listes de l'espace santé. Un patient n'atteint que ses propres éléments. */
abstract class HealthController extends Controller
{
    abstract protected function items(Request $request): HasMany;

    abstract protected function resource(Model $item): JsonResource;

    /** Champs validés, toujours complets : une modification remplace tout l'élément. */
    abstract protected function data(Request $request, ?Model $item): array;

    public function store(Request $request): JsonResponse
    {
        $data = $this->data($request, null);
        $max = config('rapidpharma.health.max_items');
        if ($this->items($request)->count() >= $max) {
            throw new ApiException(409, 'too_many_items', "Vous avez atteint {$max} éléments. Supprimez-en pour continuer.");
        }

        return $this->resource($this->items($request)->create($data)->refresh())->response()->setStatusCode(201);
    }

    public function show(Request $request, int $id): JsonResource
    {
        return $this->resource($this->find($request, $id));
    }

    public function update(Request $request, int $id): JsonResource
    {
        $item = $this->find($request, $id);
        $item->update($this->data($request, $item));

        return $this->resource($item);
    }

    public function destroy(Request $request, int $id): Response
    {
        $this->find($request, $id)->delete();

        return response()->noContent();
    }

    public function storePhoto(Request $request, int $id): JsonResource
    {
        $request->validate(['photo' => ['bail', 'required', ...Photo::RULES]]);
        $item = $this->find($request, $id);
        $item->replacePhoto($request->file('photo'));

        return $this->resource($item);
    }

    public function destroyPhoto(Request $request, int $id): JsonResource
    {
        $item = $this->find($request, $id);
        $item->replacePhoto(null);

        return $this->resource($item);
    }

    protected function find(Request $request, int $id): Model
    {
        return $this->items($request)->findOrFail($id);
    }

    protected function productRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'form' => ['required', 'string', Rule::in(config('rapidpharma.health.forms'))],
            'dosage' => ['nullable', 'string', 'max:20'],
            'dosage_unit' => ['nullable', 'required_with:dosage', 'string', Rule::in(config('rapidpharma.health.units'))],
        ];
    }
}
