<?php

namespace App\Http\Controllers\Concerns;

use App\Http\Resources\ConversationResource;
use App\Models\Conversation;
use App\Support\Photo;
use Illuminate\Http\Request;

/** Lecture et envoi, communs au patient et à la pharmacie. */
trait HandlesMessages
{
    private const PAGE = 100;

    /** Les derniers messages, ceux d'après `after`, ou ceux d'avant `before`. Les messages reçus sont marqués comme lus. */
    private function thread(Request $request, Conversation $conversation, string $reader): ConversationResource
    {
        $data = $request->isMethod('get') ? $request->validate(['after' => ['nullable', 'integer'], 'before' => ['nullable', 'integer']]) : [];
        $after = $data['after'] ?? null;
        $messages = $conversation->messages()->with('author')
            ->when($after, fn ($query) => $query->where('id', '>', $after))
            ->when($data['before'] ?? null, fn ($query, $id) => $query->where('id', '<', $id))
            ->orderBy('id', $after ? 'asc' : 'desc')->limit(self::PAGE)->get();
        $this->conversations->read($conversation, $reader);

        return new ConversationResource($conversation->load(['pharmacy', 'client', 'closer'])->setRelation('messages', $messages->sortBy('id')->values()));
    }

    /** @return array{body: ?string, photo: mixed, kind: string} */
    private function message(Request $request): array
    {
        $data = $request->validate([
            'body' => ['required_without:photo', 'nullable', 'string', 'max:2000'],
            'photo' => ['bail', 'nullable', ...Photo::RULES],
            'kind' => ['nullable', 'in:photo,ordonnance'],
        ]);

        return ['body' => $data['body'] ?? null, 'photo' => $request->file('photo'), 'kind' => $data['kind'] ?? 'photo'];
    }
}
