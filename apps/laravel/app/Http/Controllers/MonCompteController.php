<?php

namespace App\Http\Controllers;

use App\Actions\Dialogue\QuestionEnAttente;
use App\Actions\Ecoles\AccesEcoles;
use App\Actions\Identite\ChangerAdresse;
use App\Enums\StatutMandat;
use App\Models\AccessCase;
use App\Models\RelayApplication;
use App\Models\RepresentationRequest;
use App\Models\SchoolEnquiry;
use App\Models\SchoolInvitation;
use App\Models\SchoolOwnership;
use App\Models\SchoolReport;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Support\ServicesScolaires;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class MonCompteController extends Controller
{
    public function show(Request $request, AccesEcoles $acces, QuestionEnAttente $questions, ChangerAdresse $adresses): View
    {
        $compte = $request->user();
        // Les non lues d'abord, puis la plus récente ; les autres se lisent dans « Mes messages aux écoles ».
        $reponses = SchoolEnquiry::query()->parAuteur($compte)->avecReponseEnAttente()->with('messages')
            ->orderByDesc('updated_at')->orderByDesc('id')->get()->sortByDesc(fn (SchoolEnquiry $question) => $question->estNonLuPourVisiteur())->values();

        return view('mon-compte', [
            'question' => $questions->retenue($request),
            'ecoles' => $acces->etablissements($acces->fonctions($compte), pagesPubliques: true),
            'fermees' => $acces->fermees($compte),
            'titresEnAttente' => SchoolOwnership::query()->where('user_id', $compte->id)->whereNull('accepted_at')->whereNull('revoked_at')
                ->whereHas('institution')->with(['institution', 'campus'])->get(),
            'fonctionSuspendue' => $compte->schoolMemberships()->enCours()
                ->where('status', StatutMandat::Suspendu)->whereHas('institution', fn ($q) => $q->withoutTrashed())->exists(),
            'reponses' => $reponses,
            'attentes' => SchoolEnquiry::query()->parAuteur($compte)->aTraiterParEcole()->count(),
            'accesEnCours' => $compte->schoolMemberships()->enCours()->exists(),
            'administration' => $compte->peutEnInterne('entrer'),
            'relais' => $compte->estRelais(),
            'enseigne' => ServicesScolaires::actif('professeur') && TeachingAssignment::query()->where('user_id', $compte->id)->ouvertes()->exists(),
            'invitations' => $compte->hasVerifiedEmail()
                ? SchoolInvitation::query()->encoreOffertes()->addressedTo($compte->email, $compte->id)
                    ->with(['institution', 'campus', 'fonction'])->orderBy('expires_at')->get()
                : collect(),
            'adresseEnAttente' => $adresses->enAttente($compte),
            'demarches' => $this->demarchesDuCompte($compte),
        ]);
    }

    public function confirmerAdresse(Request $request, string $reference, ChangerAdresse $adresses): RedirectResponse
    {
        return $request->hasValidSignature() && $adresses->confirmer($request->user(), $reference)
            ? to_route('mon-compte')->with('status', 'Votre nouvelle adresse est active. L’ancienne n’ouvre plus votre compte.')
            : to_route('mon-compte')->withErrors(['adresse' => 'Ce lien ne vaut plus, ou il concerne un autre compte. Votre adresse n’a pas changé : refaites la demande dans « Mes réglages ».']);
    }

    public function fermerAutresSessions(Request $request): RedirectResponse
    {
        $compte = $request->user();
        if ($compte->password !== null) {
            $champs = $request->validate([
                'mot_de_passe_sessions' => 'required|string',
            ], [
                'mot_de_passe_sessions.required' => 'Saisissez votre mot de passe actuel pour fermer vos autres sessions.',
            ]);
            if (! Hash::check($champs['mot_de_passe_sessions'], $compte->password)) {
                throw ValidationException::withMessages([
                    'mot_de_passe_sessions' => 'Le mot de passe indiqué ne correspond pas à votre compte.',
                ]);
            }
        }

        $compte->fermerAutresSessions(false);
        activity('compte')->causedBy($compte)->event('autres_sessions_fermees')
            ->log('Fermeture des autres sessions par l’utilisateur');

        return to_route('mon-compte')->with('status', 'Vos autres sessions ont été fermées. Cet appareil reste connecté.');
    }

    /**
     * Synthèse des démarches actives et passées autorisées pour ce seul compte (jamais celles d'un tiers).
     *
     * @return list<array{type:string,objet:string,etat:string,suite:string,date:string,lien:string}>
     */
    private function demarchesDuCompte(User $compte): array
    {
        $lignes = [];

        foreach (RepresentationRequest::query()->where('user_id', $compte->id)->with(['campus.institution', 'invitation.membership'])->latest('updated_at')->limit(10)->get() as $rep) {
            $nom = $rep->campus ? $rep->campus->institution->name : 'Établissement';
            $lignes[] = [
                'type' => 'Représentation d’école',
                'objet' => $nom.($rep->campus?->label ? ' · '.$rep->campus->label : ''),
                'etat' => RepresentationRequest::ETATS[$rep->status] ?? $rep->status,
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
                'date' => $rep->updated_at?->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY') ?? '',
                'lien' => route('representation.index'),
            ];
        }

        foreach (RelayApplication::query()->where('user_id', $compte->id)->latest('updated_at')->limit(5)->get() as $cand) {
            $lignes[] = [
                'type' => 'Candidature relais',
                'objet' => 'Congo-Brazzaville',
                'etat' => RelayApplication::ETATS[$cand->status] ?? $cand->status,
                'suite' => $cand->status === 'precision' ? 'Précision demandée par NTanova.' : 'Suivre l’état de ma candidature.',
                'date' => $cand->updated_at?->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY') ?? '',
                'lien' => route('candidature.index'),
            ];
        }

        foreach (SchoolReport::query()->where('author_id', $compte->id)->where('origin', '!=', 'relais')->latest('updated_at')->limit(8)->get() as $sig) {
            $lignes[] = [
                'type' => 'Signalement d’école',
                'objet' => $sig->school_name,
                'etat' => SchoolReport::ETATS[$sig->status] ?? $sig->status,
                'suite' => $sig->status === 'precision' ? 'Précision attendue.' : 'Consulter le suivi.',
                'date' => $sig->updated_at?->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY') ?? '',
                'lien' => route('signalements.index'),
            ];
        }

        foreach (AccessCase::query()->where('user_id', $compte->id)->latest('updated_at')->limit(8)->get() as $cas) {
            $lignes[] = [
                'type' => 'Aide ou fermeture',
                'objet' => AccessCase::MOTIFS[$cas->topic] ?? $cas->topic,
                'etat' => AccessCase::ETATS[$cas->status] ?? $cas->status,
                'suite' => $cas->status === 'repondue' ? 'Réponse disponible dans votre espace d’aide.' : 'Suivre ou retirer la demande.',
                'date' => $cas->updated_at?->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY') ?? '',
                'lien' => route('aide.index'),
            ];
        }

        return $lignes;
    }
}
