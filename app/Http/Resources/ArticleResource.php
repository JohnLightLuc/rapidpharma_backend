<?php

namespace App\Http\Resources;

use App\Models\Article;
use App\Models\Client;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Conseil ou astuce. Le statut et les statistiques internes ne vont qu'à la pharmacie et à RapidPharma.
 *
 * @mixin Article
 */
class ArticleResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $account = $request->user('sanctum');
        $staff = $account && ! $account instanceof Client;

        return [
            ...$this->only('id', 'type', 'theme', 'title', 'body', 'author', 'shares'),
            'minutes' => $this->minutes(),
            'pharmacy' => $this->pharmacy->only('code', 'name'),
            'cover_url' => $this->photoUrl(),
            'likes' => $this->likers_count,
            'liked' => $this->when($account instanceof Client, fn () => (bool) $this->liked),
            'published_at' => $this->published_at?->toIso8601String(),
            $this->mergeWhen($staff, fn () => [
                'status' => $this->status,
                'views' => $this->views,
                'reports' => $this->reports,
                'conversations' => $this->conversations_count,
                'updated_at' => $this->updated_at->toIso8601String(),
            ]),
        ];
    }
}
