<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Controllers\Concerns\HandlesMessages;
use App\Http\Controllers\Controller;
use App\Http\Resources\ConversationResource;
use App\Models\Conversation;
use App\Services\ConversationService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/** Discussions de la pharmacie, communes aux membres qui ont le droit `chat`. */
class ConversationController extends Controller
{
    use HandlesMessages;

    public function __construct(private ConversationService $conversations) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $status = $request->validate(['status' => ['nullable', 'in:open,closed']])['status'] ?? 'open';
        $mine = $request->user()->pharmacy->conversations();

        return ConversationResource::collection((clone $mine)->where('status', $status)->with(['client', 'pharmacy', 'lastMessage.author'])->latest('last_message_at')->latest('id')->paginate(20)->withQueryString())
            ->additional(['unread_count' => (int) (clone $mine)->where('status', 'open')->sum('unread_pharmacy')]);
    }

    public function show(Request $request, int $id): ConversationResource
    {
        return $this->thread($request, $this->find($request, $id), 'pharmacy');
    }

    public function send(Request $request, int $id): ConversationResource
    {
        $conversation = $this->find($request, $id);
        $this->conversations->send($conversation, $request->user(), $this->message($request));

        return $this->thread($request, $conversation, 'pharmacy');
    }

    public function close(Request $request, int $id): ConversationResource
    {
        $conversation = $this->find($request, $id);
        $this->conversations->close($conversation, $request->user());

        return $this->thread($request, $conversation, 'pharmacy');
    }

    public function reopen(Request $request, int $id): ConversationResource
    {
        $conversation = $this->find($request, $id);
        $this->conversations->reopen($conversation, $request->user());

        return $this->thread($request, $conversation, 'pharmacy');
    }

    private function find(Request $request, int $id): Conversation
    {
        return $request->user()->pharmacy->conversations()->findOrFail($id);
    }
}
