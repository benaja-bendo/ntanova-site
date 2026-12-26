<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Acces\ConsequencesCompte;
use App\Actions\Relais\BilanDesRelais;
use App\Actions\Relais\GererCandidature;
use App\Http\Controllers\Controller;
use App\Http\Requests\CandidatureRequest;
use App\Models\RelayApplication;
use App\Models\SchoolReport;
use App\Models\User;
use App\Support\Acces\Relecture;
use App\Support\Demandes\Place;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class RelaisController extends Controller
{
    /** Les candidatures à qui gère les accès, l'argent et les relevés à qui décide : une seule page, chacun sa part. */
    public function index(Request $request, BilanDesRelais $bilans): View
    {
        ['acces' => $acces, 'decider' => $decider] = $this->droits($request);
        $visee = Place::visee($request, 'candidatures');

        return view('admin.relais', [
            'acces' => $acces, 'decider' => $decider, 'visee' => $visee,
            'candidatures' => $acces ? RelayApplication::query()->with('user')->where('status', 'attente')
                ->when($visee, fn ($q) => $q->orderByRaw('case when id::text = ? then 0 else 1 end', [$visee]))
                ->oldest()->orderBy('id')->paginate(20, ['*'], 'candidatures') : null,
            'relais' => $bilans->lister($decider),
            'du' => $decider ? $bilans->aVerser() : null,
        ]);
    }

    public function voir(Request $request, string $compte, BilanDesRelais $bilans): View
    {
        $droits = $this->droits($request);
        $relais = $bilans->pour($compte);
        $candidature = RelayApplication::query()->where('user_id', $compte)->orderByDesc('id')->first();
        $actif = $relais->estRelais();
        abort_unless($actif || in_array($candidature?->status, ['acceptee', 'suspendue'], true) || $relais->getAttribute('gagne') > 0 || $relais->getAttribute('decides') > 0
            || $bilans->historique($compte)->total() > 0, 404);
        // Qui a relevé quelle école ne se lit que par qui voit déjà le nom des relais sur un relevé.
        $releves = fn () => SchoolReport::query()->where('origin', 'relais')->where('author_id', $compte);

        return view('admin.relais-un', $droits + [
            'relais' => $relais, 'actif' => $actif, 'candidature' => $candidature,
            'releves' => $droits['decider'] && $request->user()->voitContactsPrives() ? $releves()->latest()->orderByDesc('id')->paginate(8, ['*'], 'releves') : null,
            'aExaminer' => $droits['decider'] ? $releves()->whereIn('status', ['soumis', 'examen'])->count() : 0,
            'historique' => $droits['decider'] ? $bilans->historique($compte) : null,
            'autresAPayer' => $rien = $droits['decider'] && $relais->getAttribute('reste') <= 0 ? $bilans->aVerser()['relais'] : 0,
            'suivant' => $rien ? $bilans->suivant() : null,
            'jour' => now('Africa/Brazzaville')->toDateString(),
        ]);
    }

    public function suspendre(Request $request, string $compte, GererCandidature $action, ConsequencesCompte $consequences): RedirectResponse
    {
        $champs = $request->validate(['message' => 'required|string|min:3|max:300'], ['message.required' => 'Écris le motif : la personne le lira.'], ['message' => '« Motif de la suspension »']);
        $agir = fn () => $action->suspendreExistant($request->user(), $compte, $champs['message']);
        if ($page = Relecture::demander($request, $agir, fn () => $consequences->collecte(User::query()->findOrFail($compte), true, $champs['message']))) {
            return $page;
        }
        $agir();

        return back()->with('status', 'Collecte suspendue.');
    }

    public function traiter(CandidatureRequest $request, string $demande, GererCandidature $action, ConsequencesCompte $consequences): RedirectResponse
    {
        $geste = $request->validated('geste');
        $agir = fn () => $action->traiter($request->user(), $demande, $geste, $request->integer('revision'), $request->validated('message'));
        // Accepter ou refuser une candidature se lit déjà sur sa carte ; fermer ou rouvrir la collecte de quelqu'un se relit.
        if (in_array($geste, ['suspendre', 'retablir'], true)) {
            $relais = fn (): User => RelayApplication::query()->with('user')->findOrFail($demande)->user;
            if ($page = Relecture::demander($request, $agir, fn () => $consequences->collecte($relais(), $geste === 'suspendre', $request->validated('message')))) {
                return $page;
            }
        }
        $agir();
        // Venue de « À traiter », la phrase reçoit déjà le nom, et la liste dit ce qui reste.
        $seule = Place::portee($request) !== null;
        $nom = $seule ? '' : ' pour '.RelayApplication::query()->with('user')->findOrFail($demande)->user->name;
        $fait = match ($geste) {
            'accepter' => 'Candidature acceptée'.$nom.' : la collecte lui est ouverte.',
            'refuser' => 'Candidature refusée'.$nom.'.',
            'suspendre' => 'Collecte suspendue.',
            default => 'Collecte rétablie.',
        };
        if (! $seule && in_array($geste, ['accepter', 'refuser'], true)) {
            $reste = RelayApplication::query()->where('status', 'attente')->count();
            $fait .= $reste ? ' Il en reste '.$reste.' à décider.' : ' Il n’en reste plus à décider.';
        }

        return back()->with('status', $fait);
    }

    /** @return array{acces:bool, decider:bool} */
    private function droits(Request $request): array
    {
        /** @var User $agent */
        $agent = $request->user();
        $gestes = $agent->gestesInternes();
        $droits = ['acces' => in_array('acces', $gestes, true), 'decider' => in_array('decider', $gestes, true)];
        abort_unless($droits['acces'] || $droits['decider'], 403);

        return $droits;
    }
}
