<?php

namespace App\Actions\Assistance;

use App\Enums\RoleEcole;
use App\Models\AccessCase;
use App\Models\SchoolMembership;
use App\Models\SchoolOwnership;
use App\Models\User;
use App\Support\Enseignement;

class ExpliquerAcces
{
    /** @return list<string> */
    public function diagnostic(AccessCase $cas): array
    {
        $personne = $cas->user;
        if (! $personne->hasVerifiedEmail()) {
            return ['Compte à confirmer.'];
        }
        if ($cas->topic === 'fermeture') {
            return $this->impacts($personne);
        }
        if ($cas->topic === 'telephone') {
            return ['Compte confirmé.', $personne->estRelais() ? 'Collecte active. Vérifier la nécessité de suspendre la collecte.' : 'Aucun accès relais actif.',
                'La perte d’un appareil ne justifie aucun rapprochement de comptes.'];
        }
        if (! in_array($cas->topic, ['acces', 'depart'], true)) {
            return ['Compte confirmé. Vérifier séparément l’identité avant toute récupération ou correction.'];
        }
        $site = $cas->campus;
        if ($site && ($site->trashed() || $site->private_status !== 'ouvert' || ! $site->institution()->exists())) {
            return ['Espace privé indisponible. Demandez une vérification à NTanova.'];
        }
        $messages = [];
        $mandat = $cas->mandat;
        $invitation = $cas->invitation;
        if ($invitation && (! $invitation->recipient_id || $invitation->recipient_id === $personne->id)
            && strcasecmp($invitation->email, $personne->email) === 0) {
            if ($site && ($invitation->institution_id !== $site->institution_id || ($invitation->campus_id && $invitation->campus_id !== $site->id))) {
                $messages[] = 'L’invitation concerne un autre site ou établissement.';
            } else {
                $messages[] = $invitation->isExpired() ? 'Invitation échue.' : 'Invitation · '.$invitation->effectiveStatus()->libelle().'.';
            }
        } elseif ($invitation) {
            $messages[] = 'Destination à vérifier avant toute réémission.';
        }
        if ($mandat && $mandat->user_id === $personne->id) {
            $messages[] = $site && ! SchoolMembership::query()->whereKey($mandat->id)->covering($site)->exists()
                ? 'La fonction concerne un autre site ou établissement.' : 'Fonction · '.$mandat->etatLisible().'.';
        }
        if ($site && ! SchoolMembership::query()->where('role', RoleEcole::Directeur)->open()->covering($site)->exists()) {
            $messages[] = 'Aucune direction active ne couvre ce site.';
        }

        // Une fonction ou une invitation sur tout l’établissement n’a pas de site à examiner.
        $lien = $mandat?->user_id === $personne->id ? $mandat : null;
        $lien ??= $invitation && strcasecmp($invitation->email, $personne->email) === 0
            && (! $invitation->recipient_id || $invitation->recipient_id === $personne->id) ? $invitation : null;
        if (! $site && $lien && ! $lien->campus_id && ! SchoolMembership::query()->where('institution_id', $lien->institution_id)
            ->whereNull('campus_id')->where('role', RoleEcole::Directeur)->open()->exists()) {
            $messages[] = 'Aucune direction active ne couvre tout l’établissement.';
        }

        return $messages ?: ['Demander à la direction de vérifier le périmètre et le rattachement.'];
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
            Enseignement::nombre($mandats, 'fonction d’école', 'fonctions d’école').' à examiner et '.Enseignement::nombre($titres, 'responsabilité de promoteur', 'responsabilités de promoteur').' à vérifier.',
        ];
        if ($vacancesAnticipees > 0) {
            $lignes[] = 'Vacance de direction anticipée sur '.Enseignement::nombre($vacancesAnticipees, 'périmètre', 'périmètres').' : cette personne est la seule direction active. Aucune radiation d’élève ni suppression d’école ne se produit.';
        }
        $lignes[] = $personne->estRelais() ? 'Relevés du téléphone à vérifier avant tout départ du relais.' : 'Aucun accès relais actif.';
        $lignes[] = $personne->peutEnInterne('entrer') ? 'Accès interne à transmettre à un autre responsable.' : 'Aucune fonction interne active.';
        $lignes[] = 'La demande laisse le compte et les dossiers en place. La conservation et l’effacement exigent une décision distincte.';

        return $lignes;
    }
}
