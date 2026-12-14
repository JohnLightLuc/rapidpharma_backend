<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Article;
use App\Models\Client;
use App\Models\Conversation;
use App\Models\Pharmacy;
use App\Models\PharmacyUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Conseils publiés par les pharmacies et discussions avec les patients. */
class AdviceTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT = '/api/v1/client';

    private const PRO = '/api/v1/pharmacy';

    private const ADMIN = '/api/v1/admin/articles';

    private const BODY = 'Adulte : 500 mg à 1 g par prise, 3 g par jour au plus.';

    private Client $client;

    private Pharmacy $pharmacy;

    private PharmacyUser $member;

    private Admin $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake();
        $this->travelTo('2026-12-08 10:00:00');
        $this->client = Client::create(['public_id' => 'RP-10001', 'phone' => '0700000001', 'nom' => 'Kouassi', 'prenoms' => 'Aya'])->refresh();
        $this->client->subscriptions()->create(['plan' => 'mensuel', 'price' => 500, 'starts_at' => '2026-12-01', 'ends_at' => '2026-12-31']);
        $this->pharmacy = $this->pharmacy('OFF-0141', 5.35);
        $this->member = $this->pharmacy->users()->sole();
        $this->admin = Admin::create(['name' => 'Fanta', 'email' => 'f@example.test', 'role' => 'super', 'status' => 'active'])->refresh();
    }

    // --- Articles

    public function test_article_is_reviewed_before_patients_can_read_it(): void
    {
        $id = $this->as($this->member)->postJson(self::PRO.'/articles', ['type' => 'conseil', 'title' => 'Paracétamol'])->assertCreated()->assertJsonPath('data.status', 'draft')->json('data.id');
        $this->postJson(self::PRO."/articles/{$id}/submit")->assertUnprocessable()->assertJsonPath('missing', ['photo', 'theme', 'body']);
        $this->as($this->admin)->getJson(self::ADMIN."/{$id}")->assertNotFound(); // un brouillon est privé

        $this->as($this->member)->putJson(self::PRO."/articles/{$id}", $this->article())->assertOk()->assertJsonPath('data.status', 'draft');
        $this->postJson(self::PRO."/articles/{$id}/cover", ['photo' => UploadedFile::fake()->image('c.jpg', 300, 200)])->assertOk();
        $this->postJson(self::PRO."/articles/{$id}/submit")->assertOk()->assertJsonPath('data.status', 'review');
        $this->as($this->client)->getJson(self::CLIENT."/articles/{$id}")->assertNotFound();

        $this->decide($id, 'publish')->assertOk()->assertJsonPath('data.status', 'published');
        $this->decide($id, 'publish')->assertConflict()->assertJsonPath('error', 'already_decided');
        $this->as($this->client)->getJson(self::CLIENT.'/articles?type=conseil&theme=Médicaments')->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.minutes', 1)->assertJsonMissingPath('data.0.views')->assertJsonMissingPath('data.0.status');
        $this->getJson(self::CLIENT.'/articles?type=astuce')->assertJsonCount(0, 'data');

        $this->as($this->member)->putJson(self::PRO."/articles/{$id}", $this->article(['title' => 'Nouveau titre']))->assertJsonPath('data.status', 'review');
        $this->as($this->client)->getJson(self::CLIENT.'/articles')->assertJsonCount(0, 'data');
        $this->assertSame(['article.published'], $this->member->notifications()->pluck('type')->all());
    }

    public function test_version_changed_during_review_is_not_published(): void
    {
        $article = $this->published(['status' => 'review']);
        $seen = $this->as($this->admin)->getJson(self::ADMIN."/{$article->id}")->json('data.updated_at');
        $this->travel(1)->minutes();
        $this->as($this->member)->putJson(self::PRO."/articles/{$article->id}", $this->article(['title' => 'Autre']))->assertOk();
        $this->as($this->admin)->postJson(self::ADMIN."/{$article->id}/decision", ['decision' => 'publish', 'updated_at' => $seen])->assertConflict()->assertJsonPath('error', 'article_changed');
        $this->assertSame('review', $article->fresh()->status);
    }

    public function test_likes_shares_and_views_are_counted(): void
    {
        $article = $this->published();
        $url = self::CLIENT."/articles/{$article->id}";
        $this->travel(1)->minutes();
        $this->as($this->client)->putJson("{$url}/like")->assertOk();
        $this->putJson("{$url}/like")->assertJsonPath('data.likes', 1)->assertJsonPath('data.liked', true);
        $this->postJson("{$url}/share", ['channel' => 'whatsapp'])->assertJsonPath('data.shares', 1);
        $this->postJson("{$url}/share", ['channel' => 'pigeon'])->assertJsonValidationErrors('channel');
        $this->assertDatabaseHas('article_shares', ['article_id' => $article->id, 'client_id' => $this->client->id, 'channel' => 'whatsapp']);
        $this->getJson($url)->assertOk();
        $this->as($this->member)->getJson(self::PRO.'/articles')->assertJsonPath('totals', ['views' => 1, 'conversations' => 0, 'likes' => 1])->assertJsonPath('data.0.shares', 1)->assertJsonPath('themes', config('rapidpharma.advice.themes'));
        $this->as($this->client)->deleteJson("{$url}/like")->assertJsonPath('data.likes', 0)->assertJsonPath('data.liked', false);
        $this->assertEquals($article->updated_at, $article->fresh()->updated_at); // la relecture s'appuie sur cette date
    }

    public function test_shared_link_is_readable_without_account(): void
    {
        $article = $this->published();
        $this->getJson("/api/v1/articles/{$article->id}")->assertOk()->assertJsonPath('data.title', 'Paracétamol')->assertJsonMissingPath('data.liked')->assertJsonMissingPath('data.views');
        $this->getJson(self::CLIENT.'/articles')->assertUnauthorized();
        $this->pharmacy->update(['status' => 'suspended']);
        $this->getJson("/api/v1/articles/{$article->id}")->assertNotFound();
    }

    public function test_reported_article_stays_visible_until_the_decision(): void
    {
        $article = $this->published();
        $this->as($this->client)->postJson(self::CLIENT."/articles/{$article->id}/report")->assertNoContent();
        $this->postJson(self::CLIENT."/articles/{$article->id}/report")->assertNoContent();
        $this->assertSame(['reported', 1], [$article->fresh()->status, $article->fresh()->reports]);
        $this->getJson(self::CLIENT."/articles/{$article->id}")->assertOk();

        $this->as($this->admin)->getJson(self::ADMIN.'?status=reported')->assertJsonPath('data.0.reports', 1)->assertJsonPath('counts.reported', 1);
        $this->decide($article->id, 'remove')->assertJsonValidationErrors('reason');
        $this->decide($article->id, 'remove', 'Dose erronée')->assertOk()->assertJsonPath('data.status', 'removed');
        $this->as($this->client)->getJson(self::CLIENT."/articles/{$article->id}")->assertNotFound();
        $this->assertStringContainsString('Dose erronée', $this->member->notifications()->sole()->data['body']);
        $this->as($this->member)->putJson(self::PRO."/articles/{$article->id}", $this->article(['title' => 'Corrigé']))->assertJsonPath('data.status', 'draft');
    }

    public function test_article_belongs_to_its_pharmacy_and_needs_the_right(): void
    {
        $article = $this->published();
        $path = $article->cover_path;
        $other = $this->pharmacy('OFF-0200', 5.40)->users()->sole();
        $this->as($other)->putJson(self::PRO."/articles/{$article->id}", $this->article())->assertNotFound();
        $this->deleteJson(self::PRO."/articles/{$article->id}")->assertNotFound();
        $assistant = $this->pharmacy->users()->create(['name' => 'Yao', 'phone' => '0500000001', 'rights' => ['chat']])->refresh();
        $this->as($assistant)->getJson(self::PRO.'/articles')->assertForbidden();
        $this->admin->update(['role' => 'support']);
        $this->decide($article->id, 'remove', 'x')->assertForbidden();

        $this->as($this->member)->postJson(self::PRO."/articles/{$article->id}/unpublish")->assertOk()->assertJsonPath('data.status', 'draft');
        $this->postJson(self::PRO."/articles/{$article->id}/unpublish")->assertConflict();
        $this->deleteJson(self::PRO."/articles/{$article->id}")->assertNoContent();
        Storage::assertMissing($path);
    }

    // --- Discussions

    public function test_question_goes_to_the_nearest_available_pharmacy(): void
    {
        $this->pharmacy('OFF-0200', 5.40);
        $this->pharmacy('OFF-0300', 5.34, ['available' => false]);
        $this->pharmacy('OFF-0400', 5.34, ['status' => 'suspended']);
        $article = $this->published();
        $this->ask(['lat' => null, 'lng' => null])->assertUnprocessable()->assertJsonPath('error', 'position_missing');
        $this->ask(['article_id' => $article->id])->assertCreated()->assertJsonPath('data.with.code', 'OFF-0141')->assertJsonPath('data.article_id', $article->id)->assertJsonPath('data.messages.0.body', 'Puis-je les associer ?');
        $this->ask(['lat' => 5.41])->assertJsonPath('data.with.code', 'OFF-0200');
        $this->ask(['topic' => 'Football', 'body' => ''])->assertJsonValidationErrors(['topic', 'body']);
        $this->as($this->member)->getJson(self::PRO.'/articles')->assertJsonPath('totals.conversations', 1);
    }

    public function test_patient_and_pharmacist_discuss(): void
    {
        $id = $this->ask()->json('data.id');
        $this->say(self::CLIENT, $id, ['body' => 'Précision']);
        $this->assertSame(1, $this->member->notifications()->count()); // une seule pour deux messages non lus

        $list = $this->as($this->member)->getJson(self::PRO.'/conversations')->assertOk()->assertJsonPath('unread_count', 2)->assertJsonPath('data.0.last_message.body', 'Précision')->assertJsonPath('data.0.with.name', '07 •• •• •• 01');
        $this->assertStringNotContainsString('Kouassi', $list->getContent());
        $first = $this->getJson(self::PRO."/conversations/{$id}")->assertJsonCount(2, 'data.messages')->assertJsonPath('data.unread', 0)->json('data.messages.0.id');
        $this->getJson(self::PRO."/conversations/{$id}?after={$first}")->assertJsonPath('data.messages.*.body', ['Précision']);
        $this->getJson(self::PRO."/conversations/{$id}?before=".($first + 1))->assertJsonCount(1, 'data.messages');
        $this->say(self::PRO, $id, ['body' => 'Non, jamais ensemble'])->assertOk();

        $this->as($this->client)->getJson(self::CLIENT.'/conversations')->assertJsonPath('data.0.unread', 1);
        $this->getJson(self::CLIENT."/conversations/{$id}")->assertJsonPath('data.messages.2.author', 'Dr OFF-0141')->assertJsonPath('data.messages.0.read', true);
        $notification = $this->client->notifications()->sole();
        $this->assertStringNotContainsString('jamais', json_encode($notification->data));

        // Une ligne de journal par réponse au patient, pas une par message.
        $this->as($this->member)->postJson(self::PRO."/conversations/{$id}/messages", ['body' => 'Et buvez de l\'eau'])->assertOk();
        $this->assertSame(['Discussion répondue'], $this->member->pharmacy->activities()->where('category', 'discussions')->pluck('action')->all());
    }

    public function test_closing_deletes_prescriptions_and_blocks_messages(): void
    {
        $id = $this->ask()->json('data.id');
        $this->say(self::CLIENT, $id, [])->assertJsonValidationErrors('body');
        foreach (['photo', 'ordonnance'] as $kind) {
            $this->say(self::CLIENT, $id, ['photo' => UploadedFile::fake()->image('o.jpg', 300, 300), 'kind' => $kind])->assertOk();
        }
        $this->assertCount(2, Storage::allFiles());
        $this->as($this->member)->postJson(self::PRO."/conversations/{$id}/close")->assertOk()->assertJsonPath('data.status', 'closed')->assertJsonPath('data.closed_by', 'Dr OFF-0141')
            ->assertJsonPath('data.messages.2.attachment_kind', 'ordonnance')->assertJsonPath('data.messages.2.attachment_url', null);
        $this->assertCount(1, Storage::allFiles());
        $this->postJson(self::PRO."/conversations/{$id}/close")->assertConflict();
        $this->getJson(self::PRO.'/conversations')->assertJsonCount(0, 'data');
        $this->getJson(self::PRO.'/conversations?status=closed')->assertJsonCount(1, 'data');

        $this->as($this->client);
        $this->say(self::CLIENT, $id, ['photo' => UploadedFile::fake()->image('o.jpg', 300, 300)])->assertConflict()->assertJsonPath('error', 'conversation_closed');
        $this->assertCount(1, Storage::allFiles()); // la photo refusée n'est pas gardée
        $this->as($this->member)->postJson(self::PRO."/conversations/{$id}/reopen")->assertOk()->assertJsonPath('data.status', 'open');
    }

    public function test_discussion_is_for_subscribers_and_stays_private(): void
    {
        $id = $this->ask()->json('data.id');
        $other = Client::create(['public_id' => 'RP-10002', 'phone' => '0700000002', 'nom' => 'B', 'prenoms' => 'B'])->refresh();
        $this->as($other)->getJson(self::CLIENT."/conversations/{$id}")->assertNotFound();
        $this->postJson(self::CLIENT.'/conversations', $this->question())->assertForbidden()->assertJsonPath('error', 'subscription_required');
        $this->as($this->pharmacy('OFF-0200', 5.40)->users()->sole())->getJson(self::PRO."/conversations/{$id}")->assertNotFound();
        $assistant = $this->pharmacy->users()->create(['name' => 'Yao', 'phone' => '0500000001', 'rights' => ['art']])->refresh();
        $this->as($assistant)->getJson(self::PRO."/conversations/{$id}")->assertForbidden();

        $this->travelTo('2027-01-05 10:00:00'); // abonnement terminé : lecture seule
        $this->as($this->client)->getJson(self::CLIENT."/conversations/{$id}")->assertOk();
        $this->say(self::CLIENT, $id, ['body' => 'x'])->assertForbidden();
        $this->assertSame(1, Conversation::sole()->messages()->count());
    }

    // --- Outils

    private function as(Client|PharmacyUser|Admin $account): static
    {
        Sanctum::actingAs($account);

        return $this;
    }

    private function ask(array $data = []): TestResponse
    {
        return $this->as($this->client)->postJson(self::CLIENT.'/conversations', $data + $this->question());
    }

    private function question(): array
    {
        return ['topic' => 'Interaction entre médicaments', 'product' => 'Doliprane', 'body' => 'Puis-je les associer ?', 'lat' => 5.34, 'lng' => -4.0];
    }

    private function say(string $base, int $id, array $message): TestResponse
    {
        return $this->postJson("{$base}/conversations/{$id}/messages", $message);
    }

    private function decide(int $id, string $decision, ?string $reason = null): TestResponse
    {
        return $this->as($this->admin)->postJson(self::ADMIN."/{$id}/decision", ['decision' => $decision, 'reason' => $reason, 'updated_at' => Article::find($id)->updated_at->toIso8601String()]);
    }

    private function article(array $data = []): array
    {
        return $data + ['type' => 'conseil', 'theme' => 'Médicaments', 'title' => 'Paracétamol', 'body' => self::BODY];
    }

    private function published(array $data = []): Article
    {
        Storage::put('articles/c.jpg', 'x');

        return $this->pharmacy->articles()->create($data + $this->article() + ['author' => 'Dr', 'cover_path' => 'articles/c.jpg', 'status' => 'published', 'published_at' => now()])->refresh();
    }

    private function pharmacy(string $code, float $lat, array $data = []): Pharmacy
    {
        $pharmacy = Pharmacy::create($data + ['code' => $code, 'name' => $code, 'commune' => 'Cocody', 'titulaire' => 'Dr', 'status' => 'active', 'lat' => $lat, 'lng' => -4.0])->refresh();
        $pharmacy->users()->create(['name' => "Dr {$code}", 'phone' => '01000'.substr($code, -4).'0', 'role' => 'titulaire', 'rights' => []]);

        return $pharmacy;
    }
}
