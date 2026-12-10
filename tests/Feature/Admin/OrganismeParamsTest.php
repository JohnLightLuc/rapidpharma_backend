<?php

namespace Tests\Feature\Admin;

use App\Models\Admin;
use App\Models\Client;
use App\Models\Organisme;
use App\Models\Pharmacy;
use App\Support\SearchSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Référentiel des organismes et paramètres de recherche du back office. */
class OrganismeParamsTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/admin';

    private Organisme $mci;

    private Organisme $typo;

    private Pharmacy $pharmacy;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin('ref');
        $this->mci = Organisme::create(['name' => 'MCI CARE', 'type' => 'assurance', 'status' => 'ok']);
        $this->typo = Organisme::create(['name' => 'MCI KARE', 'type' => 'assurance', 'status' => 'new', 'declared_by_type' => 'client']);
        $this->pharmacy = Pharmacy::create(['code' => 'OFF-0001', 'name' => 'Riviera', 'commune' => 'Cocody', 'titulaire' => 'Dr', 'status' => 'active'])->refresh();
        $this->client = Client::create(['public_id' => 'RP-10001', 'phone' => '0500000001', 'nom' => 'Kouassi', 'prenoms' => 'Aya'])->refresh();
        $this->pharmacy->organismes()->attach([$this->mci->id, $this->typo->id]);
        $this->client->organismes()->attach($this->typo->id);
    }

    public function test_organismes_are_listed_with_their_use_and_filtered(): void
    {
        $this->getJson(self::URL.'/organismes')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('counts.to_review', 1)
            ->assertJsonPath('data.1', fn ($o) => $o['name'] === 'MCI KARE' && $o['pharmacies'] === 1 && $o['clients'] === 1 && $o['declared_by'] === 'client');
        $this->getJson(self::URL.'/organismes?status=to_review')->assertJsonCount(1, 'data');
        $this->getJson(self::URL.'/organismes?q=care')->assertJsonCount(1, 'data');
    }

    public function test_admin_adds_a_validated_organisme_once(): void
    {
        $this->postJson(self::URL.'/organismes', ['name' => '  ascoma   ci ', 'type' => 'gestionnaire'])->assertCreated()->assertJsonPath('data.name', 'ASCOMA CI')->assertJsonPath('data.status', 'ok');
        $this->postJson(self::URL.'/organismes', ['name' => 'Ascoma CI', 'type' => 'assurance'])->assertConflict()->assertJsonPath('error', 'organisme_exists');
    }

    public function test_validation_renaming_and_deactivation_are_audited(): void
    {
        $this->patchJson(self::URL."/organismes/{$this->typo->id}", ['status' => 'ok', 'sigle' => 'MK'])->assertOk()->assertJsonPath('data.status', 'ok');
        $this->assertDatabaseHas('audit_logs', ['action' => 'Organisme validé', 'target' => 'MCI KARE']);
        $this->patchJson(self::URL."/organismes/{$this->typo->id}", ['name' => 'mci care'])->assertConflict()->assertJsonPath('error', 'organisme_exists');
        $this->patchJson(self::URL."/organismes/{$this->mci->id}", ['status' => 'off'])->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'Organisme désactivé', 'target' => 'MCI CARE']);
        // Désactivé : absent de la liste commune des applications.
        $this->assertFalse(Organisme::whereIn('status', Organisme::LISTED)->whereKey($this->mci->id)->exists());
    }

    public function test_duplicate_is_merged_into_a_validated_organisme(): void
    {
        $this->postJson(self::URL."/organismes/{$this->typo->id}/merge", ['target_id' => $this->typo->id])->assertUnprocessable()->assertJsonPath('error', 'merge_target');
        $this->postJson(self::URL."/organismes/{$this->typo->id}/merge", ['target_id' => $this->mci->id])->assertOk()
            ->assertJsonPath('data.name', 'MCI CARE')->assertJsonPath('data.pharmacies', 1)->assertJsonPath('data.clients', 1);
        $this->assertSame(['merged', $this->mci->id], [$this->typo->fresh()->status, $this->typo->fresh()->merged_into]);
        // Un nouvel ajout du même nom mène à l'organisme retenu.
        $this->assertTrue(Organisme::findOrDeclare('mci kare', 'assurance', $this->client)->is($this->mci));
        $this->postJson(self::URL."/organismes/{$this->typo->id}/merge", ['target_id' => $this->mci->id])->assertConflict();
    }

    public function test_rejected_organisme_is_removed_from_pharmacies_and_patients(): void
    {
        $this->postJson(self::URL."/organismes/{$this->mci->id}/reject")->assertConflict()->assertJsonPath('error', 'not_to_review');
        $this->postJson(self::URL."/organismes/{$this->typo->id}/reject")->assertOk()->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.clients', 0);
        $this->assertSame(['MCI CARE'], $this->pharmacy->organismes()->pluck('name')->all());
    }

    public function test_search_params_override_the_defaults_and_are_audited(): void
    {
        $this->admin('tech');
        $this->getJson(self::URL.'/params')->assertOk()->assertJsonPath('data.values.radius_default', 3)->assertJsonPath('data.updated_at', null);

        $values = ['radius_default' => 2.5, 'radius_max' => 2, 'response_timeout' => 45, 'code_validity_hours' => 12, 'unanswered_alert_after' => 3];
        $this->putJson(self::URL.'/params', $values)->assertUnprocessable()->assertJsonValidationErrors('radius_max');
        $this->putJson(self::URL.'/params', ['radius_max' => 8] + $values)->assertOk()->assertJsonPath('data.values.response_timeout', 45)->assertJsonPath('data.defaults.response_timeout', 30);
        $this->assertSame(2.5, SearchSettings::get('radius_default'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'Paramètres de recherche modifiés']);
    }

    public function test_access_follows_the_role(): void
    {
        $this->admin('lecture');
        $this->getJson(self::URL.'/organismes')->assertOk();
        $this->postJson(self::URL."/organismes/{$this->typo->id}/reject")->assertForbidden();
        $this->getJson(self::URL.'/params')->assertForbidden();
        $this->admin('ref');
        $this->putJson(self::URL.'/params', [])->assertForbidden();
    }

    private function admin(string $role): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(Admin::firstOrCreate(['email' => "{$role}@example.test"], ['name' => $role, 'role' => $role, 'status' => 'active'])->refresh());
    }
}
