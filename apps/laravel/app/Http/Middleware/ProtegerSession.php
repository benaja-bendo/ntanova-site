<?php

namespace App\Http\Middleware;

use App\Http\Controllers\CarteController;
use App\Models\User;
use App\Support\DestinationsFormulaires;
use App\Support\SitePublic;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class ProtegerSession
{
    public function __construct(private SitePublic $public) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (config('espaces.hotes') && $request->routeIs('register.store')) {
            $request->merge(['remember' => false]);
        }
        if ($request->routeIs('verification.verify', 'password.update', 'password.email', 'mon-compte.adresse.confirmer')) {
            $request->session()->forget('demonstration.courrier');
        }
        abort_if($request->routeIs('two-factor.enable') && $request->boolean('force'), 403);
        if ($request->routeIs('two-factor.login.store') && $id = $request->session()->get('login.id')) {
            $response = DB::transaction(function () use ($request, $next, $id): Response {
                $compte = User::query()->whereKey($id)->lockForUpdate()->first();
                if (! $compte?->hasEnabledTwoFactorAuthentication()
                    || $request->session()->get('login.expiration', 0) <= now()->timestamp
                    || $request->session()->get('login.version') !== $compte->authVersion()) {
                    $request->session()->forget('login');

                    return redirect()->route('login')->withErrors(['email' => 'La demande a expiré. Reconnectez-vous.']);
                }

                return $next($request);
            });
        } else {
            $response = $next($request);
        }

        if ($request->routeIs('contact', 'contact.fiche', 'contact.liaison', 'contribuer')) {
            $response = ReponsePublique::ajouterBarreFinaleSiNecessaire($request, $response);
        }

        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'same-origin');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set(
            'Permissions-Policy',
            $request->routeIs('relais', 'relais.*')
                ? 'microphone=(), camera=(self), geolocation=(self)'
                : 'microphone=(), camera=(), geolocation=()',
        );
        if (! $response->headers->has('Content-Security-Policy')) {
            // Les photos déjà publiées viennent du site public : l'espace école ajoute son adresse exacte, les autres rien.
            $images = $request->getHost() === config('espaces.hotes.ecole') ? $this->public->origine() : null;
            $images = $images === null ? "'self'" : "'self' ".$images;
            $formulaires = DestinationsFormulaires::pour($request->getHost());
            $response->headers->set(
                'Content-Security-Policy',
                "default-src 'self'; base-uri 'none'; frame-ancestors 'none'; object-src 'none'; form-action {$formulaires}; img-src {$images} data: blob:; style-src 'self' 'unsafe-inline'; worker-src 'self' blob:"
                    // La carte d'un relevé lit le même fond que la carte publique.
                    .($request->routeIs('admin.signalements.examiner') ? '; connect-src '.CarteController::connexions().';' : ''),
            );
        }

        return $response;
    }
}
