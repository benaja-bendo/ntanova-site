<?php

use App\Http\Middleware\ArreterCompteFerme;
use App\Http\Middleware\ExigerAdministration;
use App\Http\Middleware\ExigerJetonFormulaire;
use App\Http\Middleware\LierSession;
use App\Http\Middleware\ProtegerSession;
use App\Http\Middleware\RelireAvantDAgir;
use App\Http\Middleware\RetourATraiter;
use App\Http\Middleware\VerifierHote;
use App\Http\Responses\ReponseMandatArrete;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Spatie\Permission\Middleware\RoleMiddleware;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(VerifierHote::class);
        $middleware->web(append: [LierSession::class, ProtegerSession::class, ArreterCompteFerme::class], replace: [
            PreventRequestForgery::class => ExigerJetonFormulaire::class,
        ]);
        $middleware->appendToPriorityList(StartSession::class, LierSession::class);
        $middleware->alias([
            'administration' => ExigerAdministration::class,
            'relire' => RelireAvantDAgir::class,
            'retour.a-traiter' => RetourATraiter::class,
            'role' => RoleMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        // Un formulaire refusé rend ce qui a été écrit, jamais un code à usage unique (Laravel écarte déjà les mots de passe).
        $exceptions->dontFlash(['code', 'recovery_code']);
        $exceptions->render(app(ReponseMandatArrete::class));
    })->create();

// La démonstration isolée ne charge jamais le .env de travail du développeur.
if (getenv('NTANOVA_ENV_DIR') !== false) {
    $dossier = (string) getenv('NTANOVA_ENV_DIR');
    $app->useEnvironmentPath($dossier);
    $app->useStoragePath($dossier.'/stockage');
}

return $app;
