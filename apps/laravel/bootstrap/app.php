<?php

declare(strict_types=1);

use App\Http\Middleware\AjouterBarreFinale;
use App\Http\Middleware\AjouterEnTetesDeSecurite;
use App\Http\Middleware\IdentifierRequete;
use App\Http\Middleware\ReserverALaPileLocale;
use App\Metier\Acces\ServiceDIdentiteIndisponible;
use App\Routing\BarreFinale;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        apiPrefix: 'api/v1',
        then: function (): void {
            // Santé : 204 sans corps. La page native de Laravel charge des polices et un script tiers.
            Route::get('/up', fn () => response()->noContent())->name('sante');

            // Pages publiques : ni session ni cookie, pour qu'une même page puisse être servie à tous depuis un cache.
            Route::middleware(BarreFinale::GROUPE)->group(base_path('routes/public.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend([IdentifierRequete::class, ReserverALaPileLocale::class]);
        // Le middleware `auth` (garde `web`, config/auth.php) renvoie un visiteur vers la connexion, puis vers la page voulue.
        $middleware->trimStrings(except: ['mot_de_passe', 'mot_de_passe_confirmation']);
        $middleware->redirectGuestsTo(fn () => route('connexion'));
        $middleware->append(AjouterEnTetesDeSecurite::class);

        // Pas de cache tant que la stratégie de cache des pages n'est pas décidée.
        $middleware->group(BarreFinale::GROUPE, [
            SubstituteBindings::class,
            AjouterBarreFinale::class,
            'cache.headers:no_store',
        ]);
        $middleware->appendToGroup('api', 'cache.headers:no_store');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Ni le mot de passe ni le code ne reviennent dans le formulaire après une erreur de validation.
        $exceptions->dontFlash(['mot_de_passe', 'mot_de_passe_confirmation', 'code']);

        // Une panne passagère du service d'identité ne ferme pas la session : une page 503, et la requête suivante réessaie.
        $exceptions->render(fn (ServiceDIdentiteIndisponible $e, Request $request) => $request->is('api', 'api/*')
            ? null
            : response()->view('erreurs.service-indisponible', [], 503, ['Retry-After' => '30']));

        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api', 'api/*'));

        // L'API répond par un code d'erreur stable, jamais par un message ou une trace.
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
