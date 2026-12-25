<?php

namespace App\Http\Controllers\Ecole;

use App\Actions\Ecoles\ResoudreMandatSite;
use App\Actions\Pages\AccordDePublication;
use App\Actions\Pages\BrouillonDeFrais;
use App\Actions\Pages\ConfirmerFiche;
use App\Actions\Pages\NumeroEnseigne;
use App\Actions\Pages\RetirerAncienneValeur;
use App\Enums\PermissionEcole;
use App\Enums\RoleEcole;
use App\Enums\RubriquePublique;
use App\Http\Controllers\Controller;
use App\Http\Requests\DonnerAccordRequest;
use App\Models\Campus;
use App\Models\PublicationAgreement;
use App\Models\SchoolMembership;
use App\Support\AdressesEcole;
use App\Support\TelephoneCongo;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AccordController extends Controller
{
    public function __construct(private ResoudreMandatSite $resolution, private NumeroEnseigne $enseigne, private BrouillonDeFrais $brouillon) {}

    public function index(Request $request, AccordDePublication $accord, RetirerAncienneValeur $anciennes): View|RedirectResponse
    {
        $rubrique = $this->rubrique($request);
        [$lieu, $choix, $ancienneUrl] = $this->resoudreAccord($request, $rubrique);
        if ($ancienneUrl && $lieu->public_number) {
            return redirect()->to(AdressesEcole::accords($lieu, $rubrique, $choix));
        }

        $historique = PublicationAgreement::query()->where('campus_id', $lieu->id)->where('section', $rubrique)->orderByDesc('edition');
        $enLigne = $accord->enLigne($lieu, $rubrique);
        // Un accord refusé se rouvre avec ce que l'école avait écrit.
        $refuse = $request->query('reprendre');
        $reprise = is_string($refuse) && Str::isUuid($refuse) ? (clone $historique)->where('status', 'refuse')->find($refuse) : null;
        $reprise = $reprise?->intact() ? $reprise : null;

        $ancienne = $this->ancienne($lieu, $rubrique, $anciennes);

        return view('ecole.accord', ['mandat' => $choix, 'site' => $lieu, 'rubrique' => $rubrique, 'preuve' => $accord->preuve($lieu, $choix, $rubrique),
            'reprise' => $reprise, ...($rubrique === RubriquePublique::Frais ? $this->prix($request, $lieu, $reprise, $enLigne, $ancienne !== null, (clone $historique)->exists()) : ['seul' => false]),
            'aConfirmer' => (clone $historique)->aConfirmer()->get()->filter(fn (PublicationAgreement $item): bool => $item->attendEcole())->values(),
            'attente' => (clone $historique)->whereIn('status', PublicationAgreement::EN_ATTENTE)->exists(),
            'ancienne' => $ancienne,
            // Un ancien numéro ne part que par le retrait urgent, ouvert à qui tient la page.
            'retraitUrgent' => Campus::query()->publiques()->visiblesPar($request->user(), $choix, PermissionEcole::ProposerSite)->whereKey($lieu->id)->exists()
                ? AdressesEcole::avec(AdressesEcole::maPage($lieu, $choix), ['retrait' => 'telephone']).'#titre-retrait-urgent' : null,
            // Un accord à confirmer se retire déjà dans « À confirmer ».
            'enLigne' => $enLigne?->attendEcole() ? null : $enLigne,
            'enseigne' => $rubrique === RubriquePublique::Telephone ? $this->enseigne->public($lieu) : null,
            'historique' => $historique->paginate(10)]);
    }

    /**
     * Où en est la préparation des prix : ce qui a été écrit, sinon le refus repris, sinon ce que la page montre.
     *
     * @return array{tarifs:list<array<string,mixed>>,change:bool,ouvert:int|null,copie:int|null,seul:bool,choix:array<string,string>,cycles:list<string>}
     */
    private function prix(Request $request, Campus $lieu, ?PublicationAgreement $reprise, ?PublicationAgreement $enLigne, bool $ancienne, bool $historique): array
    {
        $prepares = is_array($request->old('tarifs')) && ! $request->old('prix') && ! $request->old('geste') ? BrouillonDeFrais::propres($request->old('tarifs')) : $this->brouillon->lire($lieu);
        $tarifs = $prepares ?? $reprise->payload['tarifs'] ?? $enLigne->payload['tarifs'] ?? $this->brouillon->anciens($lieu);
        $rang = fn (string $champ): ?int => ($n = $request->integer($champ)) >= 1 && $n <= count($tarifs) ? $n - 1 : null;
        $ouvert = $tarifs === [] || ($request->query('prix') === 'nouveau' && count($tarifs) < BrouillonDeFrais::MAXIMUM) ? count($tarifs) : $rang('prix');
        $copie = $ouvert === null && ($n = $rang('copier')) !== null && BrouillonDeFrais::phrase($tarifs[$n]) !== null ? $n : null;

        return ['tarifs' => $tarifs, 'change' => $prepares !== null || $reprise !== null, 'ouvert' => $ouvert, 'copie' => $copie, 'seul' => $copie !== null || ($ouvert !== null && ($request->query('prix') !== null || ($enLigne === null && ! $ancienne && ! $historique))),
            'choix' => $this->brouillon->choix($lieu), 'cycles' => $this->brouillon->cycles($lieu)];
    }

    /** Un prix gardé, copié ou ôté dans la préparation : rien ne part à NTanova, rien ne change sur la page. */
    public function preparer(Request $request): RedirectResponse
    {
        [$lieu, $choix] = $this->resoudreAccord($request, RubriquePublique::Frais);
        $suite = redirect()->to(AdressesEcole::accords($lieu, RubriquePublique::Frais, $choix));
        if ($request->input('geste') === 'abandonner') {
            $this->brouillon->oublier($lieu);

            return $suite->with('status', 'C’est abandonné. Votre page n’a pas changé.');
        }
        $tarifs = BrouillonDeFrais::propres($request->input('tarifs'));
        $rang = $request->filled('oter') ? $request->integer('oter') : $request->integer('rang');
        $statut = null;
        if ($request->filled('oter')) {
            unset($tarifs[$rang]);
            $statut = 'Ce prix est ôté de votre liste. Votre page n’a pas encore changé.';
            if ($tarifs === []) {
                $this->brouillon->oublier($lieu);

                return $suite->with('status', 'Votre liste est vide. Votre page n’a pas changé.');
            }
        } elseif ($request->input('geste') === 'copier') {
            abort_unless(isset($tarifs[$rang]), 404);
            $autres = $request->input('autres_classes');
            array_push($tarifs, ...$this->brouillon->copier($tarifs[$rang], (array) $request->input('classes'), is_string($autres) ? $autres : null, $lieu));
        } else {
            $tarifs[min($rang, count($tarifs))] = $this->brouillon->ligne((array) $request->input('prix'), $lieu);
        }
        if (count($tarifs) > BrouillonDeFrais::MAXIMUM) {
            throw ValidationException::withMessages(['classes' => 'Une page montre '.BrouillonDeFrais::MAXIMUM.' prix au plus. Choisissez moins de classes.']);
        }
        $this->brouillon->garder($lieu, array_values($tarifs));

        return $statut ? $suite->with('status', $statut) : $suite;
    }

    /**
     * Le prix ou le numéro repris de l'ancien site que la page montre aujourd'hui. Un numéro déjà masqué en urgence n'y est plus.
     *
     * @return array{lignes:list<string>,dates:list<string>,preuve:string,enseigne:string|null}|null
     */
    private function ancienne(Campus $lieu, RubriquePublique $rubrique, RetirerAncienneValeur $anciennes): ?array
    {
        $ancienne = $anciennes->lire($lieu, $rubrique);

        return $ancienne !== null && $rubrique === RubriquePublique::Telephone && $this->enseigne->masque($lieu, $ancienne['lignes'][0]) ? null : $ancienne;
    }

    public function donner(DonnerAccordRequest $request, AccordDePublication $accord): RedirectResponse
    {
        $rubrique = $this->rubrique($request);
        [$lieu, $choix] = $this->resoudreAccord($request, $rubrique);
        $accord->donner($request->user(), $choix->id, $lieu->id, $rubrique, $request->validated());
        if ($rubrique === RubriquePublique::Frais) {
            $this->brouillon->oublier($lieu);
        }

        return redirect()->to(AdressesEcole::accords($lieu, $rubrique, $choix))
            ->with('status', 'C’est envoyé. NTanova vérifie, puis met votre page à jour.');
    }

    /** L'école fait sien un accord que NTanova avait noté pour elle. */
    public function confirmer(Request $request, AccordDePublication $accord): RedirectResponse
    {
        $rubrique = $this->rubrique($request);
        $id = (string) $request->route('id');
        [$lieu, $choix] = $this->resoudreAccord($request, $rubrique);
        $request->validate(['revision' => 'required|integer|min:1']);
        $item = $accord->confirmer($request->user(), $choix->id, $lieu->id, $rubrique, $id, $request->integer('revision'));

        return redirect()->to(AdressesEcole::accords($lieu, $rubrique, $choix))
            ->with('status', $item->published_at ? 'Accord confirmé. Cette information reste sur votre page.' : 'Accord confirmé. NTanova va publier cette information.');
    }

    public function retirer(Request $request, AccordDePublication $accord, RetirerAncienneValeur $anciennes): RedirectResponse
    {
        $rubrique = $this->rubrique($request);
        $id = (string) $request->route('id');
        [$lieu, $choix] = $this->resoudreAccord($request, $rubrique);
        $request->validate(['revision' => 'required|integer|min:1', 'retrait' => 'accepted']);
        $enLigne = $accord->enLigne($lieu, $rubrique);
        $retire = $accord->retirer($request->user(), $choix->id, $lieu->id, $rubrique, $id, $request->integer('revision'));
        $enseigne = $rubrique === RubriquePublique::Telephone ? $this->enseigne->public($lieu) : null;

        return redirect()->to(AdressesEcole::accords($lieu, $rubrique, $choix))->with('status', match (true) {
            ! $retire => $this->dejaRetire($rubrique, $id, $enseigne, $anciennes),
            $enLigne?->id !== $id => 'Version retirée. Elle n’était pas en ligne : rien n’a quitté votre page.',
            $enseigne !== null && TelephoneCongo::memesNumeros($enseigne, $enLigne->payload['numero']) => 'Accord retiré. Ce numéro reste sur votre page, comme numéro de l’enseigne. Pour l’ôter aussi, demandez son retrait urgent depuis « Ma page ».',
            $enseigne !== null => 'Retiré. Ce numéro n’est plus sur votre page, qui reste en ligne. Elle montre maintenant le numéro de l’enseigne : '.$rubrique->affichage('+'.$enseigne).'.',
            default => $this->parti($rubrique, count($enLigne->lignes())),
        });
    }

    /** Un deuxième appui redit ce qui est vrai de la page, sans laisser croire que ce geste vient d'agir. */
    private function dejaRetire(RubriquePublique $rubrique, string $id, ?string $enseigne, RetirerAncienneValeur $anciennes): string
    {
        $item = PublicationAgreement::query()->findOrFail($id);

        return $item->published_at === null || ($enseigne !== null && TelephoneCongo::memesNumeros($enseigne, $item->payload['numero']))
            ? 'C’est déjà retiré. Rien d’autre n’a changé.' : $anciennes->dejaFait($rubrique, count($item->lignes()));
    }

    /** La même réponse, que le prix vienne d'un accord donné ici ou de l'ancien site. */
    private function parti(RubriquePublique $rubrique, int $nombre): string
    {
        return 'Retiré. '.match (true) {
            $rubrique === RubriquePublique::Telephone => 'Ce numéro n’est plus',
            $nombre > 1 => 'Ces prix ne sont plus',
            default => 'Ce prix n’est plus',
        }.' sur votre page. La page, elle, reste en ligne.';
    }

    /** Un prix repris de l'ancien site n'a pas d'accord à retirer : l'école l'ôte directement. */
    public function retirerAncienPrix(Request $request, RetirerAncienneValeur $anciennes): RedirectResponse
    {
        [$lieu, $choix] = $this->resoudreAccord($request, RubriquePublique::Frais);
        $champs = $request->validate(['ancienne' => 'required|string|size:64', 'retrait' => 'accepted']);
        $retrait = $anciennes->parEcole($request->user(), $choix->id, $lieu->id, $champs['ancienne']);

        return redirect()->to(AdressesEcole::accords($lieu, RubriquePublique::Frais, $choix))->with('status', $retrait['deja']
            ? $anciennes->dejaFait(RubriquePublique::Frais, count($retrait['lignes']))
            : $this->parti(RubriquePublique::Frais, count($retrait['lignes'])));
    }

    private function rubrique(Request $request): RubriquePublique
    {
        $valeur = $request->route('rubrique');
        if ($valeur instanceof RubriquePublique) {
            return $valeur;
        }
        $rubrique = is_string($valeur) ? RubriquePublique::tryFrom($valeur) : null;
        abort_if($rubrique === null, 404);

        return $rubrique;
    }

    public function fiche(Request $request, ConfirmerFiche $confirmation): View|RedirectResponse
    {
        [$lieu, $direction, $ancienneUrl] = $this->resoudreConfirmation($request);
        if ($request->isMethod('post')) {
            $champs = $request->validate(['confirmation' => 'accepted', 'preuve' => 'required|string|size:64']);
            $confirmation->handle($request->user(), $direction->id, $lieu->id, $champs['preuve']);

            return redirect()->to(AdressesEcole::confirmer($lieu, $direction))
                ->with('status', 'La direction a confirmé cette version de la page.');
        }

        if ($ancienneUrl && $lieu->public_number) {
            return redirect()->to(AdressesEcole::confirmer($lieu, $direction));
        }

        return view('ecole.confirmation', ['mandat' => $direction, 'site' => $lieu, 'affiche' => $confirmation->affiche($lieu), 'empreinte' => $confirmation->empreinte($lieu), ...$confirmation->presentation($lieu)]);
    }

    /** @return array{0:Campus,1:SchoolMembership,2:bool} */
    private function resoudreAccord(Request $request, RubriquePublique $rubrique): array
    {
        $numero = $request->route('numero');
        if (is_string($numero)) {
            $mandatSouhaite = $request->query('mandat');
            [$lieu, $choix] = $this->resolution->pourPermission(
                $request->user(),
                $numero,
                $rubrique->permission(),
                is_string($mandatSouhaite) ? $mandatSouhaite : null,
                false,
            );

            return [$lieu, $choix, false];
        }

        $choix = SchoolMembership::query()->disponibles($request->user())->findOrFail((string) $request->route('mandat'));
        $lieu = Campus::query()->visiblesPar($request->user(), $choix, $rubrique->permission())->findOrFail((string) $request->route('site'));

        return [$lieu, $choix, true];
    }

    /** @return array{0:Campus,1:SchoolMembership,2:bool} */
    private function resoudreConfirmation(Request $request): array
    {
        $numero = $request->route('numero');
        if (is_string($numero)) {
            $mandatSouhaite = $request->query('mandat');
            [$lieu, $direction] = $this->resolution->pourDirection(
                $request->user(),
                $numero,
                is_string($mandatSouhaite) ? $mandatSouhaite : null,
            );

            return [$lieu, $direction, false];
        }

        $lieu = Campus::query()->ouvert()->publiques()->findOrFail((string) $request->route('site'));
        $direction = SchoolMembership::query()->disponibles($request->user())->where('role', RoleEcole::Directeur)
            ->covering($lieu)->findOrFail((string) $request->route('mandat'));

        return [$lieu, $direction, true];
    }
}
