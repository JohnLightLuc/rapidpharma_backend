<?php

namespace Tests\Feature\Client;

use App\Models\Client;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\Subscription;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SubscriptionTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/client/subscriptions';

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-10-12 10:00:00');
        $this->client = Client::create(['public_id' => 'RP-10001', 'phone' => '0700000001', 'nom' => 'Kouassi', 'prenoms' => 'Aya', 'wallet' => 6000])->refresh();
        Sanctum::actingAs($this->client);
    }

    public function test_subscription_is_paid_with_the_wallet_and_makes_searches_free(): void
    {
        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.current', null)->assertJsonPath('data.plans.*.price', [500, 1250, 4000])->assertJsonPath('data.plans.0.ends_at', '2026-11-11');
        $this->buy('mensuel')->assertCreated()->assertJsonPath('data.state', 'active')->assertJsonPath('data.starts_at', '2026-10-12')->assertJsonPath('data.ends_at', '2026-11-11')->assertJsonPath('data.payment.method', 'wallet');
        $this->assertSame([5500, 0], [$this->client->fresh()->wallet, $this->client->searchCost()]);
        $this->assertDatabaseHas('payments', ['purpose' => 'subscription', 'plan' => 'mensuel', 'amount' => 500, 'status' => 'success']);
        $this->getJson('/api/v1/client/me')->assertJsonPath('data.subscription.plan', 'mensuel');

        $this->travelTo('2026-11-11 23:00:00');
        $this->assertSame(0, $this->client->searchCost());
        $this->travelTo('2026-11-12 00:01:00');
        $this->assertSame(100, $this->client->searchCost());
        $this->getJson(self::URL)->assertJsonPath('data.current', null)->assertJsonPath('data.history.0.state', 'expired');
    }

    public function test_a_second_tap_does_not_charge_twice(): void
    {
        $this->buy('mensuel')->assertCreated();
        $this->buy('mensuel')->assertConflict()->assertJsonPath('error', 'already_subscribed')->assertJsonPath('available_from', '2026-11-04');
        $this->buy('trimestriel')->assertConflict();
        $this->assertSame([5500, 1], [$this->client->fresh()->wallet, Payment::count()]);
    }

    public function test_renewal_starts_after_the_current_subscription(): void
    {
        $this->buy('mensuel');
        $this->travelTo('2026-11-04 10:00:00');
        $this->buy('trimestriel')->assertCreated()->assertJsonPath('data.state', 'upcoming')->assertJsonPath('data.starts_at', '2026-11-12')->assertJsonPath('data.ends_at', '2027-02-11');
        $this->getJson(self::URL)->assertJsonPath('data.current.plan', 'mensuel');
        $this->buy('trimestriel')->assertConflict();
        $this->travelTo('2026-11-12 10:00:00');
        $this->getJson(self::URL)->assertJsonPath('data.current.plan', 'trimestriel');
    }

    public function test_upgrade_starts_at_once_and_keeps_the_remaining_days(): void
    {
        $this->buy('mensuel');
        $this->travel(5)->days();
        $this->buy('annuel')->assertCreated()->assertJsonPath('data.starts_at', '2026-10-17')->assertJsonPath('data.ends_at', '2027-11-11');
        $this->getJson(self::URL)->assertJsonPath('data.current.plan', 'annuel')->assertJsonPath('data.plans.0.available_from', '2027-11-04');
        $this->buy('annuel')->assertConflict();
    }

    public function test_nothing_is_kept_without_enough_credit_and_fields_are_validated(): void
    {
        $this->client->update(['wallet' => 499]);
        $this->buy('mensuel')->assertStatus(402)->assertJsonPath('error', 'wallet_insufficient')->assertJsonPath('amount', 500);
        $this->assertSame([0, 0, 499], [Payment::count(), Subscription::count(), $this->client->fresh()->wallet]);
        $this->postJson(self::URL, ['plan' => 'hebdo', 'method' => 'wave'])->assertJsonValidationErrors(['plan', 'method']);
    }

    public function test_new_prices_only_apply_to_new_purchases(): void
    {
        $this->buy('mensuel');
        Setting::create(['key' => 'plans', 'value' => ['mensuel' => ['price' => 700]]]);
        $this->getJson(self::URL)->assertJsonPath('data.plans.0.price', 700)->assertJsonPath('data.plans.0.months', 1)->assertJsonPath('data.plans.1.price', 1250)->assertJsonPath('data.history.0.price', 500);
        $this->travelTo('2026-11-20 10:00:00');
        $this->buy('mensuel')->assertJsonPath('data.price', 700);
    }

    public function test_patients_are_reminded_once_before_the_end(): void
    {
        $other = Client::create(['public_id' => 'RP-10002', 'phone' => '0700000002', 'nom' => 'B', 'prenoms' => 'B']);
        $muted = Client::create(['public_id' => 'RP-10003', 'phone' => '0700000003', 'nom' => 'C', 'prenoms' => 'C', 'notify_subscription' => false]);
        foreach ([$other, $muted] as $client) {
            $client->subscriptions()->create(['plan' => 'mensuel', 'price' => 500, 'starts_at' => '2026-10-12', 'ends_at' => '2026-11-11']);
        }
        $this->buy('mensuel');
        $this->travelTo('2026-11-03 08:00:00');
        $this->artisan('subscriptions:daily');
        $this->assertDatabaseCount('notifications', 0);
        $this->travelTo('2026-11-04 08:00:00');
        $this->buy('mensuel')->assertCreated(); // déjà renouvelé : pas de rappel
        $this->artisan('subscriptions:daily');
        $this->artisan('subscriptions:daily');
        $this->assertSame([0, 1, 0], [$this->client->notifications()->count(), $other->notifications()->count(), $muted->notifications()->count()]);

        $this->travelTo('2026-11-12 08:00:00');
        $this->artisan('subscriptions:daily');
        $this->artisan('subscriptions:daily');
        $this->assertSame(['expired'], $other->subscriptions()->pluck('status')->all());
        $this->assertSame(['expired', 'active'], $this->client->subscriptions()->orderBy('id')->pluck('status')->all());
        // Fin sans relais : prévenu une fois ; le patient renouvelé ne l'est pas ; le réglage coupe seulement le push.
        $this->assertSame(['subscription.ending', 'subscription.expired'], $other->notifications()->pluck('type')->sort()->values()->all());
        $this->assertSame([0, 1], [$this->client->notifications()->count(), $muted->notifications()->where('type', 'subscription.expired')->count()]);
    }

    public function test_wallet_shows_balance_and_own_history(): void
    {
        $other = Client::create(['public_id' => 'RP-10002', 'phone' => '0700000002', 'nom' => 'B', 'prenoms' => 'B']);
        app(WalletService::class)->credit($other, 100, 'recredit', 'RQ-1');
        app(WalletService::class)->credit($this->client, 100, 'recredit', 'RQ-261012-12345');
        app(WalletService::class)->credit($this->client, 50, 'recredit', 'PAY-261012-123456');
        $this->buy('mensuel');
        $this->getJson('/api/v1/client/wallet')->assertOk()->assertJsonPath('wallet', 5650)->assertJsonPath('searches_left', 56)->assertJsonPath('next_page', null)
            ->assertJsonPath('data.*.amount', [-500, 50, 100])->assertJsonPath('data.*.label', ['Abonnement', 'Recrédit · réservation', 'Recrédit · recherche sans réponse']);
    }

    private function buy(string $plan): TestResponse
    {
        return $this->postJson(self::URL, ['plan' => $plan, 'method' => 'wallet']);
    }
}
