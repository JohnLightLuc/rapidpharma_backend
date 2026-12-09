<?php

namespace App\Http\Controllers\Client;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Resources\DataExportResource;
use App\Services\ClientDataService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Écran « Mes données ». */
class DataController extends Controller
{
    public function __construct(private ClientDataService $data) {}

    public function show(Request $request): JsonResponse
    {
        $summary = $this->data->summary($request->user());
        $summary['export'] = $summary['export'] ? new DataExportResource($summary['export']) : null;

        return response()->json(['data' => $summary]);
    }

    /** Préparé en quelques minutes ; une notification prévient le patient. */
    public function export(Request $request): JsonResponse
    {
        $export = $this->data->requestExport($request->user());

        return (new DataExportResource($export))->response()->setStatusCode($export->wasRecentlyCreated ? 202 : 200);
    }

    public function download(Request $request, int $id): StreamedResponse
    {
        $export = $request->user()->dataExports()->findOrFail($id);
        if ($export->status !== 'ready') {
            throw new ApiException(409, 'export_not_ready', $export->status === 'failed' ? "L'export a échoué. Relancez la demande." : "L'export est en cours de préparation.");
        }
        if ($export->expires_at->isPast()) {
            throw new ApiException(410, 'export_expired', 'Ce lien a expiré. Relancez la demande.');
        }

        return Storage::download($export->path, "rapidpharma-{$request->user()->public_id}.zip", ['Content-Type' => 'application/zip']);
    }

    /** Définitif. Toutes les sessions du patient sont fermées. */
    public function destroy(Request $request): Response
    {
        $this->data->delete($request->user());

        return response()->noContent();
    }
}
