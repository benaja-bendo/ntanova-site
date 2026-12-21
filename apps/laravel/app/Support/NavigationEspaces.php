<?php

namespace App\Support;

use App\Models\Institution;
use App\Models\SchoolMembership;
use App\Models\SchoolOwnership;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Construit la navigation du bandeau et du menu mobile pour le layout connecté.
 * Les trois piliers publics restent toujours présents et dans le même ordre ;
 * les espaces actifs du compte s'y ajoutent de manière stable entre Mon compte et l'espace.
 */
final class NavigationEspaces
{
    /**
     * @return array{
     *     navigation: list<array{url: string, libelle: string, courant: ?string}>,
     *     estAdmin: bool,
     *     estEcole: bool,
     *     estRelais: bool,
     *     compteCourant: ?string,
     *     afficherDeconnexion: bool,
     *     actionDeconnexion: ?string,
     *     horsHotePublic: bool,
     *     afficherPays: bool,
     *     etendu: bool,
     *     accueil: string,
     *     siteRacine: string,
     * }
     */
    public static function pour(Request $request, ?Institution $ecole = null, bool $public = false): array
    {
        $hote = $request->getHost();
        $hotes = config('espaces.hotes');
        $hotesActifs = is_array($hotes) && $hotes !== [] ? $hotes : null;

        $estAdmin = $request->routeIs('admin', 'admin.*', 'aide.assistance.*', 'aide.acces.*');
        $estEcole = $ecole !== null
            || ($hotesActifs !== null && ($hotesActifs['ecole'] ?? null) === $hote)
            || $request->routeIs('ecole.*', 'equipe.*', 'fonctions.*', 'accords.*', 'horaires.*', 'aide.direction.*', 'promoteur.*');
        $estRelais = ($hotesActifs !== null && ($hotesActifs['relais'] ?? null) === $hote)
            || $request->routeIs('relais', 'relais.*');

        $accueil = route('accueil');
        $siteRacine = rtrim($accueil, '/');

        $navigation = [
            ['url' => $siteRacine.'/ecoles/', 'libelle' => 'Écoles et formations', 'courant' => null],
            ['url' => $siteRacine.'/orienter/', 'libelle' => 'S’orienter', 'courant' => null],
            ['url' => $siteRacine.'/pour-les-ecoles/', 'libelle' => 'Pour les écoles', 'courant' => null],
        ];

        $compte = $request->user();
        if ($compte instanceof User && $compte->hasVerifiedEmail()) {
            $urlEcole = self::urlEspaceEcole($request, $compte, $ecole, $estEcole, $hotesActifs);
            if ($urlEcole !== null) {
                $navigation[] = [
                    'url' => $urlEcole,
                    'libelle' => 'Espace école',
                    'courant' => $estEcole
                        ? ($request->routeIs('ecole.page.espace', 'ecole.espace', 'ecole.entree', 'ecole.choisir', 'promoteur.voir') ? 'page' : 'true')
                        : null,
                ];
            }

            if ($estAdmin || $compte->peutEnInterne('entrer')) {
                $navigation[] = [
                    'url' => route('admin'),
                    'libelle' => 'Administration',
                    'courant' => $estAdmin ? ($request->routeIs('admin') ? 'page' : 'true') : null,
                ];
            }

            if ($estRelais || $compte->estRelais()) {
                $navigation[] = [
                    'url' => route('relais'),
                    'libelle' => 'Espace relais',
                    'courant' => $estRelais ? ($request->routeIs('relais') ? 'page' : 'true') : null,
                ];
            }
        }

        $compteCourant = null;
        if ($compte instanceof User && ! $public && ! $estAdmin && ! $estEcole && ! $estRelais) {
            $compteCourant = $request->routeIs('mon-compte') ? 'page' : 'true';
        }

        $horsHotePublic = $compte instanceof User && $hotesActifs !== null && $hote !== ($hotesActifs['site'] ?? null);
        $afficherDeconnexion = $compte instanceof User && ($request->routeIs('mon-compte') || $horsHotePublic);
        $actionDeconnexion = $afficherDeconnexion
            ? ($horsHotePublic
                ? route($hote === ($hotesActifs['ecole'] ?? null) ? 'ecole.deconnexion' : 'relais.deconnexion')
                : route('logout'))
            : null;

        $etendu = count($navigation) > 3;

        return [
            'navigation' => $navigation,
            'estAdmin' => $estAdmin,
            'estEcole' => $estEcole,
            'estRelais' => $estRelais,
            'compteCourant' => $compteCourant,
            'afficherDeconnexion' => $afficherDeconnexion,
            'actionDeconnexion' => $actionDeconnexion,
            'horsHotePublic' => $horsHotePublic,
            'afficherPays' => ! $etendu,
            'etendu' => $etendu,
            'accueil' => $accueil,
            'siteRacine' => $siteRacine,
        ];
    }

