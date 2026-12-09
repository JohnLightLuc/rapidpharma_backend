<?php

namespace App\Http\Controllers\Client;

use App\Http\Controllers\Controller;
use App\Http\Resources\ArticleResource;
use App\Models\Article;
use App\Models\Client;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ArticleController extends Controller
{
    public function options(): JsonResponse
    {
        return response()->json(['data' => config('rapidpharma.advice')]);
    }

    public function index(Request $request): AnonymousResourceCollection
    {
        $data = $request->validate(['type' => ['nullable', 'in:conseil,astuce'], 'theme' => ['nullable', Rule::in(config('rapidpharma.advice.themes'))]]);

        return ArticleResource::collection($this->query($request)
            ->when($data['type'] ?? null, fn ($query, $type) => $query->where('type', $type))
            ->when($data['theme'] ?? null, fn ($query, $theme) => $query->where('theme', $theme))
            ->latest('published_at')->latest('id')->paginate(20)->withQueryString());
    }

    /** Aussi sans compte, depuis un lien partagé. */
    public function show(Request $request, int $id): ArticleResource
    {
        $article = $this->query($request)->findOrFail($id);
        $article->bump('views');

        return new ArticleResource($article);
    }

    public function like(Request $request, int $id): ArticleResource
    {
        DB::table('article_likes')->insertOrIgnore(['article_id' => Article::visible()->findOrFail($id)->id, 'client_id' => $request->user()->id]);

        return new ArticleResource($this->query($request)->findOrFail($id));
    }

    public function unlike(Request $request, int $id): ArticleResource
    {
        $request->user()->likedArticles()->detach($id);

        return new ArticleResource($this->query($request)->findOrFail($id));
    }

    public function share(Request $request, int $id): ArticleResource
    {
        $article = $this->query($request)->findOrFail($id);
        $article->bump('shares');

        return new ArticleResource($article);
    }

    /** Un patient ne signale un article qu'une fois par mois. L'article reste visible jusqu'à la décision de RapidPharma. */
    public function report(Request $request, int $id): JsonResponse
    {
        $article = Article::visible()->findOrFail($id);
        if (Cache::add("article-report:{$id}:{$request->user()->id}", true, now()->addDays(30))) {
            $article->bump('reports');
            Article::whereKey($article->id)->where('status', 'published')->toBase()->update(['status' => 'reported']);
        }

        return response()->json(null, 204);
    }

    private function query(Request $request): Builder
    {
        $account = $request->user('sanctum');

        return Article::visible()->with('pharmacy')->withCount('likers')
            ->when($account instanceof Client, fn ($query) => $query->withExists(['likers as liked' => fn ($likers) => $likers->whereKey($account->id)]));
    }
}
