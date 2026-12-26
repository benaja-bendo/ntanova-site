<?php

namespace App\Http\Controllers\Ecole;

use App\Actions\Ecoles\ResoudreMandatSite;
use App\Actions\Gouvernance\DesaccordOuvert;
use App\Actions\Pages\FaireConfirmerPage;
use App\Actions\Pages\PresenterSite;
use App\Actions\Pages\PublierBrouillon;
use App\Enums\PermissionEcole;
use App\Enums\Publication;
use App\Http\Controllers\Controller;
use App\Http\Controllers\RubriqueController;
use App\Models\Campus;
use App\Models\CampusPublicationProposal;
use App\Models\CampusSectionProposal;
use App\Models\SchoolMembership;
use App\Support\AdressesEcole;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\HtmlString;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** « Ma page » tant qu'elle n'est pas en ligne : la page entière préparée par NTanova, et la réponse de l'école. */
final class PageProposeeController extends Controller
{
    public function __construct(
        private FaireConfirmerPage $confirmation,
        private PublierBrouillon $publication,
        private PresenterSite $presenter,
        private ResoudreMandatSite $resolution,
    ) {}

    /** Rien si la page est en ligne, ou si NTanova n'a encore rien envoyé à lire : l'écran ordinaire décide. */
    public function voir(Request $request): ?Response
    {
        $acces = $this->acces($request);
        [$site, $page] = $acces ? $this->confirmation->pourEcole($request->user(), $acces[1], $acces[0]) ?? [null, null] : [null, null];
        if ($acces === null || $site === null || $page === null) {
            return null;
        }
        $mandat = $acces[1];
        $changee = in_array($page->status, CampusPublicationProposal::ENVOYEES, true) && $this->confirmation->depassee($page, $site);
        $lisible = in_array($page->status, CampusPublicationProposal::ENVOYEES, true) && ! $changee;

        // Une personne lit sa page avant de répondre : ni le navigateur ni un relais n'en garde la copie.
        return response()->view('ecole.page-proposee', [
            'site' => $site,
            'page' => $page,
            'mandat' => $mandat,
            'changee' => $changee,
            'lue' => $lisible ? $this->publication->lireCommeUneFamille($page, fn (Campus $rendu): HtmlString => new HtmlString(
                view('ecole.apercu.fiche', ['galerie' => collect(), 'couverture' => null, 'estPubliee' => false, 'horsLigne' => true, 'numero' => $site->public_number]
                    + $this->presenter->handle($rendu, []))->render(),
            )) : null,
            'photos' => $lisible ? $this->confirmation->retenues($page)->where('section', 'photos')->values() : collect(),
            'peutRepondre' => $this->confirmation->peutRepondre($request->user(), $page, $site, $mandat),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function repondre(Request $request): RedirectResponse
    {
        $acces = $this->acces($request, horsLigne: false);
        abort_if($acces === null, 404);
        [$siteId, $mandat] = $acces;
        $geste = $this->confirmation->repondre($request->user(), $siteId, (string) $request->route('proposition'), $mandat->id, $request->post());

        $site = Campus::query()->findOrFail($siteId);
        $reponse = CampusPublicationProposal::PAGE_REPONSES[$geste];

        return redirect()->to(AdressesEcole::maPage($site, $mandat))->with('status', $geste === 'confirmer' ? DesaccordOuvert::apresConfirmation($site, $reponse) : $reponse);
    }

    /** Une photo de la page à lire, tant qu'elle attend la réponse ou la mise en ligne. */
    public function photo(Request $request): BinaryFileResponse
    {
        $acces = $this->acces($request);
        [, $page] = $acces ? $this->confirmation->pourEcole($request->user(), $acces[1], $acces[0]) ?? [null, null] : [null, null];
        abort_unless($page !== null && in_array($page->status, CampusPublicationProposal::ENVOYEES, true), 404);
        $photo = $this->confirmation->retenues($page)->where('section', 'photos')->firstWhere('id', (string) $request->route('rubrique'));
        abort_unless($photo instanceof CampusSectionProposal, 404);
        $fichier = $photo->payload['fichier_masque'] ?? $photo->payload['fichier'] ?? [];

        return RubriqueController::servir($fichier['storage_path'] ?? null, $fichier['sha256'] ?? null);
    }

    /** @return array{string, SchoolMembership}|null Le site et l'accès de cette personne ; rien si l'adresse mène à une page en ligne. */
    private function acces(Request $request, bool $horsLigne = true): ?array
    {
        $numero = $request->route('numero');
        if (is_string($numero)) {
            if ($horsLigne && Campus::query()->where('public_number', $numero)->where('publication', Publication::Brouillon)->doesntExist()) {
                return null;
            }
            $souhaite = $request->query('mandat');
            [$site, $mandat] = $this->resolution->pourPermission($request->user(), $numero, PermissionEcole::ProposerSite, is_string($souhaite) ? $souhaite : null, publieUniquement: false);

            return [$site->id, $mandat];
        }
        $mandat = $request->route('mandat') ? SchoolMembership::query()->disponibles($request->user())->find((string) $request->route('mandat')) : null;

        return $mandat ? [(string) $request->route('site'), $mandat] : null;
    }
}
