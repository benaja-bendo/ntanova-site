<?php

namespace App\Http\Controllers\Ecole;

use App\Actions\Dialogue\TraiterQuestion;
use App\Enums\PermissionEcole;
use App\Enums\RubriquePublique;
use App\Http\Controllers\Controller;
use App\Models\Campus;
use App\Models\SchoolEnquiry;
use App\Models\SchoolMembership;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;

class QuestionController extends Controller
{
    public function index(Request $request, string $mandat): View
    {
        $habilite = $this->habilite($request, $mandat);
        $messages = SchoolEnquiry::query()->pourDirection($habilite)
            ->with('messages:id,enquiry_id,sender_side,created_at')
            ->select(['id', 'destination', 'topic', 'context_label', 'consented_at', 'answered_at', 'closed_at', 'abuse_reported_at'])
            ->orderByRaw('closed_at is not null')
            ->orderByRaw('answered_at is not null')
            ->orderByDesc('updated_at')->orderByDesc('id')->paginate(15);

        return view('dialogue.direction', ['mandat' => $habilite, 'messages' => $messages]);
    }

    public function lire(Request $request, string $mandat, string $id): View
    {
        $habilite = $this->habilite($request, $mandat);
        $message = SchoolEnquiry::query()->pourDirection($habilite)->with(['messages', 'campus'])->findOrFail($id);

        return view('dialogue.question', [
            'mandat' => $habilite,
            'message' => $message,
            'lienMaPage' => $this->lienMiseAJourMaPage($request, $habilite, $message),
        ]);
    }

    public function repondre(Request $request, string $mandat, string $id, TraiterQuestion $action): Response|RedirectResponse
    {
        $validation = Validator::make($request->post(), ['reponse' => 'required|string|max:1200'], [
            'reponse.required' => 'Écrivez votre réponse.',
            'reponse.max' => 'Votre réponse peut contenir 1 200 caractères au maximum.',
        ]);
        if ($validation->fails()) {
            $habilite = $this->habilite($request, $mandat);
            $message = SchoolEnquiry::query()->pourDirection($habilite)->with(['messages', 'campus'])->findOrFail($id);

            return response()->view('dialogue.question', [
                'mandat' => $habilite, 'message' => $message, 'erreur' => $validation->errors()->first('reponse'),
                'reponse' => is_string($request->post('reponse')) ? $request->post('reponse') : '',
                'lienMaPage' => $this->lienMiseAJourMaPage($request, $habilite, $message),
            ], 422);
        }

        $action->repondre($request->user(), $mandat, $id, $validation->validated()['reponse']);

        return to_route('ecole.dialogue.lire', [$mandat, $id])->with('status', 'Réponse envoyée dans le compte du visiteur.');
    }

    public function clore(Request $request, string $mandat, string $id, TraiterQuestion $action): RedirectResponse
    {
        $action->clore($request->user(), $id, $mandat);

        return to_route('ecole.dialogue.lire', [$mandat, $id])->with('status', 'Échange marqué comme clos.');
    }

    public function signaler(Request $request, string $mandat, string $id, TraiterQuestion $action): RedirectResponse
    {
        $champs = $request->validate([
            'motif' => 'required|string|min:3|max:240',
        ], [
            'motif.required' => 'Précisez le motif du signalement (3 à 240 caractères).',
            'motif.min' => 'Précisez le motif du signalement (3 caractères au moins).',
        ]);

        $action->signalerAbus($request->user(), $mandat, $id, $champs['motif']);

        return to_route('ecole.dialogue.lire', [$mandat, $id])->with('status', 'Abus signalé à NTanova et échange clos.');
    }

    private function habilite(Request $request, string $mandat): SchoolMembership
    {
        return SchoolMembership::query()->disponibles($request->user())
            ->autorise($request->user(), PermissionEcole::RepondreQuestions)
            ->with(['institution', 'campus', 'fonction'])->findOrFail($mandat);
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
                ? ['url' => route('accords.index', [$habilite, $site, RubriquePublique::Frais]), 'libelle' => $cible['libelle']]
                : null;
        }

        $autorisePage = Campus::query()->publiques()->visiblesPar($request->user(), $habilite, PermissionEcole::ProposerSite)
            ->whereKey($site->id)->exists();
        if (! $autorisePage) {
            return null;
        }

        $url = match ($cible['cle']) {
            'formations' => route('ecole.formations.site', [$habilite, $site]),
            'ma-page' => route('ecole.ma-page', [$habilite, $site]),
            default => route('ecole.rubriques.site', [$habilite, $site, $cible['cle']]),
        };

        return ['url' => $url, 'libelle' => $cible['libelle']];
    }
}
