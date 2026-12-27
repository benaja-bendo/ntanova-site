<?php

namespace App\Http\Controllers\Ecole;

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
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;

class QuestionController extends Controller
{
    public function __construct(
        private ResoudreMandatSite $resolution,
        private ResoudreContexteQuestion $contexte,
        private LignesDeMaPage $lignes,
    ) {}

    public function index(Request $request): View|RedirectResponse
    {
        $habilite = $this->habilite($request);
        if ($request->route('numero') === null && AdressesEcole::siteReference($habilite) !== null) {
            return redirect()->to(AdressesEcole::questions($habilite));
        }
        RetourQuestion::oublier($request);

        $messages = SchoolEnquiry::query()->pourDirection($habilite)
            ->with('messages:id,enquiry_id,sender_side,created_at')
            ->select([
                'id', 'destination', 'topic', 'context_label', 'context_kind',
                'consented_at', 'answered_at', 'school_read_at', 'closed_at', 'abuse_reported_at',
            ])
            ->orderByRaw("case when closed_at is not null then 2 when answered_at is null
                or (select sender_side from school_enquiry_messages where enquiry_id = school_enquiries.id order by created_at desc, id desc limit 1) = 'visiteur' then 0 else 1 end")
            ->orderByDesc('updated_at')->orderByDesc('id')->paginate(15);

        $plusieursLieux = $habilite->campus_id === null && Campus::query()->ouvert()->where('institution_id', $habilite->institution_id)->count() > 1;

        return view('dialogue.direction', ['mandat' => $habilite, 'messages' => $messages, 'plusieursLieux' => $plusieursLieux]);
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

        if ($message->estNonLuPourEcole()) {
            $message->timestamps = false;
            $message->school_read_at = now();
            $message->save();
            $message->timestamps = true;
        }

        return view('dialogue.question', [
            'mandat' => $habilite,
            'message' => $message,
            'retourPage' => $this->contexte->verifierRetour($message),
            'liensMaPage' => $this->liensMaPage($request, $habilite, $message),
        ]);
    }

    public function repondre(Request $request, TraiterQuestion $action): Response|RedirectResponse
    {
        $id = (string) $request->route('id');
        $habilite = $this->habilite($request);
        $validation = Validator::make($request->post(), ['reponse' => 'required|string|max:1200'], [
            'reponse.required' => 'Écrivez votre réponse.',
            'reponse.max' => 'Votre réponse peut contenir 1 200 caractères au maximum.',
        ]);
        if ($validation->fails()) {
            $message = SchoolEnquiry::query()->pourDirection($habilite)->with(['messages', 'campus'])->findOrFail($id);

            return response()->view('dialogue.question', [
                'mandat' => $habilite, 'message' => $message, 'erreur' => $validation->errors()->first('reponse'),
                'reponse' => is_string($request->post('reponse')) ? $request->post('reponse') : '',
                'retourPage' => $this->contexte->verifierRetour($message),
                'liensMaPage' => $this->liensMaPage($request, $habilite, $message),
            ], 422);
        }

        $action->repondre($request->user(), $habilite->id, $id, $validation->validated()['reponse']);
        $message = SchoolEnquiry::query()->findOrFail($id);

        return redirect()->to(AdressesEcole::question($habilite, $message))->with('status', 'Réponse envoyée. La personne la lira dans son compte.');
    }

    public function clore(Request $request, TraiterQuestion $action): RedirectResponse
    {
        $id = (string) $request->route('id');
        $habilite = $this->habilite($request);
        $action->clore($request->user(), $id, $habilite->id);
        $message = SchoolEnquiry::query()->findOrFail($id);

        return redirect()->to(AdressesEcole::question($habilite, $message))->with('status', 'Échange terminé.');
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
