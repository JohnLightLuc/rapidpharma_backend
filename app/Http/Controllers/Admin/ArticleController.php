<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Resources\ArticleResource;
use App\Models\Admin;
use App\Models\Article;
use App\Notifications\NotificationType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Relecture des conseils (RG-100). Les brouillons restent privés à la pharmacie. */
class ArticleController extends Controller
{
    private const STATUSES = ['review', 'reported', 'published', 'removed'];

    /** Ce qui attend une décision : les plus anciens d'abord ; sinon les derniers publiés ou modifiés. */
    public function index(Request $request): AnonymousResourceCollection
    {
        $data = $request->validate([
            'status' => ['nullable', 'in:all,'.implode(',', self::STATUSES)],
            'type' => ['nullable', 'in:conseil,astuce'],
            'theme' => ['nullable', 'string', 'max:40'],
            'pharmacy' => ['nullable', 'string', 'max:20'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $status = $data['status'] ?? 'review';
        $like = isset($data['q']) ? '%'.addcslashes($data['q'], '%_\\').'%' : null;
        $counts = Article::toBase()->whereIn('status', self::STATUSES)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        $query = $this->query()
            ->when($status !== 'all', fn (Builder $q) => $q->where('status', $status))
            ->when($data['type'] ?? null, fn (Builder $q, string $type) => $q->where('type', $type))
            ->when($data['theme'] ?? null, fn (Builder $q, string $theme) => $q->where('theme', $theme))
            ->when($data['pharmacy'] ?? null, fn (Builder $q, string $code) => $q->whereHas('pharmacy', fn (Builder $p) => $p->where('code', $code)))
            ->when($like, fn (Builder $q) => $q->where(fn (Builder $w) => $w->whereAny(['title', 'author'], 'like', $like)->orWhereHas('pharmacy', fn (Builder $p) => $p->where('name', 'like', $like))));
        match ($status) {
            'review', 'reported' => $query->orderBy('updated_at')->orderBy('id'),
            'published' => $query->orderByDesc('published_at')->orderByDesc('id'),
            default => $query->orderByDesc('updated_at')->orderByDesc('id'),
        };

        return ArticleResource::collection($query->paginate(20)->withQueryString())
            ->additional([
                'counts' => collect(self::STATUSES)->mapWithKeys(fn (string $key) => [$key => (int) ($counts[$key] ?? 0)])->put('all', (int) $counts->sum()),
                // Partages cumulés des articles en ligne, et par canal sur les 30 derniers jours.
                'summary' => ['published' => (int) ($counts['published'] ?? 0), 'shares' => (int) Article::where('status', 'published')->sum('shares'),
                    'shares_30d' => collect(Article::SHARE_CHANNELS)->mapWithKeys(fn ($c) => [$c => 0])->merge(DB::table('article_shares')->where('created_at', '>=', now()->subDays(30))->selectRaw('channel, count(*) as n')->groupBy('channel')->pluck('n', 'channel')->map(fn ($n) => (int) $n)),
                    'types' => Article::toBase()->where('status', 'published')->selectRaw('type, count(*) as n')->groupBy('type')->pluck('n', 'type')],
            ]);
    }

    public function show(int $id): ArticleResource
    {
        return new ArticleResource($this->query()->findOrFail($id));
    }

    /** `updated_at` est celui de la version relue : une version modifiée entre-temps n'est pas publiée sans relecture. */
    public function decide(Request $request, int $id): ArticleResource
    {
        $data = $request->validate([
            'decision' => ['required', 'in:publish,remove'],
            'reason' => ['required_if:decision,remove', 'nullable', 'string', 'max:500'],
            'updated_at' => ['required', 'date'],
        ]);
        DB::transaction(function () use ($request, $id, $data) {
            $article = Article::whereIn('status', self::STATUSES)->lockForUpdate()->findOrFail($id);
            if (! $article->updated_at->equalTo(Carbon::parse($data['updated_at']))) {
                throw new ApiException(409, 'article_changed', "Cet article a été modifié depuis l'ouverture. Relisez-le.");
            }
            if ($article->status === ['publish' => 'published', 'remove' => 'removed'][$data['decision']]) {
                throw new ApiException(409, 'already_decided', 'Cette décision est déjà prise.', ['status' => $article->status]);
            }
            $this->{$data['decision']}($request->user(), $article, $data['reason'] ?? null);
        });

        return $this->show($id);
    }

    private function publish(Admin $admin, Article $article): void
    {
        $article->update(['status' => 'published', 'reports' => 0, 'published_at' => $article->published_at ?? now()]);
        $admin->audit('Conseil publié', "#{$article->id} {$article->title}");
        $this->inform($article, NotificationType::ArticlePublished, 'Votre article est publié', $article->title);
    }

    private function remove(Admin $admin, Article $article, string $reason): void
    {
        $article->update(['status' => 'removed']);
        $admin->audit('Conseil retiré', "#{$article->id} {$article->title}", ['reason' => $reason]);
        $this->inform($article, NotificationType::ArticleRemoved, "Votre article n'est pas publié", "{$article->title} : {$reason}");
    }

    private function inform(Article $article, NotificationType $type, string $title, string $body): void
    {
        $article->pharmacy?->informTeam('art', $type, $title, $body, ['article' => $article->id]);
    }

    private function query(): Builder
    {
        return Article::with('pharmacy')->withCount(['likers', 'conversations'])->whereIn('status', self::STATUSES);
    }
}
