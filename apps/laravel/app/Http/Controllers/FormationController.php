<?php

namespace App\Http\Controllers;

use App\Actions\Ecoles\ResoudreMandatSite;
use App\Actions\Ecoles\VerifierRepresentationSite;
use App\Actions\Formations\ComparerFormation;
use App\Actions\Formations\ContenuFormation;
use App\Actions\Formations\ProposerFormation;
use App\Actions\Formations\SuivreFormation;
use App\Actions\Pages\OffresPubliques;
use App\Enums\PermissionEcole;
use App\Enums\Publication;
use App\Models\Campus;
use App\Models\CampusProgram;
use App\Models\ProgramProposal;
use App\Models\SchoolMembership;
use App\Models\User;
use App\Support\AdressesEcole;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\View as Vues;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;

final class FormationController extends Controller
{
    public function __construct(private ProposerFormation $proposer, private ResoudreMandatSite $resolution, private VerifierRepresentationSite $representation) {}

    public function site(Request $request): View|RedirectResponse
    {
        $acteur = $request->user();
        [$site, $mandat, $ancienneUrl] = $this->resoudre($request);
        if ($ancienneUrl && $mandat !== null && $site->public_number) {
            return redirect()->to(AdressesEcole::formations($site, $mandat));
        }
        $formations = $site->programs()->actifs()->orderBy('title')->orderBy('id')->paginate(15, ['*'], 'catalogue');
        $propositions = ProgramProposal::query()->where('campus_id', $site->id)
            ->when($mandat, fn ($q) => $q->whereNotNull('proposed_at'))
            ->with('formation')->orderByDesc('updated_at')->orderByDesc('id')->paginate(10, ['*'], 'suivi');

        return view('formations.site', compact('site', 'mandat', 'formations', 'propositions') + $this->fondateur($acteur, $site, $mandat) + [
            'relecture' => ! $mandat, 'decision' => ! $mandat && $acteur->peutEnInterne('decider'),
            'publication' => ! $mandat && $acteur->peutEnInterne('publier'),
            'cycles' => $site->cycles()->actifs()->exists(),
            'aPublier' => ! $mandat && $site->publication === Publication::Brouillon && $acteur->peutEnInterne('publier_sans_compte'),
        ]);
    }

    public function preparer(Request $request): View|Response|RedirectResponse
    {
        $acteur = $request->user();
        [$site, $mandat] = $this->resoudre($request);
        $demande = $request->route('demande') ? ProgramProposal::query()->where('campus_id', $site->id)
            ->whereNull('membership_id')->where('author_id', $acteur->id)->findOrFail($request->route('demande')) : null;
        $dossier = $this->proposer->ouvrir($acteur, $site, $mandat,
            $demande->operation ?? $request->route('operation'), $demande->program_id ?? $request->route('formation'),
            $demande->session_code ?? $request->route('groupe'), $demande);
        $retour = AdressesEcole::formations($site, $mandat);
        ['seul' => $seul, 'blocage' => $blocage] = $this->fondateur($acteur, $site, $mandat);
        // Le fondateur peut encore préparer une question quand il n'a pas le renseignement. Lu dans l'adresse seule :
        // le texte de la question porte le même nom dans le formulaire.
        $seul = $seul && ($demande || ! $request->query->getBoolean('question'));
        $manque = ! $mandat && ! $demande && ! $seul;
        $champs = $request->post();
        $mode = $request->isMethod('post') ? $request->post('geste') : null;
        if ($blocage && $manque && in_array($mode, ['apercu', 'creneau'], true)) {
            return redirect($retour)->withErrors(['representation' => $blocage]);
        }
        $apercu = $erreurs = null;
        $preuve = $request->isMethodSafe() ? $this->proposer->formulaire($dossier) : $request->post('preuve');
        abort_unless(is_string($preuve), 409);
        try {
            if ($manque && $mode === 'demander') {
                $this->proposer->demander($acteur, $dossier, $champs);

                return redirect($retour)->with('status', 'Question préparée. Contactez l’établissement, puis renseignez ce que vous avez fait.');
            }
            if (! $manque && ! $seul && $mode === 'envoyer') {
                Validator::make($champs, ['accord' => 'accepted'], ['accord.accepted' => 'Confirmez votre accord pour transmettre la demande.'])->validate();
                $this->proposer->envoyer($acteur, $dossier, $preuve);

                return redirect($retour)->with('status', $mandat
                    ? 'Demande envoyée pour vérification. La page publique reste inchangée pour le moment.'
                    : 'Proposition envoyée en relecture. La page publique reste inchangée pour le moment.');
            }
            if (! $manque && $mode === 'apercu') {
                $apercu = $this->proposer->apercu($dossier, $champs, $seul);
            } elseif ($request->isMethod('post')) {
                abort_unless(! $manque && $mode === 'creneau', 422);
            }
        } catch (ValidationException $exception) {
            $erreurs = $exception->validator->errors();
            if ($mode === 'envoyer') {
                return redirect($retour)->withErrors($erreurs);
            }
        }
        $donnees = $dossier + compact('retour', 'manque', 'preuve', 'apercu', 'erreurs', 'mode') + [
            'saisie' => $this->saisie($champs), 'jour' => ContenuFormation::jour(), 'action' => $request->fullUrl(),
            'cycles' => $site->cycles()->actifs()->pluck('cycle')->all(),
            'domaines' => ContenuFormation::domaines($dossier['formation']),
        ];

        if ($seul && $apercu) {
            $donnees += $this->commeSurLaPage($dossier, $apercu);
        }
        $vue = $seul ? 'formations.publier' : 'formations.preparer';
        if (! $erreurs) {
            return view($vue, $donnees);
        }
        // La saisie n'entre jamais dans la session : la page revient telle quelle, chaque refus à côté de son champ.
        Vues::share('errors', (new ViewErrorBag)->put('default', $erreurs));

        return response()->view($vue, $donnees, 422);
    }

