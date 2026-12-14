<?php

namespace Tests\Feature\Pharmacy;

use App\Models\Pharmacy;
use App\Models\PharmacyUser;
use App\Sms\SmsSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\FakeSms;
use Tests\TestCase;

class TeamTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/pharmacy/team';

    private FakeSms $sms;

    private Pharmacy $pharmacy;

    private PharmacyUser $titulaire;

    private PharmacyUser $yao;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(SmsSender::class, $this->sms = new FakeSms);
        $this->pharmacy = $this->pharmacy('OFF-0102');
        $this->titulaire = $this->member($this->pharmacy, '0700000001', 'titulaire');
        $this->yao = $this->member($this->pharmacy, '0700000002', 'assistant', ['codes', 'team']);
    }

    public function test_titulaire_adds_a_member_who_can_log_in(): void
    {
        $this->as($this->titulaire)->postJson(self::URL, ['name' => 'Awa', 'phone' => '+225 05 44 12 09 87', 'rights' => ['reply', 'home'], 'role' => 'titulaire', 'pharmacy_id' => 99])
            ->assertCreated()->assertJsonPath('data.role', 'assistant')->assertJsonPath('data.active', true)->assertJsonPath('data.rights', ['home', 'reply']);
        $this->assertDatabaseHas('pharmacy_users', ['phone' => '0544120987', 'pharmacy_id' => $this->pharmacy->id]);
        $this->assertDatabaseHas('pharmacy_activity', ['action' => 'Membre ajouté', 'target' => 'Awa', 'pharmacy_user_id' => $this->titulaire->id, 'device' => 'web']);

        $this->postJson('/api/v1/pharmacy/auth/code', ['phone' => '0544120987'])->assertOk();
        $this->assertSame('0544120987', $this->sms->sent[0][0]);
    }

    public function test_member_fields_are_validated(): void
    {
        $this->as($this->titulaire)->postJson(self::URL, [])->assertJsonValidationErrors(['name', 'phone', 'rights']);
        $this->as($this->titulaire)->postJson(self::URL, ['name' => 'Awa', 'phone' => '0700000002', 'rights' => ['roi']])->assertJsonValidationErrors(['phone', 'rights.0']);
        $this->as($this->titulaire)->postJson(self::URL, ['name' => 'Awa', 'phone' => '2722000000', 'rights' => ['a' => 'home']])->assertJsonValidationErrors(['phone', 'rights']);
    }

    public function test_only_the_titulaire_can_change_the_team(): void
    {
        $this->as($this->yao)->getJson(self::URL)->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.role', 'titulaire')->assertJsonCount(10, 'rights');
        $this->as($this->yao)->postJson(self::URL, [])->assertForbidden()->assertJsonPath('error', 'titulaire_only');
        $this->as($this->yao)->patchJson(self::URL."/{$this->yao->id}", ['rights' => ['agr']])->assertForbidden();
        $this->as($this->yao)->deleteJson(self::URL."/{$this->titulaire->id}")->assertForbidden();

        $this->yao->update(['rights' => []]);
        $this->as($this->yao)->getJson(self::URL)->assertForbidden()->assertJsonPath('error', 'right_missing');
    }

    public function test_rights_and_access_changes_apply_at_once(): void
    {
        $token = $this->yao->createToken('mobile')->plainTextToken;
        $url = self::URL."/{$this->yao->id}";
        $this->as($this->titulaire)->patchJson($url, ['rights' => ['agr']])->assertOk()->assertJsonPath('data.rights', ['agr'])->assertJsonPath('data.phone', '0700000002');
        $this->as($this->titulaire)->patchJson($url, ['active' => false])->assertOk();
        $this->withFresh($token)->getJson('/api/v1/pharmacy/me')->assertForbidden()->assertJsonPath('error', 'account_disabled');
        $this->as($this->titulaire)->patchJson($url, ['active' => true])->assertOk();
        $this->withFresh($token)->getJson('/api/v1/pharmacy/me')->assertOk();
        $this->assertSame(['Droits modifiés', 'Membre désactivé', 'Membre réactivé'], $this->pharmacy->activities()->orderBy('id')->pluck('action')->all());
        $this->assertSame(['category' => 'equipe', 'details' => 'ajout de Profil & garde · retrait de Remise de codes, Équipe'], $this->pharmacy->activities()->orderBy('id')->first()->only('category', 'details'));
    }

    public function test_member_job_title_is_free_text_from_a_suggested_list(): void
    {
        $this->as($this->titulaire)->getJson(self::URL)->assertOk()->assertJsonPath('job_titles.2', 'Pharmacien adjoint');
        $this->patchJson(self::URL."/{$this->yao->id}", ['job_title' => 'Préparateur en pharmacie'])->assertOk()->assertJsonPath('data.job_title', 'Préparateur en pharmacie')->assertJsonPath('data.role', 'assistant');
        $this->patchJson(self::URL."/{$this->yao->id}", ['job_title' => str_repeat('a', 61)])->assertJsonValidationErrors('job_title');
        $this->assertSame('Membre modifié', $this->pharmacy->activities()->latest('id')->value('action'));
    }

    public function test_replacing_a_phone_closes_access_and_cancels_codes(): void
    {
        $token = $this->yao->createToken('mobile')->plainTextToken;
        $url = self::URL."/{$this->yao->id}";
        $this->as($this->titulaire)->patchJson($url, ['name' => 'Yao S.', 'phone' => '0700000002', 'email' => 'yao@example.test'])->assertOk();
        $this->withFresh($token)->getJson('/api/v1/pharmacy/me')->assertOk(); // e-mail ajouté, numéro identique

        $this->postJson('/api/v1/pharmacy/auth/code', ['phone' => '0700000002'])->assertOk();
        preg_match('/\b\d{6}\b/', $this->sms->sent[0][1], $code);
        $this->as($this->titulaire)->patchJson($url, ['phone' => '0700000009'])->assertOk();
        $this->withFresh($token)->getJson('/api/v1/pharmacy/me')->assertUnauthorized();
        $this->postJson('/api/v1/pharmacy/auth/verify', ['phone' => '0700000009', 'code' => $code[0]])->assertUnprocessable()->assertJsonPath('error', 'otp_expired');
    }

    public function test_removed_member_loses_access_but_stays_in_the_history(): void
    {
        $token = $this->yao->createToken('mobile')->plainTextToken;
        $this->yao->log('Code remis', 'mobile');
        $this->as($this->titulaire)->deleteJson(self::URL."/{$this->yao->id}")->assertNoContent();

        $this->withFresh($token)->getJson('/api/v1/pharmacy/me')->assertUnauthorized();
        $this->as($this->titulaire)->getJson(self::URL)->assertJsonCount(1, 'data');
        $this->assertSame($this->yao->name, $this->pharmacy->activities()->where('action', 'Code remis')->sole()->user->name);
        $this->as($this->titulaire)->patchJson(self::URL."/{$this->yao->id}", ['active' => true])->assertNotFound();

        $other = $this->member($this->pharmacy('OFF-0200'), '0700000005', 'titulaire');
        $this->as($other)->postJson(self::URL, ['name' => 'Yao', 'phone' => '0700000002', 'rights' => []])->assertCreated();
    }

    public function test_titulaire_account_and_other_pharmacies_are_out_of_reach(): void
    {
        $this->as($this->titulaire)->deleteJson(self::URL."/{$this->titulaire->id}")->assertUnprocessable()->assertJsonPath('error', 'titulaire_locked');
        $this->as($this->titulaire)->patchJson(self::URL."/{$this->titulaire->id}", ['active' => false])->assertUnprocessable();
        $other = $this->member($this->pharmacy('OFF-0200'), '0700000006');
        $this->as($this->titulaire)->patchJson(self::URL."/{$other->id}", ['active' => false])->assertNotFound();
        $this->as($this->titulaire)->deleteJson(self::URL."/{$other->id}")->assertNotFound();
    }

    public function test_team_is_closed_until_the_pharmacy_is_validated(): void
    {
        $this->pharmacy->update(['status' => 'pending']);
        $this->as($this->titulaire)->getJson(self::URL)->assertForbidden()->assertJsonPath('error', 'pharmacy_not_validated')->assertJsonPath('status', 'pending');
    }

    private function pharmacy(string $code): Pharmacy
    {
        return Pharmacy::create(['code' => $code, 'name' => 'Pharmacie', 'commune' => 'Cocody', 'titulaire' => 'Dr Koné', 'status' => 'active']);
    }

    private function member(Pharmacy $pharmacy, string $phone, string $role = 'assistant', array $rights = []): PharmacyUser
    {
        return $pharmacy->users()->create(['name' => "Membre {$phone}", 'phone' => $phone, 'role' => $role, 'rights' => $rights])->refresh();
    }

    private function as(PharmacyUser $member): static
    {
        return $this->withFresh($member->createToken('web')->plainTextToken);
    }

    private function withFresh(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token);
    }
}
