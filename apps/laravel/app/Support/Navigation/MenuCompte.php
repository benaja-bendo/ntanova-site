<?php

namespace App\Support\Navigation;

use Illuminate\Http\Request;

/** Les mêmes cinq entrées pour tous ; seules les pages de cours d'un professeur ont leur propre départ. */
final class MenuCompte
{
    private const MESSAGES = ['dialogue.*'];

    private const DEMANDES = ['mon-compte.demandes', 'scolarite.demandes', 'famille.demandes', 'archives.suivi', 'representation.*', 'signalements.*', 'candidature.*'];

    // Une page ouverte dans une école, ou qui parle de ses accès, se range sous « Espaces ».
    private const ESPACES = ['mon-compte.espaces', 'acces.*', 'ecole.*', 'promoteur.*', 'equipe.*', 'fonctions.*', 'accords.*', 'horaires.*', 'aide.direction.*',
        'enseignement.equipe', 'scolarite.etudiant', 'scolarite.document', 'scolarite.gestion', 'famille.enfant', 'famille.avis', 'archives.voir', 'archives.document', 'archives.gestion'];

    private const PLUS = ['mon-compte.plus', 'aide.index'];

    private const COURS = ['enseignement.index', 'enseignement.cours'];

    /** Devant ses élèves, un professeur part de ses cours, pas de son compte. */
    public static function enseigne(Request $request): bool
    {
        return $request->routeIs(self::COURS);
    }

    /** @return list<Entree> */
    public static function cours(Request $request): array
    {
        $url = route('enseignement.index');

        return [
            new Entree('cours', 'Mes cours', $url, 'liste', Cadre::courant($request, $url, true)),
            new Entree('messages', 'Messages', route('dialogue.index'), 'message'),
            new Entree('compte', 'Mon compte', route('mon-compte'), 'compte'),
        ];
    }

    public static function concerne(Request $request): bool
    {
        return $request->routeIs('mon-compte', ...self::MESSAGES, ...self::DEMANDES, ...self::ESPACES, ...self::PLUS);
    }

    /** @return list<Entree> */
    public static function entrees(Request $request): array
    {
        $entrees = [];
        foreach ([
            ['accueil', 'Accueil', 'mon-compte', 'accueil', ['mon-compte']],
            ['messages', 'Messages', 'dialogue.index', 'message', self::MESSAGES],
            ['demandes', 'Demandes', 'mon-compte.demandes', 'liste', self::DEMANDES],
            ['espaces', 'Espaces', 'mon-compte.espaces', 'ecole', self::ESPACES],
            ['plus', 'Plus', 'mon-compte.plus', 'menu', self::PLUS],
        ] as [$cle, $libelle, $route, $icone, $routes]) {
            $url = route($route);
            $entrees[] = new Entree($cle, $libelle, $url, $icone, Cadre::courant($request, $url, $request->routeIs($routes)));
        }

        return $entrees;
    }
}