    public function agir(Request $request, SuivreFormation $suivi): RedirectResponse
    {
        [$site, $mandat] = $this->resoudre($request);
        try {
            $suivi->agir($request->user(), $site->id, (string) $request->route('proposition'), $mandat?->id, $request->post());
        } catch (ValidationException $erreur) {
            return back()->withErrors($erreur->validator);
        }

        return redirect(AdressesEcole::formations($site, $mandat))->with('status', 'Suivi mis à jour.');
    }

    /**
     * Le fondateur habilité publie seul sur une page en ligne tant que personne ne représente l'école.
     *
     * @return array{seul:bool,blocage:string|null}
     */
    private function fondateur(User $acteur, Campus $site, ?SchoolMembership $mandat): array
    {
        if ($mandat || ! $acteur->peutEnInterne('publier_sans_compte') || $site->publication !== Publication::Publiee) {
            return ['seul' => false, 'blocage' => null];
        }
        $blocage = $this->representation->motifBlocage($site);

        return ['seul' => $blocage === null, 'blocage' => $blocage];
    }

    /**
     * La formation telle que la page la montrera et, pour une correction, ce qui change. Rien n'est enregistré.
     *
     * @param  array<string,mixed>  $dossier
     * @param  array<string,mixed>  $apercu
     * @return array<string,mixed>
     */
    private function commeSurLaPage(array $dossier, array $apercu): array
    {
        ['operation' => $operation, 'formation' => $formation, 'site' => $site] = $dossier;
        if ($operation === 'retirer') {
            return ['offre' => null, 'comparaison' => null];
        }
        $offre = ContenuFormation::poser($formation ? clone $formation : new CampusProgram, $operation, $apercu['contenu'], ContenuFormation::source($apercu['provenance']));
        $proposition = (new ProgramProposal)->forceFill([
            'campus_id' => $site->id, 'program_id' => $formation?->id, 'session_code' => $dossier['contexte']['groupe'],
            'operation' => $operation, 'status' => 'envoyee', 'payload' => $apercu['contenu'],
        ])->setRelation('formation', $formation);

        return [
            'offre' => $offre,
            'proches' => $operation === 'creer' ? ContenuFormation::proches($site, $apercu['contenu']['apres']) : [],
            'sessions' => [$offre->public_code => OffresPubliques::groupes($offre)],
            'comparaison' => app(ComparerFormation::class)->handle($proposition, $site),
        ];
    }

    /** @return array{0:Campus,1:?SchoolMembership,2:bool} */
    private function resoudre(Request $request): array
    {
        $numero = $request->route('numero');
        if (is_string($numero)) {
            $mandatSouhaite = $request->query('mandat');
            [$site, $mandat] = $this->resolution->pourPermission(
                $request->user(),
                $numero,
                PermissionEcole::ProposerSite,
                is_string($mandatSouhaite) ? $mandatSouhaite : null,
            );
            [$site, $mandat] = $this->proposer->site($request->user(), $site->id, $mandat->id);

            return [$site, $mandat, false];
        }

        $mandatId = $request->route('mandat') ? (string) $request->route('mandat') : null;
        [$site, $mandat] = $this->proposer->site($request->user(), (string) $request->route('site'), $mandatId);

        return [$site, $mandat, $mandat !== null];
    }

    /** @param array<string,mixed> $champs
     * @return array<string,mixed> */
    private function saisie(array $champs): array
    {
        $saisie = array_filter($champs, fn ($v) => is_string($v) || $v === null);
        $saisie['rythmes'] = is_array($champs['rythmes'] ?? null) ? array_filter($champs['rythmes'], 'is_string') : [];
        $saisie['seances'] = [];
        foreach (array_slice((array) ($champs['seances'] ?? []), 0, 21) as $ligne) {
            $saisie['seances'][] = array_filter((array) $ligne, 'is_string');
        }

        return $saisie;
    }
}
