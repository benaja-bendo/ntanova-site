<?php

namespace App\Support;

use App\Models\SchoolMembership;
use App\Models\SchoolOwnership;
use App\Models\User;
use App\Support\Navigation\Cadre;
use Illuminate\Http\Request;

/**
 * L'en-tête des pages connectées qui n'ont pas de menu d'espace : connexion, vérification, espace relais.
 * Les trois piliers publics restent toujours présents et dans le même ordre ; les espaces du compte suivent.
 */
final class NavigationEspaces
{
    /**
     * @return array{
     *     navigation: list<array{url: string, libelle: string, courant: ?string}>,
     *     actionDeconnexion: ?string,
     *     etendu: bool,
     *     accueil: string,
     *     siteRacine: string,
     * }
     */
    public static function pour(Request $request): array
    {
        $accueil = route('accueil');
        $siteRacine = rtrim($accueil, '/');
        $hotes = config('espaces.hotes') ?: [];
        $compte = $request->user();
        $navigation = [
            ['url' => $siteRacine.'/ecoles/', 'libelle' => 'Écoles et formations', 'courant' => null],
            ['url' => $siteRacine.'/orienter/', 'libelle' => 'S’orienter', 'courant' => null],
            ['url' => $siteRacine.'/pour-les-ecoles/', 'libelle' => 'Pour les écoles', 'courant' => null],
        ];

        if ($compte instanceof User && $compte->hasVerifiedEmail()) {
            if (SchoolMembership::query()->disponibles($compte)->exists() || SchoolOwnership::query()->enExercice()->where('user_id', $compte->id)->exists()) {
                $navigation[] = ['url' => route($hotes !== [] ? 'ecole.entree' : 'mon-compte.espaces'), 'libelle' => 'Espace école', 'courant' => null];
            }
            if ($compte->peutEnInterne('entrer')) {
                $navigation[] = ['url' => route('admin'), 'libelle' => 'Administration', 'courant' => null];
            }
            if ($compte->estRelais()) {
                $navigation[] = ['url' => route('relais'), 'libelle' => 'Espace relais', 'courant' => $request->routeIs('relais', 'relais.*') ? 'page' : null];
            }
        }
        $horsHotePublic = $compte instanceof User && $hotes !== [] && $request->getHost() !== ($hotes['site'] ?? null);

        return [
            'navigation' => $navigation,
            'actionDeconnexion' => $horsHotePublic ? Cadre::deconnexion($request) : null,
            'etendu' => count($navigation) > 3,
            'accueil' => $accueil,
            'siteRacine' => $siteRacine,
        ];
    }
}
