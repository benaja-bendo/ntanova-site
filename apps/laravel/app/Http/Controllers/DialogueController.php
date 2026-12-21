<?php

namespace App\Http\Controllers;

use App\Actions\Dialogue\DirectionJoignable;
use App\Actions\Dialogue\TraiterQuestion;
use App\Models\Campus;
use App\Models\CampusProgram;
use App\Models\SchoolEnquiry;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class DialogueController extends Controller
{
    public function __construct(private DirectionJoignable $direction, private TraiterQuestion $action) {}

    public function index(Request $request): View
    {
        $messages = SchoolEnquiry::query()->parAuteur($request->user())
            ->with('messages:id,enquiry_id,sender_side,created_at')
            ->select(['id', 'destination', 'topic', 'context_label', 'consented_at', 'answered_at', 'withdrawn_at', 'closed_at', 'abuse_reported_at'])
            ->orderByDesc('updated_at')->orderByDesc('id')->paginate(15);

        return view('dialogue.historique', compact('messages'));
    }

    public function ecrire(Request $request, string $numero): View
    {
        abort_if($request->user()->estBloqueDialogue(), 403, 'L’envoi de messages aux établissements est actuellement suspendu sur votre compte.');
        $site = $this->destinataire($request, $numero);
        $programme = $this->formationSelectionnee($site, $request->query('formation'));
        $sujetDemande = $request->query('sujet');
        $sujet = is_string($sujetDemande) && array_key_exists($sujetDemande, SchoolEnquiry::SUJETS)
            ? $sujetDemande
            : ($programme ? 'formation' : 'autre');

        return view('dialogue.ecrire', [
            'site' => $site,
            'programme' => $programme,
            'sujet' => $sujet,
            'envoi' => $this->action->preparer($request->user(), $site, $programme?->id),
        ]);
    }

    public function envoyer(Request $request, string $numero): Response|RedirectResponse
    {
        abort_if($request->user()->estBloqueDialogue(), 403, 'L’envoi de messages aux établissements est actuellement suspendu sur votre compte.');

        $validation = Validator::make($request->post(), [
            'envoi' => 'required|string|max:1024',
            'sujet' => ['sometimes', 'string', Rule::in(array_keys(SchoolEnquiry::SUJETS))],
            'question' => 'required|string|max:800',
            'accord' => 'accepted',
        ], [
            'question.required' => 'Écrivez votre question.',
            'question.max' => 'Votre question peut contenir 800 caractères au maximum.',
            'sujet.in' => 'Choisissez un sujet dans la liste.',
            'accord.accepted' => 'Confirmez que vous souhaitez transmettre cette question à la direction.',
        ]);

        if ($validation->fails()) {
            // Rendre le texte sur place, sans le mettre en session ni le reporter sur un autre formulaire.
            $site = $this->destinataire($request, $numero);
            abort_if($validation->errors()->has('envoi'), 409);
            $jeton = $this->action->verifierEnvoi($request->user(), $site, $request->post('envoi'));
            $programme = $this->formationSelectionnee($site, $jeton['program_id']);

            return response()->view('dialogue.ecrire', [
                'site' => $site, 'programme' => $programme, 'envoi' => $request->post('envoi'),
                'question' => is_string($request->post('question')) ? $request->post('question') : '',
                'sujet' => $request->post('sujet'), 'erreurs' => $validation->errors(),
            ], 422);
        }

        $champs = $validation->validated();
        $message = $this->action->envoyer($request->user(), $numero, $champs['envoi'], $champs['sujet'] ?? 'autre', $champs['question']);

        return to_route('dialogue.lire', $message)->with('status', 'Question envoyée. Si l’établissement répond, vous retrouverez sa réponse ici.');
    }

    public function lire(Request $request, string $id): View
    {
        $message = SchoolEnquiry::query()->parAuteur($request->user())->with('messages')->findOrFail($id);

        return view('dialogue.question', [
            'message' => $message,
            'bloqueDialogue' => $request->user()->estBloqueDialogue(),
        ]);
    }

    public function suivre(Request $request, string $id): Response|RedirectResponse
    {
        abort_if($request->user()->estBloqueDialogue(), 403, 'L’envoi de messages aux établissements est actuellement suspendu sur votre compte.');

        $validation = Validator::make($request->post(), [
            'precision' => 'required|string|max:800',
        ], [
            'precision.required' => 'Écrivez votre précision.',
            'precision.max' => 'Votre précision peut contenir 800 caractères au maximum.',
        ]);

        if ($validation->fails()) {
            $message = SchoolEnquiry::query()->parAuteur($request->user())->with('messages')->findOrFail($id);

            return response()->view('dialogue.question', [
                'message' => $message,
                'bloqueDialogue' => false,
                'erreurPrecision' => $validation->errors()->first('precision'),
                'precision' => is_string($request->post('precision')) ? $request->post('precision') : '',
            ], 422);
        }

        $this->action->suivreVisiteur($request->user(), $id, $validation->validated()['precision']);

        return to_route('dialogue.lire', $id)->with('status', 'Précision envoyée à l’établissement.');
    }

    public function clore(Request $request, string $id): RedirectResponse
    {
        $this->action->clore($request->user(), $id);

        return to_route('dialogue.lire', $id)->with('status', 'Échange marqué comme clos.');
    }

    public function retirer(Request $request, string $id): RedirectResponse
    {
        $this->action->retirer($request->user(), $id);

        return to_route('dialogue.lire', $id)->with('status', 'Question retirée de la boîte de la direction.');
    }

    private function destinataire(Request $request, string $numero): Campus
    {
        $site = Campus::query()->publiques()->with('institution:id,name')->where('public_number', $numero)->firstOrFail();
        abort_unless($this->direction->handle($site, $request->user()), 404);

        return $site;
    }

    private function formationSelectionnee(Campus $site, mixed $formationId): ?CampusProgram
    {
        if (! is_string($formationId) || ! Str::isUuid($formationId)) {
            return null;
        }

        return CampusProgram::query()->actifs()->where('campus_id', $site->id)->find($formationId);
    }
}
