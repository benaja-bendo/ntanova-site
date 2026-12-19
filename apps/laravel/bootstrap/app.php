<?php

use App\Http\Middleware\ExigerAdministration;
use App\Http\Middleware\ProtegerSession;
use App\Http\Middleware\VerifierHote;
use App\Http\Responses\ReponseMandatArrete;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Spatie\Permission\Middleware\RoleMiddleware;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(VerifierHote::class);
        $middleware->web(append: [ProtegerSession::class]);
        $middleware->alias([
            'administration' => ExigerAdministration::class,
            'role' => RoleMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        $exceptions->render(app(ReponseMandatArrete::class));
    })->create();

// La démonstration isolée ne charge jamais le .env de travail du développeur.
if (getenv('NTANOVA_ENV_DIR') !== false) {
    $app->useEnvironmentPath((string) getenv('NTANOVA_ENV_DIR'));
}

return $app;
