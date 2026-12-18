<?php

declare(strict_types=1);

namespace App\Infrastructure\Postgres;

use App\Metier\Acces\Identite;
use App\Metier\Acces\InvitationRecue;
use App\Metier\Acces\InvitationsRecues;
use App\Metier\Acces\ReponseAInvitation;
use App\Metier\Acces\SessionFermee;
use App\Metier\Annuaire\Accueil\Jour;

/**
 * Les invitations nominatives sur la copie autonome : deux fonctions du schéma `identite` retrouvent le compte dans la
 * session vivante, puis appellent les fonctions existantes de la base (contrôles, verrous et journal compris).
 */
final readonly class InvitationsPostgres implements InvitationsRecues
{
    public function __construct(private BaseComptes $base) {}

    public function enAttente(Identite $identite): array
    {
        $json = $this->base->ligne('select identite.invitations(?) as liste', [self::session($identite)])['liste'] ?? null;
        if (! is_string($json)) {
            throw new SessionFermee;
        }
        $lignes = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        return array_values(array_map(fn (array $i) => new InvitationRecue(
            id: is_string($i['id'] ?? null) ? $i['id'] : '',
            ecole: is_string($i['ecole'] ?? null) ? $i['ecole'] : '',
            site: is_string($i['site'] ?? null) ? $i['site'] : null,
            role: is_string($i['role'] ?? null) ? $i['role'] : '',
            echeance: new Jour(is_string($i['echeance'] ?? null) ? $i['echeance'] : ''),
            numeroPublic: ($i['numero_public'] ?? false) === true,
        ), array_filter(is_array($lignes) ? $lignes : [], is_array(...))));
    }

    public function repondre(Identite $identite, string $invitation, bool $accepter): ReponseAInvitation
    {
        $code = $this->base->ligne('select identite.repondre_invitation(?,?::uuid,?::boolean) as code', [self::session($identite), $invitation, $accepter ? 'true' : 'false'])['code'] ?? null;

        return ReponseAInvitation::tryFrom(is_string($code) ? $code : '') ?? ReponseAInvitation::SessionFermee;
    }

    private static function session(Identite $identite): string
    {
        return hash('sha256', $identite->jeton->valeur());
    }
}
