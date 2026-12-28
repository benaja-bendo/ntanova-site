<?php

namespace App\Http\Controllers;

use App\Actions\Dialogue\DirectionJoignable;
use App\Actions\Dialogue\QuestionEnAttente;
use App\Actions\Dialogue\ResoudreContexteQuestion;
use App\Actions\Dialogue\TraiterQuestion;
use App\Models\Campus;
use App\Models\SchoolEnquiry;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\HttpException;

class DialogueController extends Controller
{
    public function __construct(
        private DirectionJoignable $direction,
        private TraiterQuestion $action,
        private ResoudreContexteQuestion $contexte,
        private QuestionEnAttente $enAttente,
    ) {}

    public function index(Request $request): View
    {
        $messages = SchoolEnquiry::query()->parAuteur($request->user())
            ->with('messages:id,enquiry_id,sender_side,created_at')
            ->select([
                'id', 'destination', 'topic', 'context_label', 'context_kind',
                'consented_at', 'answered_at', 'visitor_read_at', 'withdrawn_at', 'closed_at', 'abuse_reported_at',
            ])
            ->orderByDesc('updated_at')->orderByDesc('id')->paginate(15);

        return view('dialogue.historique', compact('messages'));
    }

    public function ecrire(Request $request, string $numero): View
    {
        abort_if($request->user()->estBloqueDialogue(), 403, 'L’envoi de messages aux établissements est actuellement suspendu sur votre compte.');
        $site = $this->destinataire($request, $numero);
        $selection = $this->contexte->resoudre(
            $site,
            $request->query('formation'),
            $request->query('groupe'),
            $request->query('classe'),
            404,
        );
        $sujetDemande = $request->query('sujet');
        $sujet = is_string($sujetDemande) && array_key_exists($sujetDemande, SchoolEnquiry::SUJETS)
            ? $sujetDemande
            : $selection['sujet_defaut'];
        $this->enAttente->retenir($request, ['numero' => $numero, 'sujet' => $sujet] + $selection['retour_query']);

        return view('dialogue.ecrire', [
            'site' => $site,
            'programme' => $selection['program'],
            'contexteSelection' => $selection,
            'sujet' => $sujet,
            'envoi' => $this->action->preparer($request->user(), $site, $selection['program_id'], $selection),
        ]);
    }

    public function envoyer(Request $request, string $numero): Response|RedirectResponse
    {
        abort_if($request->user()->estBloqueDialogue(), 403, 'L’envoi de messages aux établissements est actuellement suspendu sur votre compte.');

        try {
            return $this->transmettre($request, $numero);
        } catch (ModelNotFoundException|HttpException $refus) {
            // Ouvert par un autre compte ou pour une autre école, un formulaire ne rend rien.
            if (! $this->action->estSonBrouillon($request->user(), $numero, $request->post('envoi'))) {
                throw $refus;
            }

            return $this->rendreLeTexte($request, $refus, $request->post('question'), Campus::query()->publiques()->where('public_number', $numero)->first());
        }
    }

    private function transmettre(Request $request, string $numero): Response|RedirectResponse
    {
        $validation = Validator::make($request->post(), [
            'envoi' => 'required|string|max:2048',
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
            $selection = $this->contexte->resoudre(
                $site,
                $jeton['program_public_code'] ?? $jeton['program_id'],
                $jeton['group_code'],
                $jeton['class_code'],
                409,
            );

            return response()->view('dialogue.ecrire', [
                'site' => $site,
                'programme' => $selection['program'],
                'contexteSelection' => $selection,
                'envoi' => $request->post('envoi'),
                'question' => is_string($request->post('question')) ? $request->post('question') : '',
                'sujet' => $request->post('sujet'),
                'erreurs' => $validation->errors(),
            ], 422);
        }

        $champs = $validation->validated();
        $message = $this->action->envoyer($request->user(), $numero, $champs['envoi'], $champs['sujet'] ?? 'autre', $champs['question']);
        $this->enAttente->envoyee($request, $numero);

        return to_route('dialogue.lire', $message)->with('status', $message->wasRecentlyCreated
            ? 'Question envoyée. Si l’établissement répond, vous retrouverez sa réponse ici.'
            : 'Cette question était déjà envoyée. Rien n’est parti deux fois.');
    }

    public function lire(Request $request, string $id): View
    {
        $message = SchoolEnquiry::query()->parAuteur($request->user())->with(['messages', 'campus'])->findOrFail($id);
        if ($message->estNonLuPourVisiteur()) {
            $message->timestamps = false;
            $message->visitor_read_at = now();
            $message->save();
            $message->timestamps = true;
        }

        return view('dialogue.question', [
            'message' => $message,
            'bloqueDialogue' => $request->user()->estBloqueDialogue(),
            'retourPage' => $this->contexte->verifierRetour($message),
        ]);
    }

    public function suivre(Request $request, string $id): Response|RedirectResponse
    {
        abort_if($request->user()->estBloqueDialogue(), 403, 'L’envoi de messages aux établissements est actuellement suspendu sur votre compte.');

        $validation = Validator::make($request->post(), [
            'precision' => 'required|string|max:800',
        ], [
            'precision.required' => 'Écrivez votre question.',
            'precision.max' => 'Votre question peut contenir 800 caractères au maximum.',
        ]);

        if ($validation->fails()) {
            $message = SchoolEnquiry::query()->parAuteur($request->user())->with(['messages', 'campus'])->findOrFail($id);

            return response()->view('dialogue.question', [
                'message' => $message,
                'bloqueDialogue' => false,
                'retourPage' => $this->contexte->verifierRetour($message),
                'erreurPrecision' => $validation->errors()->first('precision'),
                'precision' => is_string($request->post('precision')) ? $request->post('precision') : '',
            ], 422);
        }

        try {
            $this->action->suivreVisiteur($request->user(), $id, $validation->validated()['precision']);
        } catch (ModelNotFoundException|HttpException $refus) {
            $message = SchoolEnquiry::query()->parAuteur($request->user())->findOrFail($id);

            return $this->rendreLeTexte($request, $refus, $validation->validated()['precision'], Campus::query()->publiques()->find($message->campus_id));
        }

        return to_route('dialogue.lire', $id)->with('status', 'Question envoyée à l’établissement.');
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

    /** L’école n’est plus joignable, ou sa page a changé : rien ne part, et le texte revient dans la page, jamais en session. */
    private function rendreLeTexte(Request $request, ModelNotFoundException|HttpException $refus, mixed $texte, ?Campus $site): Response
    {
        return response()->view('dialogue.interrompue', [
            'texte' => is_string($texte) ? mb_substr($texte, 0, 800) : '',
            'site' => $site,
            'joignable' => $site !== null && $this->direction->handle($site, $request->user()),
        ], $refus instanceof HttpException ? $refus->getStatusCode() : 404);
    }

    private function destinataire(Request $request, string $numero): Campus
    {
        $site = Campus::query()->publiques()->with('institution:id,name')->where('public_number', $numero)->firstOrFail();
        abort_unless($this->direction->handle($site, $request->user()), 404);

        return $site;
    }
}
