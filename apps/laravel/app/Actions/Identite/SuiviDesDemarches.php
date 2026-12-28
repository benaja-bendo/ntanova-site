<?php

namespace App\Actions\Identite;

use App\Models\AccessCase;
use App\Models\RelayApplication;
use App\Models\RepresentationRequest;
use App\Models\SchoolReport;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/** Les démarches du seul compte connecté, en cours et passées. Chaque page de démarche garde sa propre liste entière. */
final class SuiviDesDemarches
{
    private const PAR_SORTE = 10;

    /**
     * Ce qui attend un geste de la personne d'abord, puis les plus récentes.
     *
     * @return Collection<int,array{type:string,objet:string,etat:string,attend:bool,suite:string,instant:?Carbon,lien:string}>
     */
    public function pour(User $compte): Collection
    {
        $lignes = [];

        foreach (RepresentationRequest::query()->where('user_id', $compte->id)->with(['campus.institution', 'invitation.membership'])->latest('updated_at')->limit(self::PAR_SORTE)->get() as $rep) {
            $nom = $rep->campus ? $rep->campus->institution->name : 'Établissement';
            $lignes[] = [
                'type' => 'Représentation d’école',
                'objet' => $nom.($rep->campus?->label ? ' · '.$rep->campus->label : ''),
                'etat' => RepresentationRequest::ETATS[$rep->status] ?? $rep->status,
                'attend' => $rep->status === 'precision',
                'suite' => match ($rep->status) {
                    'precision' => 'Précision attendue de votre part.',
                    'envoyee' => 'En cours d’examen par NTanova.',
                    'acceptee' => match (true) {
                        (bool) $rep->invitation?->isPending() => 'Acceptée : consultez vos invitations.',
                        $rep->ouvreEncore() => 'Votre accès est ouvert.',
                        $rep->invitation?->membership?->etatLisible() === 'Actif' => 'L’espace de cette école est fermé pour le moment. Votre rôle est gardé.',
                        default => 'Ouvrez la démarche pour lire où en est votre accès.',
                    },
                    'refusee' => 'Refusée : ouvrez la démarche pour lire le motif.',
                    default => 'Démarche clôturée.',
                },
                'instant' => $rep->updated_at,
                'lien' => route('representation.index'),
            ];
        }

        foreach (RelayApplication::query()->where('user_id', $compte->id)->latest('updated_at')->limit(self::PAR_SORTE)->get() as $cand) {
            $lignes[] = [
                'type' => 'Candidature relais',
                'objet' => 'Congo-Brazzaville',
                'etat' => RelayApplication::ETATS[$cand->status] ?? $cand->status,
                'attend' => false,
                'suite' => 'Suivre l’état de ma candidature.',
                'instant' => $cand->updated_at,
                'lien' => route('candidature.index'),
            ];
        }

        foreach (SchoolReport::query()->where('author_id', $compte->id)->where('origin', '!=', 'relais')->latest('updated_at')->limit(self::PAR_SORTE)->get() as $sig) {
            $lignes[] = [
                'type' => 'Signalement d’école',
                'objet' => $sig->school_name,
                'etat' => SchoolReport::ETATS[$sig->status] ?? $sig->status,
                'attend' => $sig->status === 'precision',
                'suite' => $sig->status === 'precision' ? 'Précision attendue.' : 'Consulter le suivi.',
                'instant' => $sig->updated_at,
                'lien' => route('signalements.index'),
            ];
        }

        foreach (AccessCase::query()->where('user_id', $compte->id)->latest('updated_at')->limit(self::PAR_SORTE)->get() as $cas) {
            $lignes[] = [
                'type' => 'Aide ou fermeture',
                'objet' => AccessCase::MOTIFS[$cas->topic] ?? $cas->topic,
                'etat' => AccessCase::ETATS[$cas->status] ?? $cas->status,
                'attend' => false,
                'suite' => $cas->status === 'repondue' ? 'Réponse disponible dans votre espace d’aide.' : 'Suivre ou retirer la demande.',
                'instant' => $cas->updated_at,
                'lien' => route('aide.index'),
            ];
        }

        return collect($lignes)->sortBy([['attend', 'desc'], ['instant', 'desc']])->values();
    }
}
