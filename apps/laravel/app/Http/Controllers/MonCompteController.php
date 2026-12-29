<?php

namespace App\Http\Controllers;

use App\Actions\Dialogue\QuestionEnAttente;
use App\Actions\Ecoles\AccesEcoles;
use App\Actions\Identite\ChangerAdresse;
use App\Actions\Identite\SuiviDesDemarches;
use App\Enums\StatutMandat;
use App\Models\SchoolEnquiry;
use App\Models\SchoolInvitation;
use App\Models\SchoolOwnership;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Support\PersonneConnectee;
use App\Support\ServicesScolaires;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class MonCompteController extends Controller
{
    private const APERCU = 3;

    public function show(Request $request, AccesEcoles $acces, QuestionEnAttente $questions, SuiviDesDemarches $suivi): View
    {
        $compte = $request->user();
        $reponses = SchoolEnquiry::query()->parAuteur($compte)->avecReponseEnAttente();
        $fonctions = $acces->fonctions($compte, adresses: false);

        return view('mon-compte', [
            'personne' => PersonneConnectee::de($compte),
            'apercu' => self::APERCU,
            'question' => $questions->retenue($request),
            'nombreReponses' => (clone $reponses)->count(),
            // Les non lues d'abord, puis la plus récente ; les autres se lisent dans « Mes messages aux écoles ».
            'reponses' => $reponses->with('messages')->nonLuesParVisiteurDAbord()->orderByDesc('updated_at')->orderByDesc('id')->limit(self::APERCU)->get(),
            'attentes' => SchoolEnquiry::query()->parAuteur($compte)->aTraiterParEcole()->count(),
            'ecoles' => $acces->etablissements($fonctions),
            'fonctions' => $fonctions,
            'fermees' => $acces->fermees($compte),
            'titresEnAttente' => SchoolOwnership::query()->where('user_id', $compte->id)->whereNull('accepted_at')->whereNull('revoked_at')
                ->whereHas('institution')->with(['institution', 'campus'])->get(),
            'fonctionSuspendue' => $compte->schoolMemberships()->enCours()
                ->where('status', StatutMandat::Suspendu)->whereHas('institution', fn ($q) => $q->withoutTrashed())->exists(),
            'accesEnCours' => $compte->schoolMemberships()->enCours()->exists(),
            'administration' => $compte->peutEnInterne('entrer'),
            'relais' => $compte->estRelais(),
            'enseigne' => ServicesScolaires::actif('professeur') && TeachingAssignment::query()->where('user_id', $compte->id)->ouvertes()->exists(),
            'invitations' => $this->invitations($compte),
            'demarches' => $suivi->pour($compte),
        ]);
    }

    /** Le profil et la sécurité, à part des tâches courantes. */
    public function profil(Request $request, ChangerAdresse $adresses): View
    {
        $compte = $request->user();

        return view('mon-compte.profil', [
            'personne' => $compte,
            'administration' => $compte->peutEnInterne('entrer'),
            'invitations' => $this->invitations($compte),
            'adresseEnAttente' => $adresses->enAttente($compte),
        ]);
    }

    public function confirmerAdresse(Request $request, string $reference, ChangerAdresse $adresses): RedirectResponse
    {
        return $request->hasValidSignature() && $adresses->confirmer($request->user(), $reference)
            ? to_route('mon-compte.profil')->with('status', 'Votre nouvelle adresse est active. L’ancienne n’ouvre plus votre compte.')
            : to_route('mon-compte.profil')->withErrors(['adresse' => 'Ce lien ne vaut plus, ou il concerne un autre compte. Votre adresse n’a pas changé : refaites la demande ci-dessous.']);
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

        return to_route('mon-compte.profil')->with('status', 'Vos autres sessions ont été fermées. Cet appareil reste connecté.');
    }

    /** @return Collection<int,SchoolInvitation> Une invitation n'ouvre rien tant qu'elle n'est pas acceptée. */
    private function invitations(User $compte): Collection
    {
        return SchoolInvitation::query()->encoreOffertes()->addressedTo($compte->email, $compte->id)
            ->with(['institution', 'campus', 'fonction'])->orderBy('expires_at')->get();
    }
}
