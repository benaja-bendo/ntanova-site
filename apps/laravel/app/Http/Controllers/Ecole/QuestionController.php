<?php

namespace App\Http\Controllers\Ecole;

use App\Actions\Dialogue\ResoudreContexteQuestion;
use App\Actions\Dialogue\TraiterQuestion;
use App\Actions\Ecoles\ResoudreMandatSite;
use App\Enums\PermissionEcole;
use App\Enums\RubriquePublique;
use App\Http\Controllers\Controller;
use App\Models\Campus;
use App\Models\SchoolEnquiry;
use App\Models\SchoolMembership;
use App\Support\AdressesEcole;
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
    ) {}

    public function index(Request $request): View|RedirectResponse
    {
        $habilite = $this->habilite($request);
        if ($request->route('numero') === null && AdressesEcole::siteReference($habilite) !== null) {
            return redirect()->to(AdressesEcole::questions($habilite));
        }

        $messages = SchoolEnquiry::query()->pourDirection($habilite)
            ->with('messages:id,enquiry_id,sender_side,created_at')
            ->select([
                'id', 'destination', 'topic', 'context_label', 'context_kind',
                'consented_at', 'answered_at', 'school_read_at', 'closed_at', 'abuse_reported_at',
            ])
            ->orderByRaw('closed_at is not null')
            ->orderByRaw('answered_at is not null')
            ->orderByDesc('updated_at')->orderByDesc('id')->paginate(15);

        return view('dialogue.direction', ['mandat' => $habilite, 'messages' => $messages]);
    }

    public function lire(Request $request): View|RedirectResponse
    {
        $id = (string) $request->route('id');
        $habilite = $this->habilite($request);
        $message = SchoolEnquiry::query()->pourDirection($habilite)->with(['messages', 'campus'])->findOrFail($id);
        if ($request->route('numero') === null && AdressesEcole::siteReference($habilite) !== null) {
            return redirect()->to(AdressesEcole::question($habilite, $message));
        }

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
            'lienMaPage' => $this->lienMiseAJourMaPage($request, $habilite, $message),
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
                'lienMaPage' => $this->lienMiseAJourMaPage($request, $habilite, $message),
            ], 422);
        }

        $action->repondre($request->user(), $habilite->id, $id, $validation->validated()['reponse']);
        $message = SchoolEnquiry::query()->findOrFail($id);

        return redirect()->to(AdressesEcole::question($habilite, $message))->with('status', 'Réponse envoyée dans le compte du visiteur.');
    }

    public function clore(Request $request, TraiterQuestion $action): RedirectResponse
    {
        $id = (string) $request->route('id');
        $habilite = $this->habilite($request);
        $action->clore($request->user(), $id, $habilite->id);
        $message = SchoolEnquiry::query()->findOrFail($id);

        return redirect()->to(AdressesEcole::question($habilite, $message))->with('status', 'Échange marqué comme clos.');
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

        return redirect()->to(AdressesEcole::question($habilite, $message))->with('status', 'Abus signalé à NTanova et échange clos.');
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

    /** @return array{url:string,libelle:string}|null */
    private function lienMiseAJourMaPage(Request $request, SchoolMembership $habilite, SchoolEnquiry $message): ?array
    {
        $site = $message->campus;
        if (! $site || ! $site->public_number) {
            return null;
        }
        $cible = SchoolEnquiry::RUBRIQUES_MA_PAGE[$message->topic] ?? SchoolEnquiry::RUBRIQUES_MA_PAGE['autre'];
        if ($cible['cle'] === 'frais') {
            $autoriseFrais = Campus::query()->visiblesPar($request->user(), $habilite, PermissionEcole::AutoriserFrais)
                ->whereKey($site->id)->exists();

            return $autoriseFrais
                ? ['url' => AdressesEcole::accords($site, RubriquePublique::Frais, $habilite), 'libelle' => $cible['libelle']]
                : null;
        }

        $autorisePage = Campus::query()->publiques()->visiblesPar($request->user(), $habilite, PermissionEcole::ProposerSite)
            ->whereKey($site->id)->exists();
        if (! $autorisePage) {
            return null;
        }

        $url = match ($cible['cle']) {
            'formations' => AdressesEcole::formations($site, $habilite),
            'ma-page' => AdressesEcole::maPage($site, $habilite),
            default => AdressesEcole::rubrique($site, $cible['cle'], $habilite),
        };

        return ['url' => $url, 'libelle' => $cible['libelle']];
    }
}
