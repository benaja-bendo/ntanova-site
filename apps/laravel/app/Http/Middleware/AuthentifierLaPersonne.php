<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\SessionDeLaPersonne;
use App\Metier\Acces\Authentification;
use App\Metier\Acces\Identite;
use App\Metier\Acces\ProfilAbsent;
use App\Metier\Acces\SessionFermee;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Une page privée : la personne doit avoir une session Supabase vivante et un profil. À chaque requête, le jeton est
 * renouvelé s'il expire dans la minute, puis Auth confirme la session (déconnexion ailleurs, compte supprimé). Sinon,
 * la session Laravel est fermée et la personne renvoyée vers la connexion. L'identité confirmée est donnée aux
 * contrôleurs (`Identite`), jamais gardée d'une requête à l'autre : un retrait se voit à la requête suivante.
 */
final readonly class AuthentifierLaPersonne
{
    private const int MARGE_AVANT_EXPIRATION = 60;

    public function __construct(private Authentification $auth) {}

    public function handle(Request $request, Closure $next): Response
    {
        $session = new SessionDeLaPersonne($request->session());
        $ouverte = $session->courante();
        if ($ouverte === null) {
            return redirect()->guest(route('connexion'));
        }

        try {
            if ($ouverte->expireDansMoinsDe(self::MARGE_AVANT_EXPIRATION, now()->getTimestamp())) {
                $ouverte = $this->auth->renouveler($ouverte->renouvellement);
                $session->garder($ouverte);
            }
            $identite = $this->auth->identifier($ouverte->acces);
        } catch (SessionFermee|ProfilAbsent $e) {
            $session->fermer();

            return redirect()->guest(route('connexion'))->with('statut', $e->getMessage());
        }

        app()->instance(Identite::class, $identite);

        return $next($request);
    }
}
