<?php

namespace App\Http\Controllers;

use App\Actions\Formations\ContenuFormation;
use App\Actions\Formations\ProposerFormation;
use App\Actions\Formations\SuivreFormation;
use App\Models\ProgramProposal;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class FormationController extends Controller
{
    public function __construct(private ProposerFormation $proposer) {}

    public function site(Request $request): View
    {
        $acteur = $request->user();
        [$site,$mandat] = $this->proposer->site($acteur, $request->route('site'), $request->route('mandat'));
        $formations = $site->programs()->actifs()->orderBy('title')->orderBy('id')->paginate(15, ['*'], 'catalogue');
        $propositions = ProgramProposal::query()->where('campus_id', $site->id)
            ->when($mandat, fn ($q) => $q->whereNotNull('proposed_at'))
            ->with('formation')->orderByDesc('updated_at')->orderByDesc('id')->paginate(10, ['*'], 'suivi');

        return view('formations.site', compact('site', 'mandat', 'formations', 'propositions') + [
            'relecture' => ! $mandat, 'decision' => ! $mandat && $acteur->peutEnInterne('decider'),
            'publication' => ! $mandat && $acteur->peutEnInterne('publier'),
            'cycles' => $site->cycles()->actifs()->exists(),
        ]);
    }

    public function preparer(Request $request): View|Response|RedirectResponse
    {
        $acteur = $request->user();
        [$site,$mandat] = $this->proposer->site($acteur, $request->route('site'), $request->route('mandat'));
        $demande = $request->route('demande') ? ProgramProposal::query()->where('campus_id', $site->id)
            ->whereNull('membership_id')->where('author_id', $acteur->id)->findOrFail($request->route('demande')) : null;
        $dossier = $this->proposer->ouvrir($acteur, $site, $mandat,
            $demande->operation ?? $request->route('operation'), $demande->program_id ?? $request->route('formation'),
            $demande->session_code ?? $request->route('groupe'), $demande);
        $retour = $mandat ? route('ecole.formations.site', [$mandat, $site]) : route('admin.formations.site', $site);
        $manque = ! $mandat && ! $demande;
        $champs = $request->post();
        $mode = $request->isMethod('post') ? $request->post('geste') : null;
        $apercu = $erreurs = null;
        $preuve = $request->isMethod('get') ? $this->proposer->formulaire($dossier) : $request->post('preuve');
        abort_unless(is_string($preuve), 409);
        try {
            if ($manque && $mode === 'demander') {
                $this->proposer->demander($acteur, $dossier, $champs);

                return redirect($retour)->with('status', 'Question préparée. Contactez l’établissement, puis renseignez ce que vous avez fait.');
            }
            if (! $manque && $mode === 'envoyer') {
                Validator::make($champs, ['accord' => 'accepted'], ['accord.accepted' => 'Confirmez votre accord pour transmettre la proposition.'])->validate();
                $this->proposer->envoyer($acteur, $dossier, $preuve);

                return redirect($retour)->with('status', 'Proposition envoyée en relecture. La page publique reste inchangée pour le moment.');
            }
            if (! $manque && $mode === 'apercu') {
                $apercu = $this->proposer->apercu($dossier, $champs);
            } elseif ($request->isMethod('post')) {
                abort_unless(! $manque && $mode === 'creneau', 422);
            }
        } catch (ValidationException $exception) {
            $erreurs = $exception->validator->errors();
            if ($mode === 'envoyer') {
                return redirect($retour)->withErrors($erreurs);
            }
        }
        $donnees = $dossier + compact('retour', 'manque', 'preuve', 'apercu', 'erreurs', 'mode') + [
            'saisie' => $this->saisie($champs), 'jour' => ContenuFormation::jour(), 'action' => $request->url(),
            'cycles' => $site->cycles()->actifs()->pluck('cycle')->all(),
            'domaines' => ContenuFormation::domaines($dossier['formation']),
        ];

        return $erreurs ? response()->view('formations.preparer', $donnees, 422) : view('formations.preparer', $donnees);
    }

    public function agir(Request $request, SuivreFormation $suivi): RedirectResponse
    {
        $site = $request->route('site');
        $mandat = $request->route('mandat');
        try {
            $suivi->agir($request->user(), $site, $request->route('proposition'), $mandat, $request->post());
        } catch (ValidationException $erreur) {
            return back()->withErrors($erreur->validator);
        }
        $retour = $mandat ? route('ecole.formations.site', [$mandat, $site]) : route('admin.formations.site', $site);

        return redirect($retour)->with('status', 'Suivi mis à jour.');
    }

    /** @param array<string,mixed> $champs
     * @return array<string,mixed> */
    private function saisie(array $champs): array
    {
        $saisie = array_filter($champs, fn ($v) => is_string($v) || $v === null);
        $saisie['rythmes'] = is_array($champs['rythmes'] ?? null) ? array_filter($champs['rythmes'], 'is_string') : [];
        $saisie['seances'] = [];
        foreach (array_slice((array) ($champs['seances'] ?? []), 0, 21) as $ligne) {
            $saisie['seances'][] = array_filter((array) $ligne, 'is_string');
        }

        return $saisie;
    }
}
