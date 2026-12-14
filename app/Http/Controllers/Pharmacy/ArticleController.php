<?php

namespace App\Http\Controllers\Pharmacy;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Resources\ArticleResource;
use App\Models\Article;
use App\Support\Photo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Conseils et astuces de la pharmacie, relus par RapidPharma avant d'être visibles (RO-51). */
class ArticleController extends Controller
{
    private const COUNTS = ['likers', 'conversations'];

    public function index(Request $request): AnonymousResourceCollection
    {
        $type = $request->validate(['type' => ['nullable', 'in:conseil,astuce']])['type'] ?? null;
        $articles = $request->user()->pharmacy->articles()->with('pharmacy')->withCount(self::COUNTS)->latest('id')->get();

        return ArticleResource::collection($articles->when($type, fn ($list) => $list->where('type', $type))->values())->additional(['totals' => [
            'views' => $articles->sum('views'),
            'conversations' => $articles->sum('conversations_count'),
            'likes' => $articles->sum('likers_count'),
        ], 'themes' => config('rapidpharma.advice.themes')]);
    }

    public function show(Request $request, int $id): ArticleResource
    {
        return $this->detail($this->find($request, $id));
    }

    /** Toujours un brouillon : l'image s'ajoute ensuite, puis l'article est envoyé en relecture. */
    public function store(Request $request): JsonResponse
    {
        $member = $request->user();
        $article = $member->pharmacy->articles()->create($this->data($request) + ['author' => $member->name, 'pharmacy_user_id' => $member->id, 'status' => 'draft']);

        return $this->detail($article)->response()->setStatusCode(201);
    }

    public function update(Request $request, int $id): ArticleResource
    {
        $data = $this->data($request);

        return $this->change($request, $id, function (Article $article) use ($data) {
            $article->fill($data);
            if ($article->isDirty()) {
                $this->ensureComplete($article);
                $article->fill(['status' => $this->afterChange($article)])->save();
            }
        });
    }

    public function cover(Request $request, int $id): ArticleResource
    {
        $request->validate(['photo' => ['bail', 'required', ...Photo::RULES]]);

        return $this->change($request, $id, fn (Article $article) => $article->fill(['status' => $this->afterChange($article)])->replacePhoto($request->file('photo'), 'articles'));
    }

    public function submit(Request $request, int $id): ArticleResource
    {
        $member = $request->user();
        $member->pharmacy->ensureActive();

        return $this->change($request, $id, function (Article $article) use ($member) {
            if ($article->status !== 'draft') {
                throw new ApiException(409, 'not_a_draft', 'Seul un brouillon peut être envoyé en relecture.', ['status' => $article->status]);
            }
            $this->ensureComplete($article, submitted: true);
            $article->update(['status' => 'review']);
            $member->log('Conseil soumis', target: Str::limit($article->title, 80), details: $article->title);
        });
    }

    /** L'article redevient un brouillon ; il repassera en relecture. */
    public function unpublish(Request $request, int $id): ArticleResource
    {
        return $this->change($request, $id, function (Article $article) use ($request) {
            if (! in_array($article->status, ['review', ...Article::VISIBLE], true)) {
                throw new ApiException(409, 'not_published', "Cet article n'est pas publié.", ['status' => $article->status]);
            }
            $article->update(['status' => 'draft']);
            $request->user()->log('Conseil dépublié', target: Str::limit($article->title, 80), details: $article->title);
        });
    }

    public function destroy(Request $request, int $id): Response
    {
        $article = $this->find($request, $id);
        $article->delete();
        $request->user()->log('Conseil supprimé', target: Str::limit($article->title, 80), details: $article->title);

        return response()->noContent();
    }

    /** Un article déjà soumis repasse en relecture ; un article retiré redevient un brouillon. */
    private function afterChange(Article $article): string
    {
        return in_array($article->status, ['draft', 'removed'], true) ? 'draft' : 'review';
    }

    /** Un brouillon peut être incomplet, pas un article soumis. */
    private function ensureComplete(Article $article, bool $submitted = false): void
    {
        $missing = array_keys(array_filter(['photo' => ! $article->cover_path, 'theme' => ! $article->theme, 'body' => Str::length($article->body) < 20]));
        if ($missing && ($submitted || $this->afterChange($article) === 'review')) {
            throw new ApiException(422, 'article_incomplete', "Ajoutez une image, un thème et un texte d'au moins 20 caractères.", ['missing' => $missing]);
        }
    }

    private function data(Request $request): array
    {
        $data = $request->validate([
            'type' => ['required', 'in:conseil,astuce'],
            'theme' => ['nullable', Rule::in(config('rapidpharma.advice.themes'))],
            'title' => ['required', 'string', 'max:80'],
            'body' => ['nullable', 'string', 'max:1200'],
        ]);

        return ['body' => $data['body'] ?? ''] + $data + ['theme' => null];
    }

    /** Verrou : RapidPharma peut publier l'article au même moment, et rien ne doit paraître sans relecture. */
    private function change(Request $request, int $id, callable $write): ArticleResource
    {
        return DB::transaction(function () use ($request, $id, $write) {
            $article = $request->user()->pharmacy->articles()->lockForUpdate()->findOrFail($id);
            $write($article);

            return $this->detail($article);
        });
    }

    private function find(Request $request, int $id): Article
    {
        return $request->user()->pharmacy->articles()->findOrFail($id);
    }

    private function detail(Article $article): ArticleResource
    {
        return new ArticleResource($article->refresh()->load('pharmacy')->loadCount(self::COUNTS));
    }
}
