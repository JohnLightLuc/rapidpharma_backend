<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\ContactMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Messages du formulaire de la landing page, traités dans le back office. */
class ContactMessageTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = '/api/v1/admin/contact-messages';

    private array $message = ['name' => 'Aya Kouassi', 'contact' => '0700000001', 'profile' => 'pharmacie', 'message' => 'Je voudrais inscrire ma pharmacie à Bouaké.'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-12 10:00:00');
        config(['rapidpharma.landing_key' => 'cle-landing']);
    }

    public function test_seule_la_landing_page_depose_des_messages(): void
    {
        $this->postJson('/api/v1/public/contact', $this->message)->assertForbidden()->assertJsonPath('error', 'landing_key');
        $this->postJson('/api/v1/public/contact', $this->message, ['X-Landing-Key' => 'autre'])->assertForbidden();
        config(['rapidpharma.landing_key' => null]);
        $this->postJson('/api/v1/public/contact', $this->message, ['X-Landing-Key' => ''])->assertForbidden();
        config(['rapidpharma.landing_key' => 'cle-landing']);

        $ref = $this->deposit()->assertCreated()->json('data.ref');
        $this->assertMatchesRegularExpression('/^CT-2612-\d{5}$/', $ref);
        $this->assertSame(['status' => 'new', 'profile' => 'pharmacie'], ContactMessage::sole()->only('status', 'profile'));
        $this->deposit(['profile' => 'Pharmacie', 'message' => 'court'])->assertJsonValidationErrors(['profile', 'message']);
    }

    public function test_le_support_prend_en_charge_et_traite_un_message(): void
    {
        $ref = $this->deposit()->json('data.ref');
        $this->deposit(['name' => 'Moussa', 'contact' => 'moussa@example.test', 'profile' => 'patient', 'message' => 'Comment marche le code de recherche ?']);
        $support = Admin::create(['name' => 'Fanta', 'email' => 'f@example.test', 'role' => 'support', 'status' => 'active'])->refresh();
        Sanctum::actingAs($support);

        $this->getJson(self::ADMIN)->assertOk()
            ->assertJsonPath('data.*.name', ['Aya Kouassi', 'Moussa'])
            ->assertJsonPath('data.1.contact_type', 'email')
            ->assertJsonPath('counts', ['new' => 2, 'in_progress' => 0, 'unassigned' => 2]);
        $this->getJson(self::ADMIN.'?profile=patient&q=code')->assertJsonPath('data.*.name', ['Moussa']);
        $this->getJson(self::ADMIN.'/options')->assertJsonPath('data.assignees.0.name', 'Fanta');

        $this->postJson(self::ADMIN."/{$ref}/take")->assertOk()->assertJsonPath('data.status', 'in_progress')->assertJsonPath('data.assignee.name', 'Fanta');
        $this->getJson(self::ADMIN.'?mine=1')->assertJsonPath('data.*.ref', [$ref]);
        $this->patchJson(self::ADMIN."/{$ref}", ['status' => 'done', 'note' => 'Rappelée, dossier envoyé.'])->assertOk()
            ->assertJsonPath('data.status', 'done')->assertJsonPath('data.handled_at', '2026-12-12T10:00:00+00:00')->assertJsonPath('data.note', 'Rappelée, dossier envoyé.');
        $this->getJson(self::ADMIN)->assertJsonCount(1, 'data');
        $this->getJson(self::ADMIN.'?status=done')->assertJsonPath('data.*.ref', [$ref]);
        $this->patchJson(self::ADMIN."/{$ref}", ['status' => 'in_progress'])->assertJsonPath('data.handled_at', null);
        $this->assertSame(['Message du site modifié'], AuditLog::distinct()->pluck('action')->all());
        $this->getJson('/api/v1/admin/dashboard')->assertJsonPath('data.alerts.1', ['key' => 'contact_messages', 'label' => 'Messages du site non traités', 'count' => 1, 'hint' => null]);
    }

    public function test_lecture_seule_ou_sans_acces(): void
    {
        $ref = $this->deposit()->json('data.ref');
        Sanctum::actingAs(Admin::create(['name' => 'Lecteur', 'email' => 'l@example.test', 'role' => 'lecture', 'status' => 'active'])->refresh());
        $this->getJson(self::ADMIN."/{$ref}")->assertOk()->assertJsonPath('data.message', $this->message['message']);
        $this->patchJson(self::ADMIN."/{$ref}", ['status' => 'done'])->assertForbidden();

        Sanctum::actingAs(Admin::create(['name' => 'Tech', 'email' => 't@example.test', 'role' => 'tech', 'status' => 'active'])->refresh());
        $this->getJson(self::ADMIN)->assertForbidden();
    }

    private function deposit(array $data = [])
    {
        return $this->postJson('/api/v1/public/contact', $data + $this->message, ['X-Landing-Key' => 'cle-landing']);
    }
}
