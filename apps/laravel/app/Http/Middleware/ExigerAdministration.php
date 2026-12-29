<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class ExigerAdministration
{
    /** Clé de session : compte et heure de la dernière preuve d’identité (connexion, ou second facteur s’il est activé). */
    public const CLE_SESSION = 'second_facteur_verifie';

    /** Vrai quand la personne peut ouvrir l'accueil de l'administration : la page de refus le lit sans interroger la base. */
    public const PEUT_ENTRER = 'peut_entrer_en_administration';

    /** Durée stricte maximale d’une session d’administration (2 heures), indépendante de la session longue. */
    public const DUREE_MAX_MINUTES = 120;

    public static function dureeMinutes(): int
    {
        return min(max(1, (int) config('espaces.duree_admin', self::DUREE_MAX_MINUTES)), self::DUREE_MAX_MINUTES);
    }

    /**
     * Le rôle est relu à chaque requête. La double vérification est facultative :
     * si la personne l’a activée, le code doit avoir été donné dans la session courante ;
     * sinon la connexion fait foi. Dans les deux cas, pas plus de 2 heures.
     */
    public function handle(Request $request, Closure $next, string $geste = 'entrer'): Response
    {
        $compte = $request->user();

        if (! $compte instanceof User || ! $compte->peutEnInterne('entrer')) {
            abort(403);
        }
        $request->attributes->set(self::PEUT_ENTRER, true);
        abort_unless($compte->peutEnInterne($geste), 403);

        if (! $this->connexionProuvee($request, $compte)) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            if ($request->isMethod('GET')) {
                $request->session()->put('url.intended', $request->fullUrl());
            }

            return redirect()->route('login')
                ->with('status', $compte->hasEnabledTwoFactorAuthentication()
                    ? 'Pour entrer dans l’administration, reconnectez-vous et saisissez le code de la double vérification.'
                    : 'Pour entrer dans l’administration, reconnectez-vous.');
        }

        $reponse = $next($request);
        if ($request->isMethod('GET') && $reponse->getStatusCode() === 200 && str_contains((string) $reponse->headers->get('Content-Type'), 'text/html')) {
            RetourATraiter::affichee($request);
        }

        return $reponse;
    }

    private function connexionProuvee(Request $request, User $compte): bool
    {
        if (Auth::viaRemember()) {
            return false;
        }

        $preuve = $request->session()->get(self::CLE_SESSION);

        return is_array($preuve) && ($preuve['compte'] ?? null) === $compte->getAuthIdentifier()
            && ($preuve['version'] ?? null) === $compte->authVersion()
            && is_int($preuve['a'] ?? null) && $preuve['a'] <= now()->timestamp
            && $preuve['a'] > now()->subMinutes(self::dureeMinutes())->timestamp;
    }
}
