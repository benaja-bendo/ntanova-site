<?php

namespace App\Support;

use App\Enums\RoleEcole;
use App\Models\SchoolFunction;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use Illuminate\Support\Str;

/** Ce qu'un accès permet, dit comme on le dirait à la personne. Les droits eux-mêmes restent dans PermissionEcole et SchoolFunction. */
final class AccesEnPhrases
{
    private const GESTES = [
        'page.proposer' => 'proposer des changements sur la page',
        'page.consulter' => 'lire la page et ses demandes en cours, sans rien changer',
        'questions.repondre' => 'lire les questions des parents et y répondre',
        'telephone.autoriser' => 'autoriser ou retirer le numéro de téléphone affiché',
        'dossier.preparer' => 'préparer une inscription',
        'dossier.decider' => 'vérifier ou retirer le lien d’une personne avec une inscription',
        'dossier.archives' => 'ouvrir une archive et examiner les demandes de correction',
        'dossier.documents' => 'valider et retirer des documents',
    ];

    public static function membre(SchoolMembership $acces): string
    {
        return self::phrase($acces->role, [...($acces->fonction->permissions ?? []),
            ...($acces->can_answer_enquiries ? ['questions.repondre'] : []), ...($acces->can_authorize_public_phone ? ['telephone.autoriser'] : [])]);
    }

    public static function invitation(SchoolInvitation $invitation): string
    {
        return self::phrase($invitation->role, $invitation->fonction->permissions ?? []);
    }

    /** Le mot d'accueil, juste après l'acceptation. */
    public static function bienvenue(SchoolMembership $acces): string
    {
        $phrase = self::membre($acces);

        return 'Invitation acceptée.'.(str_starts_with($phrase, 'Peut ') ? ' Ici, vous pouvez '.Str::after($phrase, 'Peut ') : '');
    }

    /** La même chose, dite à la personne invitée : « Ce que l’école vous confie : … ». */
    public static function confie(SchoolInvitation $invitation): string
    {
        return $invitation->role === RoleEcole::Directeur
            ? 'diriger l’école : tenir la page, répondre aux parents et choisir qui peut vous aider.'
            : Str::after(self::invitation($invitation), 'Peut ');
    }

    /** @param list<string> $droits */
    public static function phrase(RoleEcole $role, array $droits): string
    {
        if ($role === RoleEcole::Directeur) {
            return 'Dirige l’école : tient la page, répond aux parents et choisit qui peut l’aider.';
        }
        $gestes = self::gestes($role === RoleEcole::Personnel ? $droits : ['page.proposer', ...$droits]);
        if ($role === RoleEcole::ResponsableDePage) {
            $gestes[] = 'changer ce qui est commun à toute l’école, comme son nom ou son logo';
        }

        return $gestes === [] ? 'Ne peut encore rien faire ici.' : 'Peut '.self::liste($gestes).'.';
    }

    /**
     * Qui propose des changements lit forcément la page : on ne le dit qu'une fois. Un essai en pause ne se détaille pas.
     *
     * @param  list<string>  $droits
     * @return list<string>
     */
    public static function gestes(array $droits): array
    {
        $droits = array_intersect($droits, array_keys(SchoolFunction::disponibles()));
        if (in_array('page.proposer', $droits, true)) {
            $droits = array_diff($droits, ['page.consulter']);
        }

        return array_values(array_intersect_key(self::GESTES, array_flip($droits)));
    }

    /** @param non-empty-list<string> $gestes */
    private static function liste(array $gestes): string
    {
        $dernier = array_pop($gestes);

        return $gestes === [] ? $dernier : implode(', ', $gestes).' et '.$dernier;
    }
}
