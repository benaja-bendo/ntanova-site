<?php

namespace App\Support\Navigation;

use App\Enums\PermissionEcole;
use App\Enums\Publication;
use App\Enums\RoleEcole;
use App\Models\Campus;
use App\Models\CampusPublicationProposal;
use App\Models\SchoolEnquiry;
use App\Models\SchoolMembership;
use App\Models\User;
use App\Support\AdressesEcole;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Le menu de la fonction ouverte : jamais celui d'une autre école, ni d'une autre fonction de la même personne. */
final class MenuEcole
{
    private const MA_PAGE = ['ecole.page.hub', 'ecole.page.lieux', 'ecole.page.proposee.*', 'ecole.page.rubrique', 'ecole.page.rubrique.*', 'ecole.page.formations', 'ecole.page.formations.*', 'ecole.page.apercu', 'ecole.page.historique',
        'ecole.page.accords.*', 'ecole.page.confirmer', 'ecole.ma-page', 'ecole.ma-page.*', 'ecole.rubriques.*', 'ecole.formations.*', 'accords.*', 'horaires.*'];

    private const EQUIPE = ['ecole.page.equipe.*', 'equipe.*', 'ecole.page.fonctions.*', 'fonctions.*', 'ecole.page.invitations.*', 'ecole.invitations.*'];

    private const PLUS = ['ecole.page.plus', 'ecole.plus', 'ecole.page.difficultes.*', 'aide.direction.*', 'scolarite.*', 'archives.*', 'enseignement.*'];

    /** @return list<Entree> */
    public static function entrees(Request $request, User $compte, SchoolMembership $mandat): array
    {
        $site = self::siteDeLaPage($request, $compte, $mandat);
        $adresses = AdressesEcole::menu($mandat, $site);
        $lignes = [['accueil', 'Accueil', $adresses['espace'], 'accueil', ['ecole.page.espace', 'ecole.espace']]];
        if ($site !== null) {
            $lignes[] = ['page', 'Page publique', self::aChoisir($request, $compte, $mandat) ? AdressesEcole::lieux($mandat, $site) : $adresses['page'], 'ecole', self::MA_PAGE];
        } elseif ($proposee = Campus::query()->visiblesPar($compte, $mandat, PermissionEcole::ProposerSite)->where('publication', Publication::Brouillon)
            ->whereIn('id', CampusPublicationProposal::query()->pourEcole()->select('campus_id'))->orderBy('label')->orderBy('id')->first()) {
            // Pas encore en ligne, mais déjà préparée : l'école la lit et répond au même endroit qu'ensuite.
            $lignes[] = ['page', 'Page publique', AdressesEcole::maPage($proposee, $mandat), 'ecole', self::MA_PAGE];
        } elseif ($brouillon = Campus::query()->visiblesPar($compte, $mandat)->orderBy('label')->orderBy('id')->first()) {
            // Une école sans page en ligne, ou une fonction qui la lit sans la changer : ses horaires et leur suivi.
            $lignes[] = ['page', 'Horaires', route('horaires.fiche', [$mandat, $brouillon]), 'horloge', self::MA_PAGE];
        }
        if ($mandat->estIntervention() || SchoolMembership::query()->autorise($compte, PermissionEcole::RepondreQuestions, $mandat)->exists()) {
            $lignes[] = ['questions', 'Questions', $adresses['questions'], 'message', ['ecole.page.questions.*', 'ecole.dialogue.*']];
        }
        if ($mandat->estIntervention() || $mandat->role === RoleEcole::Directeur) {
            $lignes[] = ['equipe', 'Équipe', $adresses['equipe'], 'equipe', self::EQUIPE];
        }
        $lignes[] = ['plus', 'Plus', $adresses['plus'], 'menu', self::PLUS];

        $nouveaux = in_array('questions', array_column($lignes, 0), true)
            ? SchoolEnquiry::query()->pourDirection($mandat)->nonLusPourEcole()->count(DB::raw('distinct (user_id, campus_id)')) : 0;

        return array_map(fn (array $l): Entree => new Entree($l[0], $l[1], $l[2], $l[3], Cadre::courant($request, $l[2], $request->routeIs($l[4])),
            nouveaux: $l[0] === 'questions' ? $nouveaux : 0), $lignes);
    }

    /** La page en ligne que cette fonction peut changer : celle qu'on regarde, sinon la première. */
    public static function siteDeLaPage(Request $request, User $compte, SchoolMembership $mandat): ?Campus
    {
        $sites = self::lieux($compte, $mandat);

        return $sites->firstWhere('public_number', (int) $request->route('numero')) ?? $sites->firstWhere('id', self::lieuDansLAdresse($request)) ?? $sites->first();
    }

    /** Plusieurs lieux et aucun d'ouvert : « Ma page » demande lequel au lieu de le choisir en silence. */
    private static function aChoisir(Request $request, User $compte, SchoolMembership $mandat): bool
    {
        return (! $request->routeIs(self::MA_PAGE) || $request->routeIs('ecole.page.lieux')) && self::lieux($compte, $mandat)->count() > 1;
    }

    private static function lieuDansLAdresse(Request $request): mixed
    {
        $lieu = $request->route('site');

        return $lieu instanceof Campus ? $lieu->id : $lieu;
    }

    /** @return Collection<int, Campus> */
    private static function lieux(User $compte, SchoolMembership $mandat): Collection
    {
        return Campus::query()->visiblesPar($compte, $mandat, PermissionEcole::ProposerSite)
            ->where(fn ($q) => $q->where('publication', Publication::Publiee)->whereNotNull('public_number')
                ->orWhere(fn ($b) => $b->where('publication', Publication::Brouillon)->whereNotNull('public_number')))
            ->orderBy('public_number')->get();
    }
}
