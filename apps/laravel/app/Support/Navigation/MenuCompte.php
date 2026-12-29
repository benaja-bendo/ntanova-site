<?php

namespace App\Support\Navigation;

use App\Enums\PermissionEcole;
use App\Models\AcademicGroup;
use App\Models\Campus;
use App\Models\SchoolEnquiry;
use App\Models\SchoolMembership;
use App\Models\TeachingAssignment;
use App\Support\AdressesEcole;
use Illuminate\Http\Request;

/** Les mêmes entrées pour tous, cinq au téléphone ; seules les pages de cours d'un professeur ont leur propre départ. */
final class MenuCompte
{
    private const MESSAGES = ['dialogue.*'];

    private const DEMANDES = ['mon-compte.demandes', 'scolarite.demandes', 'famille.demandes', 'archives.suivi', 'representation.*', 'signalements.*', 'candidature.*'];

    // Une page ouverte dans une école, ou qui parle de ses accès, se range sous « Espaces ».
    private const ESPACES = ['mon-compte.espaces', 'acces.*', 'ecole.*', 'promoteur.*', 'equipe.*', 'fonctions.*', 'accords.*', 'horaires.*', 'aide.direction.*',
        'enseignement.equipe', 'scolarite.etudiant', 'scolarite.document', 'scolarite.gestion', 'famille.enfant', 'famille.avis', 'archives.voir', 'archives.document', 'archives.gestion'];

    private const PROFIL = ['mon-compte.profil', 'mon-compte.fermer'];

    private const AIDE = ['aide.index'];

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

        $questions = self::questions($request);

        return array_values(array_filter([
            new Entree('cours', 'Mes cours', $url, 'liste', Cadre::courant($request, $url, true)),
            $questions === null ? null : new Entree('questions', 'Questions', $questions, 'message'),
            new Entree('compte', 'Mon compte', route('mon-compte'), 'compte'),
        ]));
    }

    /**
     * Les questions des familles, dans l'espace de l'école où il enseigne, s'il est chargé d'y répondre. Ses propres messages
     * aux écoles restent dans son compte. Deux écoles possibles : il choisit depuis son compte, pas ici en silence.
     */
    private static function questions(Request $request): ?string
    {
        $compte = $request->user();
        $cours = $request->route('cours');
        $lieux = Campus::query()->whereIn('id', AcademicGroup::query()->whereIn('id', TeachingAssignment::query()
            ->enCours()->where('user_id', $compte->id)
            ->when(is_string($cours), fn ($q) => $q->whereKey($cours))->select('academic_group_id'))->select('campus_id'));
        $mandats = SchoolMembership::query()->autorise($compte, PermissionEcole::RepondreQuestions)
            ->whereIn('institution_id', (clone $lieux)->select('institution_id'))
            ->where(fn ($q) => $q->whereNull('campus_id')->orWhereIn('campus_id', $lieux->select('id')))->limit(2)->get();

        return $mandats->count() === 1 ? AdressesEcole::questions($mandats->sole()) : null;
    }

    public static function concerne(Request $request): bool
    {
        return $request->routeIs('mon-compte', 'mon-compte.plus', ...self::MESSAGES, ...self::DEMANDES, ...self::ESPACES, ...self::PROFIL, ...self::AIDE);
    }

    /** @return list<Entree> */
    public static function entrees(Request $request): array
    {
        $entrees = [];
        $nouveaux = $request->user() === null ? 0
            : SchoolEnquiry::query()->parAuteur($request->user())->nonLusPourVisiteur()->distinct()->count('campus_id');
        foreach ([
            ['accueil', 'Accueil', 'mon-compte', 'accueil', ['mon-compte'], null],
            ['messages', 'Messages', 'dialogue.index', 'message', self::MESSAGES, null],
            ['demandes', 'Demandes', 'mon-compte.demandes', 'liste', self::DEMANDES, null],
            ['espaces', 'Espaces', 'mon-compte.espaces', 'ecole', self::ESPACES, null],
            ['profil', 'Profil et sécurité', 'mon-compte.profil', 'acces', self::PROFIL, 'large'],
            ['aide', 'Aide', 'aide.index', 'telephone', self::AIDE, 'large'],
            // Au téléphone, une seule entrée mène aux deux précédentes.
            ['plus', 'Plus', 'mon-compte.plus', 'menu', ['mon-compte.plus', ...self::PROFIL, ...self::AIDE], 'etroit'],
        ] as [$cle, $libelle, $route, $icone, $routes, $largeur]) {
            $url = route($route);
            $entrees[] = new Entree($cle, $libelle, $url, $icone, Cadre::courant($request, $url, $request->routeIs($routes)), $largeur, $cle === 'messages' ? $nouveaux : 0);
        }

        return $entrees;
    }
}
