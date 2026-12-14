<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Client;
use App\Models\Subscription;
use App\Notifications\NotificationType;
use App\Support\Plans;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Souscription, renouvellement et échéance des abonnements (RG-60 à RG-62). */
class SubscriptionService
{
    public function __construct(private WalletService $wallet) {}

    /** Payé avec le solde. Les jours restants d'un abonnement en cours ne sont jamais perdus. */
    public function subscribe(Client $client, string $plan): Subscription
    {
        return DB::transaction(function () use ($client, $plan) {
            Client::lockForUpdate()->findOrFail($client->id); // un seul achat à la fois
            ['starts_at' => $start, 'ends_at' => $end, 'available_from' => $from] = $this->period($client, $plan);
            if ($from) {
                throw new ApiException(409, 'already_subscribed', 'Vous avez déjà un abonnement. Vous pourrez le renouveler à partir du '.$from->format('d/m/Y').'.', ['available_from' => $from->toDateString()]);
            }

            $offer = Plans::all()[$plan];
            if (! $offer['active']) {
                throw new ApiException(409, 'plan_unavailable', "Cette formule n'est plus proposée pour le moment.");
            }
            $price = $offer['price'];
            $payment = $this->wallet->pay($client, $price, 'subscription', ['plan' => $plan]);

            return $client->subscriptions()->create(['plan' => $plan, 'price' => $price, 'starts_at' => $start, 'ends_at' => $end, 'payment_id' => $payment->id])->refresh();
        });
    }

    /**
     * Période qu'ouvrirait cette formule aujourd'hui. Un renouvellement commence après l'abonnement en cours ; une
     * formule avec plus de services commence aussitôt, et les jours restants s'ajoutent à sa durée.
     *
     * @return array{starts_at: CarbonImmutable, ends_at: CarbonImmutable, available_from: ?CarbonImmutable} available_from : achat possible plus tard seulement
     */
    public function period(Client $client, string $plan): array
    {
        $today = CarbonImmutable::today();
        $plans = Plans::all();
        $paid = $client->subscriptions()->where('status', 'active')->whereDate('ends_at', '>=', $today)->get();
        $last = $paid->max('ends_at')?->toImmutable();
        $next = $last?->addDay() ?? $today;
        $upgrade = $last === null || array_diff($plans[$plan]['services'], ...$paid->map(fn (Subscription $subscription) => $plans[$subscription->plan]['services'])->all()) !== [];
        $from = $last?->subDays((int) config('rapidpharma.subscription_notice_days'));

        return [
            'starts_at' => $upgrade ? $today : $next,
            'ends_at' => $next->addMonthsNoOverflow($plans[$plan]['months'])->subDay(),
            'available_from' => ! $upgrade && $from->gt($today) ? $from : null,
        ];
    }

    /** Chaque jour : clôt les abonnements finis et prévient avant l'échéance, une seule fois. */
    public function daily(): void
    {
        Subscription::with('client')->where('status', 'active')->whereDate('ends_at', '<', today())->lazyById()->each(function (Subscription $subscription) {
            try {
                $this->expire($subscription);
            } catch (Throwable $e) {
                report($e);
            }
        });

        $days = (int) config('rapidpharma.subscription_notice_days');
        Subscription::with('client')->where('status', 'active')->whereDate('starts_at', '<=', today())->whereDate('ends_at', '<=', today()->addDays($days))
            ->whereHas('client', fn ($client) => $client->where('status', 'active')->whereNull('anonymized_at')->where('notify_subscription', true))
            ->lazyById()->each(function (Subscription $subscription) {
                try {
                    $this->remind($subscription);
                } catch (Throwable $e) {
                    report($e); // les autres patients doivent être prévenus quand même
                }
            });
    }

    /** Abonnement fini : le patient est prévenu, sauf s'il a déjà un abonnement qui prend le relais. */
    private function expire(Subscription $subscription): void
    {
        DB::transaction(function () use ($subscription) {
            if (! Subscription::whereKey($subscription->id)->where('status', 'active')->update(['status' => 'expired'])) {
                return;
            }
            $client = $subscription->client;
            if ($client->status !== 'active' || $client->anonymized_at || $client->subscriptions()->where('status', 'active')->whereDate('ends_at', '>=', today())->exists()) {
                return;
            }
            $client->inform(NotificationType::SubscriptionExpired, 'Votre abonnement est terminé', 'Renouvelez-le pour retrouver vos recherches illimitées.', ['subscription' => $subscription->id], "subscription.expired.{$subscription->id}");
        });
    }

    private function remind(Subscription $subscription): void
    {
        $client = $subscription->client;
        $renewed = $client->subscriptions()->where('status', 'active')->whereDate('ends_at', '>', $subscription->ends_at)->exists();
        if ($renewed || $client->notifications()->where('type', NotificationType::SubscriptionEnding->value)->where('data->subscription', $subscription->id)->exists()) {
            return;
        }
        $client->inform(NotificationType::SubscriptionEnding, 'Votre abonnement se termine bientôt', 'Il prend fin le '.$subscription->ends_at->format('d/m/Y').'. Renouvelez-le pour garder vos recherches illimitées.', ['subscription' => $subscription->id]);
    }
}
