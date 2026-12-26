<?php

namespace App\Actions\Assistance;

use App\Enums\RoleEcole;
use App\Models\AccessCase;
use App\Models\SchoolMembership;
use App\Models\SchoolOwnership;
use App\Models\User;
use App\Support\Enseignement;
use Illuminate\Support\Str;

class ExpliquerAcces
{
    /** @return list<string> */
    public function diagnostic(AccessCase $cas): array
    {
        $personne = $cas->user;
        if (! $personne->hasVerifiedEmail()) {
            return ['Son adresse e-mail n’est pas encore confirmée : tant qu’elle ne l’est pas, cette personne n’a aucun accès.'];
        }
        if ($cas->topic === 'fermeture') {
            return $this->impacts($personne);
        }
        if ($cas->topic === 'telephone') {
            return ['Son adresse e-mail est confirmée.', $personne->estRelais() ? 'Cette personne est relais. Si son téléphone est perdu ou volé, transmets la demande : la gestion des accès peut suspendre sa collecte.' : 'Cette personne n’est pas relais.',
                'Un téléphone perdu ne suffit jamais pour réunir deux comptes ou changer une adresse.'];
        }
        if (! in_array($cas->topic, ['acces', 'depart'], true)) {
            return ['Son adresse e-mail est confirmée. Vérifie qui écrit avant de changer quoi que ce soit.'];
        }
        $site = $cas->campus;
        if ($site && ($site->trashed() || $site->private_status !== 'ouvert' || ! $site->institution()->exists())) {
            return ['L’espace privé de cette école est fermé, ou pas encore ouvert : personne n’y entre pour le moment.'];
        }
        $messages = [];
        $mandat = $cas->mandat;
        $invitation = $cas->invitation;
        if ($invitation && (! $invitation->recipient_id || $invitation->recipient_id === $personne->id)
            && strcasecmp($invitation->email, $personne->email) === 0) {
            if ($site && ($invitation->institution_id !== $site->institution_id || ($invitation->campus_id && $invitation->campus_id !== $site->id))) {
                $messages[] = 'Son invitation concerne un autre lieu, ou une autre école, que celui de sa demande.';
            } else {
                $messages[] = $invitation->isExpired() ? 'Son invitation a expiré : elle ne peut plus être acceptée.' : 'Son invitation : '.Str::lower($invitation->effectiveStatus()->libelle()).'.';
            }
        } elseif ($invitation) {
            $messages[] = 'Son invitation est partie à une autre adresse que celle de ce compte. Vérifie l’adresse avant d’en renvoyer une.';
        }
        if ($mandat && $mandat->user_id === $personne->id) {
            $messages[] = $site && ! SchoolMembership::query()->whereKey($mandat->id)->covering($site)->exists()
                ? 'Son rôle concerne un autre lieu, ou une autre école, que celui de sa demande.' : 'Son rôle dans cette école : '.Str::lower($mandat->etatLisible()).'.';
        }
        if ($site && ! SchoolMembership::query()->where('role', RoleEcole::Directeur)->open()->covering($site)->exists()) {
            $messages[] = 'Personne ne dirige ce lieu en ce moment.';
        }

        // Une fonction ou une invitation sur tout l’établissement n’a pas de site à examiner.
        $lien = $mandat?->user_id === $personne->id ? $mandat : null;
        $lien ??= $invitation && strcasecmp($invitation->email, $personne->email) === 0
            && (! $invitation->recipient_id || $invitation->recipient_id === $personne->id) ? $invitation : null;
        if (! $site && $lien && ! $lien->campus_id && ! SchoolMembership::query()->where('institution_id', $lien->institution_id)
            ->whereNull('campus_id')->where('role', RoleEcole::Directeur)->open()->exists()) {
            $messages[] = 'Personne ne dirige toute l’école en ce moment.';
        }

        return $messages ?: ['Aucun rôle ni invitation dans sa demande. La direction de l’école peut lui donner un accès.'];
    }

    /** @return list<string> */
    public function impacts(User $personne): array
    {
        $mandatsActifs = $personne->schoolMemberships()->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))->get();
        $mandats = $mandatsActifs->count();
        $titres = SchoolOwnership::query()->where('user_id', $personne->id)->whereNull('revoked_at')->count();

        $vacancesAnticipees = 0;
        foreach ($mandatsActifs->where('role', RoleEcole::Directeur) as $direction) {
            $autreDirecteur = SchoolMembership::query()
                ->where('institution_id', $direction->institution_id)
                ->where('role', RoleEcole::Directeur)
                ->open()
                ->where('user_id', '!=', $personne->id)
                ->when(
                    $direction->campus_id === null,
                    fn ($q) => $q->whereNull('campus_id'),
                    fn ($q) => $q->where(fn ($p) => $p->whereNull('campus_id')->orWhere('campus_id', $direction->campus_id)),
                )
                ->exists();
            if (! $autreDirecteur) {
                $vacancesAnticipees++;
            }
        }

        $lignes = [
            'À régler d’abord : '.Enseignement::nombre($mandats, 'accès dans une école', 'accès dans des écoles').', '.Enseignement::nombre($titres, 'rôle de promoteur', 'rôles de promoteur').'.',
        ];
        if ($vacancesAnticipees > 0) {
            $lignes[] = Enseignement::nombre($vacancesAnticipees, 'lieu n’aura plus de direction', 'lieux n’auront plus de direction').' : cette personne est seule à y diriger. Aucun élève n’est retiré, aucune école n’est supprimée.';
        }
        if ($personne->estRelais()) {
            $lignes[] = 'Relais : les relevés encore sur le téléphone doivent partir avant la fermeture.';
        }
        if ($personne->peutEnInterne('entrer')) {
            $lignes[] = 'Équipe NTanova : ce travail doit d’abord être confié à quelqu’un d’autre.';
        }
        $lignes[] = 'Demander la fermeture n’efface rien : le compte et les dossiers restent en place tant que NTanova n’a pas décidé.';

        return $lignes;
    }
}
