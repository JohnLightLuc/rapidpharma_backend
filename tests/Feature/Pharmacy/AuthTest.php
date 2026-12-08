<?php

namespace Tests\Feature\Pharmacy;

use App\Models\Client;
use App\Models\Pharmacy;
use App\Models\PharmacyUser;
use App\Sms\SmsSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\FakeSms;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = ['phone' => '0758171619'];

    private FakeSms $sms;

    private Pharmacy $pharmacy;

    private PharmacyUser $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        $this->app->instance(SmsSender::class, $this->sms = new FakeSms);
        $this->pharmacy = Pharmacy::create(['code' => 'OFF-0102', 'name' => 'Les Flamboyants', 'commune' => 'Cocody', 'titulaire' => 'Dr Koné', 'status' => 'active']);
        $this->member = $this->pharmacy->users()->create(self::PHONE + ['name' => 'Yao Serge', 'email' => 'yao@example.test', 'rights' => ['codes', 'reply']])->refresh();
    }

    public function test_member_logs_in_by_phone_and_logs_out(): void
    {
        $this->sendCode(['phone' => '+225 07 58 17 16 19'])->assertOk();
        $this->assertSame('0758171619', $this->sms->sent[0][0]);

        $token = $this->verify(self::PHONE + ['device' => 'web'])->assertOk()
            ->assertJsonPath('data.member.rights', ['reply', 'codes'])
            ->assertJsonPath('data.member.pharmacy.status', 'active')
            ->json('data.token');
        $this->assertSame('web', $this->member->fresh()->last_device);

        $this->withToken($token)->getJson('/api/v1/pharmacy/me')->assertOk()->assertJsonPath('data.name', 'Yao Serge');
        $this->withToken($token)->postJson('/api/v1/pharmacy/auth/logout')->assertNoContent();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/pharmacy/me')->assertUnauthorized();

        $this->assertSame([['Connexion', 'web'], ['Déconnexion', 'web']], $this->pharmacy->activities()->orderBy('id')->get()->map(fn ($a) => [$a->action, $a->device])->all());
    }

    public function test_member_logs_in_by_email(): void
    {
        $this->sendCode(['email' => ' Yao@Example.test '])->assertOk();
        $mail = Mail::mailer('array')->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
        $this->assertSame('yao@example.test', $mail->getTo()[0]->getAddress());
        preg_match('/\b\d{6}\b/', $mail->getTextBody(), $m);

        $this->verify(['email' => 'yao@example.test', 'code' => $m[0]])->assertOk()->assertJsonPath('data.member.id', $this->member->id);
        $this->assertSame([], $this->sms->sent);
    }

    public function test_titulaire_has_every_right(): void
    {
        $this->member->update(['role' => 'titulaire', 'rights' => []]);
        $this->sendCode();
        $this->verify()->assertJsonCount(count(config('rights')), 'data.member.rights');
    }

    public function test_unknown_and_disabled_accounts_get_the_same_answers_as_real_ones(): void
    {
        $this->pharmacy->users()->create(['name' => 'Ancien', 'phone' => '0500000002', 'rights' => [], 'active' => false]);
        $steps = function (string $phone): array {
            $answers = [$this->postJson('/api/v1/pharmacy/auth/verify', ['phone' => $phone, 'code' => '000000'])]; // avant tout envoi
            $answers[] = $this->sendCode(['phone' => $phone]);
            $answers[] = $this->sendCode(['phone' => $phone]);
            $wrong = $this->sms->sent && $this->sms->lastCode() === '000000' ? '111111' : '000000';
            for ($i = 0; $i < 4; $i++) {
                $answers[] = $this->postJson('/api/v1/pharmacy/auth/verify', ['phone' => $phone, 'code' => $wrong]);
            }
            $answers[] = $this->sendCode(['phone' => $phone]);

            return array_map(fn (TestResponse $r) => [$r->status(), $r->json()], $answers);
        };

        $real = $steps('0758171619');
        $this->assertSame([422, 200, 429, 422, 422, 429, 429, 429], array_column($real, 0));
        $this->assertSame($real, $steps('0500000001'));
        $this->assertSame($real, $steps('0500000002'));
        $this->assertCount(1, $this->sms->sent);
    }

    public function test_email_shared_by_two_members_cannot_be_used(): void
    {
        $this->pharmacy->users()->create(['name' => 'Autre', 'phone' => '0500000003', 'email' => 'yao@example.test', 'rights' => []]);
        $this->sendCode(['email' => 'yao@example.test'])->assertOk();
        $this->assertCount(0, Mail::mailer('array')->getSymfonyTransport()->messages());
    }

    public function test_login_needs_exactly_one_identifier(): void
    {
        $this->sendCode([])->assertJsonValidationErrors(['phone', 'email']);
        $this->sendCode(self::PHONE + ['email' => 'yao@example.test'])->assertJsonValidationErrors('phone');
        $this->sendCode(['phone' => ['x']])->assertJsonValidationErrors('phone');
        $this->sendCode(['email' => ['x']])->assertJsonValidationErrors('email');
    }

    public function test_pending_pharmacy_sees_its_review_status(): void
    {
        $this->pharmacy->update(['status' => 'more', 'review_note' => 'Photo de façade floue']);
        $this->sendCode();
        $this->verify()->assertOk()->assertJsonPath('data.member.pharmacy.status', 'more')->assertJsonPath('data.member.pharmacy.review_note', 'Photo de façade floue');
    }

    public function test_disabled_member_loses_access_at_once(): void
    {
        $token = $this->member->createToken('mobile')->plainTextToken;
        $this->member->update(['active' => false]);
        $this->withToken($token)->getJson('/api/v1/pharmacy/me')->assertForbidden()->assertJsonPath('error', 'account_disabled');
    }

    public function test_patient_and_pharmacy_accounts_do_not_mix(): void
    {
        $client = Client::create(['public_id' => 'RP-1', 'nom' => 'K', 'prenoms' => 'A'] + self::PHONE); // même numéro
        $this->withToken($client->createToken('x')->plainTextToken)->getJson('/api/v1/pharmacy/me')->assertForbidden()->assertJsonPath('error', 'wrong_account');
        $this->app['auth']->forgetGuards();
        $this->withToken($this->member->createToken('x')->plainTextToken)->getJson('/api/v1/client/me')->assertForbidden();

        $this->sendCode(); // un code pharmacie n'ouvre pas le compte patient
        $this->postJson('/api/v1/client/auth/verify', self::PHONE + ['code' => $this->sms->lastCode()])->assertUnprocessable();
    }

    public function test_forwarded_ip_is_used_only_from_trusted_servers(): void
    {
        config(['rapidpharma.otp.max_per_ip_hourly' => 1]);
        $send = fn (string $phone, string $ip) => $this->postJson('/api/v1/pharmacy/auth/code', ['phone' => $phone], ['X-Forwarded-For' => $ip]);

        $send('0500000001', '10.0.0.1')->assertOk();
        $send('0500000002', '10.0.0.2')->assertTooManyRequests(); // en-tête ignoré

        config(['trustedproxy.proxies' => '127.0.0.1']);
        $send('0500000003', '10.0.0.3')->assertOk();
        $send('0500000004', '10.0.0.4')->assertOk();
    }

    private function sendCode(array $login = self::PHONE): TestResponse
    {
        return $this->postJson('/api/v1/pharmacy/auth/code', $login);
    }

    private function verify(array $body = self::PHONE): TestResponse
    {
        return $this->postJson('/api/v1/pharmacy/auth/verify', $body + ['code' => $this->sms->sent ? $this->sms->lastCode() : '']);
    }
}
