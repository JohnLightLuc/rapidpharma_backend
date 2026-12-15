<?php

use App\Http\Controllers\Admin;
use App\Http\Controllers\Client;
use App\Http\Controllers\ContactMessageController;
use App\Http\Controllers\JekoWebhookController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OrganismeController;
use App\Http\Controllers\PaymentSimulatorController;
use App\Http\Controllers\Pharmacy;
use App\Http\Controllers\PublicController;
use App\Http\Controllers\PushDeviceController;
use App\Http\Controllers\Realtime\RealtimeController;
use App\Http\Controllers\TicketController;
use Illuminate\Support\Facades\Route;

// Toutes les routes sont préfixées par /api/v1 (voir bootstrap/app.php).
Route::get('status', fn () => response()->json([
    'data' => ['name' => config('app.name'), 'version' => 'v1', 'time' => now()->toIso8601String()],
]))->name('status');

// Commun à tous les comptes connectés
Route::get('organismes', [OrganismeController::class, 'index'])->middleware('auth:sanctum')->name('organismes');

// Article partagé, lu sans compte (landing page)
Route::get('articles/{id}', [Client\ArticleController::class, 'show'])->whereNumber('id')->name('articles.show');

// Données publiques, sans compte (landing page, applications)
Route::prefix('public')->name('public.')->withoutMiddleware('throttle:api')->middleware('throttle:public')->group(function () {
    Route::get('pricing', [PublicController::class, 'pricing'])->name('pricing');
    Route::get('garde', [PublicController::class, 'garde'])->name('garde');
    Route::get('boxes', [PublicController::class, 'boxes'])->name('boxes');
    Route::get('company', [PublicController::class, 'company'])->name('company');
    Route::post('contact', [ContactMessageController::class, 'store'])->name('contact'); // clé X-Landing-Key
});

// Temps réel des discussions : où se connecter (docs/api-realtime.md)
Route::get('realtime', [RealtimeController::class, 'config'])->name('realtime');

// Confirmations de paiement de Jeko, signées. Sans limite d'appels : une confirmation refusée serait perdue.
Route::post('webhooks/jeko', JekoWebhookController::class)->withoutMiddleware('throttle:api')->name('webhooks.jeko');

// Faux mobile money, hors production
Route::get('simulator/payments/{id}', [PaymentSimulatorController::class, 'show'])->whereUuid('id')->name('simulator.payment');
Route::post('simulator/payments/{id}', [PaymentSimulatorController::class, 'finish'])->whereUuid('id')->name('simulator.payment.finish');

