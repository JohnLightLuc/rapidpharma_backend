<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Notifications\DatabaseNotification;

/** Notifications du compte connecté, patient ou membre de pharmacie. */
class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $page = $request->user()->notifications()->simplePaginate(30);

        return response()->json([
            'data' => $page->getCollection()->map(fn (DatabaseNotification $notification) => [
                'id' => $notification->id,
                'type' => $notification->type,
                ...$notification->data,
                'read' => $notification->read_at !== null,
                'created_at' => $notification->created_at->toIso8601String(),
            ]),
            'unread_count' => $request->user()->unreadNotifications()->count(),
            'next_page' => $page->hasMorePages() ? $page->currentPage() + 1 : null,
        ]);
    }

    /** Une notification avec `id`, sinon toutes. */
    public function read(Request $request): Response
    {
        $id = $request->validate(['id' => ['nullable', 'uuid']])['id'] ?? null;
        $request->user()->unreadNotifications()->when($id, fn ($query) => $query->whereKey($id))->update(['read_at' => now()]);

        return response()->noContent();
    }
}
