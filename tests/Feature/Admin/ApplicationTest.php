<?php

namespace Tests\Feature\Admin;

use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\Pharmacy;
use App\Sms\SmsSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\FakeSms;
use Tests\TestCase;

class ApplicationTest extends TestCase
{
    use RefreshDatabase;

    private FakeSms $sms;

    private Admin $admin;

    private Pharmacy $pharmacy;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake();
        $this->app->instance(SmsSender::class, $this->sms = new FakeSms);
        $this->admin = Admin::create(['name' => 'Fanta', 'email' => 'fanta@example.test', 'role' => 'ref', 'status' => 'active'])->refresh();
        Sanctum::actingAs($this->admin);
        $this->pharmacy = $this->application('OFF-0187');
    }

    public function test_applications_are_listed_by_status_and_searched(): void
    {
        $this->application('OFF-0200');
        $this->application('OFF-0300', 'more');
        $this->getJson('/api/v1/admin/applications')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.code', 'OFF-0187')->assertJsonMissingPath('data.0.documents')
            ->assertJsonPath('counts', ['pending' => 2, 'more' => 1, 'rejected' => 0, 'active' => 0]);
        $this->getJson('/api/v1/admin/applications?status=more')->assertJsonPath('data.0.code', 'OFF-0300');
        $this->getJson('/api/v1/admin/applications?q=0200')->assertJsonCount(1, 'data');
    }

    public function test_detail_gives_documents_contact_and_possible_duplicates(): void
    {
        $this->application('OFF-0200');
        $this->getJson('/api/v1/admin/applications/OFF-0187')->assertOk()
            ->assertJsonPath('data.titulaire_phone', $this->pharmacy->titulaireAccount->phone)
            ->assertJsonPath('data.same_agrement', [['code' => 'OFF-0200', 'name' => 'Pharmacie', 'status' => 'pending']])
            ->assertJsonCount(3, 'data.documents')->assertJsonStructure(['data' => ['documents' => [['type', 'check', 'url']]]]);
        $this->getJson('/api/v1/admin/applications/OFF-9999')->assertNotFound()->assertJsonPath('message', 'Élément introuvable.');
    }

    public function test_approval_requires_every_document_to_be_checked(): void
    {
        $this->check('autorisation', 'ok')->assertOk();
        $this->check('carte_ordre', 'ok');
        $this->decide('approve')->assertUnprocessable()->assertJsonPath('error', 'documents_not_checked')->assertJsonPath('documents', ['facade']);
        $this->check('facade', 'ok');
        $this->decide('approve')->assertOk()->assertJsonPath('data.status', 'active')->assertJsonPath('notified', true);

        $this->assertNotNull($this->pharmacy->fresh()->validated_at);
        $this->assertStringContainsString('validée', $this->sms->sent[0][1]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'Dossier validé', 'target' => 'OFF-0187', 'admin_id' => $this->admin->id]);
        $this->decide('reject', 'Erreur')->assertConflict()->assertJsonPath('error', 'application_changed');
    }

    public function test_application_without_documents_cannot_be_approved(): void
    {
        $this->pharmacy->documents()->delete();
        $this->decide('approve')->assertUnprocessable()->assertJsonCount(3, 'documents');
    }

    public function test_complement_and_refusal_need_a_reason_visible_to_the_pharmacy(): void
    {
        $this->decide('more')->assertJsonValidationErrors('reason');
        $this->decide('reject')->assertJsonValidationErrors('reason');
        $this->decide('more', 'Façade floue')->assertOk()->assertJsonPath('data.status', 'more');
        $this->check('facade', 'ok')->assertConflict(); // en attente de la pharmacie

        $this->decide('reject', 'Autorisation expirée')->assertOk()->assertJsonPath('data.review_note', 'Autorisation expirée');
        $this->decide('approve')->assertConflict();
        $this->decide('more', 'Refus par erreur')->assertOk();
        Sanctum::actingAs($this->pharmacy->titulaireAccount);
        $this->getJson('/api/v1/pharmacy/application')->assertJsonPath('data.review_note', 'Refus par erreur');
    }

    public function test_two_pharmacies_cannot_be_validated_with_the_same_authorization(): void
    {
        $this->application('OFF-0200', 'active');
        $this->pharmacy->documents()->update(['check' => 'ok']);
        $this->decide('approve')->assertConflict()->assertJsonPath('error', 'agrement_taken');
        $this->assertSame('pending', $this->pharmacy->fresh()->status);
    }

    public function test_decision_is_kept_when_the_sms_fails(): void
    {
        $this->sms->down = true;
        $this->decide('more', 'Façade floue')->assertOk()->assertJsonPath('notified', false);
        $this->assertSame('more', $this->pharmacy->fresh()->status);
    }

    public function test_a_missing_piece_is_requested_with_a_reason_and_blocks_approval(): void
    {
        $this->check('rccm', 'ok')->assertNotFound()->assertJsonPath('error', 'document_missing');
        $this->putJson('/api/v1/admin/applications/OFF-0187/documents/inconnu', ['check' => 'ok'])->assertNotFound();
        $this->putJson('/api/v1/admin/applications/OFF-0187/documents/rccm', ['check' => 'ko', 'note' => 'Envoyez un extrait de moins de 3 mois.'])->assertOk()
            ->assertJsonPath('data.documents.2', ['type' => 'rccm', 'check' => 'ko', 'note' => 'Envoyez un extrait de moins de 3 mois.', 'url' => null, 'name' => null, 'size' => null, 'uploaded_at' => null]);
        foreach (['autorisation', 'carte_ordre', 'facade'] as $type) {
            $this->check($type, 'ok')->assertOk();
        }
        $this->decide('approve')->assertUnprocessable()->assertJsonPath('documents', ['rccm']);

        $this->decide('more', 'RCCM manquant')->assertOk();
        $this->assertSame(['Pièce demandée', 'Pièce vérifiée', 'Pièce vérifiée', 'Pièce vérifiée', 'Complément demandé'], AuditLog::orderBy('id')->pluck('action')->all());
    }

    public function test_official_list_is_imported_and_matched_by_authorisation_number(): void
    {
        $this->getJson('/api/v1/admin/applications/OFF-0187')->assertJsonPath('data.official', null)->assertJsonPath('data.official_list_size', 0);
        $this->postJson('/api/v1/admin/official-pharmacies', ['rows' => [['agrement' => ' a-1 ', 'name' => 'Pharmacie  Officielle', 'commune' => 'Cocody'], ['agrement' => 'B-2', 'name' => 'Autre']]])
            ->assertOk()->assertJsonPath('data.count', 2);
        $this->getJson('/api/v1/admin/applications/OFF-0187')->assertJsonPath('data.official.name', 'Pharmacie Officielle')->assertJsonPath('data.official_list_size', 2);

        $this->postJson('/api/v1/admin/official-pharmacies', ['rows' => [['agrement' => 'C-3', 'name' => 'Seule']]])->assertJsonPath('data.count', 1); // remplace la liste
        $this->postJson('/api/v1/admin/official-pharmacies', ['rows' => [['agrement' => 'C-3']]])->assertJsonValidationErrors('rows.0.name');
        $this->admin->update(['role' => 'lecture']);
        $this->postJson('/api/v1/admin/official-pharmacies', ['rows' => [['agrement' => 'C-3', 'name' => 'x']]])->assertForbidden();
    }

    public function test_read_only_role_cannot_decide(): void
    {
        $this->admin->update(['role' => 'lecture']);
        $this->getJson('/api/v1/admin/applications/OFF-0187')->assertOk();
        $this->check('facade', 'ok')->assertForbidden();
        $this->decide('approve')->assertForbidden();
    }

    private function check(string $type, string $check): TestResponse
    {
        return $this->putJson("/api/v1/admin/applications/OFF-0187/documents/{$type}", ['check' => $check]);
    }

    private function decide(string $decision, ?string $reason = null): TestResponse
    {
        return $this->postJson('/api/v1/admin/applications/OFF-0187/decision', compact('decision', 'reason'));
    }

    private function application(string $code, string $status = 'pending'): Pharmacy
    {
        $pharmacy = Pharmacy::create(['code' => $code, 'name' => 'Pharmacie', 'agrement' => 'A-1', 'commune' => 'Cocody', 'titulaire' => 'Dr Koné', 'status' => $status])->refresh();
        $pharmacy->users()->create(['name' => 'Dr Koné', 'phone' => '070000'.substr($code, -4), 'role' => 'titulaire', 'rights' => []]);
        foreach (['autorisation', 'carte_ordre', 'facade'] as $type) {
            $pharmacy->documents()->create(['type' => $type, 'path' => "kyc/{$code}-{$type}"]);
        }

        return $pharmacy;
    }
}