// Application patient
Route::prefix('client')->name('client.')->group(function () {
    Route::post('auth/code', [Client\AuthController::class, 'sendCode'])->name('auth.code');
    Route::post('auth/verify', [Client\AuthController::class, 'verifyCode'])->name('auth.verify');
    Route::post('auth/register', [Client\AuthController::class, 'register'])->name('auth.register');

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('auth/logout', [Client\AuthController::class, 'logout'])->name('auth.logout'); // même compte suspendu

        Route::middleware('client')->group(function () {
            Route::get('me', [Client\ProfileController::class, 'show'])->name('me');
            Route::patch('me', [Client\ProfileController::class, 'update'])->name('me.update');
            Route::post('me/avatar', [Client\ProfileController::class, 'storeAvatar'])->name('me.avatar');
            Route::delete('me/avatar', [Client\ProfileController::class, 'destroyAvatar'])->name('me.avatar.destroy');
            Route::get('me/data', [Client\DataController::class, 'show'])->name('data');
            Route::post('me/data/exports', [Client\DataController::class, 'export'])->name('data.export');
            Route::get('me/data/exports/{id}', [Client\DataController::class, 'download'])->whereNumber('id')->name('data.download');
            Route::delete('me', [Client\DataController::class, 'destroy'])->name('me.destroy');
            Route::put('me/organismes', [Client\ProfileController::class, 'syncOrganismes'])->name('me.organismes');
            Route::post('me/organismes', [OrganismeController::class, 'storeForClient'])->middleware('throttle:declare')->name('me.organismes.store');

            Route::get('notifications', [NotificationController::class, 'index'])->name('notifications');
            Route::post('notifications/read', [NotificationController::class, 'read'])->name('notifications.read');
            Route::put('devices', [PushDeviceController::class, 'store'])->name('devices.store');
            Route::delete('devices', [PushDeviceController::class, 'destroy'])->name('devices.destroy');

            // Conseils en ligne : lecture pour tous, discussions pour les abonnés
            Route::get('advice/options', [Client\ArticleController::class, 'options'])->name('advice.options');
            Route::get('articles', [Client\ArticleController::class, 'index'])->name('articles');
            Route::get('articles/{id}', [Client\ArticleController::class, 'show'])->whereNumber('id')->name('articles.show');
            Route::put('articles/{id}/like', [Client\ArticleController::class, 'like'])->whereNumber('id')->name('articles.like');
            Route::delete('articles/{id}/like', [Client\ArticleController::class, 'unlike'])->whereNumber('id')->name('articles.unlike');
            Route::post('articles/{id}/share', [Client\ArticleController::class, 'share'])->whereNumber('id')->name('articles.share');
            Route::post('articles/{id}/report', [Client\ArticleController::class, 'report'])->whereNumber('id')->name('articles.report');
            Route::get('conversations', [Client\ConversationController::class, 'index'])->name('conversations');
            Route::get('realtime', [RealtimeController::class, 'mine'])->name('realtime');
            Route::post('realtime/auth', [RealtimeController::class, 'auth'])->name('realtime.auth');
            Route::get('conversations/{id}', [Client\ConversationController::class, 'show'])->whereNumber('id')->name('conversations.show');
            Route::middleware('service:discussions')->group(function () {
                Route::post('conversations', [Client\ConversationController::class, 'store'])->middleware('throttle:conversations')->name('conversations.store');
                Route::post('conversations/{id}/messages', [Client\ConversationController::class, 'send'])->whereNumber('id')->name('conversations.send');
            });

            // Support
            Route::get('tickets', [TicketController::class, 'index'])->name('tickets');
            Route::post('tickets', [TicketController::class, 'store'])->middleware('throttle:tickets')->name('tickets.store');
            Route::get('tickets/{ref}', [TicketController::class, 'show'])->name('tickets.show');
            Route::post('tickets/{ref}/messages', [TicketController::class, 'reply'])->name('tickets.reply');

            Route::get('me/addresses', [Client\AddressController::class, 'index'])->name('addresses');
            Route::post('me/addresses', [Client\AddressController::class, 'store'])->name('addresses.store');
            Route::put('me/addresses/{address}', [Client\AddressController::class, 'update'])->whereNumber('address')->name('addresses.update');
            Route::post('me/addresses/{address}/default', [Client\AddressController::class, 'makeDefault'])->whereNumber('address')->name('addresses.default');
            Route::delete('me/addresses/{address}', [Client\AddressController::class, 'destroy'])->whereNumber('address')->name('addresses.destroy');

            Route::get('pharmacies', [Client\PharmacyController::class, 'index'])->name('pharmacies');
            Route::get('pharmacies/{code}', [Client\PharmacyController::class, 'show'])->name('pharmacies.show');

            // Espace santé, compris dans l'abonnement annuel
            Route::prefix('health')->name('health.')->group(function () {
                Route::get('options', [Client\Health\MedicationController::class, 'options'])->name('options');

                Route::middleware('service:rappels')->group(function () {
                    Route::get('intakes', [Client\Health\MedicationController::class, 'day'])->name('intakes');
                    Route::post('medications/{id}/intakes', [Client\Health\MedicationController::class, 'record'])->whereNumber('id')->name('medications.record');
                    Route::post('medications/{id}/photo', [Client\Health\MedicationController::class, 'storePhoto'])->whereNumber('id')->name('medications.photo');
                    Route::delete('medications/{id}/photo', [Client\Health\MedicationController::class, 'destroyPhoto'])->whereNumber('id')->name('medications.photo.destroy');
                    Route::apiResource('medications', Client\Health\MedicationController::class)->parameter('medications', 'id')->whereNumber('id');
                });

                Route::middleware('service:rendez_vous')->group(function () {
                    Route::post('appointments/{id}/cancel', [Client\Health\AppointmentController::class, 'cancel'])->whereNumber('id')->name('appointments.cancel');
                    Route::put('appointments/{id}/attendance', [Client\Health\AppointmentController::class, 'attendance'])->whereNumber('id')->name('appointments.attendance');
                    Route::post('appointments/{id}/restore', [Client\Health\AppointmentController::class, 'restore'])->whereNumber('id')->name('appointments.restore');
                    Route::apiResource('appointments', Client\Health\AppointmentController::class)->parameter('appointments', 'id')->whereNumber('id');
                });

                Route::middleware('service:boite_pharmacie')->group(function () {
                    Route::get('boxes/nearest', [Client\Health\BoxController::class, 'nearest'])->name('boxes.nearest');
                    Route::post('boxes/scan', [Client\Health\BoxController::class, 'scan'])->name('boxes.scan');
                    Route::post('boxes/deposits', [Client\Health\BoxController::class, 'deposit'])->name('boxes.deposit');
                    Route::post('cabinet/{id}/photo', [Client\Health\CabinetController::class, 'storePhoto'])->whereNumber('id')->name('cabinet.photo');
                    Route::delete('cabinet/{id}/photo', [Client\Health\CabinetController::class, 'destroyPhoto'])->whereNumber('id')->name('cabinet.photo.destroy');
                    Route::apiResource('cabinet', Client\Health\CabinetController::class)->parameter('cabinet', 'id')->whereNumber('id');
                });
            });

            Route::get('wallet', Client\WalletController::class)->name('wallet');
            Route::post('wallet/recharges', [Client\RechargeController::class, 'store'])->middleware('throttle:recharge')->name('recharges.store');
            Route::get('wallet/recharges/{ref}', [Client\RechargeController::class, 'show'])->name('recharges.show');
            Route::get('subscriptions', [Client\SubscriptionController::class, 'index'])->name('subscriptions');
            Route::post('subscriptions', [Client\SubscriptionController::class, 'store'])->name('subscriptions.store');

            Route::get('products', [Client\SearchController::class, 'products'])->name('products');
            Route::post('codes/check', [Client\SearchController::class, 'checkCode'])->middleware('throttle:search-code')->name('codes.check');
            Route::get('searches', [Client\SearchController::class, 'index'])->name('searches');
            Route::post('searches', [Client\SearchController::class, 'store'])->middleware('throttle:search-code')->name('searches.store');
            Route::get('searches/{ref}', [Client\SearchController::class, 'show'])->name('searches.show');
            Route::post('searches/{ref}/relaunch', [Client\SearchController::class, 'relaunch'])->name('searches.relaunch');
            Route::post('searches/{ref}/stop', [Client\SearchController::class, 'stop'])->name('searches.stop');
            Route::post('searches/{ref}/feedback', [Client\SearchController::class, 'feedback'])->name('searches.feedback');
            Route::post('searches/{ref}/review', Client\ReviewController::class)->name('searches.review');

            Route::get('searches/{ref}/responses/{response}', [Client\ReservationController::class, 'quote'])->whereNumber('response')->name('reservations.quote');
            Route::post('searches/{ref}/reservations', [Client\ReservationController::class, 'store'])->name('reservations.store');
            Route::get('reservations', [Client\ReservationController::class, 'index'])->name('reservations');
            Route::get('reservations/{reservation}', [Client\ReservationController::class, 'show'])->whereNumber('reservation')->name('reservations.show');
        });
    });
});

