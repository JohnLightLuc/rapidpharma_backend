<?php

namespace Tests\Feature\Client;

use App\Models\Client;
use App\Models\ClientDataExport;
use App\Models\Conversation;
use App\Models\Pharmacy;
use App\Models\Search;
use App\Models\SearchCode;
use App\Services\ClientDataService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;
use ZipArchive;

/** Écran « Mes données » : résumé, export et suppression du compte. */
class DataTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/client/me';

    private Client $client;

    private Pharmacy $pharmacy;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake();
        $this->travelTo('2026-12-08 10:00:00');
        $this->client = Client::create(['public_id' => 'RP-10001', 'phone' => '0700000001', 'nom' => 'Kouassi', 'prenoms' => 'Aya', 'email' => 'aya@example.com', 'wallet' => 700])->refresh();
        $this->pharmacy = Pharmacy::create(['code' => 'OFF-0001', 'name' => 'Pharmacie du Lac', 'commune' => 'Cocody', 'titulaire' => 'Dr', 'status' => 'active', 'lat' => 5.35, 'lng' => -4.0])->refresh();
        Sanctum::actingAs($this->client);
    }

    public function test_summary_counts_what_the_patient_has_entrusted(): void
    {
        $this->fill($this->client);
        $this->fill($this->other());

        $this->getJson(self::URL.'/data')->assertOk()
            ->assertJsonPath('data.profile', ['nom', 'telephone', 'email', 'photo'])
            ->assertJsonPath('data.searches', 1)
            ->assertJsonPath('data.reservations', 1)
            ->assertJsonPath('data.conversations', 1)
            ->assertJsonPath('data.medications', 1)
            ->assertJsonPath('data.appointments', 1)
            ->assertJsonPath('data.cabinet', 1)
            ->assertJsonPath('data.wallet', 700)
            ->assertJsonPath('data.export', null);
    }

    public function test_export_is_prepared_once_then_downloaded(): void
    {
        $this->fill($this->client);
        $this->fill($this->other());

        $id = $this->postJson(self::URL.'/data/exports')->assertAccepted()->assertJsonPath('data.status', 'pending')->json('data.id');
        $this->postJson(self::URL.'/data/exports')->assertOk()->assertJsonPath('data.id', $id); // déjà demandé
        $this->get(self::URL."/data/exports/{$id}")->assertConflict()->assertJsonPath('error', 'export_not_ready');

        $this->artisan('data:exports')->assertSuccessful();
        $this->getJson(self::URL.'/data')->assertJsonPath('data.export.status', 'ready')->assertJsonPath('data.export.expires_at', '2026-12-15T10:00:00+00:00');
        $this->assertSame('data.export_ready', $this->client->notifications()->sole()->type);
        $this->postJson(self::URL.'/data/exports')->assertOk()->assertJsonPath('data.id', $id); // un par jour

        $response = $this->get(self::URL."/data/exports/{$id}")->assertOk()->assertDownload('rapidpharma-RP-10001.zip');
        $data = $this->unzip($response->streamedContent(), $files);

        $this->assertSame('Aya', $data['profil']['prenoms']);
        $this->assertSame('fichiers/profil.jpg', $data['profil']['photo']);
        $this->assertSame(['RQ-1'], array_column($data['recherches'], 'ref'));
        $this->assertSame('Pharmacie du Lac', $data['recherches'][0]['reponses'][0]['pharmacie']);
        $this->assertSame('Amoxicilline', $data['traitements'][0]['name']);
        $this->assertSame('taken', $data['traitements'][0]['prises'][0]['status']);
        $this->assertSame(['Bonjour', 'Pris en charge'], array_column($data['support'][0]['messages'], 'body')); // sans la note interne
        $this->assertArrayNotHasKey('client_id', $data['reservations'][0]);
        $this->assertArrayNotHasKey('provider_ref', $data['paiements'][0]);
        $this->assertContains('fichiers/traitement-'.$this->client->medications()->value('id').'.jpg', $files);
        $this->assertCount(3, array_filter($files, fn ($file) => str_starts_with($file, 'fichiers/')));

        $this->actingAs($this->other())->get(self::URL."/data/exports/{$id}")->assertNotFound();
    }

    public function test_export_includes_a_review_without_pharmacy(): void
    {
        $this->fill($this->client);
        $this->client->reservations()->delete(); // recherche terminée sans réservation : l'avis ne désigne aucune pharmacie
        $this->postJson('/api/v1/client/searches/RQ-1/review', ['rating' => 4])->assertCreated();
        $this->assertNull($this->client->reviews()->sole()->pharmacy_id);

        $id = $this->postJson(self::URL.'/data/exports')->assertAccepted()->json('data.id');
        $this->artisan('data:exports')->assertSuccessful();
        $this->getJson(self::URL.'/data')->assertJsonPath('data.export.status', 'ready');

        $data = $this->unzip($this->get(self::URL."/data/exports/{$id}")->assertOk()->streamedContent(), $files);
        $this->assertNull($data['avis'][0]['pharmacie']);
        $this->assertSame(4, $data['avis'][0]['rating']);
    }

    public function test_expired_or_failed_exports_can_be_requested_again(): void
    {
        $id = $this->postJson(self::URL.'/data/exports')->json('data.id');
        $this->artisan('data:exports');
        $path = ClientDataExport::find($id)->path;
        Storage::assertExists($path);

        $this->travelTo('2026-12-15 10:01:00');
        $this->get(self::URL."/data/exports/{$id}")->assertStatus(410)->assertJsonPath('error', 'export_expired');
        $this->artisan('data:exports');
        Storage::assertMissing($path);
        $this->assertDatabaseMissing('client_data_exports', ['id' => $id]);

        ClientDataExport::create(['client_id' => $this->client->id, 'status' => 'failed']);
        $this->postJson(self::URL.'/data/exports')->assertAccepted();
    }

    public function test_deleting_the_account_erases_health_and_files_and_anonymizes_the_rest(): void
    {
        $this->fill($this->client);
        $other = $this->other();
        $this->fill($other);
        $this->postJson(self::URL.'/data/exports');
        $this->artisan('data:exports');
        $files = Storage::allFiles();
        $token = $this->client->createToken('mobile')->plainTextToken;
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->deleteJson(self::URL)->assertNoContent();

        $client = $this->client->fresh();
        $this->assertNotNull($client->anonymized_at);
        $this->assertSame(['supprime-'.$client->id, 'Compte', 'supprimé', null, null, 700], [$client->phone, $client->prenoms, $client->nom, $client->email, $client->avatar_path, $client->wallet]);
        $this->assertSame('Compte supprimé', $client->maskedPhone());
        foreach (['medications', 'appointments', 'cabinetItems', 'addresses', 'conversations', 'dataExports', 'notifications', 'tokens', 'organismes'] as $relation) {
            $this->assertSame(0, $client->{$relation}()->count(), $relation);
        }
        $this->assertDatabaseCount('medication_intakes', 1); // celle de l'autre patient
        $this->assertDatabaseCount('conversation_messages', 1);

        // L'historique reste, sans ce qui désigne la personne.
        $search = $client->searches()->sole();
        $this->assertSame([5.35, -4.01, null, null], [(float) $search->lat, (float) $search->lng, $search->zone_label, $search->media_path]);
        $this->assertNull($client->payments()->sole()->phone);
        $this->assertSame('cancelled', $client->subscriptions()->sole()->status);
        $this->assertSame(1, $client->reservations()->count());
        $ticket = $client->tickets()->sole();
        $this->assertSame(['closed', 'Le patient a supprimé son compte.'], [$ticket->status, $ticket->messages()->latest('id')->value('body')]);

        // Fichiers du patient supprimés, ceux de l'autre gardés.
        $left = Storage::allFiles();
        $this->assertSame(array_values(array_filter($files, fn ($file) => str_ends_with($file, "-{$other->id}.jpg"))), $left);
        $this->assertCount(4, $left);

        // Le numéro peut servir à un nouveau compte.
        $this->assertNotNull(Client::register('0700000001', ['nom' => 'Kouassi', 'prenoms' => 'Aya']));
        $this->app['auth']->forgetGuards();
        $this->getJson(self::URL)->assertUnauthorized();
    }

    public function test_deletion_waits_for_a_running_search_or_reservation(): void
    {
        $this->fill($this->client);
        $search = $this->client->searches()->sole();
        $search->update(['ended_at' => null]);
        $this->deleteJson(self::URL)->assertConflict()->assertJsonPath('error', 'search_running');

        $search->update(['ended_at' => now()]);
        $this->client->reservations()->update(['status' => 'to_pickup']);
        $this->deleteJson(self::URL)->assertConflict()->assertJsonPath('error', 'reservation_running');
        $this->assertNull($this->client->fresh()->anonymized_at);
        $this->assertSame(1, $this->client->medications()->count());
    }

    public function test_export_prepared_during_deletion_is_dropped(): void
    {
        $this->postJson(self::URL.'/data/exports');
        $export = ClientDataExport::sole();
        $this->deleteJson(self::URL)->assertNoContent();

        app(ClientDataService::class)->build($export); // demande effacée, compte anonyme
        $this->assertSame([], Storage::allFiles());
    }

    /** Un peu de tout : profil, recherche terminée, réservation retirée, paiement, discussion, santé, ticket. */
    private function fill(Client $client): void
    {
        $tag = "-{$client->id}";
        Storage::put($avatar = "avatars/a{$tag}.jpg", 'x');
        Storage::put($photo = "health/m{$tag}.jpg", 'x');
        Storage::put($order = "searches/o{$tag}.jpg", 'x');
        Storage::put($attachment = "conversations/c{$tag}.jpg", 'x');
        $client->update(['avatar_path' => $avatar]);
        $client->addresses()->create(['type' => 'domicile', 'line' => 'Rue 12', 'commune' => 'Cocody']);
        $client->subscriptions()->create(['plan' => 'annuel', 'price' => 4000, 'starts_at' => '2026-12-01', 'ends_at' => '2027-11-30']);
        $payment = $client->payments()->create(['ref' => "PAY{$tag}", 'purpose' => 'reservation_fee', 'method' => 'wave', 'amount' => 100, 'status' => 'success', 'phone' => $client->phone, 'provider_ref' => "W{$tag}"]);

        $code = SearchCode::create(['code' => 'K7P 4'.$client->id, 'pharmacy_id' => $this->pharmacy->id, 'channel' => 'comptoir', 'client_id' => $client->id, 'issued_at' => now(), 'expires_at' => now()->addDay(), 'used_at' => now()]);
        $search = Search::create(['search_code_id' => $code->id, 'ref' => $client->is($this->client) ? 'RQ-1' : 'RQ-2', 'client_id' => $client->id, 'mode' => 'ordonnance', 'media_path' => $order, 'products' => [], 'lat' => 5.3456, 'lng' => -4.0123, 'radius_km' => 3, 'zone_label' => 'Maison', 'cost' => 0, 'status' => 'reserved', 'closes_at' => now(), 'ended_at' => now()]);
        $response = $search->responses()->create(['pharmacy_id' => $this->pharmacy->id, 'kind' => 'all', 'total' => 3000, 'answer_seconds' => 60, 'lines' => []]);
        $client->reservations()->create(['search_id' => $search->id, 'search_response_id' => $response->id, 'pharmacy_id' => $this->pharmacy->id, 'pickup_code' => 'P'.$client->id, 'fee' => 100, 'fee_pharmacy' => 50, 'fee_platform' => 50, 'total_counter' => 3000, 'paid_at' => now(), 'expires_at' => now(), 'status' => 'picked', 'payment_id' => $payment->id]);

        $conversation = Conversation::create(['pharmacy_id' => $this->pharmacy->id, 'client_id' => $client->id]);
        $conversation->messages()->create(['from' => 'client', 'body' => 'Bonjour', 'attachment_path' => $attachment, 'attachment_kind' => 'photo']);

        $medication = $client->medications()->create(['name' => 'Amoxicilline', 'form' => 'comprimé', 'frequency' => 'daily', 'times' => ['08:00'], 'starts_on' => '2026-12-01', 'photo_path' => $photo]);
        $medication->intakes()->create(['scheduled_at' => now(), 'status' => 'taken']);
        $client->appointments()->create(['type' => 'consultation', 'reason' => 'Contrôle', 'scheduled_at' => now()->addDay()]);
        $client->cabinetItems()->create(['name' => 'Doliprane', 'form' => 'comprimé']);

        $ticket = $client->tickets()->create(['ref' => "TK{$tag}", 'subject' => 'Question', 'category' => 'autre']);
        $ticket->messages()->createMany([['kind' => 'requester', 'body' => 'Bonjour'], ['kind' => 'note', 'body' => 'Note interne'], ['kind' => 'admin', 'body' => 'Pris en charge']]);
    }

    private function other(): Client
    {
        return Client::firstOrCreate(['public_id' => 'RP-10002'], ['phone' => '0700000002', 'nom' => 'Yao', 'prenoms' => 'Koffi'])->refresh();
    }

    /** @return array<string, mixed> */
    private function unzip(string $content, ?array &$files): array
    {
        $path = tempnam(sys_get_temp_dir(), 'rp-test');
        file_put_contents($path, $content);
        $zip = new ZipArchive;
        $zip->open($path);
        $files = array_map(fn (int $i) => $zip->getNameIndex($i), range(0, $zip->numFiles - 1));
        $data = json_decode($zip->getFromName('donnees.json'), true, flags: JSON_THROW_ON_ERROR);
        $zip->close();
        unlink($path);

        return $data;
    }
}
