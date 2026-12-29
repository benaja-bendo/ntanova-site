<?php

namespace App\Http\Middleware;

use App\Actions\Identite\ConnexionNavigateur;
use App\Actions\Identite\EchangeDeCode;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

final class LierSession
{
    public function __construct(private ConnexionNavigateur $connexions, private EchangeDeCode $echange) {}

    /** Contrôle commun, avant auth et avant toute résolution de dossier privé. */
    public function handle(Request $requete, Closure $suite): Response
    {
        $hotes = config('espaces.hotes');
        if (! $hotes) {
            return $suite($requete);
        }

        $espace = array_search($requete->getHost(), $hotes, true);
        abort_unless(is_string($espace), 421);
        $session = $requete->session();
        $compte = $requete->user();
        $id = $session->get('connexion.id');
        if (($compte || $id) && (! $compte || $requete->getHost() !== $session->get('connexion.hote')
            || ! $this->connexions->valide($compte, $id))) {
            Auth::logoutCurrentDevice();
            $session->invalidate();
            $session->regenerateToken();
            if (! $requete->isMethodSafe()) {
                abort(401);
            }
            $compte = null;
        }
        if ($espace !== 'site' && ! $compte && ! $requete->routeIs('ecole.retour', 'relais.retour', 'ecole.bienvenue')) {
            if (! $requete->isMethod('GET') || $requete->is('api/*') || $requete->expectsJson()) {
                abort(401);
            }

            // Arrivée directe sur ecole.ntanova.com/ : vérifier silencieusement si une session existe sur le site,
            // sinon afficher la porte d'entrée professionnelle dédiée sur ecole.ntanova.com/bienvenue.
            if ($espace === 'ecole' && $requete->routeIs('ecole.entree') && Route::has('connexion.espace-ecole')) {
                return redirect()->away(route('connexion.espace-ecole'));
            }

            return $this->echange->commencer($requete, $espace);
        }

        if ($requete->isMethod('HEAD') && $requete->headers->has('X-CSRF-TOKEN')) {
            abort_unless(hash_equals($session->token(), (string) $requete->header('X-CSRF-TOKEN')), 419);
        }
        $ancienneVersion = $compte?->authVersion();
        $reponse = $suite($requete);
        if ($id && $requete->routeIs('logout', 'ecole.deconnexion', 'relais.deconnexion')
            && $reponse->isRedirection() && ! $requete->user()) {
            $avis = $this->connexions->avisDeFermeture($id);
            if ($avis) {
                return redirect()->route('relais.verrou', ['avis' => $avis], 303);
            }
        }
        if ($espace === 'site' && $compte && $ancienneVersion !== $compte->authVersion() && $requete->user()?->is($compte)) {
            $this->connexions->actualiser($id, $compte, $ancienneVersion);
        }

        return $reponse;
    }
}