// Application pharmacie et web pharmacie
Route::prefix('pharmacy')->name('pharmacy.')->group(function () {
    Route::post('auth/code', [Pharmacy\AuthController::class, 'sendCode'])->name('auth.code');
    Route::post('auth/verify', [Pharmacy\AuthController::class, 'verifyCode'])->name('auth.verify');

    Route::get('signup/options', [Pharmacy\SignupController::class, 'options'])->name('signup.options');
    Route::post('signup/code', [Pharmacy\SignupController::class, 'sendCode'])->name('signup.code');
    Route::post('signup/verify', [Pharmacy\SignupController::class, 'verifyCode'])->name('signup.verify');
    Route::post('signup', [Pharmacy\SignupController::class, 'store'])->name('signup');

    Route::middleware(['auth:sanctum', 'pharmacy'])->group(function () {
        // Dossier d'inscription : accessible avant la validation
        Route::get('application', [Pharmacy\ApplicationController::class, 'show'])->name('application');
        Route::post('application', [Pharmacy\ApplicationController::class, 'update'])->name('application.update');

        Route::post('auth/logout', [Pharmacy\AuthController::class, 'logout'])->name('auth.logout');
        Route::get('me', [Pharmacy\AuthController::class, 'me'])->name('me');

        // Support et notifications : tous les membres, même avant la validation
        Route::get('tickets', [TicketController::class, 'index'])->name('tickets');
        Route::post('tickets', [TicketController::class, 'store'])->middleware('throttle:tickets')->name('tickets.store');
        Route::get('tickets/{ref}', [TicketController::class, 'show'])->name('tickets.show');
        Route::post('tickets/{ref}/messages', [TicketController::class, 'reply'])->name('tickets.reply');
        Route::get('notifications', [NotificationController::class, 'index'])->name('notifications');
        Route::post('notifications/read', [NotificationController::class, 'read'])->name('notifications.read');
        Route::put('devices', [PushDeviceController::class, 'store'])->name('devices.store');
        Route::delete('devices', [PushDeviceController::class, 'destroy'])->name('devices.destroy');

        // Pharmacie validée, tous les membres
        Route::middleware('right')->group(function () {
            Route::get('profile', [Pharmacy\ProfileController::class, 'show'])->name('profile');
            Route::put('availability', [Pharmacy\ProfileController::class, 'availability'])->name('availability');
            Route::get('garde', Pharmacy\GardeController::class)->name('garde');
        });

        Route::middleware('right:agr')->group(function () {
            Route::patch('profile', [Pharmacy\ProfileController::class, 'update'])->name('profile.update');
            Route::post('profile/organismes', [Pharmacy\ProfileController::class, 'declareOrganisme'])->middleware('throttle:declare')->name('profile.organismes.store');
            Route::post('profile/organismes/confirm', [Pharmacy\ProfileController::class, 'confirmOrganismes'])->name('profile.organismes.confirm');
            Route::put('profile/organismes/{organisme}', [Pharmacy\ProfileController::class, 'addOrganisme'])->whereNumber('organisme')->name('profile.organismes.add');
            Route::delete('profile/organismes/{organisme}', [Pharmacy\ProfileController::class, 'removeOrganisme'])->whereNumber('organisme')->name('profile.organismes.remove');
        });

        Route::get('dashboard', [Pharmacy\ActivityController::class, 'dashboard'])->middleware('right:home')->name('dashboard');
        Route::get('activity', [Pharmacy\ActivityController::class, 'show'])->middleware('right:activity')->name('activity');
        Route::get('activity/journal', [Pharmacy\ActivityController::class, 'journal'])->middleware('right:activity')->name('activity.journal');

        Route::middleware('right:codes')->group(function () {
            Route::get('codes', [Pharmacy\CodeController::class, 'index'])->name('codes');
            Route::get('codes/draft', [Pharmacy\CodeController::class, 'draft'])->name('codes.draft');
            Route::post('codes', [Pharmacy\CodeController::class, 'store'])->name('codes.store');
            Route::post('codes/lookup', [Pharmacy\CodeController::class, 'lookup'])->middleware('throttle:client-lookup')->name('codes.lookup');
            Route::post('codes/send', [Pharmacy\CodeController::class, 'send'])->middleware('throttle:client-lookup')->name('codes.send');
        });

        Route::middleware('right:reply')->group(function () {
            Route::get('requests', [Pharmacy\PatientRequestController::class, 'index'])->name('requests');
            Route::get('requests/{dispatch}', [Pharmacy\PatientRequestController::class, 'show'])->whereNumber('dispatch')->name('requests.show');
            Route::post('requests/{dispatch}/answer', [Pharmacy\PatientRequestController::class, 'answer'])->whereNumber('dispatch')->name('requests.answer');
            Route::post('requests/{dispatch}/ignore', [Pharmacy\PatientRequestController::class, 'ignore'])->whereNumber('dispatch')->name('requests.ignore');
        });

        Route::middleware('right:retrait')->group(function () {
            Route::get('reservations', [Pharmacy\ReservationController::class, 'index'])->name('reservations');
            Route::post('reservations/lookup', [Pharmacy\ReservationController::class, 'lookup'])->name('reservations.lookup');
            Route::post('reservations/pickup', [Pharmacy\ReservationController::class, 'pickup'])->name('reservations.pickup');
            Route::get('reservations/{reservation}', [Pharmacy\ReservationController::class, 'show'])->whereNumber('reservation')->name('reservations.show');
            Route::post('reservations/{reservation}/confirm', [Pharmacy\ReservationController::class, 'confirm'])->whereNumber('reservation')->name('reservations.confirm');
            Route::post('reservations/{reservation}/refuse', [Pharmacy\ReservationController::class, 'refuse'])->whereNumber('reservation')->name('reservations.refuse');
        });

        Route::middleware('right:art')->group(function () {
            Route::get('articles', [Pharmacy\ArticleController::class, 'index'])->name('articles');
            Route::post('articles', [Pharmacy\ArticleController::class, 'store'])->name('articles.store');
            Route::get('articles/{id}', [Pharmacy\ArticleController::class, 'show'])->whereNumber('id')->name('articles.show');
            Route::put('articles/{id}', [Pharmacy\ArticleController::class, 'update'])->whereNumber('id')->name('articles.update');
            Route::delete('articles/{id}', [Pharmacy\ArticleController::class, 'destroy'])->whereNumber('id')->name('articles.destroy');
            Route::post('articles/{id}/cover', [Pharmacy\ArticleController::class, 'cover'])->whereNumber('id')->name('articles.cover');
            Route::post('articles/{id}/submit', [Pharmacy\ArticleController::class, 'submit'])->whereNumber('id')->name('articles.submit');
            Route::post('articles/{id}/unpublish', [Pharmacy\ArticleController::class, 'unpublish'])->whereNumber('id')->name('articles.unpublish');
        });

        Route::middleware('right:chat')->group(function () {
            Route::get('conversations', [Pharmacy\ConversationController::class, 'index'])->name('conversations');
            Route::get('realtime', [RealtimeController::class, 'mine'])->name('realtime');
            Route::post('realtime/auth', [RealtimeController::class, 'auth'])->name('realtime.auth');
            Route::get('conversations/{id}', [Pharmacy\ConversationController::class, 'show'])->whereNumber('id')->name('conversations.show');
            Route::post('conversations/{id}/messages', [Pharmacy\ConversationController::class, 'send'])->whereNumber('id')->name('conversations.send');
            Route::post('conversations/{id}/close', [Pharmacy\ConversationController::class, 'close'])->whereNumber('id')->name('conversations.close');
            Route::post('conversations/{id}/reopen', [Pharmacy\ConversationController::class, 'reopen'])->whereNumber('id')->name('conversations.reopen');
        });

        Route::middleware('right:box')->group(function () {
            Route::get('box', [Pharmacy\BoxController::class, 'show'])->name('box');
            Route::get('box/deposits', [Pharmacy\BoxController::class, 'deposits'])->name('box.deposits');
            Route::get('box/collections', [Pharmacy\BoxController::class, 'collections'])->name('box.collections');
            Route::post('box/collect', [Pharmacy\BoxController::class, 'collect'])->name('box.collect');
        });

        Route::get('team', [Pharmacy\TeamController::class, 'index'])->middleware('right:team')->name('team');
        Route::middleware('right:titulaire')->group(function () {
            Route::post('team', [Pharmacy\TeamController::class, 'store'])->name('team.store');
            Route::patch('team/{member}', [Pharmacy\TeamController::class, 'update'])->whereNumber('member')->name('team.update');
            Route::delete('team/{member}', [Pharmacy\TeamController::class, 'destroy'])->whereNumber('member')->name('team.destroy');
        });
    });
});

