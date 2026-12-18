<?php

use App\Http\Middleware\RequeteLocale;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api/v1',
        then: function (): void {
            // Le rendu anonyme ne crée ni session, ni cookie.
            Route::get('/up', fn () => response()->noContent());
            require __DIR__.'/../routes/web.php';
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(RequeteLocale::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api', 'api/*'));
        $exceptions->respond(function (Response $response, Throwable $exception, Request $request): Response {
            if (! $request->is('api', 'api/*')) {
                return $response;
            }

            $statut = $response->getStatusCode();
            $code = match ($statut) {
                404 => 'introuvable',
                405 => 'methode_refusee',
                default => 'indisponible',
            };

            $erreur = response()->json(['erreur' => $code], $statut);
            if ($response->headers->has('Allow')) {
                $erreur->headers->set('Allow', $response->headers->get('Allow'));
            }

            return $erreur;
        });
    })->create();
