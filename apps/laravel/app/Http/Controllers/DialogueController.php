<?php

namespace App\Http\Controllers;

use App\Actions\Dialogue\DirectionJoignable;
use App\Actions\Dialogue\TraiterQuestion;
use App\Models\Campus;
use App\Models\SchoolEnquiry;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class DialogueController extends Controller
{
    public function __construct(private DirectionJoignable $direction, private TraiterQuestion $action) {}

    public function index(Request $request): View
    {
        $messages = SchoolEnquiry::query()->parAuteur($request->user())
            ->select(['id', 'destination', 'topic', 'consented_at', 'answered_at', 'withdrawn_at'])
            ->orderByDesc('updated_at')->orderByDesc('id')->paginate(15);

        return view('dialogue.historique', compact('messages'));
    }

    public function ecrire(Request $request, string $numero): View
    {
        $site = $this->destinataire($request, $numero);

        return view('dialogue.ecrire', ['site' => $site, 'envoi' => $this->action->preparer($request->user(), $site)]);
    }

    public function envoyer(Request $request, string $numero): Response|RedirectResponse
    {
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
            $this->action->verifierEnvoi($request->user(), $site, $request->post('envoi'));

            return response()->view('dialogue.ecrire', [
                'site' => $site, 'envoi' => $request->post('envoi'),
                'question' => is_string($request->post('question')) ? $request->post('question') : '',
                'sujet' => $request->post('sujet'), 'erreurs' => $validation->errors(),
            ], 422);
        }

        $champs = $validation->validated();
        $message = $this->action->envoyer($request->user(), $numero, $champs['envoi'], $champs['sujet'] ?? 'autre', $champs['question']);

        return to_route('dialogue.lire', $message)->with('status', 'Question envoyée. Si la direction répond, vous retrouverez sa réponse ici.');
    }

    public function lire(Request $request, string $id): View
    {
        $message = SchoolEnquiry::query()->parAuteur($request->user())->findOrFail($id);

        return view('dialogue.question', compact('message'));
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
}
