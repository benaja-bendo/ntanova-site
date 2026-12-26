<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Pilotage\LireHistorique;
use App\Http\Controllers\Controller;
use App\Models\Campus;
use App\Models\CampusPublicationProposal;
use App\Models\CampusSectionProposal;
use App\Models\PageProposal;
use App\Models\ProgramProposal;
use App\Models\PublicationAgreement;
use App\Models\User;
use App\Support\Acces\RechercheGardee;
use App\Support\Demandes\MotsDEtat;
use App\Support\Demandes\Place;
use App\Support\SitePublic;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

final class HistoriqueController extends Controller
{
    private const REGLES = [
        'site' => 'nullable|uuid', 'ecole' => 'nullable|string|max:120', 'circuit' => 'nullable|in:rubriques,formations,horaires,accords,premiere', 'statut' => 'nullable|string|max:30',
        'urgent' => 'nullable|boolean', 'origine' => 'nullable|in:ecole,ntanova', 'depuis' => 'nullable|date_format:Y-m-d', 'jusqua' => 'nullable|date_format:Y-m-d',
    ];

    private RechercheGardee $recherches;

    public function __construct(private readonly SitePublic $public)
    {
        $this->recherches = new RechercheGardee('historique');
    }

    /** Le nom cherché part dans le corps de l'envoi, puis reste dans la session : l'adresse de la page n'en porte rien. */
    public function chercher(Request $request): RedirectResponse
    {
        $this->autoriser($request);
        $champs = $request->validate(['jusqua' => 'nullable|date_format:Y-m-d'.($request->filled('depuis') ? '|after_or_equal:depuis' : ''), 'personne' => 'nullable|string|max:120'] + self::REGLES,
            ['jusqua.after_or_equal' => 'La fin est avant le début. Change une des deux dates.']);
        $liste = $request->user()->voitContactsPrives() ? $this->recherches->garder($request, $champs['personne'] ?? null) : null;

        return redirect()->to(Place::garder(route('admin.historique', array_filter([...Arr::except($champs, 'personne'), 'liste' => $liste], filled(...)))));
    }

    public function index(Request $request, LireHistorique $historique): View
    {
        $acteur = $this->autoriser($request);
        $champs = $request->validate(self::REGLES);
        $etats = $this->etats();
        $statut = LireHistorique::statut($champs['statut'] ?? '');
        $peutChercherPersonne = $acteur->voitContactsPrives();
        $filtres = [
            'site' => $champs['site'] ?? '', 'ecole' => Str::squish($champs['ecole'] ?? ''),
            'personne' => $peutChercherPersonne ? $this->recherches->lire($request, $request->query('liste')) : '',
            'circuit' => $champs['circuit'] ?? '', 'statut' => isset($etats[$statut]) ? $statut : '', 'urgent' => (bool) ($champs['urgent'] ?? false),
            'origine' => $champs['origine'] ?? '', 'depuis' => $champs['depuis'] ?? '', 'jusqua' => $champs['jusqua'] ?? '',
        ];

        // Lus une fois : la liste demande la même chose à chaque ligne.
        $peut = array_filter(['relire' => $acteur->peutEnInterne('relire'), 'decider' => $acteur->peutEnInterne('decider'), 'publier' => $acteur->peutEnInterne('publier')]);

        return view('admin.historique', [
            'lignes' => $historique->handle($filtres, $acteur)->withQueryString()
                ->through(fn (array $ligne): array => $ligne + ['ouvrir' => $this->ouvrir($ligne['demande'], $ligne['site'], $peut), 'verifier' => $this->verifier($ligne['demande'], $ligne['site'])]),
            'filtres' => $filtres, 'etats' => $etats, 'peutChercherPersonne' => $peutChercherPersonne,
            'dossier' => isset($peut['decider']), 'siteFiltre' => $filtres['site'] === '' ? null : Campus::query()->with('institution:id,name')->find($filtres['site']),
        ]);
    }

    private function autoriser(Request $request): User
    {
        $acteur = $request->user();
        abort_unless($acteur->peutEnInterne('relire') || $acteur->peutEnInterne('publier'), 403);

        return $acteur;
    }

    /** @return array<string, string> Mêmes mots que sur les demandes ; seuls les cas de contrôle de la page n'existent qu'ici. */
    private function etats(): array
    {
        $mots = ['a_verifier' => 'À vérifier (tous les cas)', 'diffusee' => 'À vérifier, contrôle prévu', 'echec' => 'À vérifier, pas encore visible', 'constatee' => 'En ligne ou retrait vérifié'];
        foreach (['preparee', 'contactee', 'recue', 'envoyee', 'precision', 'acceptee', 'a_confirmer', 'confirmee', 'sans_reponse', 'refusee', 'retiree', 'ancienne_retiree', 'remplacee'] as $etat) {
            $mots[$etat] = MotsDEtat::mot($etat, false);
        }

        return ['retiree' => 'Demande ou accord retiré'] + $mots;
    }

    /**
     * L'écran où ce changement se corrige, quand cette personne peut l'ouvrir.
     *
     * @param  array<string, bool>  $peut
     */
    private function ouvrir(?object $item, ?Campus $site, array $peut): ?string
    {
        $relire = isset($peut['relire']);
        $publier = isset($peut['publier']);

        return $site === null ? null : match (true) {
            $item instanceof CampusSectionProposal => $relire && array_key_exists($item->section, CampusSectionProposal::RUBRIQUES) ? route('admin.rubriques.site', [$site, $item->section]) : null,
            $item instanceof ProgramProposal => $relire ? route('admin.formations.site', $site) : null,
            $item instanceof PageProposal => $publier && ! in_array($item->status, PageProposal::EN_COURS, true) ? route('admin.publication.index') : ($relire ? route('admin.relecture') : null),
            $item instanceof PublicationAgreement => match (true) {
                $publier => route('admin.accords.site', [$site, $item->section]),
                ! $item->note() && isset($peut['decider']) => route('admin.accords'),
                default => null,
            },
            $item instanceof CampusPublicationProposal => $relire ? route('admin.catalogue.publier.voir', $site) : null,
            default => null,
        };
    }

    private function verifier(?object $item, ?Campus $site): ?string
    {
        return $item instanceof CampusPublicationProposal && $site !== null && $item->attendControle() && $this->public->origine() !== null
            ? route('admin.catalogue.publier.constater', [$site, $item]) : null;
    }
}
