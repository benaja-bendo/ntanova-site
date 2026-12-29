<?php

namespace App\Http\Controllers;

use App\Actions\Dialogue\DirectionJoignable;
use App\Actions\Dialogue\QuestionEnAttente;
use App\Actions\Dialogue\ResoudreContexteQuestion;
use App\Actions\Dialogue\TraiterQuestion;
use App\Models\Campus;
use App\Models\SchoolEnquiry;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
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
        return $this->messagerie($request, $this->conversations($request->user()));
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
            'pleine' => $this->action->sansReponse($request->user(), $site->id) >= TraiterQuestion::MAX_SANS_REPONSE,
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
        return $this->messagerie($request, ...$this->ouvrir($request->user(), $id));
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
            return response($this->messagerie($request, ...$this->ouvrir($request->user(), $id), saisie: [
                'erreur' => $validation->errors()->first('precision'),
                'texte' => is_string($request->post('precision')) ? $request->post('precision') : '',
            ]), 422);
        }

        try {
            $this->action->suivreVisiteur($request->user(), $id, $validation->validated()['precision']);
        } catch (ModelNotFoundException|HttpException $refus) {
            $message = SchoolEnquiry::query()->parAuteur($request->user())->findOrFail($id);

            return $this->rendreLeTexte($request, $refus, $validation->validated()['precision'], Campus::query()->publiques()->find($message->campus_id));
        }

        return to_route('dialogue.lire', $id)->with('status', 'Question envoyée à l’établissement.');
    }

    public function message(Request $request, string $id): Response|RedirectResponse
    {
        abort_if($request->user()->estBloqueDialogue(), 403, 'L’envoi de messages aux établissements est actuellement suspendu sur votre compte.');

        $validation = Validator::make($request->post(), [
            'sujet' => ['required', 'string', Rule::in(array_keys(SchoolEnquiry::SUJETS))],
            'message' => 'required|string|max:800',
            'envoi' => 'nullable|string|max:2048',
        ], [
            'sujet.required' => 'Choisissez un motif.',
            'sujet.in' => 'Choisissez un motif dans la liste.',
            'message.required' => 'Écrivez votre message.',
            'message.max' => 'Votre message peut contenir 800 caractères au maximum.',
        ]);
        $texte = is_string($request->post('message')) ? $request->post('message') : '';
        $rendre = fn (string $erreur, int $statut) => response($this->messagerie($request, ...$this->ouvrir($request->user(), $id), saisie: [
            'erreur' => $erreur,
            'sujet' => is_string($request->post('sujet')) ? $request->post('sujet') : null,
            'texte' => mb_substr($texte, 0, 800),
        ]), $statut);

        if ($validation->fails()) {
            return $rendre($validation->errors()->first(), 422);
        }

        $champs = $validation->validated();
        try {
            $question = $this->action->ecrire($request->user(), $id, $champs['envoi'] ?? null, $champs['sujet'], $champs['message']);
        } catch (ModelNotFoundException|HttpException $refus) {
            $campus = SchoolEnquiry::query()->parAuteur($request->user())->findOrFail($id)->campus_id;
            if ($refus instanceof HttpException && $refus->getStatusCode() === 429) {
                return $rendre($refus->getMessage(), 429);
            }

            return $this->rendreLeTexte($request, $refus, $texte, Campus::query()->publiques()->find($campus));
        }

        return to_route('dialogue.lire', $question);
    }

    public function clore(Request $request, string $id): RedirectResponse
    {
        $this->action->clore($request->user(), $id);

        // La conversation le montre elle-même : pas de bandeau en plus.
        return to_route('dialogue.lire', $id);
    }

    public function retirer(Request $request, string $id): RedirectResponse
    {
        $this->action->retirer($request->user(), $id);

        return to_route('dialogue.lire', $id)->with('status', 'Question retirée de la boîte de la direction.');
    }

    /**
     * Une conversation par école : toutes les questions posées au même lieu, la plus récente d'abord.
     *
     * @return Collection<int, Collection<int, SchoolEnquiry>>
     */
    private function conversations(User $compte): Collection
    {
        return SchoolEnquiry::query()->parAuteur($compte)->with('messages')
            ->get()
            // La dernière parole fait remonter l'école, pas un retrait ou une clôture.
            ->sortByDesc(fn (SchoolEnquiry $question) => [$question->dateDernierMessage()->getTimestamp(), $question->id])
            ->groupBy('campus_id')->values()->toBase()
            ->map(fn ($questions) => $questions->toBase());
    }

    /**
     * La conversation qui contient cette question, lue à l'instant où on l'ouvre.
     *
     * @return array{Collection<int, Collection<int, SchoolEnquiry>>, Collection<int, SchoolEnquiry>, ?Carbon}
     */
    private function ouvrir(User $compte, string $id): array
    {
        $campus = SchoolEnquiry::query()->parAuteur($compte)->findOrFail($id)->campus_id;
        $conversations = $this->conversations($compte);
        $fil = $conversations->first(fn (Collection $questions) => $questions->first()?->campus_id === $campus) ?? abort(404);

        // Relevé avant de marquer comme lu : où commence ce que la personne n'a pas encore vu.
        $nouveau = $fil->filter(fn (SchoolEnquiry $q) => $q->estNonLuPourVisiteur())
            ->flatMap(fn (SchoolEnquiry $q) => collect([$q->answered_at])
                ->concat($q->messages->where('sender_side', 'ecole')->pluck('created_at'))
                ->filter(fn (?Carbon $date) => $date !== null && ($q->visitor_read_at === null || $date->gt($q->visitor_read_at))))
            ->sortBy(fn (Carbon $date) => $date->getTimestamp())->first();

        foreach ($fil as $message) {
            if ($message->estNonLuPourVisiteur()) {
                $message->timestamps = false;
                $message->visitor_read_at = now();
                $message->save();
                $message->timestamps = true;
            }
        }

        // La liste garde la plus récente en tête ; le fil se lit de haut en bas, dans l'ordre des envois.
        return [$conversations, $fil->sortBy('consented_at')->values(), $nouveau];
    }

    /**
     * @param  Collection<int, Collection<int, SchoolEnquiry>>  $conversations
     * @param  Collection<int, SchoolEnquiry>|null  $fil
     * @param  array<string,string>  $saisie
     */
    private function messagerie(Request $request, Collection $conversations, ?Collection $fil = null, ?Carbon $nouveau = null, array $saisie = []): View
    {
        $site = $fil ? Campus::query()->publiques()->with('institution:id,name')->find($fil->first()?->campus_id) : null;
        $joignable = $site !== null && $this->direction->handle($site, $request->user());

        return view('dialogue.messagerie', $saisie + [
            'conversations' => $conversations,
            'fil' => $fil,
            'nouveau' => $nouveau,
            'page' => $site?->adressePublique(),
            'contact' => ($site ? route('contact.fiche', $site->public_number) : route('contact')).'/',
            'retours' => $fil?->mapWithKeys(fn (SchoolEnquiry $message) => [$message->id => $this->contexte->verifierRetour($message)])->all() ?? [],
            'envoi' => $joignable ? $this->action->preparer($request->user(), $site) : null,
            // La question où la prochaine parole prolonge une réponse de l'école.
            'cible' => $fil?->sortByDesc(fn (SchoolEnquiry $q) => $q->dateDernierMessage()->getTimestamp())->first(fn (SchoolEnquiry $q) => $q->peutSuivreVisiteur()),
            'sansReponse' => $fil ? $this->action->sansReponse($request->user(), (string) $fil->first()?->campus_id) : 0,
            'bloqueDialogue' => $request->user()->estBloqueDialogue(),
            'erreur' => null,
            'sujet' => null,
            'texte' => '',
        ]);
    }

    /** L’école n’est plus joignable, ou sa page a changé : rien ne part, et le texte revient dans la page, jamais en session. */
    private function rendreLeTexte(Request $request, ModelNotFoundException|HttpException $refus, mixed $texte, ?Campus $site): Response
    {
        return response()->view('dialogue.interrompue', [
            'texte' => is_string($texte) ? mb_substr($texte, 0, 800) : '',
            'site' => $site,
            'joignable' => $site !== null && $this->direction->handle($site, $request->user()),
            'motif' => $refus instanceof HttpException && $refus->getStatusCode() === 429 ? $refus->getMessage() : null,
        ], $refus instanceof HttpException ? $refus->getStatusCode() : 404);
    }

    private function destinataire(Request $request, string $numero): Campus
    {
        $site = Campus::query()->publiques()->with('institution:id,name')->where('public_number', $numero)->firstOrFail();
        abort_unless($this->direction->handle($site, $request->user()), 404);

        return $site;
    }
}
