<?php

namespace App\Http\Controllers\Ecole;

use App\Actions\Dialogue\ReponsesDeLaPage;
use App\Actions\Dialogue\ResoudreContexteQuestion;
use App\Actions\Dialogue\TraiterQuestion;
use App\Actions\Ecoles\ResoudreMandatSite;
use App\Actions\Pages\LignesDeMaPage;
use App\Enums\PermissionEcole;
use App\Enums\RubriquePublique;
use App\Http\Controllers\Controller;
use App\Models\Campus;
use App\Models\SchoolEnquiry;
use App\Models\SchoolMembership;
use App\Support\AdressesEcole;
use App\Support\RetourQuestion;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class QuestionController extends Controller
{
    /** Ce que montre chaque onglet de la liste. */
    private const VUES = ['a-repondre' => 'À répondre', 'terminees' => 'Échanges terminés'];

    public function __construct(
        private ResoudreMandatSite $resolution,
        private ResoudreContexteQuestion $contexte,
        private LignesDeMaPage $lignes,
        private ReponsesDeLaPage $reponsesDeLaPage,
    ) {}

    public function index(Request $request): View|RedirectResponse
    {
        $habilite = $this->habilite($request);
        if ($request->route('numero') === null && AdressesEcole::siteReference($habilite) !== null) {
            return redirect()->to(AdressesEcole::questions($habilite));
        }
        RetourQuestion::oublier($request);

        return $this->messagerie($request, $habilite);
    }

    public function lire(Request $request): View|RedirectResponse
    {
        $id = (string) $request->route('id');
        $habilite = $this->habilite($request);
        $message = SchoolEnquiry::query()->pourDirection($habilite)->with(['messages', 'campus'])->findOrFail($id);
        if ($request->route('numero') === null && AdressesEcole::siteReference($habilite) !== null) {
            return redirect()->to(AdressesEcole::question($habilite, $message));
        }
        RetourQuestion::oublier($request);

        [$fil, $nouveau] = $this->ouvrir($habilite, $message);

        return $this->messagerie($request, $habilite, $fil, $nouveau);
    }

    public function repondre(Request $request, TraiterQuestion $action): Response|RedirectResponse
    {
        $habilite = $this->habilite($request);
        $ancre = SchoolEnquiry::query()->pourDirection($habilite)->findOrFail((string) $request->route('id'));
        // La réponse vise l'une des questions de cette conversation, et d'aucune autre.
        $choisie = $request->post('question', $ancre->id);
        abort_unless(is_string($choisie) && Str::isUuid($choisie), 404);
        $this->conversation($habilite, $ancre)->findOrFail($choisie);

        $validation = Validator::make($request->post(), ['reponse' => 'required|string|max:1200'], [
            'reponse.required' => 'Écrivez votre réponse.',
            'reponse.max' => 'Votre réponse peut contenir 1 200 caractères au maximum.',
        ]);
        if ($validation->fails()) {
            [$fil] = $this->ouvrir($habilite, $ancre);

            return response($this->messagerie($request, $habilite, $fil, saisie: [
                'erreur' => $validation->errors()->first('reponse'),
                'reponse' => is_string($request->post('reponse')) ? $request->post('reponse') : '',
                'choisie' => $choisie,
            ]), 422);
        }

        $action->repondre($request->user(), $habilite->id, $choisie, $validation->validated()['reponse']);

        return redirect()->to(AdressesEcole::question($habilite, $ancre));
    }

    public function clore(Request $request, TraiterQuestion $action): RedirectResponse
    {
        $id = (string) $request->route('id');
        $habilite = $this->habilite($request);
        $action->clore($request->user(), $id, $habilite->id);
        $message = SchoolEnquiry::query()->findOrFail($id);

        // La conversation le montre elle-même.
        return redirect()->to(AdressesEcole::question($habilite, $message));
    }

    public function signaler(Request $request, TraiterQuestion $action): RedirectResponse
    {
        $id = (string) $request->route('id');
        $habilite = $this->habilite($request);
        $champs = $request->validate([
            'motif' => 'required|string|min:3|max:240',
        ], [
            'motif.required' => 'Précisez le motif du signalement (3 à 240 caractères).',
            'motif.min' => 'Précisez le motif du signalement (3 caractères au moins).',
        ]);

        $action->signalerAbus($request->user(), $habilite->id, $id, $champs['motif']);
        $message = SchoolEnquiry::query()->findOrFail($id);

        return redirect()->to(AdressesEcole::question($habilite, $message))->with('status', 'Échange signalé à NTanova et terminé.');
    }

    /**
     * Les questions d'une même personne sur un même lieu, parmi celles que cette fonction peut lire.
     *
     * @return Builder<SchoolEnquiry>
     */
    private function conversation(SchoolMembership $habilite, SchoolEnquiry $ancre): Builder
    {
        return SchoolEnquiry::query()->pourDirection($habilite)->where('user_id', $ancre->user_id)->where('campus_id', $ancre->campus_id);
    }

    /** @return array{Collection<int, SchoolEnquiry>, ?Carbon} */
    private function ouvrir(SchoolMembership $habilite, SchoolEnquiry $ancre): array
    {
        $fil = $this->conversation($habilite, $ancre)->with(['messages', 'campus'])->orderBy('consented_at')->orderBy('id')->get()->toBase();
        $nouveau = $fil->filter(fn (SchoolEnquiry $q) => $q->estNonLuPourEcole())
            ->flatMap(fn (SchoolEnquiry $q) => collect([$q->consented_at])
                ->concat($q->messages->where('sender_side', 'visiteur')->pluck('created_at'))
                ->filter(fn (?Carbon $date) => $date !== null && ($q->school_read_at === null || $date->gt($q->school_read_at))))
            ->sortBy(fn (Carbon $date) => $date->getTimestamp())->first();

        foreach ($fil as $message) {
            if ($message->estNonLuPourEcole()) {
                $message->timestamps = false;
                $message->school_read_at = now();
                $message->save();
                $message->timestamps = true;
            }
        }

        return [$fil, $nouveau];
    }

    /** @return LengthAwarePaginator<int, array{cle:string,groupe:string,questions:Collection<int, SchoolEnquiry>}> */
    private function conversations(Request $request, SchoolMembership $habilite): LengthAwarePaginator
    {
        $rangs = ['À répondre' => 0, 'Vous avez répondu' => 1, 'Échanges terminés' => 2];
        $toutes = SchoolEnquiry::query()->pourDirection($habilite)
            ->with('messages:id,enquiry_id,sender_side,created_at')
            ->get(['id', 'user_id', 'campus_id', 'destination', 'topic', 'context_label', 'context_kind',
                'consented_at', 'answered_at', 'school_read_at', 'closed_at', 'abuse_reported_at'])
            ->toBase()
            ->groupBy(fn (SchoolEnquiry $q) => $q->user_id.'|'.$q->campus_id)
            ->map(function (Collection $questions, string $cle): array {
                $questions = $questions->sortByDesc(fn (SchoolEnquiry $q) => $q->dateDernierMessage()->getTimestamp())->values();
                $groupe = match (true) {
                    $questions->every(fn (SchoolEnquiry $q) => $q->estClos()) => 'Échanges terminés',
                    $questions->contains(fn (SchoolEnquiry $q) => $q->peutRepondreEcole()) => 'À répondre',
                    default => 'Vous avez répondu',
                };

                return ['cle' => $cle, 'groupe' => $groupe, 'questions' => $questions];
            })
            ->sortBy(fn (array $c) => [$rangs[$c['groupe']], -$c['questions']->max(fn (SchoolEnquiry $q) => $q->dateDernierMessage()->getTimestamp())])
            ->values();
        $voir = self::VUES[$request->query('voir')] ?? null;
        if ($voir !== null) {
            $toutes = $toutes->where('groupe', $voir)->values();
        }
        $page = LengthAwarePaginator::resolveCurrentPage();

        return new LengthAwarePaginator($toutes->forPage($page, 15)->values(), $toutes->count(), 15, $page,
            ['path' => AdressesEcole::questions($habilite), 'query' => $request->query()]);
    }

    /**
     * @param  Collection<int, SchoolEnquiry>|null  $fil
     * @param  array<string,?string>  $saisie
     */
    private function messagerie(Request $request, SchoolMembership $habilite, ?Collection $fil = null, ?Carbon $nouveau = null, array $saisie = []): View
    {
        $site = $fil?->last()?->campus;
        // Le lien vers la page suit la question qui attend, sinon la dernière.
        $visee = $fil?->first(fn (SchoolEnquiry $q) => $q->id === ($saisie['choisie'] ?? null))
            ?? $fil?->first(fn (SchoolEnquiry $q) => $q->peutRepondreEcole()) ?? $fil?->last();
        $plusieursLieux = $habilite->campus_id === null && Campus::query()->ouvert()->where('institution_id', $habilite->institution_id)->count() > 1;

        // Dans le menu : le groupe demandé sur la page publique, sinon la page elle-même.
        $retour = $visee ? $this->contexte->verifierRetour($visee) : [];
        $publique = $site && Campus::query()->publiques()->whereKey($site->id)->exists() ? $site->adressePublique().'/' : null;

        // Une réponse prête par question qui attend : la saisie n'en montre qu'une à la fois.
        $pretes = $site ? $fil->filter(fn (SchoolEnquiry $q) => $q->peutRepondreEcole())
            ->mapWithKeys(fn (SchoolEnquiry $q) => [$q->id => $this->reponsesDeLaPage->handle($site, $q)])->all() : [];

        return view('dialogue.direction', $saisie + [
            'mandat' => $habilite,
            'pretes' => $pretes,
            'voir' => isset(self::VUES[$request->query('voir')]) ? (string) $request->query('voir') : null,
            'aRepondre' => SchoolEnquiry::query()->pourDirection($habilite)->aTraiterParEcole()->count(DB::raw('distinct (user_id, campus_id)')),
            'conversations' => $this->conversations($request, $habilite),
            'plusieursLieux' => $plusieursLieux,
            'fil' => $fil,
            'nouveau' => $nouveau,
            'retours' => $fil?->mapWithKeys(fn (SchoolEnquiry $q) => [$q->id => $this->contexte->verifierRetour($q)])->all() ?? [],
            'liensMaPage' => $visee ? $this->liensMaPage($request, $habilite, $visee) : [],
            'page' => empty($retour['url']) ? ($publique ? ['url' => $publique, 'libelle' => 'Voir ma page publique'] : null)
                : ['url' => $retour['url'], 'libelle' => str_contains($retour['url'], '?') ? 'Voir ce qui était demandé sur ma page' : 'Voir ma page publique'],
            'erreur' => null,
            'reponse' => '',
            'choisie' => null,
        ]);
    }

    private function habilite(Request $request): SchoolMembership
    {
        $numero = $request->route('numero');
        if (is_string($numero)) {
            $mandatSouhaite = $request->query('mandat');
            [, $habilite] = $this->resolution->pourPermission(
                $request->user(),
                $numero,
                PermissionEcole::RepondreQuestions,
                is_string($mandatSouhaite) ? $mandatSouhaite : null,
                false,
            );

            return $habilite;
        }

        return SchoolMembership::query()->disponibles($request->user())
            ->autorise($request->user(), PermissionEcole::RepondreQuestions)
            ->with(['institution', 'campus', 'fonction'])->findOrFail((string) $request->route('mandat'));
    }

    /**
     * Où corriger la page : le groupe demandé s'il y est encore, sinon le sujet de la question.
     *
     * @return list<array{url:string,geste:string,libelle:string}>
     */
    private function liensMaPage(Request $request, SchoolMembership $habilite, SchoolEnquiry $message): array
    {
        $site = $message->campus;
        if (! $site || ! $site->public_number) {
            return [];
        }
        if ($message->context_kind === 'groupe' && in_array($message->topic, ['formation', 'horaires', 'autre'], true)) {
            $formation = $site->programs()->whereKey($message->program_id)->first();
            $present = collect($formation->sessions ?? [])->contains(fn (array $groupe): bool => ($groupe['code'] ?? null) === $message->group_code);
            if ($formation && $present && $this->peutProposer($request, $habilite, $site)) {
                return [['url' => AdressesEcole::formationsPreparer($site, 'modifier_groupe', $formation, $message->group_code, $habilite), 'geste' => 'Corriger', 'libelle' => (string) $message->context_label]];
            }
        }
        $lien = $this->lienDuSujet($request, $habilite, $message, $site);

        return $lien === null ? [] : [$lien];
    }

    private function peutProposer(Request $request, SchoolMembership $habilite, Campus $site): bool
    {
        return Campus::query()->publiques()->visiblesPar($request->user(), $habilite, PermissionEcole::ProposerSite)->whereKey($site->id)->exists();
    }

    /** @return array{url:string,geste:string,libelle:string}|null */
    private function lienDuSujet(Request $request, SchoolMembership $habilite, SchoolEnquiry $message, Campus $site): ?array
    {
        $cible = $message->rubriqueMaPage();
        $geste = fn (): string => $this->lignes->estVide($site, $cible['cle']) ? 'Ajouter' : 'Corriger';
        if ($cible['cle'] === 'frais') {
            $autoriseFrais = Campus::query()->visiblesPar($request->user(), $habilite, PermissionEcole::AutoriserFrais)
                ->whereKey($site->id)->exists();

            return $autoriseFrais
                ? ['url' => AdressesEcole::accords($site, RubriquePublique::Frais, $habilite), 'geste' => $geste(), 'libelle' => $cible['libelle']]
                : null;
        }

        if (! $this->peutProposer($request, $habilite, $site)) {
            return null;
        }

        $url = match ($cible['cle']) {
            'formations' => AdressesEcole::formations($site, $habilite),
            'ma-page' => AdressesEcole::maPage($site, $habilite),
            default => AdressesEcole::rubrique($site, $cible['cle'], $habilite),
        };

        return ['url' => $url, 'geste' => $cible['cle'] === 'ma-page' ? 'Ouvrir' : $geste(), 'libelle' => $cible['libelle']];
    }
}
