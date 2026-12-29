<?php

namespace App\Http\Controllers;

use App\Actions\Ecoles\ResoudreMandatSite;
use App\Actions\Ecoles\VerifierRepresentationSite;
use App\Actions\Formations\ComparerFormation;
use App\Actions\Formations\ContenuFormation;
use App\Actions\Formations\ProposerFormation;
use App\Actions\Formations\SuivreFormation;
use App\Actions\Gouvernance\DesaccordOuvert;
use App\Actions\Pages\OffresPubliques;
use App\Enums\PermissionEcole;
use App\Enums\Publication;
use App\Http\Middleware\RetourATraiter;
use App\Models\Campus;
use App\Models\CampusProgram;
use App\Models\ProgramProposal;
use App\Models\SchoolMembership;
use App\Models\User;
use App\Support\AdressesEcole;
use App\Support\Demandes\Place;
use App\Support\MessageDeSuivi;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\View as Vues;
use Illuminate\Support\Str;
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

        return view('formations.site', compact('site', 'mandat', 'formations', 'propositions') + $this->interne($acteur, $site, $mandat) + [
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
        $retour = $mandat ? AdressesEcole::formations($site, $mandat) : Place::garder(AdressesEcole::formations($site, null));
        ['seul' => $seul, 'ecoleConfirme' => $ecoleConfirme, 'blocage' => $blocage] = $this->interne($acteur, $site, $mandat);
        // NTanova peut encore préparer une question quand il lui manque le renseignement. Lu dans l'adresse seule :
        // le texte de la question porte le même nom dans le formulaire.
        $usage = match (true) {
            ! $demande && $request->query->getBoolean('question') => null,
            $seul => 'publication',
            $ecoleConfirme => 'confirmation',
            default => null,
        };
        $manque = ! $mandat && ! $demande && ! $usage;
        $champs = $request->post();
        $plages = array_slice(array_values(array_filter((array) ($champs['plages'] ?? []), is_array(...))), 0, 21);
        unset($champs['plages']);
        $reprise = $mandat && $request->isMethod('get') ? $this->aReprendre($request, $dossier) : null;
        $mode = $request->isMethod('post') ? $request->post('geste') : null;
        if ($blocage && $manque && in_array($mode, ['apercu', 'creneau'], true)) {
            return redirect($retour)->withErrors(['representation' => $blocage]);
        }
        $apercu = $erreurs = null;
        $preuve = $request->isMethodSafe() ? $this->proposer->formulaire($dossier) : $request->post('preuve');
        abort_unless(is_string($preuve), 409);
        try {
            if ($manque && $mode === 'demander') {
                $item = $this->proposer->demander($acteur, $dossier, $champs);
                RetourATraiter::naitre($request, 'formations.'.$item->id);

                return redirect($retour)->with('status', 'Question préparée. Contacte l’établissement, puis renseigne ce que tu as fait.');
            }
            if (! $manque && $usage !== 'publication' && $mode === 'envoyer') {
                Validator::make($champs, ['accord' => 'accepted'], ['accord.accepted' => 'Confirmez votre accord pour transmettre la demande.'])->validate();
                $item = $this->proposer->envoyer($acteur, $dossier, $preuve);
                RetourATraiter::naitre($request, 'formations.'.$item->id);

                return redirect($retour)->with('status', match (true) {
                    $item->direct_publication => 'Formation enregistrée et visible tout de suite sur la page publique.',
                    $mandat !== null => 'Demande envoyée pour vérification. La page publique reste inchangée pour le moment.',
                    $item->assistee() => ProgramProposal::ENVOYEE,
                    default => 'Proposition envoyée en relecture. La page publique reste inchangée pour le moment.',
                });
            }
            if (! $manque && $mode === 'apercu') {
                $apercu = $this->proposer->apercu($dossier, $plages ? ['seances' => ContenuFormation::seances($plages)] + $champs : $champs, $usage ?? 'apercu');
            } elseif ($request->isMethod('post')) {
                abort_unless(! $manque && $mode === 'creneau', 422);
            }
        } catch (ValidationException $exception) {
            $erreurs = $exception->validator->errors();
            if ($mode === 'envoyer') {
                return redirect($retour)->withErrors($erreurs);
            }
        }
        $donnees = $dossier + compact('retour', 'manque', 'preuve', 'apercu', 'erreurs', 'mode', 'ecoleConfirme') + [
            'saisie' => $reprise ? $this->reprise($reprise) : $this->saisie($champs, $plages), 'reprise' => $reprise, 'jour' => ContenuFormation::jour(), 'action' => $request->fullUrl(),
            'cycles' => $site->cycles()->actifs()->pluck('cycle')->all(),
            'domaines' => ContenuFormation::domaines($dossier['formation']),
        ];

        if ($usage && $apercu) {
            $donnees += $this->commeSurLaPage($dossier, $apercu);
        }
        $vue = $usage ? 'formations.publier' : 'formations.preparer';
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
        $propositionId = (string) $request->route('proposition');
        try {
            $suivi->agir($request->user(), $site->id, $propositionId, $mandat?->id, $request->post());
        } catch (ValidationException $erreur) {
            return back()->withErrors($erreur->validator)
                ->withInput(['demande' => $propositionId] + array_filter($request->only(['geste', 'message']), is_string(...)));
        }

        $geste = (string) $request->post('geste');
        $reponse = $mandat ? ProgramProposal::REPONSES[$geste] ?? null : null;
        if ($reponse) {
            return redirect(AdressesEcole::maPage($site, $mandat))->with('status', $geste === 'confirmer' ? DesaccordOuvert::apresConfirmation($site, $reponse) : $reponse);
        }
        [$message, $ancre] = $geste === 'approuver'
            ? MessageDeSuivi::apresAccord(ProgramProposal::query()->findOrFail($propositionId), $site, $request->user())
            : [MessageDeSuivi::apresGeste($geste, $mandat !== null), ''];

        return redirect(AdressesEcole::formations($site, $mandat).$ancre)->with('status', $message);
    }

    /**
     * Sur une page en ligne, l'école qui a un compte confirme ce que NTanova prépare. Tant que personne ne la représente,
     * le fondateur habilité publie seul.
     *
     * @return array{seul:bool,ecoleConfirme:bool,blocage:string|null}
     */
    private function interne(User $acteur, Campus $site, ?SchoolMembership $mandat): array
    {
        $ecoleConfirme = ! $mandat && $this->representation->ecoleConfirme($site);
        if ($mandat || $ecoleConfirme || ! $acteur->peutEnInterne('publier_sans_compte') || $site->publication !== Publication::Publiee) {
            return ['seul' => false, 'ecoleConfirme' => $ecoleConfirme, 'blocage' => null];
        }
        $blocage = $this->representation->motifBlocage($site);

        return ['seul' => $blocage === null, 'ecoleConfirme' => false, 'blocage' => $blocage];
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

    /**
     * La demande refusée que l'école rouvre pour la corriger : la sienne, sur le même geste.
     *
     * @param  array<string,mixed>  $dossier
     */
    private function aReprendre(Request $request, array $dossier): ?ProgramProposal
    {
        $id = $request->query('reprendre');
        $item = is_string($id) && Str::isUuid($id) ? ProgramProposal::query()->where('campus_id', $dossier['site']->id)->where('operation', $dossier['operation'])
            ->where('program_id', $dossier['formation']?->id)->where('session_code', $dossier['contexte']['groupe'])->where('status', 'refusee')->find($id) : null;

        return $item?->parEcole() ? $item : null;
    }

    /** @return array<string,mixed> Ce qui avait été écrit, dans les mots du formulaire. */
    private function reprise(ProgramProposal $item): array
    {
        $apres = $item->payload['apres'];
        $groupe = collect($apres['sessions'] ?? [])->firstWhere('code', $item->session_code) ?? collect($apres['sessions'] ?? [])->last() ?? [];

        return [
            'titre' => $apres['title'] ?? '', 'cycle' => $apres['cycle'] ?? '', 'diplome' => $apres['diploma'] ?? '', 'serie' => $apres['track'] ?? '', 'domaine' => $apres['domain'] ?? '',
            'duree' => $apres['duration'] ?? '', 'unite' => $apres['duration_unit'] ?? '', 'rythmes' => $apres['schedules'] ?? [], 'admission' => $apres['admission_level'] ?? '',
            'selection' => $apres['selection'] ?? '', 'emetteur' => $apres['diploma_issuer'] ?? '', 'date' => $item->payload['date'] ?? null,
            'groupe' => $groupe['title'] ?? '', 'etat' => ($groupe['full'] ?? false) ? 'complet' : 'inconnu', 'debut' => $groupe['starts_on'] ?? '', 'fin' => $groupe['ends_on'] ?? '',
            'seances' => array_map(fn (array $seance): array => ['jour' => $seance['day'], 'debut' => $seance['start'], 'fin' => $seance['end']], $groupe['slots'] ?? []),
        ];
    }

    /** @param array<string,mixed> $champs
     * @param list<array<mixed>> $plages
     * @return array<string,mixed> */
    private function saisie(array $champs, array $plages = []): array
    {
        $saisie = array_filter($champs, fn ($v) => is_string($v) || $v === null);
        $saisie['rythmes'] = is_array($champs['rythmes'] ?? null) ? array_filter($champs['rythmes'], 'is_string') : [];
        $saisie['seances'] = [];
        foreach (array_slice((array) ($champs['seances'] ?? []), 0, 21) as $ligne) {
            $saisie['seances'][] = array_filter((array) $ligne, 'is_string');
        }

        // Des jours et leurs heures, rendus tels qu'ils ont été touchés.
        $saisie['plages'] = array_map(fn (array $plage): array => ['jours' => array_map(intval(...), array_filter((array) ($plage['jours'] ?? []), is_string(...))),
            'debut' => is_string($plage['debut'] ?? null) ? $plage['debut'] : '', 'fin' => is_string($plage['fin'] ?? null) ? $plage['fin'] : ''], $plages);

        return $saisie;
    }
}
