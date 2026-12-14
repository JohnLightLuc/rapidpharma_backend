<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Organisme;
use App\Models\Pharmacy;
use App\Models\PharmacyActivity;
use App\Models\PharmacyUser;
use App\Models\Product;
use App\Models\Search;
use App\Models\SearchCode;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Du code remis par une pharmacie à la réponse d'une autre. */
class SearchTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private Pharmacy $issuer;

    private Pharmacy $near;

    private Pharmacy $far;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake();
        $this->travelTo('2026-12-08 10:00:00');
        $this->client = $this->patient('0700000001', 'RP-10001', 250);
        $this->issuer = $this->pharmacy('OFF-0001', 5.3400);
        $this->near = $this->pharmacy('OFF-0002', 5.3500); // 1,1 km
        $this->far = $this->pharmacy('OFF-0003', 5.3850); // 5 km
    }

    // --- Codes

    public function test_counter_code_is_issued_and_checked(): void
    {
        $code = $this->as($this->issuer)->postJson('/api/v1/pharmacy/codes')->assertCreated()->assertJsonPath('data.state', 'unused')->assertJsonPath('data.channel', 'comptoir')->json('data.code');
        $this->assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{3} [A-HJ-NP-Z2-9]{3}$/', $code);

        $this->as($this->client)->postJson('/api/v1/client/codes/check', ['code' => strtolower(str_replace(' ', '', $code))])->assertOk()
            ->assertJsonPath('data.code', $code)->assertJsonPath('data.pharmacy.name', 'OFF-0001')->assertJsonPath('data.cost', 100)->assertJsonPath('data.wallet', 250)
            ->assertJsonPath('data.expires_at', '2026-12-09T10:00:00+00:00');
        $this->as($this->client)->postJson('/api/v1/client/codes/check', ['code' => 'ZZZ ZZZ'])->assertUnprocessable()->assertJsonPath('error', 'code_invalid');
        $this->travel(25)->hours();
        $this->as($this->client)->postJson('/api/v1/client/codes/check', ['code' => $code])->assertJsonPath('error', 'code_expired');
        $this->as($this->issuer)->getJson('/api/v1/pharmacy/codes')->assertJsonPath('data.0.state', 'expired')->assertJsonPath('data.0.issued_by', 'Dr OFF-0001');
    }

    public function test_counter_screen_shows_a_draft_and_issues_it_if_still_free(): void
    {
        $draft = $this->as($this->issuer)->getJson('/api/v1/pharmacy/codes/draft')->assertOk()->json('data.code');
        $this->assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{3} [A-HJ-NP-Z2-9]{3}$/', $draft);
        $this->assertSame(0, SearchCode::count()); // rien n'est réservé avant la remise

        $this->postJson('/api/v1/pharmacy/codes', ['code' => strtolower(str_replace(' ', '', $draft))])->assertCreated()->assertJsonPath('data.code', $draft);
        $again = $this->postJson('/api/v1/pharmacy/codes', ['code' => $draft])->assertCreated()->json('data.code'); // pris entre-temps : un autre est tiré
        $this->assertNotSame($draft, $again);
        $this->assertNotSame('AB1 0OI', $this->postJson('/api/v1/pharmacy/codes', ['code' => 'AB1 0OI'])->json('data.code')); // 0, O, 1 et I ne sont pas tirés
        $this->assertSame([$draft.' · au comptoir'], PharmacyActivity::orderBy('id')->limit(1)->pluck('details')->all());
    }

    public function test_code_is_sent_to_a_patient_who_is_the_only_one_able_to_use_it(): void
    {
        $this->as($this->issuer)->postJson('/api/v1/pharmacy/codes/lookup', ['client' => '+225 07 00 00 00 01'])->assertOk()->assertExactJson(['data' => ['id' => 'RP-10001', 'name' => 'Aya K.', 'phone' => '07 •• •• •• 01']]);
        $this->as($this->issuer)->postJson('/api/v1/pharmacy/codes/lookup', ['client' => '0700000099'])->assertNotFound()->assertJsonPath('error', 'client_not_found');
        $code = $this->as($this->issuer)->postJson('/api/v1/pharmacy/codes/send', ['client' => 'rp-10001'])->assertCreated()->assertJsonPath('data.channel', 'notification')->json('data.code');

        $list = $this->as($this->client)->getJson('/api/v1/client/notifications')->assertOk()->assertJsonPath('data.0.type', 'search.code')->assertJsonPath('data.0.code', $code)->assertJsonPath('unread_count', 1);
        $this->as($this->client)->postJson('/api/v1/client/notifications/read', ['id' => $list->json('data.0.id')])->assertNoContent();
        $this->as($this->client)->getJson('/api/v1/client/notifications')->assertJsonPath('unread_count', 0)->assertJsonPath('data.0.read', true);

        $other = $this->patient('0700000002', 'RP-10002');
        $this->as($other)->postJson('/api/v1/client/codes/check', ['code' => $code])->assertJsonPath('error', 'code_invalid');
        $this->client->update(['status' => 'suspended']);
        $this->as($this->issuer)->postJson('/api/v1/pharmacy/codes/send', ['client' => 'RP-10001'])->assertNotFound();
    }

    public function test_codes_and_requests_need_the_right_and_an_active_pharmacy(): void
    {
        $member = $this->issuer->users()->create(['name' => 'Yao', 'phone' => '0500000001', 'rights' => ['home']])->refresh();
        foreach (['codes' => 'codes', 'requests' => 'reply'] as $path => $right) {
            $this->as($member)->getJson("/api/v1/pharmacy/{$path}")->assertForbidden()->assertJsonPath('right', $right);
        }
        $this->issuer->update(['status' => 'suspended']);
        $this->as($this->issuer)->postJson('/api/v1/pharmacy/codes')->assertForbidden()->assertJsonPath('error', 'pharmacy_inactive');
        $this->assertDatabaseCount('search_codes', 0);
    }

    // --- Envoi

    public function test_search_is_paid_and_sent_to_available_pharmacies_in_the_area(): void
    {
        $this->pharmacy('OFF-0004', 5.3501, ['available' => false]);
        $this->pharmacy('OFF-0005', 5.3502, ['status' => 'suspended']);
        $this->launch()->assertCreated()->assertJsonPath('data.status', 'diffusing')->assertJsonPath('data.pharmacies_count', 1)->assertJsonPath('data.cost', 100)->assertJsonPath('data.closes_at', '2026-12-08T10:30:00+00:00');

        $this->assertSame([$this->near->id], Search::sole()->dispatches->pluck('pharmacy_id')->all());
        $this->assertSame(1.1, Search::sole()->dispatches[0]->distance_km);
        $this->assertSame(150, $this->client->fresh()->wallet);
        $this->assertDatabaseHas('wallet_transactions', ['client_id' => $this->client->id, 'type' => 'search', 'amount' => -100, 'reference' => Search::sole()->ref]);
        $this->as($this->issuer)->getJson('/api/v1/pharmacy/codes')->assertJsonPath('data.0.state', 'searching');
    }

    public function test_nothing_is_kept_or_charged_when_the_search_cannot_start(): void
    {
        $this->client->update(['wallet' => 99]);
        $this->launch(['mode' => 'ordonnance', 'photo' => UploadedFile::fake()->image('o.jpg', 300, 400)])->assertStatus(402)->assertJsonPath('error', 'wallet_insufficient')->assertJsonPath('wallet', 99);
        $this->client->update(['wallet' => 500]);
        $this->launch(['radius_km' => 0.5])->assertUnprocessable()->assertJsonPath('error', 'no_pharmacy');

        $this->assertSame([0, 0, 0], [Search::count(), count(Storage::allFiles()), $this->client->walletTransactions()->count()]);
        $this->assertSame(500, $this->client->fresh()->wallet);
        $this->assertNull(SearchCode::first()->client_id);
    }

    public function test_search_is_free_with_a_subscription_and_follows_the_settings(): void
    {
        Setting::create(['key' => 'search_price', 'value' => 150]);
        Setting::create(['key' => 'search_params', 'value' => ['radius_default' => 6, 'response_timeout' => 45]]);
        $this->launch()->assertCreated()->assertJsonPath('data.cost', 150)->assertJsonPath('data.pharmacies_count', 2)->assertJsonPath('data.closes_at', '2026-12-08T10:45:00+00:00');

        $this->client->subscriptions()->create(['plan' => 'mensuel', 'price' => 500, 'starts_at' => now(), 'ends_at' => now()->addMonth()]);
        $this->launch()->assertCreated()->assertJsonPath('data.cost', 0);
        $this->assertSame(100, $this->client->fresh()->wallet);
    }

    public function test_coverage_only_reaches_pharmacies_that_accept_it(): void
    {
        $mci = Organisme::create(['name' => 'MCI', 'type' => 'assurance']);
        $this->launch(['coverage' => 'assurance', 'organisme_id' => $mci->id])->assertJsonPath('error', 'no_pharmacy');
        $this->far->organismes()->attach($mci);
        $this->launch(['coverage' => 'bon', 'organisme_id' => $mci->id, 'voucher_number' => 'BPC-1', 'voucher_expires_on' => '2026-12-31', 'voucher_photo' => UploadedFile::fake()->image('b.png', 200, 200), 'radius_km' => 10])->assertCreated()->assertJsonPath('data.pharmacies_count', 1);

        $this->as($this->far)->getJson('/api/v1/pharmacy/requests')->assertJsonPath('data.0.coverage.organisme', 'MCI')->assertJsonPath('data.0.coverage.voucher_number', 'BPC-1');
        $this->launch(['coverage' => 'bon'])->assertJsonValidationErrors(['organisme_id', 'voucher_number']);
    }

    public function test_search_fields_are_validated(): void
    {
        $this->as($this->client)->postJson('/api/v1/client/searches', [])->assertJsonValidationErrors(['code', 'mode', 'lat', 'lng']);
        $this->launch(['products' => []])->assertJsonValidationErrors('products');
        $this->launch(['products' => [['n' => 'Coartem'], ['n' => ' COARTEM ']]])->assertJsonValidationErrors('products.0.n');
        $this->launch(['mode' => 'ordonnance'])->assertJsonValidationErrors('photo');
        $this->launch(['radius_km' => 11, 'lat' => 48])->assertJsonValidationErrors(['radius_km', 'lat']);
    }

    public function test_a_code_serves_one_running_search_at_a_time(): void
    {
        $code = $this->code();
        $ref = $this->launch([], $code)->assertCreated()->json('data.ref');
        $this->launch([], $code)->assertConflict()->assertJsonPath('error', 'search_running')->assertJsonPath('search', $ref);
        $other = $this->patient('0700000002', 'RP-10002', 500);
        $this->launch([], $code, $other)->assertJsonPath('error', 'code_invalid');
        $this->assertSame(150, $this->client->fresh()->wallet);
    }

    // --- Réponse

    public function test_pharmacy_answers_and_patient_sees_availability_without_prices(): void
    {
        $ref = $this->launch(['radius_km' => 6, 'products' => [['n' => 'Amoxicilline 500 mg'], ['n' => 'Paracétamol 1 g', 'q' => 2]]])->json('data.ref');
        $this->travel(48)->seconds();
        $id = $this->as($this->near)->getJson('/api/v1/pharmacy/requests')->assertOk()->assertJsonPath('pending_count', 1)->assertJsonPath('data.0.state', 'new')->json('data.0.id');
        $detail = $this->as($this->near)->getJson("/api/v1/pharmacy/requests/{$id}")->assertJsonPath('data.state', 'seen')->getContent();
        foreach (['Aya', '0700000001', 'RP-10001', '"lat"'] as $private) {
            $this->assertStringNotContainsString($private, $detail);
        }

        $this->answer($this->near, $id, [['n' => 'paracétamol 1 g', 'q' => 2, 'available' => true, 'unit_price' => 600]])->assertOk()
            ->assertJsonPath('data.response.kind', 'partial')->assertJsonPath('data.response.total', 1200)->assertJsonPath('data.response.answer_seconds', 48)->assertJsonPath('data.handled_by', 'Dr OFF-0002');
        $this->answer($this->near, $id, [])->assertConflict()->assertJsonPath('error', 'request_handled');
        $farId = $this->requestId($this->far);
        $this->answer($this->far, $farId, [['n' => 'Amoxicilline 500 mg', 'q' => 1, 'available' => true, 'unit_price' => 3200], ['n' => 'Paracétamol 1 g', 'q' => 2, 'available' => true, 'unit_price' => 500]])->assertJsonPath('data.response.kind', 'all');

        $show = $this->as($this->client)->getJson("/api/v1/client/searches/{$ref}")->assertOk()->assertJsonPath('data.status', 'answered')
            ->assertJsonPath('data.responses.0.pharmacy.code', 'OFF-0003') // tout disponible, même plus loin
            ->assertJsonPath('data.responses.1.lines', [['n' => 'Amoxicilline 500 mg', 'q' => 1, 'available' => false, 'equivalent' => null], ['n' => 'Paracétamol 1 g', 'q' => 2, 'available' => true, 'equivalent' => null]]);
        $this->assertStringNotContainsString('price', $show->getContent());
        $this->as($this->client)->getJson('/api/v1/client/notifications')->assertJsonPath('unread_count', 2)->assertJsonPath('data.0.search', $ref);
        $this->as($this->near)->getJson('/api/v1/pharmacy/requests?tab=answered')->assertJsonCount(1, 'data');
    }

    public function test_answer_lines_are_validated(): void
    {
        $this->launch();
        $id = $this->requestId($this->near);
        $line = ['n' => 'Coartem', 'q' => 1, 'available' => true];
        $this->answer($this->near, $id, [$line])->assertJsonValidationErrors('lines.0.unit_price');
        $this->answer($this->near, $id, [$line + ['unit_price' => 0]])->assertJsonValidationErrors('lines.0.unit_price');
        $this->answer($this->near, $id, [['n' => 'Autre', 'unit_price' => 100] + $line])->assertJsonValidationErrors('lines');
        $this->as($this->near)->postJson("/api/v1/pharmacy/requests/{$id}/answer", [])->assertJsonValidationErrors('lines');
        $this->assertDatabaseCount('search_responses', 0);
        $this->assertNull(SearchCode::sole()->used_at);

        $this->answer($this->far, $id, [])->assertNotFound(); // requête d'une autre pharmacie
        $this->answer($this->near, $id, [['available' => false, 'equivalent' => 'Riamet', 'unit_price' => 5] + $line])->assertOk()
            ->assertJsonPath('data.response.kind', 'none')->assertJsonPath('data.response.total', 0)->assertJsonPath('data.response.lines.0.unit_price', null)->assertJsonPath('data.response.lines.0.equivalent', 'Riamet');
    }

    public function test_prescription_is_visible_only_during_the_search_then_deleted(): void
    {
        $ref = $this->launch(['mode' => 'ordonnance', 'photo' => UploadedFile::fake()->image('o.jpg', 3000, 1500)])->json('data.ref');
        $path = Search::sole()->media_path;
        $this->assertSame([2000, 1000], array_slice(getimagesizefromstring(Storage::get($path)), 0, 2));
        $id = $this->requestId($this->near);
        $this->assertNotNull($this->as($this->near)->getJson("/api/v1/pharmacy/requests/{$id}")->json('data.photo_url'));
        $this->answer($this->near, $id, [['n' => 'Amoxicilline', 'q' => 1, 'available' => true, 'unit_price' => 3200]])->assertJsonPath('data.response.kind', 'all');

        $this->travel(30)->minutes();
        $this->as($this->near)->getJson("/api/v1/pharmacy/requests/{$id}")->assertJsonPath('data.photo_url', null);
        $this->artisan('searches:close');
        Storage::assertMissing($path);
        $this->assertNotNull(Search::sole()->media_purged_at);
        $this->as($this->client)->getJson("/api/v1/client/searches/{$ref}")->assertJsonPath('data.status', 'answered')->assertJsonPath('data.ended_at', '2026-12-08T10:30:00+00:00');
        $this->assertSame(150, $this->client->fresh()->wallet); // une pharmacie a répondu : pas de recrédit
    }

    // --- Fin

    public function test_unanswered_search_is_recredited_once_and_can_be_relaunched_wider(): void
    {
        $ref = $this->launch(['mode' => 'ordonnance', 'photo' => UploadedFile::fake()->image('o.jpg', 300, 400)])->json('data.ref');
        $this->as($this->client)->postJson("/api/v1/client/searches/{$ref}/relaunch")->assertConflict(); // encore en cours
        $id = $this->requestId($this->near);
        $this->travel(30)->minutes();
        $this->answer($this->near, $id, [])->assertConflict()->assertJsonPath('error', 'request_closed');
        $this->artisan('searches:close');
        $this->artisan('searches:close');
        $this->as($this->client)->getJson("/api/v1/client/searches/{$ref}")->assertJsonPath('data.status', 'recredited')->assertJsonPath('data.can_relaunch', true);
        $this->assertSame(250, $this->client->fresh()->wallet);
        $this->assertSame([-100, 100], $this->client->walletTransactions()->orderBy('id')->pluck('amount')->all());
        $this->assertSame(1, $this->near->fresh()->unanswered_streak);

        $path = Search::sole()->media_path;
        $this->as($this->client)->postJson("/api/v1/client/searches/{$ref}/relaunch", ['radius_km' => 6])->assertCreated()->assertJsonPath('data.pharmacies_count', 2)->assertJsonPath('data.mode', 'ordonnance');
        $this->assertSame([null, $path], Search::orderBy('id')->pluck('media_path')->all());
        Storage::assertExists($path);
        $this->assertSame(150, $this->client->fresh()->wallet);

        $this->answer($this->far, $this->requestId($this->far), [])->assertOk();
        $this->as($this->client)->postJson("/api/v1/client/searches/{$ref}/relaunch")->assertUnprocessable()->assertJsonPath('error', 'code_used');
    }

    public function test_files_kept_for_a_relaunch_are_deleted_when_the_code_expires(): void
    {
        $this->launch(['mode' => 'photo', 'photo' => UploadedFile::fake()->image('o.jpg', 300, 400)]);
        $this->travel(31)->minutes();
        $this->artisan('searches:close');
        $this->assertCount(1, Storage::allFiles());
        $this->travel(24)->hours();
        $this->artisan('searches:close');
        $this->assertCount(0, Storage::allFiles());
    }

    public function test_patient_stops_a_search_without_refund_or_penalty(): void
    {
        $ref = $this->launch()->json('data.ref');
        $url = "/api/v1/client/searches/{$ref}/stop";
        $this->as($this->client)->postJson($url)->assertJsonValidationErrors('reason');
        $this->as($this->client)->postJson($url, ['reason' => 'erreur'])->assertOk()->assertJsonPath('data.status', 'stopped');
        $this->as($this->client)->postJson($url, ['reason' => 'erreur'])->assertConflict()->assertJsonPath('error', 'search_ended');
        $this->assertSame([150, 0], [$this->client->fresh()->wallet, $this->near->fresh()->unanswered_streak]);
        $this->as($this->near)->getJson('/api/v1/pharmacy/requests')->assertJsonCount(0, 'data');
        $this->as($this->near)->getJson('/api/v1/pharmacy/requests?tab=ended')->assertJsonPath('data.0.state', 'expired')->assertJsonPath('data.0.search_status', 'stopped');
    }

    public function test_ignoring_counts_and_answering_resets_the_streak(): void
    {
        $this->near->update(['unanswered_streak' => 3]);
        $this->launch();
        $id = $this->requestId($this->near);
        $this->as($this->near)->postJson("/api/v1/pharmacy/requests/{$id}/ignore")->assertOk()->assertJsonPath('data.state', 'ignored');
        $this->as($this->near)->postJson("/api/v1/pharmacy/requests/{$id}/ignore")->assertConflict();
        $this->assertSame(4, $this->near->fresh()->unanswered_streak);
        $this->travel(31)->minutes();
        $this->artisan('searches:close');
        $this->assertSame(4, $this->near->fresh()->unanswered_streak); // pas comptée deux fois

        $this->launch();
        $this->answer($this->near, $this->requestId($this->near), []);
        $this->assertSame(0, $this->near->fresh()->unanswered_streak);
    }

    public function test_tabs_feedback_and_privacy_of_searches(): void
    {
        $ref = $this->launch()->json('data.ref');
        $count = fn (string $tab) => count($this->as($this->client)->getJson("/api/v1/client/searches?tab={$tab}")->assertOk()->json('data'));
        $this->assertSame([1, 0, 0], array_map($count, ['waiting', 'answered', 'ended']));
        $this->as($this->client)->postJson("/api/v1/client/searches/{$ref}/feedback", ['found' => true])->assertConflict();
        $this->answer($this->near, $this->requestId($this->near), []);
        $this->assertSame([0, 1, 0], array_map($count, ['waiting', 'answered', 'ended']));
        $this->travel(31)->minutes(); // sans la tâche planifiée : clôture à la lecture
        $this->assertSame([0, 0, 1], array_map($count, ['waiting', 'answered', 'ended']));
        $this->as($this->client)->postJson("/api/v1/client/searches/{$ref}/feedback", ['found' => true])->assertOk()->assertJsonPath('data.products_found', true);

        $this->as($this->patient('0700000002', 'RP-10002'))->getJson("/api/v1/client/searches/{$ref}")->assertNotFound();
    }

    public function test_product_suggestions(): void
    {
        Product::create(['name' => 'Amoxicilline 500 mg']);
        Product::create(['name' => 'Amoxicilline retirée', 'active' => false]);
        $this->as($this->client)->getJson('/api/v1/client/products?q=moxi')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Amoxicilline 500 mg');
        $this->as($this->client)->getJson('/api/v1/client/products?q=%25%25')->assertJsonCount(0, 'data');
        $this->as($this->client)->getJson('/api/v1/client/products?q=a')->assertJsonValidationErrors('q');
    }

    // --- Outils

    private function code(): string
    {
        return $this->as($this->issuer)->postJson('/api/v1/pharmacy/codes')->assertCreated()->json('data.code');
    }

    private function launch(array $data = [], ?string $code = null, ?Client $client = null): TestResponse
    {
        $code ??= $this->code();

        return $this->as($client ?? $this->client)->post('/api/v1/client/searches', $data + ['code' => $code, 'mode' => 'liste', 'products' => [['n' => 'Coartem']], 'lat' => 5.34, 'lng' => -4.0, 'zone_label' => 'Ma position']);
    }

    private function requestId(Pharmacy $pharmacy): int
    {
        return $pharmacy->dispatches()->latest('id')->firstOrFail()->id;
    }

    private function answer(Pharmacy $pharmacy, int $id, array $lines): TestResponse
    {
        return $this->as($pharmacy)->postJson("/api/v1/pharmacy/requests/{$id}/answer", ['lines' => $lines]);
    }

    private function patient(string $phone, string $id, int $wallet = 0): Client
    {
        return Client::create(['public_id' => $id, 'phone' => $phone, 'nom' => 'kouassi', 'prenoms' => 'Aya', 'wallet' => $wallet])->refresh();
    }

    private function pharmacy(string $code, float $lat, array $data = []): Pharmacy
    {
        $pharmacy = Pharmacy::create($data + ['code' => $code, 'name' => $code, 'commune' => 'Cocody', 'titulaire' => 'Dr', 'status' => 'active', 'lat' => $lat, 'lng' => -4.0])->refresh();
        $pharmacy->users()->create(['name' => "Dr {$code}", 'phone' => '01000'.substr($code, -4).'0', 'role' => 'titulaire', 'rights' => []]);

        return $pharmacy;
    }

    /** Une pharmacie agit par son titulaire. */
    private function as(Client|Pharmacy|PharmacyUser $account): static
    {
        $this->app['auth']->forgetGuards();
        $account = $account instanceof Pharmacy ? $account->titulaireAccount()->sole() : $account;

        return $this->withToken($account->createToken('mobile')->plainTextToken);
    }
}
