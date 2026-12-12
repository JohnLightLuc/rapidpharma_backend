<?php

namespace App\Providers;

use App\Models\Admin;
use App\Models\Client;
use App\Models\Pharmacy;
use App\Models\PharmacyUser;
use App\Payments\PaymentGateway;
use App\Payments\SimulatedGateway;
use App\Push\FcmPushSender;
use App\Push\LogPushSender;
use App\Push\PushSender;
use App\Sms\LogSmsSender;
use App\Sms\SmsSender;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(SmsSender::class, function () {
            // En production, les codes ne doivent ni rester sans envoi ni finir dans les logs.
            if (config('rapidpharma.sms.driver') !== 'log' || $this->app->isProduction()) {
                throw new RuntimeException('Aucun fournisseur de SMS configuré (SMS_DRIVER).');
            }

            return new LogSmsSender;
        });

        // Une seule instance : le jeton OAuth de Firebase sert pour tous les envois.
        $this->app->singleton(PushSender::class, fn () => match (config('rapidpharma.push.driver')) {
            'fcm' => FcmPushSender::fromConfig(config('rapidpharma.push.firebase_credentials')),
            'log' => new LogPushSender,
            default => throw new RuntimeException('Service de push inconnu (PUSH_DRIVER) : fcm ou log.'),
        });

        $this->app->bind(PaymentGateway::class, function () {
            // En production, un paiement simulé donnerait du crédit gratuit.
            if (! SimulatedGateway::enabled()) {
                throw new RuntimeException('Aucun prestataire de paiement configuré (PAYMENT_DRIVER).');
            }

            return new SimulatedGateway;
        });
    }

    public function boot(): void
    {
        Model::shouldBeStrict(! $this->app->isProduction());

        // Le back office appelle l'API par le réseau interne : les liens vers les fichiers gardent l'adresse publique.
        if (! $this->app->environment('local', 'testing')) {
            URL::forceRootUrl(config('app.url'));
            URL::forceScheme(parse_url(config('app.url'), PHP_URL_SCHEME) ?: 'https');
        }

        // Noms courts en base (jetons, appareils, notifications, tickets) plutôt que des noms de classes.
        Relation::enforceMorphMap([
            'admin' => Admin::class,
            'client' => Client::class,
            'pharmacy' => Pharmacy::class,
            'pharmacy_user' => PharmacyUser::class,
        ]);

        // Chaque type de compte a sa propre numérotation : la clé inclut le type de compte.
        RateLimiter::for('api', function (Request $request) {
            $user = $request->user();

            return Limit::perMinute(60)->by($user ? $user::class.':'.$user->getAuthIdentifier() : $request->ip());
        });

        // Essais de codes de recherche par un patient, et recherches de patients par une pharmacie.
        // Données publiques : la landing page les met en cache, mais tous ses visiteurs partagent son adresse IP.
        RateLimiter::for('public', fn (Request $request) => Limit::perMinute(120)->by('public:'.$request->ip()));
        RateLimiter::for('search-code', fn (Request $request) => Limit::perMinute(10)->by('client:'.$request->user()->getKey()));
        RateLimiter::for('client-lookup', fn (Request $request) => Limit::perHour(60)->by('pharmacy:'.$request->user()->pharmacy_id));

        // Recharges du porte-monnaie : chacune ouvre une demande chez le prestataire.
        RateLimiter::for('recharge', fn (Request $request) => Limit::perMinute(5)->by('client:'.$request->user()->getKey()));

        // Ouverture de tickets de support.
        RateLimiter::for('tickets', fn (Request $request) => Limit::perDay(10)->by($request->user()->getMorphClass().':'.$request->user()->getKey()));

        // Nouvelles discussions avec un pharmacien.
        RateLimiter::for('conversations', fn (Request $request) => Limit::perDay(10)->by('client:'.$request->user()->getKey()));

        // Ajouts à la liste commune des organismes.
        RateLimiter::for('declare', fn (Request $request) => Limit::perDay(10)->by($request->user()->getMorphClass().':'.$request->user()->getKey()));
    }
}
