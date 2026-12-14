<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\OfficialPharmacy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Liste officielle des officines : importée en entier, elle remplace la précédente. */
class OfficialPharmacyController extends Controller
{
    public function show(): JsonResponse
    {
        return response()->json(['data' => [
            'count' => OfficialPharmacy::count(),
            'updated_at' => OfficialPharmacy::max('updated_at') ? now()->parse(OfficialPharmacy::max('updated_at'))->toIso8601String() : null,
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'rows' => ['required', 'array', 'min:1', 'max:20000'],
            'rows.*.agrement' => ['required', 'string', 'max:60'],
            'rows.*.name' => ['required', 'string', 'max:160'],
            'rows.*.commune' => ['nullable', 'string', 'max:80'],
            'rows.*.quartier' => ['nullable', 'string', 'max:120'],
            'rows.*.titulaire' => ['nullable', 'string', 'max:120'],
        ]);
        // Même normalisation que le numéro saisi par la pharmacie ; un numéro en double garde sa dernière ligne.
        $rows = collect($data['rows'])->map(fn ($r) => [
            'agrement' => Str::upper(Str::squish($r['agrement'])),
            'name' => Str::squish($r['name']),
            'commune' => isset($r['commune']) ? Str::squish($r['commune']) : null,
            'quartier' => isset($r['quartier']) ? Str::squish($r['quartier']) : null,
            'titulaire' => isset($r['titulaire']) ? Str::squish($r['titulaire']) : null,
            'imported_by' => $request->user()->id,
            'created_at' => now(),
            'updated_at' => now(),
        ])->keyBy('agrement')->values();

        DB::transaction(function () use ($rows) {
            OfficialPharmacy::query()->delete();
            $rows->chunk(500)->each(fn ($chunk) => OfficialPharmacy::insert($chunk->all()));
        });
        $request->user()->audit('Liste officielle des officines importée', null, ['rows' => $rows->count()]);

        return $this->show();
    }
}
