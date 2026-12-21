<?php

namespace App\Http\Controllers;

use App\Actions\Rubriques\ContenuRubrique;
use App\Actions\Rubriques\ProposerRubrique;
use App\Actions\Rubriques\SuivreRubrique;
use App\Enums\PermissionEcole;
use App\Models\Campus;
use App\Models\CampusSectionProposal;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class RubriqueController extends Controller
{
    public function __construct(private ProposerRubrique $proposer) {}

    public function site(Request $request): View
    {
        $rubrique = (string) $request->route('rubrique');
        $acteur = $request->user();
        [$site, $mandat] = $this->proposer->site($acteur, (string) $request->route('site'), $request->route('mandat') ? (string) $request->route('mandat') : null);
        $site->loadMissing([
            'cycles' => fn ($q) => $q->actifs()->orderBy('cycle'),
            'programs' => fn ($q) => $q->actifs()->orderBy('title'),
            'media' => fn ($q) => $q->actifs()->orderBy('sort_order')->orderBy('id'),
            'institution.media' => fn ($q) => $q->actifs()->orderBy('id'),
        ]);

        $propositions = CampusSectionProposal::query()->where('campus_id', $site->id)
            ->where('section', $rubrique)
            ->when($mandat, fn ($q) => $q->whereNotNull('membership_id'))
            ->orderByDesc('updated_at')->orderByDesc('id')->paginate(10, ['*'], 'suivi');

        $peutLogo = $mandat === null
            || Campus::query()->visiblesPar($acteur, $mandat, PermissionEcole::ProposerCommun)->whereKey($site->id)->exists();

        $mediasMasques = CampusSectionProposal::query()->aSuivre()
            ->where('campus_id', $site->id)->where('section', 'photos')->where('urgent', true)
            ->pluck('target_key')->all();

        return view('rubriques.site', compact('site', 'mandat', 'rubrique', 'propositions', 'peutLogo', 'mediasMasques') + [
            'relecture' => ! $mandat,
            'decision' => ! $mandat && $acteur->peutEnInterne('decider'),
            'publication' => ! $mandat && $acteur->peutEnInterne('publier'),
            'jour' => ContenuRubrique::jour(),
        ]);
    }

    public function enregistrer(Request $request): RedirectResponse
    {
        $rubrique = (string) $request->route('rubrique');
        $siteId = (string) $request->route('site');
        $mandatId = $request->route('mandat') ? (string) $request->route('mandat') : null;
        $retour = $this->retour($siteId, $mandatId, $rubrique);
        try {
            $this->proposer->enregistrer(
                $request->user(),
                $siteId,
                $rubrique,
                $mandatId,
                $request->post(),
                $request->file('fichier'),
            );
        } catch (ValidationException $erreur) {
            return redirect($retour)->withInput($request->except('fichier'))->withErrors($erreur->validator);
        }

        return redirect($retour)->with('status', 'Proposition envoyée en relecture. La page publique reste inchangée avant validation.');
    }

    public function retirer(Request $request): RedirectResponse
    {
        $rubrique = (string) $request->route('rubrique');
        $siteId = (string) $request->route('site');
        $mandatId = $request->route('mandat') ? (string) $request->route('mandat') : null;
        $retour = $this->retour($siteId, $mandatId, $rubrique);
        $cible = $request->validate(['cible' => 'required|string|max:120'])['cible'];
        $this->proposer->retirer($request->user(), $siteId, $rubrique, $cible, $mandatId);

        return redirect($retour)->with('status', 'Demande de retrait envoyée en relecture.');
    }

    public function agir(Request $request, SuivreRubrique $suivi): RedirectResponse
    {
        $siteId = (string) $request->route('site');
        $mandatId = $request->route('mandat') ? (string) $request->route('mandat') : null;
        $propositionId = (string) $request->route('proposition');
        try {
            $suivi->agir($request->user(), $siteId, $propositionId, $mandatId, $request->post());
        } catch (ValidationException $erreur) {
            return back()->withErrors($erreur->validator);
        }

        if ($mandatId === null && $request->post('retour') === 'index') {
            return to_route('admin.rubriques.index')->with('status', 'Suivi mis à jour.');
        }

        $rubrique = CampusSectionProposal::query()->whereKey($propositionId)->value('section');

        return redirect($this->retour($siteId, $mandatId, is_string($rubrique) ? $rubrique : 'photos'))->with('status', 'Suivi mis à jour.');
    }

    public function apercu(Request $request): BinaryFileResponse
    {
        $acteur = $request->user();
        $siteId = (string) $request->route('site');
        $mandatId = $request->route('mandat') ? (string) $request->route('mandat') : null;
        if ($mandatId === null) {
            abort_unless($acteur->peutEnInterne('relire') || $acteur->peutEnInterne('publier'), 403);
            $site = Campus::query()->publiques()->ouvert()->findOrFail($siteId);
            $mandat = null;
        } else {
            [$site, $mandat] = $this->proposer->site($acteur, $siteId, $mandatId);
        }

        $item = CampusSectionProposal::query()
            ->where('campus_id', $site->id)
            ->where('section', 'photos')
            ->where('operation', 'enregistrer')
            ->when($mandat, fn ($q) => $q->whereNotNull('membership_id'))
            ->findOrFail((string) $request->route('proposition'));

        $fichier = $item->payload['fichier'] ?? null;
        $cle = is_array($fichier) ? ($fichier['thumb_path'] ?? $fichier['storage_path'] ?? null) : null;
        $empreinte = is_array($fichier) ? ($fichier['thumb_sha256'] ?? $fichier['sha256'] ?? null) : null;
        $disque = Storage::disk('local');
        abort_unless(
            is_string($cle) && is_string($empreinte) && str_starts_with($cle, 'media/propositions/') && $disque->exists($cle),
            404,
        );
        $chemin = $disque->path($cle);
        abort_unless(hash_equals($empreinte, hash_file('sha256', $chemin)) && mime_content_type($chemin) === 'image/webp', 404);

        return response()->file($chemin, ['Content-Type' => 'image/webp', 'Cache-Control' => 'private, no-store']);
    }

    private function retour(string $siteId, ?string $mandatId, string $rubrique): string
    {
        return $mandatId
            ? route('ecole.rubriques.site', [$mandatId, $siteId, $rubrique])
            : route('admin.rubriques.site', [$siteId, $rubrique]);
    }
}
