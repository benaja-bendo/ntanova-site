<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Pages\ConstaterPublicationBrouillon;
use App\Actions\Pages\PublierBrouillon;
use App\Console\Commands\ConstaterPublications;
use App\Http\Controllers\Controller;
use App\Models\Campus;
use App\Models\CampusPublicationProposal;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class PublicationBrouillonController extends Controller
{
    public function __construct(private PublierBrouillon $action) {}

    public function voir(Request $request, string $site): View
    {
        $campus = Campus::query()->active()->with('institution')->findOrFail($site);
        $diagnostic = $this->action->diagnostiquer($campus);
        $propositions = CampusPublicationProposal::query()
            ->where('campus_id', $campus->id)
            ->orderByDesc('created_at')
            ->limit(10)
            ->get();

        return view('admin.publication-brouillon', [
            'site' => $campus,
            'diagnostic' => $diagnostic,
            'propositions' => $propositions,
            'peutPublierFondateur' => $request->user()->peutEnInterne('publier_sans_compte'),
            'peutDeciderEtPublier' => $request->user()->peutEnInterne('decider') && $request->user()->peutEnInterne('publier'),
        ]);
    }

    public function preparer(Request $request, string $site): RedirectResponse
    {
        try {
            $proposition = $this->action->preparer($request->user(), $site, $request->post());
        } catch (ValidationException $erreur) {
            return back()->withInput()->withErrors($erreur->validator);
        }

        return to_route('admin.catalogue.publier.voir', $site)
            ->with('status', 'Version candidate enregistrée (geste 1/2). Rien n’est encore public tant que le second geste n’est pas confirmé (révision '.$proposition->revision.').');
    }

    public function decider(Request $request, string $site, string $proposition): RedirectResponse
    {
        $champs = $request->validate([
            'revision' => ['required', 'integer', 'min:1'],
            'confirmer' => ['accepted'],
            'mode_fondateur' => ['nullable', 'boolean'],
        ], [
            'confirmer.accepted' => 'Confirmez explicitement la décision de publier cette version exacte.',
        ]);

        try {
            $publie = $this->action->deciderEtPublier(
                $request->user(),
                $proposition,
                (int) $champs['revision'],
                (bool) ($champs['mode_fondateur'] ?? false),
            );
        } catch (ValidationException $erreur) {
            return to_route('admin.catalogue.publier.voir', $site)->withErrors($erreur->validator);
        }

        return to_route('admin.catalogue.index')
            ->with('status', 'Première publication effectuée (nº '.$publie->public_number.'). Le constat sur la page anonyme reste distinct.');
    }

    public function constater(Request $request, string $site, string $proposition, ConstaterPublicationBrouillon $constater): RedirectResponse
    {
        $acteur = $request->user();
        abort_unless($acteur->peutEnInterne('relire') || $acteur->peutEnInterne('publier'), 403);

        $item = CampusPublicationProposal::query()
            ->where('campus_id', $site)
            ->findOrFail($proposition);

        $origine = rtrim((string) config('app.url'), '/');
        if (! ConstaterPublications::origineAutorisee($origine)) {
            return back()->withErrors([
                'constat' => 'Le constat immédiat depuis l’interface est limité aux origines locales ou de recette autorisées.',
            ]);
        }

        $ok = $constater->handle($item, $origine);

        return back()->with(
            'status',
            $ok
                ? 'Constat public confirmé : la fiche anonyme sert bien la version publiée.'
                : 'Le constat public a échoué : '.($item->fresh()->last_check_error ?? 'vérifiez la page anonyme et réessayez.')
        );
    }
}
