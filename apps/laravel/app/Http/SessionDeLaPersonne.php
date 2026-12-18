<?php

declare(strict_types=1);

namespace App\Http;

use App\Metier\Acces\JetonDAcces;
use App\Metier\Acces\SessionOuverte;
use Illuminate\Contracts\Session\Session;

/**
 * Les jetons du fournisseur choisi, gardés dans la session Laravel : côté serveur, chiffrés (`SESSION_ENCRYPT`), derrière
 * un cookie HttpOnly et SameSite=Lax. Ils ne vont jamais dans le HTML, une adresse ou un journal.
 */
final readonly class SessionDeLaPersonne
{
    private const string CLE = 'personne';

    public function __construct(private Session $session) {}

    /** Une nouvelle session : nouvel identifiant de cookie (fixation de session) et nouveau jeton CSRF. */
    public function ouvrir(SessionOuverte $ouverte): void
    {
        $this->session->regenerate(true);
        $this->garder($ouverte);
    }

    /** Le même cookie, des jetons renouvelés ou portés au second facteur. */
    public function garder(SessionOuverte $ouverte): void
    {
        $this->session->put(self::CLE, [
            'pilote' => config('ntanova.comptes.pilote'),
            'acces' => $ouverte->acces->valeur(),
            'renouvellement' => $ouverte->renouvellement,
            'expire_a' => $ouverte->expireA,
        ]);
    }

    public function courante(): ?SessionOuverte
    {
        $valeur = $this->session->get(self::CLE);
        if (! is_array($valeur) || ($valeur['pilote'] ?? 'supabase') !== config('ntanova.comptes.pilote') || ! is_string($valeur['acces'] ?? null) || ! is_string($valeur['renouvellement'] ?? null) || ! is_int($valeur['expire_a'] ?? null)) {
            return null;
        }

        return new SessionOuverte(new JetonDAcces($valeur['acces']), $valeur['renouvellement'], $valeur['expire_a']);
    }

    /** Tout oublier : jetons, données de session, identifiant de cookie et jeton CSRF. */
    public function fermer(): void
    {
        $this->session->invalidate();
        $this->session->regenerateToken();
    }
}
