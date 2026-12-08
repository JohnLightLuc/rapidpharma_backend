<?php

use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\EnsureClient;
use App\Http\Middleware\EnsurePharmacyRight;
use App\Http\Middleware\EnsurePharmacyUser;
use App\Http\Middleware\EnsureService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        apiPrefix: 'api/v1',
        then: fn () => Route::redirect('/', '/api/v1/status'),
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->throttleApi();
        $middleware->alias(['admin' => EnsureAdmin::class, 'client' => EnsureClient::class, 'pharmacy' => EnsurePharmacyUser::class, 'right' => EnsurePharmacyRight::class, 'service' => EnsureService::class]);
        // Aucune page de connexion : un appel non authentifié reçoit un 401 JSON.
        $middleware->redirectGuestsTo(fn () => null);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn () => true);
        // Sans le nom des classes internes.
        $exceptions->map(ModelNotFoundException::class, fn () => new NotFoundHttpException('Élément introuvable.'));
    })->create();
