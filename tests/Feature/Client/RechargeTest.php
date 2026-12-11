<?php

namespace Tests\Feature\Client;

use App\Models\Client;
use App\Models\Payment;
use App\Payments\PaymentGateway;
use App\Payments\SimulatedGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

class RechargeTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/client/wallet/recharges';

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-14 10:00:00');
        $this->client = Client::create(['public_id' => 'RP-10001', 'phone' => '0700000001', 'nom' => 'Kouassi', 'prenoms' => 'Aya', 'wallet' => 50])->refresh();
        Sanctum::actingAs($this->client);
    }

    private function start(int $amount = 2000, string $method = 'wave'): Payment
    {
        $this->postJson(self::URL, compact('amount', 'method'))->assertCreated();

        return Payment::latest('id')->first();
    }

    private function simulate(Payment $payment, string $outcome): TestResponse
    {
        return $this->postJson("/api/v1/simulator/payments/{$payment->provider_ref}", ['outcome' => $outcome]);
    }

    /** Confirmation envoyée comme Jeko : signature du corps brut. */
    private function webhook(Payment $payment, array $data = [], string $secret = 'simulateur', string $event = 'TRANSACTION_COMPLETED'): TestResponse
    {
        $body = json_encode(array_replace_recursive([
            'id' => 'txn_1', 'amount' => ['amount' => $payment->amount * 100, 'currency' => 'XOF'], 'status' => 'success', 'transactionType' => 'payment',
            'counterpartIdentifier' => '+2250701234567', 'transactionDetails' => ['id' => $payment->provider_ref, 'reference' => $payment->ref],
        ], $data));

        return $this->call('POST', '/api/v1/webhooks/jeko', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_JEKO_EVENT' => $event, 'HTTP_JEKO_SIGNATURE' => hash_hmac('sha256', $body, $secret)], content: $body);
    }

    private function assertWallet(int $amount, int $moves): void
    {
        $this->assertSame([$amount, $moves], [$this->client->fresh()->wallet, $this->client->walletTransactions()->where('type', 'recharge')->count()]);
    }

    public function test_patient_recharges_and_the_balance_changes_only_once_paid(): void
    {
        $this->getJson('/api/v1/client/wallet')->assertJsonPath('recharge.min', 100)->assertJsonPath('recharge.methods.wave', 'Wave');
        $url = $this->postJson(self::URL, ['amount' => 2000, 'method' => 'wave'])->assertCreated()
            ->assertJsonPath('data.status', 'pending')->assertJsonPath('data.failure', null)->json('data.payment_url');
        $payment = Payment::sole();
        $this->assertWallet(50, 0);

        $this->get($url)->assertOk()->assertSee('2 000 FCFA')->assertSee('aucun argent réel')->assertSee($payment->ref);
        $this->assertWallet(50, 0);

        $this->post($url, ['outcome' => 'success'], ['Accept' => 'text/html'])->assertOk()->assertSee("rapidpharma://wallet/recharge?ref={$payment->ref}&amp;result=success", false);
        $this->assertWallet(2050, 1);
        $this->getJson(self::URL."/{$payment->ref}")->assertOk()->assertJsonPath('data.status', 'success')->assertJsonPath('wallet', 2050);
        $this->assertDatabaseHas('payments', ['ref' => $payment->ref, 'purpose' => 'recharge', 'method' => 'wave', 'amount' => 2000, 'phone' => '0700000000']);
        $this->getJson('/api/v1/client/wallet')->assertJsonPath('data.0.type', 'recharge')->assertJsonPath('data.0.amount', 2000)->assertJsonPath('data.0.reference', $payment->ref);
        $this->assertSame(1, $this->client->notifications()->where('type', 'wallet.recharged')->count());
        $this->simulate($payment, 'failed')->assertConflict();
    }

    public function test_a_repeated_confirmation_credits_once(): void
    {
        $payment = $this->start();
        $this->simulate($payment, 'success_twice')->assertOk()->assertJsonPath('data.webhooks', [200, 200]);
        $this->webhook($payment)->assertOk();
        $this->artisan('payments:check');
        $this->assertWallet(2050, 1);
    }

    public function test_refused_payment_is_found_when_the_app_comes_back(): void
    {
        $payment = $this->start();
        $this->simulate($payment, 'failed')->assertOk()->assertJsonPath('data.webhooks', []);
        $this->assertSame('pending', $payment->fresh()->status); // le prestataire ne prévient pas d'un échec

        $this->getJson(self::URL."/{$payment->ref}")->assertJsonPath('data.status', 'failed')->assertJsonPath('data.failure.code', 'failed');
        $this->assertWallet(50, 0);
        $this->assertSame(1, $this->client->notifications()->where('type', 'wallet.recharge_failed')->count());
    }

    public function test_lost_confirmation_is_caught_up_by_the_scheduled_task(): void
    {
        $payment = $this->start();
        $this->simulate($payment, 'success_silent')->assertJsonPath('data.webhooks', []);
        $this->assertWallet(50, 0);
        $this->travel(2)->minutes();
        $this->artisan('payments:check')->assertSuccessful();
        $this->assertWallet(2050, 1);
    }

    public function test_payment_expires_after_30_minutes_but_a_late_one_is_still_credited(): void
    {
        [$late, $silent] = [$this->start(), $this->start(1000)];
        $this->travel(31)->minutes();
        $this->artisan('payments:check');
        $this->assertSame(['failed', 'expired'], [$late->fresh()->status, $late->fresh()->failure_reason]);

        $this->simulate($late, 'success')->assertOk();
        $this->assertWallet(2050, 1);
        $this->assertNull($late->fresh()->failure_reason);

        $this->simulate($silent, 'success_silent');
        $this->artisan('payments:check --expired');
        $this->assertWallet(3050, 2);
    }

    public function test_only_a_signed_and_matching_confirmation_is_accepted(): void
    {
        $payment = $this->start();
        $this->webhook($payment, secret: 'faux')->assertUnauthorized()->assertJsonPath('error', 'invalid_signature');
        $this->postJson('/api/v1/webhooks/jeko', [])->assertUnauthorized();

        foreach ([
            ['amount' => ['amount' => 100]], ['amount' => ['currency' => 'EUR']], ['status' => 'error'], ['status' => 'pending'], ['transactionType' => 'transfer'],
            ['transactionDetails' => ['id' => 'autre']], ['transactionDetails' => ['reference' => 'PAY-INCONNU']],
        ] as $data) {
            $this->webhook($payment, $data)->assertOk();
        }
        $this->webhook($payment, event: 'ESCROW_HELD')->assertOk();
        $this->assertWallet(50, 0);
        $this->assertSame('pending', $payment->fresh()->status);

        $this->webhook($payment)->assertOk();
        $this->assertWallet(2050, 1);
        $this->assertSame('0701234567', $payment->fresh()->phone);
    }

    public function test_confirmations_are_not_rate_limited(): void
    {
        $payment = $this->start();
        for ($i = 0; $i < 70; $i++) {
            $this->webhook($payment)->assertOk();
        }
        $this->assertWallet(2050, 1);
    }

    public function test_fields_are_checked_and_recharges_are_private(): void
    {
        $this->postJson(self::URL, ['amount' => 99, 'method' => 'wallet'])->assertJsonValidationErrors(['amount', 'method']);
        $this->postJson(self::URL, ['amount' => 50001, 'method' => 'wave'])->assertJsonValidationErrors('amount');
        $this->assertSame(0, Payment::count());

        $payment = $this->start();
        Sanctum::actingAs(Client::create(['public_id' => 'RP-10002', 'phone' => '0700000002', 'nom' => 'B', 'prenoms' => 'B'])->refresh());
        $this->getJson(self::URL."/{$payment->ref}")->assertNotFound();
    }

    public function test_nothing_is_charged_when_the_provider_is_down(): void
    {
        $this->mock(PaymentGateway::class)->shouldReceive('start')->andThrow(new RuntimeException('panne'));
        $this->postJson(self::URL, ['amount' => 500, 'method' => 'wave'])->assertServiceUnavailable()->assertJsonPath('error', 'payment_unavailable');
        $this->assertDatabaseHas('payments', ['status' => 'failed', 'failure_reason' => 'not_started']);
        $this->assertWallet(50, 0);
    }

    public function test_one_unreachable_payment_does_not_block_the_others(): void
    {
        [$first, $second] = [$this->start(), $this->start(1000)];
        $this->travel(2)->minutes();
        $gateway = $this->mock(PaymentGateway::class);
        $gateway->shouldReceive('find')->withArgs(fn (Payment $p) => $p->is($first))->andThrow(new RuntimeException('panne'));
        $gateway->shouldReceive('find')->withArgs(fn (Payment $p) => $p->is($second))->andReturn(['status' => 'success', 'reason' => null, 'amount_cents' => 100000, 'phone' => null]);
        $this->artisan('payments:check')->assertSuccessful();
        $this->assertSame(['pending', 'success'], [$first->fresh()->status, $second->fresh()->status]);
    }

    public function test_simulator_is_impossible_in_production(): void
    {
        $payment = $this->start();
        $this->app['env'] = 'production';
        $this->assertFalse(SimulatedGateway::enabled());
        $this->get("/api/v1/simulator/payments/{$payment->provider_ref}")->assertNotFound();
        $this->simulate($payment, 'success')->assertNotFound();
        $this->webhook($payment)->assertUnauthorized(); // le secret du simulateur ne vaut rien
        $this->postJson(self::URL, ['amount' => 500, 'method' => 'wave'])->assertServiceUnavailable();
        $this->assertWallet(50, 0);

        config(['rapidpharma.payments.webhook_secret' => 'vrai-secret']);
        $this->webhook($payment, secret: 'vrai-secret')->assertOk();
        $this->assertWallet(2050, 1);
    }

    public function test_account_cannot_be_deleted_during_a_recharge(): void
    {
        $payment = $this->start();
        $this->deleteJson('/api/v1/client/me')->assertConflict()->assertJsonPath('error', 'recharge_running');
        Cache::flush(); // demande inconnue du simulateur : considérée comme expirée
        $this->getJson(self::URL."/{$payment->ref}")->assertJsonPath('data.failure.code', 'expired');
        $this->deleteJson('/api/v1/client/me')->assertNoContent();
    }
}
