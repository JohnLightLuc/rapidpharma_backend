<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Resources\ArticleResource;
use App\Models\Admin;
use App\Models\Article;
use App\Models\PharmacyUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Relecture des conseils (RG-100). Les brouillons restent privés à la pharmacie. */
class ArticleController extends Controller
{
    private const STATUSES = ['review', 'reported', 'published', 'removed'];

    /** Ce qui attend une décision : les plus anciens d'abord. */
    public function index(Request $request): AnonymousResourceCollection
    {
        $status = $request->validate(['status' => ['nullable', 'in:'.implode(',', self::STATUSES)]])['status'] ?? 'review';
        $counts = Article::toBase()->whereIn('status', self::STATUSES)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return ArticleResource::collection($this->query()->where('status', $status)->orderBy('updated_at', in_array($status, ['review', 'reported'], true) ? 'asc' : 'desc')->orderBy('id')->paginate(20)->withQueryString())
            ->additional(['counts' => collect(self::STATUSES)->mapWithKeys(fn (string $key) => [$key => (int) ($counts[$key] ?? 0)])]);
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
        $this->inform($article, 'article.published', 'Votre article est publié', $article->title);
    }

    private function remove(Admin $admin, Article $article, string $reason): void
    {
        $article->update(['status' => 'removed']);
        $admin->audit('Conseil retiré', "#{$article->id} {$article->title}", ['reason' => $reason]);
        $this->inform($article, 'article.removed', "Votre article n'est pas publié", "{$article->title} : {$reason}");
    }

    private function inform(Article $article, string $type, string $title, string $body): void
    {
        PharmacyUser::where('pharmacy_id', $article->pharmacy_id)->where('active', true)->get()
            ->filter(fn (PharmacyUser $member) => $member->hasRight('art'))
            ->each(fn (PharmacyUser $member) => $member->inform($type, $title, $body, ['article' => $article->id]));
    }

    private function query(): Builder
    {
        return Article::with('pharmacy')->withCount(['likers', 'conversations'])->whereIn('status', self::STATUSES);
    }
}
