<?php

namespace Tests\Feature\Client;

use App\Models\Admin;
use App\Models\Client;
use App\Models\ClientOtp;
use App\Providers\AppServiceProvider;
use App\Services\OtpService;
use App\Sms\SmsSender;
use App\Support\OtpTarget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\FakeSms;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '0708123456';

    private FakeSms $sms;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        $this->sms = new FakeSms;
        $this->app->instance(SmsSender::class, $this->sms);
    }

    public function test_new_patient_signs_up_then_logs_out(): void
    {
        $this->sendCode('+225 07 08 12 34 56')->assertOk()->assertExactJson(['data' => ['phone' => self::PHONE, 'expires_in' => 600, 'resend_in' => 42]]);
        $this->assertSame(self::PHONE, $this->sms->sent[0][0]);

        $signup = $this->verify($this->lastCode())->assertOk()->assertJsonPath('data.registered', false)->assertJsonMissingPath('data.token')->json('data.signup_token');
        $this->assertDatabaseCount('clients', 0);

        $token = $this->postJson('/api/v1/client/auth/register', ['signup_token' => $signup, 'nom' => 'Kouadio', 'prenoms' => 'Aya', 'birth_date' => '1994-05-12', 'blood_group' => 'O+', 'device_name' => 'iPhone'])
            ->assertCreated()
            ->assertJsonPath('data.client.phone', self::PHONE)
            ->assertJsonPath('data.client.birth_date', '1994-05-12')
            ->assertJsonPath('data.client.wallet', 0)
            ->json('data.token');

        $client = Client::sole();
        $this->assertMatchesRegularExpression('/^RP-\d{5}$/', $client->public_id);
        $this->assertNotNull($client->terms_accepted_at);

        $this->withToken($token)->getJson('/api/v1/client/me')->assertOk()->assertJsonPath('data.id', $client->public_id)->assertJsonPath('data.prenoms', 'Aya');
        $this->withToken($token)->postJson('/api/v1/client/auth/logout')->assertNoContent();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/client/me')->assertUnauthorized();
    }

    public function test_known_patient_logs_in_directly(): void
    {
        $client = $this->client();
        $this->sendCode()->assertExactJson(['data' => ['phone' => self::PHONE, 'expires_in' => 600, 'resend_in' => 42]]);
        $this->verify($this->lastCode())->assertOk()->assertJsonPath('data.registered', true)->assertJsonPath('data.client.id', 'RP-48213')->assertJsonStructure(['data' => ['token']]);
        $this->assertNotNull($client->fresh()->last_login_at);
    }

    public function test_signup_cannot_create_two_accounts(): void
    {
        $this->sendCode();
        $body = ['signup_token' => $this->verify($this->lastCode())->json('data.signup_token'), 'nom' => 'Kouadio', 'prenoms' => 'Aya'];
        $this->postJson('/api/v1/client/auth/register', $body)->assertCreated();
        $this->postJson('/api/v1/client/auth/register', $body)->assertConflict()->assertJsonPath('error', 'already_registered');
        $this->assertDatabaseCount('clients', 1);
    }

    public function test_signup_token_expires_and_cannot_be_forged(): void
    {
        $this->sendCode();
        $body = ['signup_token' => $this->verify($this->lastCode())->json('data.signup_token'), 'nom' => 'Kouadio', 'prenoms' => 'Aya'];
        $forged = [encrypt(['phone' => self::PHONE]), encrypt('x'), 'n\'importe quoi'];
        foreach ($forged as $token) {
            $this->postJson('/api/v1/client/auth/register', ['signup_token' => $token] + $body)->assertUnprocessable()->assertJsonPath('error', 'signup_expired');
        }

        $this->travel(31)->minutes();
        $this->postJson('/api/v1/client/auth/register', $body)->assertUnprocessable()->assertJsonPath('error', 'signup_expired');
    }

    public function test_profile_is_validated_in_french_and_protected_fields_are_ignored(): void
    {
        $this->sendCode();
        $token = $this->verify($this->lastCode())->json('data.signup_token');
        $this->postJson('/api/v1/client/auth/register', ['signup_token' => $token, 'nom' => ' ', 'email' => 'x', 'birth_date' => '2999-01-01', 'blood_group' => 'Z'])
            ->assertJsonValidationErrors(['nom' => 'Le champ nom est obligatoire.', 'prenoms' => 'Le champ prénoms est obligatoire.', 'email' => 'Entrez une adresse e-mail valide.', 'birth_date' => 'futur', 'blood_group' => 'reconnue']);

        $this->postJson('/api/v1/client/auth/register', ['signup_token' => $token, 'nom' => 'K', 'prenoms' => 'A', 'wallet' => 9999, 'phone' => '0500000000'])
            ->assertCreated()->assertJsonPath('data.client.wallet', 0)->assertJsonPath('data.client.phone', self::PHONE);
    }

    public function test_invalid_phone_sends_nothing(): void
    {
        foreach (['2722521840', '12', null, ['x']] as $phone) {
            $this->sendCode($phone)->assertJsonValidationErrors('phone');
        }
        $this->assertSame([], $this->sms->sent);
    }

    public function test_code_is_single_use_and_stored_hashed(): void
    {
        $this->client();
        $this->sendCode();
        $this->assertStringNotContainsString($this->lastCode(), ClientOtp::sole()->code_hash);
        $this->verify($this->lastCode())->assertOk();
        $this->verify($this->lastCode())->assertUnprocessable()->assertJsonPath('error', 'otp_expired');
    }

    public function test_code_expires_after_ten_minutes(): void
    {
        $this->sendCode();
        $this->travel(601)->seconds();
        $this->verify($this->lastCode())->assertUnprocessable()->assertJsonPath('error', 'otp_expired');
    }

    public function test_new_code_replaces_the_previous_one(): void
    {
        $this->sendCode();
        $old = $this->lastCode();
        $this->travel(43)->seconds();
        $this->sendCode()->assertOk();
        if ($old !== $this->lastCode()) {
            $this->verify($old)->assertJsonPath('error', 'otp_invalid');
        }
        $this->verify($this->lastCode())->assertOk();
    }

    public function test_three_errors_lock_the_number_even_with_a_new_code(): void
    {
        $this->sendCode();
        $wrong = $this->lastCode() === '000000' ? '111111' : '000000';
        $this->verify($wrong)->assertUnprocessable()->assertJsonPath('attempts_left', 2);
        $this->verify($wrong)->assertUnprocessable()->assertJsonPath('attempts_left', 1);
        $this->verify($wrong)->assertTooManyRequests()->assertJsonPath('error', 'otp_locked')->assertJsonPath('retry_after', 900)->assertHeader('Retry-After', 900);

        $this->verify($this->lastCode())->assertTooManyRequests();
        $this->travel(2)->minutes();
        $this->sendCode()->assertTooManyRequests()->assertJsonPath('error', 'otp_locked');

        $this->travel(14)->minutes();
        $this->sendCode()->assertOk();
        $this->verify($this->lastCode())->assertOk();
    }

    public function test_codes_cannot_be_requested_in_a_loop(): void
    {
        $this->sendCode()->assertOk();
        $this->sendCode()->assertTooManyRequests()->assertJsonPath('error', 'otp_too_many_requests')->assertJsonPath('retry_after', 42);
        $this->sendCode('0500000001')->assertOk(); // un autre numéro n'est pas bloqué

        for ($i = 0; $i < 4; $i++) {
            $this->travel(43)->seconds();
            $this->sendCode()->assertOk();
        }
        $this->travel(43)->seconds();
        $this->sendCode()->assertTooManyRequests(); // 5 codes par heure et par numéro
    }

    public function test_sms_failure_lets_the_patient_retry_at_once(): void
    {
        $this->sms->down = true;
        $this->sendCode()->assertStatus(503)->assertJsonPath('error', 'code_not_sent');
        $this->assertDatabaseCount('client_otps', 0);

        $this->sms->down = false;
        $this->sendCode()->assertOk();
    }

    public function test_suspended_patient_cannot_log_in_or_use_an_old_token(): void
    {
        $client = $this->client();
        $token = $client->createToken('mobile')->plainTextToken;
        $client->update(['status' => 'suspended']);

        $this->withToken($token)->getJson('/api/v1/client/me')->assertForbidden()->assertJsonPath('error', 'account_suspended');
        $this->sendCode();
        $this->verify($this->lastCode())->assertForbidden()->assertJsonPath('error', 'account_suspended');
        $this->assertDatabaseCount('personal_access_tokens', 1);
    }

    public function test_other_accounts_cannot_use_patient_routes(): void
    {
        $admin = Admin::create(['name' => 'Yves', 'email' => 'yves@example.test', 'role' => 'super', 'status' => 'active']);
        $this->withToken($admin->createToken('x')->plainTextToken)->getJson('/api/v1/client/me')->assertForbidden()->assertJsonPath('error', 'wrong_account');
    }

    public function test_old_codes_are_pruned(): void
    {
        $this->sendCode();
        $this->travel(25)->hours();
        $this->artisan('model:prune', ['--model' => [ClientOtp::class]]);
        $this->assertDatabaseCount('client_otps', 0);
    }

    public function test_fixed_test_code_works_except_in_production(): void
    {
        config(['rapidpharma.otp.test_code' => '123456']);
        $this->client();
        $this->verify('123456')->assertUnprocessable(); // aucun code demandé
        $this->sendCode()->assertOk();
        $this->verify('123456')->assertOk()->assertJsonPath('data.registered', true);

        $sent = function (OtpTarget $target): string {
            $this->travel(1)->minutes();
            app(OtpService::class)->send($target, '127.0.0.1');

            return $this->lastCode();
        };
        $patient = OtpTarget::phone(self::PHONE);
        $admin = Admin::create(['name' => 'Awa', 'email' => 'awa@example.test', 'role' => 'support', 'status' => 'active']);
        $adminTarget = OtpTarget::admin($admin, '0700000009'); // par numéro, pour lire le code dans le faux SMS

        $this->app['env'] = 'staging';
        $this->assertSame('123456', $sent($adminTarget)); // back office aussi, hors production
        config(['rapidpharma.otp.test_code' => '12']);
        $this->assertNotSame('12', $sent($patient));
        config(['rapidpharma.otp.test_code' => '123456']);
        $this->app['env'] = 'production';
        $this->assertNotSame('123456', $sent($patient));
        $this->assertNotSame('123456', $sent($adminTarget));
    }

    public function test_production_refuses_to_log_codes(): void
    {
        $this->app->offsetUnset(SmsSender::class);
        $this->app->register(AppServiceProvider::class, true);
        $this->app['env'] = 'production';
        $this->expectException(RuntimeException::class);
        $this->app->make(SmsSender::class);
    }

    private function sendCode(mixed $phone = self::PHONE): TestResponse
    {
        return $this->postJson('/api/v1/client/auth/code', ['phone' => $phone]);
    }

    private function verify(string $code): TestResponse
    {
        return $this->postJson('/api/v1/client/auth/verify', ['phone' => self::PHONE, 'code' => $code]);
    }

    private function lastCode(): string
    {
        return $this->sms->lastCode();
    }

    private function client(): Client
    {
        return Client::create(['public_id' => 'RP-48213', 'phone' => self::PHONE, 'nom' => 'Kouadio', 'prenoms' => 'Aya'])->refresh();
    }
}