// Back office. admin:module = lecture, admin:module,w = modification (config/roles.php)
Route::prefix('admin')->name('admin.')->group(function () {
    Route::post('auth/code', [Admin\AuthController::class, 'sendCode'])->name('auth.code');
    Route::post('auth/verify', [Admin\AuthController::class, 'verifyCode'])->name('auth.verify');
    Route::post('auth/invitation', [Admin\AuthController::class, 'acceptInvitation'])->middleware('throttle:10,1')->name('auth.invitation');

    Route::middleware('auth:sanctum')->group(function () {
        Route::middleware('admin')->group(function () {
            Route::get('me', [Admin\AuthController::class, 'me'])->name('me');
            Route::post('auth/logout', [Admin\AuthController::class, 'logout'])->name('auth.logout');
            Route::get('profile', [Admin\ProfileController::class, 'show'])->name('profile');
            Route::patch('profile', [Admin\ProfileController::class, 'update'])->name('profile.update');
            Route::delete('profile/sessions', [Admin\ProfileController::class, 'revokeOthers'])->name('profile.sessions.others');
            Route::delete('profile/sessions/{session}', [Admin\ProfileController::class, 'revoke'])->whereNumber('session')->name('profile.sessions.revoke');
            Route::get('notifications', [Admin\NotificationController::class, 'index'])->name('notifications');
            Route::post('notifications/read', [Admin\NotificationController::class, 'readAll'])->name('notifications.read-all');
            Route::post('notifications/{id}/read', [Admin\NotificationController::class, 'read'])->whereUuid('id')->name('notifications.read');
        });

        // Inscriptions des pharmacies
        Route::get('applications', [Admin\ApplicationController::class, 'index'])->middleware('admin:kyc')->name('applications');
        Route::get('official-pharmacies', [Admin\OfficialPharmacyController::class, 'show'])->middleware('admin:kyc')->name('official-pharmacies');
        Route::post('official-pharmacies', [Admin\OfficialPharmacyController::class, 'store'])->middleware('admin:kyc,w')->name('official-pharmacies.store');
        Route::get('applications/{pharmacy:code}', [Admin\ApplicationController::class, 'show'])->middleware('admin:kyc')->name('applications.show');
        Route::middleware('admin:kyc,w')->group(function () {
            Route::put('applications/{pharmacy:code}/documents/{type}', [Admin\ApplicationController::class, 'check'])->name('applications.check');
            Route::post('applications/{pharmacy:code}/decision', [Admin\ApplicationController::class, 'decide'])->name('applications.decide');
        });

        Route::get('dashboard', Admin\DashboardController::class)->middleware('admin:dash')->name('dashboard');

        // Pharmacies validées
        Route::middleware('admin:pharmas')->group(function () {
            Route::get('pharmacies', [Admin\PharmacyController::class, 'index'])->name('pharmacies');
            Route::get('pharmacies/{pharmacy:code}', [Admin\PharmacyController::class, 'show'])->name('pharmacies.show');
            Route::get('pharmacies/{pharmacy:code}/activity', [Admin\PharmacyController::class, 'activity'])->name('pharmacies.activity');
        });
        Route::post('pharmacies/{pharmacy:code}/status', [Admin\PharmacyController::class, 'status'])->middleware('admin:pharmas,w')->name('pharmacies.status');
        Route::post('pharmacies/{pharmacy:code}/remind', [Admin\PharmacyController::class, 'remind'])->middleware('admin:pharmas,w')->name('pharmacies.remind');

        // Planning des gardes, par mois AAAA-MM
        Route::get('garde/{month}', [Admin\GardeController::class, 'show'])->where('month', '20[0-9]{2}-(0[1-9]|1[0-2])')->middleware('admin:garde')->name('garde.show');
        Route::middleware('admin:garde,w')->group(function () {
            Route::put('garde/{month}', [Admin\GardeController::class, 'save'])->where('month', '20[0-9]{2}-(0[1-9]|1[0-2])')->name('garde.save');
            Route::post('garde/{month}/publish', [Admin\GardeController::class, 'publish'])->where('month', '20[0-9]{2}-(0[1-9]|1[0-2])')->name('garde.publish');
        });

        // Patients
        Route::middleware('admin:clients')->group(function () {
            Route::get('clients', [Admin\ClientController::class, 'index'])->name('clients');
            Route::get('clients/{client:public_id}', [Admin\ClientController::class, 'show'])->name('clients.show');
            Route::get('clients/{client:public_id}/transactions', [Admin\ClientController::class, 'transactions'])->name('clients.transactions');
        });
        Route::middleware('admin:clients,w')->group(function () {
            Route::post('clients/{client:public_id}/status', [Admin\ClientController::class, 'status'])->name('clients.status');
            Route::post('clients/{client:public_id}/credit', [Admin\ClientController::class, 'credit'])->name('clients.credit');
            Route::post('clients/{client:public_id}/subscription', [Admin\ClientController::class, 'subscription'])->name('clients.subscription');
        });

        // Recherches
        Route::middleware('admin:searches')->group(function () {
            Route::get('searches', [Admin\SearchController::class, 'index'])->name('searches');
            Route::get('searches/{search:ref}', [Admin\SearchController::class, 'show'])->name('searches.show');
        });
        Route::post('searches/{search:ref}/recredit', [Admin\SearchController::class, 'recredit'])->middleware('admin:searches,w')->name('searches.recredit');
        Route::post('searches/{search:ref}/close', [Admin\SearchController::class, 'close'])->middleware('admin:searches,w')->name('searches.close');

        // Organismes : assurances, mutuelles, bons
        Route::get('organismes', [Admin\OrganismeController::class, 'index'])->middleware('admin:orgs')->name('organismes');
        Route::get('organismes/{organisme}', [Admin\OrganismeController::class, 'show'])->whereNumber('organisme')->middleware('admin:orgs')->name('organismes.show');
        Route::middleware('admin:orgs,w')->group(function () {
            Route::post('organismes', [Admin\OrganismeController::class, 'store'])->name('organismes.store');
            Route::patch('organismes/{organisme}', [Admin\OrganismeController::class, 'update'])->name('organismes.update');
            Route::post('organismes/{organisme}/merge', [Admin\OrganismeController::class, 'merge'])->name('organismes.merge');
            Route::post('organismes/{organisme}/reject', [Admin\OrganismeController::class, 'reject'])->name('organismes.reject');
        });

        // Paramètres de recherche et informations de l'entreprise
        Route::get('params', [Admin\ParamsController::class, 'show'])->middleware('admin:params')->name('params');
        Route::put('params', [Admin\ParamsController::class, 'update'])->middleware('admin:params,w')->name('params.update');
        Route::get('company', [Admin\CompanyController::class, 'show'])->middleware('admin:params')->name('company');
        Route::put('company', [Admin\CompanyController::class, 'update'])->middleware('admin:params,w')->name('company.update');

        // Finances
        Route::get('subscriptions', [Admin\SubscriptionController::class, 'index'])->middleware('admin:subs')->name('subscriptions');
        Route::post('subscriptions/plans', [Admin\SubscriptionController::class, 'storePlan'])->middleware('admin:subs,w')->name('subscriptions.plans.store');
        Route::patch('subscriptions/plans/{plan}', [Admin\SubscriptionController::class, 'plan'])->middleware('admin:subs,w')->name('subscriptions.plan');
        Route::middleware('admin:pays')->group(function () {
            Route::get('payments', [Admin\PaymentController::class, 'index'])->name('payments');
            Route::get('payments/{payment:ref}', [Admin\PaymentController::class, 'show'])->name('payments.show');
        });
        Route::get('treasury', [Admin\TreasuryController::class, 'index'])->middleware('admin:treso')->name('treasury');
        Route::get('treasury/transactions', [Admin\TreasuryController::class, 'transactions'])->middleware('admin:treso')->name('treasury.transactions');
        Route::get('treasury/payouts', [Admin\PayoutController::class, 'index'])->middleware('admin:treso')->name('treasury.payouts');
        Route::middleware('admin:treso,w')->group(function () {
            Route::post('treasury/payouts', [Admin\PayoutController::class, 'store'])->name('treasury.payouts.store');
            Route::post('treasury/payouts/{payout:ref}/paid', [Admin\PayoutController::class, 'paid'])->name('treasury.payouts.paid');
            Route::post('treasury/payouts/{payout:ref}/cancel', [Admin\PayoutController::class, 'cancel'])->name('treasury.payouts.cancel');
        });
        Route::get('pricing', [Admin\PricingController::class, 'show'])->middleware('admin:tarifs')->name('pricing');
        Route::put('pricing', [Admin\PricingController::class, 'update'])->middleware('admin:tarifs,w')->name('pricing.update');

        // Box de collecte
        Route::middleware('admin:boxes')->group(function () {
            Route::get('boxes', [Admin\BoxController::class, 'index'])->name('boxes');
            Route::get('boxes/{box:code}', [Admin\BoxController::class, 'show'])->name('boxes.show');
            Route::get('boxes/{box:code}/deposits', [Admin\BoxController::class, 'deposits'])->name('boxes.deposits');
            Route::get('boxes/{box:code}/collections', [Admin\BoxController::class, 'collections'])->name('boxes.collections');
        });
        Route::middleware('admin:boxes,w')->group(function () {
            Route::post('boxes', [Admin\BoxController::class, 'store'])->name('boxes.store');
            Route::patch('boxes/{box:code}', [Admin\BoxController::class, 'update'])->name('boxes.update');
            Route::post('boxes/{box:code}/photo', [Admin\BoxController::class, 'photo'])->name('boxes.photo');
            Route::post('boxes/{box:code}/collect', [Admin\BoxController::class, 'collect'])->name('boxes.collect');
        });

        // Espace santé : chiffres anonymes (RG-110)
        Route::get('health', Admin\HealthController::class)->middleware('admin:sante')->name('health');

        // Relecture des conseils
        Route::get('articles', [Admin\ArticleController::class, 'index'])->middleware('admin:content')->name('articles');
        Route::get('articles/{id}', [Admin\ArticleController::class, 'show'])->whereNumber('id')->middleware('admin:content')->name('articles.show');
        Route::post('articles/{id}/decision', [Admin\ArticleController::class, 'decide'])->whereNumber('id')->middleware('admin:content,w')->name('articles.decide');

        // Tickets de support
        Route::middleware('admin:tickets')->group(function () {
            Route::get('tickets', [Admin\TicketController::class, 'index'])->name('tickets');
            Route::get('tickets/options', [Admin\TicketController::class, 'options'])->name('tickets.options');
            Route::get('tickets/{ticket:ref}', [Admin\TicketController::class, 'show'])->name('tickets.show');
        });
        Route::middleware('admin:tickets,w')->group(function () {
            Route::patch('tickets/{ticket:ref}', [Admin\TicketController::class, 'update'])->name('tickets.update');
            Route::post('tickets/{ticket:ref}/take', [Admin\TicketController::class, 'take'])->name('tickets.take');
            Route::post('tickets/{ticket:ref}/messages', [Admin\TicketController::class, 'reply'])->name('tickets.reply');
            Route::post('tickets/{ticket:ref}/recredit', [Admin\TicketController::class, 'recredit'])->name('tickets.recredit');
            Route::post('tickets/{ticket:ref}/close', [Admin\TicketController::class, 'close'])->name('tickets.close');
            Route::post('tickets/{ticket:ref}/reopen', [Admin\TicketController::class, 'reopen'])->name('tickets.reopen');
        });

        // Messages du site (landing page), traités par le support
        Route::middleware('admin:tickets')->group(function () {
            Route::get('contact-messages', [Admin\ContactMessageController::class, 'index'])->name('contact-messages');
            Route::get('contact-messages/options', [Admin\ContactMessageController::class, 'options'])->name('contact-messages.options');
            Route::get('contact-messages/{message}', [Admin\ContactMessageController::class, 'show'])->name('contact-messages.show');
        });
        Route::middleware('admin:tickets,w')->group(function () {
            Route::patch('contact-messages/{message}', [Admin\ContactMessageController::class, 'update'])->name('contact-messages.update');
            Route::post('contact-messages/{message}/take', [Admin\ContactMessageController::class, 'take'])->name('contact-messages.take');
        });

        // Administrateurs et journal
        Route::middleware('admin:admins')->group(function () {
            Route::get('admins', [Admin\AdminController::class, 'index'])->name('admins');
            Route::get('roles', [Admin\AdminController::class, 'roles'])->name('roles');
            Route::get('journal', [Admin\AdminController::class, 'journal'])->name('journal');
        });
        Route::middleware('admin:admins,w')->group(function () {
            Route::post('admins', [Admin\AdminController::class, 'invite'])->name('admins.invite');
            Route::post('admins/{admin}/invitation', [Admin\AdminController::class, 'resend'])->name('admins.resend');
            Route::patch('admins/{admin}', [Admin\AdminController::class, 'update'])->name('admins.update');
        });
    });
});
