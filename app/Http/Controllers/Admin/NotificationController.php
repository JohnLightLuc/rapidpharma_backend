<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\AdminNotifier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;

/** Cloche du back office : les notifications de l'administrateur connecté, lues ou non par lui seul. */
class NotificationController extends Controller
{
    public const TABS = ['all', 'unread', 'off', 'sup', 'fin'];

    public function index(Request $request): JsonResponse
    {
        $tab = $request->validate(['tab' => ['nullable', 'in:'.implode(',', self::TABS)]])['tab'] ?? 'all';
        $mine = fn (): MorphMany => $request->user()->notifications()->where('type', 'like', 'admin.%');
        $page = $this->filter($mine(), $tab)->latest()->paginate(20)->withQueryString();

        return response()->json([
            'data' => collect($page->items())->map(fn (DatabaseNotification $n) => $this->present($n)),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            'counts' => collect(self::TABS)->mapWithKeys(fn ($t) => [$t => $this->filter($mine(), $t)->count()]),
        ]);
    }

    public function read(Request $request, string $id): JsonResponse
    {
        $notification = $request->user()->notifications()->where('type', 'like', 'admin.%')->findOrFail($id);
        $notification->markAsRead();

        return response()->json(['data' => $this->present($notification)]);
    }

    public function readAll(Request $request): JsonResponse
    {
        $marked = $request->user()->unreadNotifications()->where('type', 'like', 'admin.%')->update(['read_at' => now()]);

        return response()->json(['data' => ['marked' => $marked]]);
    }

    private function filter(MorphMany|Builder $query, string $tab): MorphMany|Builder
    {
        return match ($tab) {
            'all' => $query,
            'unread' => $query->whereNull('read_at'),
            default => $query->whereIn('type', collect(AdminNotifier::CATEGORIES)->filter(fn ($c) => $c['tab'] === $tab)->keys()->map(fn ($k) => "admin.{$k}")->all()),
        };
    }

    private function present(DatabaseNotification $n): array
    {
        $category = $n->data['category'];

        return [
            'id' => $n->id,
            'category' => $category,
            'tab' => AdminNotifier::CATEGORIES[$category]['tab'] ?? null,
            'title' => $n->data['title'],
            'sub' => $n->data['sub'] ?? null,
            'link' => $n->data['link'] ?? null,
            'read' => $n->read_at !== null,
            'today' => Carbon::parse($n->created_at)->isToday(),
            'created_at' => Carbon::parse($n->created_at)->toIso8601String(),
        ];
    }
}
