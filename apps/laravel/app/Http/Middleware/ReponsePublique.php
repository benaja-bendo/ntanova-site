<?php

namespace App\Http\Middleware;

use App\Actions\Trafic\CompterTrafic;
use App\Enums\MesureTrafic;
use App\Http\Controllers\CarteController;
use App\Support\AdressesPubliques;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class ReponsePublique
{
    public function __construct(private CompterTrafic $compteur) {}

    public function handle(Request $request, Closure $next): Response
    {
        $reponse = $next($request);
        $reponse = self::ajouterBarreFinaleSiNecessaire($request, $reponse);
        $this->mesurerVisite($request, $reponse);
        $entetes = $reponse->headers;
        $entetes->set('Referrer-Policy', 'no-referrer');
        $entetes->set('X-Content-Type-Options', 'nosniff');
        $entetes->set('X-Frame-Options', 'DENY');
        if (! $entetes->has('Cache-Control') || ! str_contains((string) $entetes->get('Cache-Control'), 'public')) {
            $entetes->set('Cache-Control', 'private, no-store');
        }
        $entetes->set('Permissions-Policy', 'microphone=(), camera=(), geolocation=(self)');
        $connectSrc = "'self'";
        $tuiles = CarteController::urlTuiles();
        if ($tuiles !== null && str_starts_with($tuiles, 'https://')) {
            $parties = parse_url($tuiles);
            if (is_array($parties) && isset($parties['scheme'], $parties['host'])) {
                $origine = $parties['scheme'].'://'.$parties['host'].(isset($parties['port']) ? ':'.$parties['port'] : '');
                $connectSrc .= ' '.$origine;
            }
        }
        $entetes->set('Content-Security-Policy', "default-src 'self'; connect-src {$connectSrc}; base-uri 'none'; frame-ancestors 'none'; object-src 'none'; form-action 'self'; img-src 'self' data: blob:; style-src 'self' 'unsafe-inline'; worker-src 'self' blob:");
        if (! AdressesPubliques::indexable()) {
            $entetes->set('X-Robots-Tag', 'noindex');
        }

        return $reponse;
    }

    /**
     * Impose la forme canonique avec barre finale sur les pages HTML 200 sans toucher aux redirections (1 saut) ni aux 404.
     * En tests Pest, MakesHttpRequests::get() retire la barre finale avant d'appeler le noyau : la vérification reste activable par configuration.
     */
    public static function ajouterBarreFinaleSiNecessaire(Request $request, Response $reponse): Response
    {
        if (app()->runningUnitTests() && ! config('annuaire.barre_finale_en_test', false)) {
            return $reponse;
        }
        if (! in_array($request->method(), ['GET', 'HEAD'], true) || $reponse->getStatusCode() !== 200) {
            return $reponse;
        }
        if (! str_starts_with(strtolower((string) $reponse->headers->get('Content-Type')), 'text/html')) {
            return $reponse;
        }

        $uriBrute = (string) $request->server('REQUEST_URI', '');
        $cheminBrut = (string) parse_url($uriBrute, PHP_URL_PATH);
        if ($cheminBrut === '' || $cheminBrut === '/' || str_ends_with($cheminBrut, '/') || preg_match('/\.[a-z0-9]{1,8}$/i', $cheminBrut) === 1) {
            return $reponse;
        }

        $cheminPropre = '/'.ltrim($cheminBrut, '/').'/';
        $requete = (string) parse_url($uriBrute, PHP_URL_QUERY);
        $cible = $request->getSchemeAndHttpHost().$cheminPropre.($requete !== '' ? '?'.$requete : '');

        return new RedirectResponse($cible, 301);
    }

    private function mesurerVisite(Request $request, Response $reponse): void
    {
        if (! $request->isMethod('GET') || $reponse->getStatusCode() !== 200) {
            return;
        }

        $explicite = $request->attributes->get('mesure_trafic');
        if (is_array($explicite) && ($explicite[0] ?? null) instanceof MesureTrafic) {
            $campusId = isset($explicite[1]) && is_string($explicite[1]) ? $explicite[1] : null;
            $this->compteur->enregistrerVisite($request, $explicite[0], $campusId);

            return;
        }

        $evenement = match ($request->route()?->getName()) {
            'accueil' => MesureTrafic::VisiteAccueil,
            'villes', 'lieu' => MesureTrafic::VisiteLieu,
            'orienter' => MesureTrafic::VisiteOrienter,
            'directions' => MesureTrafic::VisitePourEcoles,
            'donnees', 'methode', 'a-propos', 'confidentialite', 'mentions-legales' => MesureTrafic::VisiteEditoriale,
            default => null,
        };
        if ($evenement !== null) {
            $this->compteur->enregistrerVisite($request, $evenement);
        }
    }
}
