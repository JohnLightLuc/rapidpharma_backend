<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Organisme;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Référentiel commun des assurances, mutuelles et bons (module `orgs`, RG-71 à RG-74).
 * Un organisme ajouté par un patient ou une pharmacie est utilisable tout de suite, puis validé, fusionné ou rejeté ici.
 */
class OrganismeController extends Controller
{
    private const TYPES = ['assurance', 'mutuelle', 'gestionnaire', 'bon'];

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'type' => ['nullable', Rule::in(self::TYPES)],
            'status' => ['nullable', 'in:to_review,ok,off,merged,rejected'],
        ]);
        $status = $data['status'] ?? null;

        $list = Organisme::with('mergedInto:id,name')->withCount('pharmacies', 'clients')
            ->when($data['q'] ?? null, fn ($q, $s) => $q->whereAny(['name', 'sigle'], 'like', '%'.addcslashes($s, '%_\\').'%'))
            ->when($data['type'] ?? null, fn ($q, $t) => $q->where('type', $t))
            ->when($status, fn ($q) => $q->whereIn('status', $status === 'to_review' ? ['new', 'dup'] : [$status]))
            ->orderBy('name')->get();

        return response()->json([
            'data' => $list->map($this->format(...)),
            'counts' => ['to_review' => Organisme::whereIn('status', ['new', 'dup'])->count()],
        ]);
    }

    /** Ajout direct au référentiel, déjà validé. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'sigle' => ['nullable', 'string', 'max:20'],
            'type' => ['required', Rule::in(self::TYPES)],
        ]);
        if (Organisme::where('name', Organisme::normalizeName($data['name']))->exists()) {
            throw new ApiException(409, 'organisme_exists', 'Cet organisme existe déjà dans le référentiel.');
        }
        $admin = $request->user();
        $organisme = Organisme::create($data + ['status' => 'ok', 'declared_by_type' => 'admin', 'declared_by_id' => $admin->id]);
        $admin->audit('Organisme ajouté', $organisme->name);

        return response()->json(['data' => $this->format($organisme->loadCount('pharmacies', 'clients'))], 201);
    }

    /** Corriger le nom, le sigle ou le type ; valider (`ok`) ou désactiver (`off`). */
    public function update(Request $request, Organisme $organisme): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'min:2', 'max:120'],
            'sigle' => ['sometimes', 'nullable', 'string', 'max:20'],
            'type' => ['sometimes', 'required', Rule::in(self::TYPES)],
            'status' => ['sometimes', 'required', 'in:ok,off'],
        ]);
        if (in_array($organisme->status, ['merged', 'rejected'], true)) {
            throw new ApiException(409, 'organisme_closed', 'Cet organisme a été fusionné ou rejeté.');
        }
        if (isset($data['name']) && Organisme::where('name', Organisme::normalizeName($data['name']))->whereKeyNot($organisme->id)->exists()) {
            throw new ApiException(409, 'organisme_exists', 'Un autre organisme porte déjà ce nom : fusionnez-les plutôt.');
        }

        $before = $organisme->only('name', 'sigle', 'type', 'status');
        $organisme->update($data);
        $action = match (true) {
            ($data['status'] ?? null) === 'ok' && in_array($before['status'], ['new', 'dup'], true) => 'Organisme validé',
            ($data['status'] ?? null) === 'off' && $before['status'] !== 'off' => 'Organisme désactivé',
            ($data['status'] ?? null) === 'ok' && $before['status'] === 'off' => 'Organisme réactivé',
            default => 'Organisme modifié',
        };
        $request->user()->audit($action, $organisme->name, array_filter(['before' => array_diff_assoc($before, $organisme->only(array_keys($before)))]));

        return response()->json(['data' => $this->format($organisme->loadCount('pharmacies', 'clients'))]);
    }

    /** Le doublon disparaît de la liste ; ses pharmacies et patients passent sur la cible. */
    public function merge(Request $request, Organisme $organisme): JsonResponse
    {
        $targetId = $request->validate(['target_id' => ['required', 'integer']])['target_id'];

        $target = DB::transaction(function () use ($request, $organisme, $targetId) {
            $organisme = Organisme::lockForUpdate()->findOrFail($organisme->id);
            $target = Organisme::lockForUpdate()->find($targetId);
            if (! $target || $target->is($organisme) || $target->status !== 'ok') {
                throw new ApiException(422, 'merge_target', 'Choisissez un autre organisme, déjà validé.');
            }
            if (in_array($organisme->status, ['merged', 'rejected'], true)) {
                throw new ApiException(409, 'organisme_closed', 'Cet organisme a été fusionné ou rejeté.');
            }
            $target->pharmacies()->syncWithoutDetaching($organisme->pharmacies()->pluck('pharmacies.id'));
            $target->clients()->syncWithoutDetaching($organisme->clients()->pluck('clients.id'));
            $organisme->pharmacies()->detach();
            $organisme->clients()->detach();
            // Les fusions précédentes vers ce doublon suivent la cible.
            Organisme::where('merged_into', $organisme->id)->update(['merged_into' => $target->id]);
            $organisme->update(['status' => 'merged', 'merged_into' => $target->id]);
            $request->user()->audit('Organisme fusionné', $organisme->name.' → '.$target->name);

            return $target;
        });

        return response()->json(['data' => $this->format($target->loadCount('pharmacies', 'clients'))]);
    }

    /** Organisme inexistant ou hors périmètre : retiré des pharmacies et des patients qui l'avaient choisi. */
    public function reject(Request $request, Organisme $organisme): JsonResponse
    {
        if (! in_array($organisme->status, ['new', 'dup'], true)) {
            throw new ApiException(409, 'not_to_review', 'Seul un organisme en attente de validation peut être rejeté. Désactivez-le plutôt.');
        }
        DB::transaction(function () use ($request, $organisme) {
            $organisme->pharmacies()->detach();
            $organisme->clients()->detach();
            $organisme->update(['status' => 'rejected']);
            $request->user()->audit('Organisme rejeté', $organisme->name);
        });

        return response()->json(['data' => $this->format($organisme->loadCount('pharmacies', 'clients'))]);
    }

    private function format(Organisme $o): array
    {
        return [
            'id' => $o->id,
            'name' => $o->name,
            'sigle' => $o->sigle,
            'type' => $o->type,
            'status' => $o->status,
            'merged_into' => $o->mergedInto?->name,
            'declared_by' => $o->declared_by_type,
            'pharmacies' => $o->pharmacies_count,
            'clients' => $o->clients_count,
            'created_at' => $o->created_at->toIso8601String(),
        ];
    }
}
