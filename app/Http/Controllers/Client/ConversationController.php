<?php

namespace App\Http\Controllers\Client;

use App\Http\Controllers\Concerns\HandlesMessages;
use App\Http\Controllers\Concerns\ReadsPosition;
use App\Http\Controllers\Controller;
use App\Http\Resources\ConversationResource;
use App\Models\Conversation;
use App\Services\ConversationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/** Discussions du patient : lecture toujours possible, écriture réservée aux abonnés. */
class ConversationController extends Controller
{
    use HandlesMessages, ReadsPosition;

    public function __construct(private ConversationService $conversations) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        return ConversationResource::collection($request->user()->conversations()->with(['pharmacy', 'client', 'lastMessage.author'])->latest('last_message_at')->latest('id')->paginate(20));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'topic' => ['required', Rule::in(config('rapidpharma.advice.topics'))],
            'product' => ['nullable', 'string', 'max:120'],
            'body' => ['required', 'string', 'max:2000'],
            'article_id' => ['nullable', 'integer'],
        ]);
        [$lat, $lng] = $this->position($request);
        $conversation = $this->conversations->open($request->user(), $data, $lat, $lng);

        return $this->thread($request, $conversation, 'client')->response()->setStatusCode(201);
    }

    public function show(Request $request, int $id): ConversationResource
    {
        return $this->thread($request, $this->find($request, $id), 'client');
    }

    public function send(Request $request, int $id): ConversationResource
    {
        $conversation = $this->find($request, $id);
        $this->conversations->send($conversation, $request->user(), $this->message($request));

        return $this->thread($request, $conversation, 'client');
    }

    private function find(Request $request, int $id): Conversation
    {
        return $request->user()->conversations()->findOrFail($id);
    }
}