    /** @param array<string, mixed>|null $hotes */
    private static function urlEspaceEcole(
        Request $request,
        User $compte,
        ?Institution $ecole,
        bool $estEcole,
        ?array $hotes,
    ): ?string {
        if ($estEcole) {
            $numero = $request->route('numero');
            if (is_string($numero) && preg_match('/^[1-9][0-9]{5}$/', $numero) === 1
                && ($ecole !== null || SchoolMembership::query()->disponibles($compte)->exists())) {
                $parametres = ['numero' => $numero];
                $mandatParam = $request->query('mandat');
                if (is_string($mandatParam) && $mandatParam !== '') {
                    $parametres['mandat'] = $mandatParam;
                }

                return route('ecole.page.espace', $parametres);
            }

            $mandatRoute = $request->route('mandat');
            if ($mandatRoute instanceof SchoolMembership) {
                return AdressesEcole::espace($mandatRoute);
            }
            if (is_string($mandatRoute) && Str::isUuid($mandatRoute)) {
                $trouve = SchoolMembership::query()->disponibles($compte)->with('campus:id,public_number')->find($mandatRoute);
                if ($trouve !== null) {
                    return AdressesEcole::espace($trouve);
                }
            }

            $ecoleRoute = $request->route('ecole');
            if ($ecoleRoute instanceof Institution) {
                return route('ecole.choisir', $ecoleRoute);
            }
            if (is_string($ecoleRoute) && Str::isUuid($ecoleRoute)) {
                return route('ecole.choisir', $ecoleRoute);
            }

            $titre = $request->route('titre');
            if ($titre instanceof SchoolOwnership) {
                return route('promoteur.voir', $titre);
            }
        }

        if ($hotes !== null) {
            $aAcces = $estEcole
                || SchoolMembership::query()->disponibles($compte)->exists()
                || SchoolOwnership::query()->enExercice()->where('user_id', $compte->id)->exists();

            return $aAcces ? route('ecole.entree') : null;
        }

        $mandats = SchoolMembership::query()
            ->disponibles($compte)
            ->with('campus:id,public_number')
            ->orderBy('role')
            ->orderBy('id')
            ->limit(2)
            ->get();

        if ($mandats->count() === 1) {
            /** @var SchoolMembership $seul */
            $seul = $mandats->first();

            return AdressesEcole::espace($seul);
        }

        if ($mandats->count() > 1) {
            /** @var SchoolMembership $premier */
            $premier = $mandats->first();
            $memeEcole = SchoolMembership::query()
                ->disponibles($compte)
                ->where('institution_id', '!=', $premier->institution_id)
                ->doesntExist();

            return $memeEcole ? route('ecole.choisir', $premier->institution_id) : route('mon-compte').'#espaces';
        }

        $titres = SchoolOwnership::query()
            ->enExercice()
            ->where('user_id', $compte->id)
            ->orderBy('id')
            ->limit(2)
            ->get();

        if ($titres->count() === 1) {
            /** @var SchoolOwnership $seulTitre */
            $seulTitre = $titres->first();

            return route('promoteur.voir', $seulTitre);
        }

        if ($titres->count() > 1) {
            return route('mon-compte').'#espaces';
        }

        return null;
    }
}
