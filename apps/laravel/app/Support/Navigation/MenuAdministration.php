<?php

namespace App\Support\Navigation;

use App\Enums\Role;
use App\Models\User;
use App\Support\Acces\Relecture;
use App\Support\Demandes\Place;
use Illuminate\Http\Request;

/** Les entrées suivent les droits exigés par les routes : le serveur les vérifie encore à l'ouverture. */
final class MenuAdministration
{
    private const ENTREES = [
        'a-traiter' => ['À traiter', 'liste', ['admin']],
        'ecoles' => ['Écoles', 'ecole', ['admin.catalogue.*']],
        'relais' => ['Relais', 'carte', ['admin.signalements.*', 'admin.relais', 'admin.relais.*', 'admin.missions.*', 'admin.paie.*']],
        'messages' => ['Messages', 'message', ['admin.messages.*']],
        'publications' => ['Publications', 'partager', ['admin.rubriques.*', 'admin.formations.*', 'admin.relecture', 'admin.relecture.*', 'admin.accords', 'admin.accords.*', 'admin.publication.*']],
        'acces' => ['Accès', 'acces', ['admin.utilisateurs.*', 'admin.representation.*', 'admin.gouvernance.*', 'admin.invitations.*', 'admin.roles', 'admin.roles.*', 'aide.assistance.*', 'aide.acces.*', 'admin.relire']],
        'historique' => ['Historique', 'horloge', ['admin.historique', 'admin.historique.*']],
        'trafic' => ['Trafic', 'trafic', ['admin.trafic.*']],
    ];

    /** Titre, phrase, puis pages : nom, précision, route et gestes dont un seul suffit. */
    private const PAGES = [
        'relais' => ['Relais', 'Les visites d’écoles et les personnes qui les font.', [
            ['Relevés à examiner', 'Reconnaître l’école, puis accepter ou refuser', 'admin.signalements.index', ['decider']],
            ['Les relais', 'Candidatures, relevés de chacun, reste à verser', 'admin.relais', ['acces', 'decider']],
        ]],
        'publications' => ['Publications', 'Ce que les écoles proposent et ce qui est en ligne.', [
            ['Rubriques des pages', 'Photos, admissions, équipements, actualités', 'admin.rubriques.index', ['relire', 'publier']],
            ['Formations et groupes', 'Les cours proposés par chaque école', 'admin.formations.index', ['relire', 'publier']],
            ['Horaires', 'Le matin, l’après-midi, le soir', 'admin.relecture', ['relire']],
            ['Accords de publication', 'Téléphone et prix autorisés', 'admin.accords', ['decider', 'publier']],
            ['Visibilité des pages', 'En ligne, brouillon ou retirée', 'admin.publication.index', ['publier']],
        ]],
        'acces' => ['Accès', 'Qui peut entrer, dans quelle école, avec quels droits.', [
            ['Personnes', 'Chercher quelqu’un et voir tous ses accès', 'admin.utilisateurs.index', ['acces']],
            ['Demandes pour représenter une école', 'Qui demande, et avec quelle preuve', 'admin.representation.index', ['acces']],
            ['Directions et promoteurs', 'Qui dirige chaque école', 'admin.gouvernance.index', ['acces']],
            ['Invitations des écoles', 'Envoyées, acceptées, expirées', 'admin.invitations.index', ['acces']],
            ['Équipe NTanova', 'Qui entre dans l’administration, et pour quoi faire', 'admin.roles', ['acces']],
            ['Demandes d’aide', 'Connexion perdue, école introuvable, départ', 'aide.assistance.index', ['assister']],
            ['Demandes d’aide transmises', 'Celles que l’aide aux comptes ne peut pas régler seule', 'aide.acces.index', ['acces']],
        ]],
    ];

    /** @return array<string, list<Entree>> */
    public static function groupes(Request $request, User $compte): array
    {
        $entrees = self::entrees($request, $compte);
        $gestion = ['publications', 'acces', 'historique', 'trafic'];
        // Au téléphone : les quatre premières entrées permises, et « Plus » pour tout le reste.
        $barre = array_slice(array_keys($entrees), 0, 4);
        $cachee = false;
        foreach ($entrees as $cle => $entree) {
            if (! in_array($cle, $barre, true)) {
                $cachee = $cachee || $entree->courant !== null;
                $entrees[$cle] = $entree->avec($entree->courant, 'large');
            }
        }
        $url = route('admin.groupe', 'plus');
        $ici = $request->routeIs('admin.groupe') && $request->route('groupe') === 'plus';
        $plus = new Entree('plus', 'Plus', $url, 'menu', $ici ? 'page' : ($cachee ? 'true' : null), 'etroit');

        return [
            'Administration' => array_values(array_diff_key($entrees, array_flip($gestion))),
            'Gestion' => [...array_values(array_intersect_key($entrees, array_flip($gestion))), $plus],
        ];
    }

    /** @return array{titre: string, intro: string, places: list<array{nom: string, detail: string, url: string}>}|null */
    public static function groupe(User $compte, string $cle): ?array
    {
        $gestes = $compte->gestesInternes();
        [$titre, $intro, $pages] = self::PAGES[$cle] ?? ['', '', []];
        $places = [];
        foreach ($pages as [$nom, $detail, $route, $suffisants]) {
            if (array_intersect($suffisants, $gestes) !== []) {
                $places[] = ['nom' => $nom, 'detail' => $detail, 'url' => route($route)];
            }
        }

        return $places === [] ? null : compact('titre', 'intro', 'places');
    }

    /** @return list<array{nom: string, detail: string, url: string, icone: string}> */
    public static function gestion(Request $request, User $compte): array
    {
        $details = [
            'publications' => 'Rubriques, formations, horaires, accords', 'acces' => 'Personnes, directions, invitations, équipe, aide',
            'historique' => 'Les décisions et les mises en ligne', 'trafic' => 'Pages vues et recherches des visiteurs',
        ];
        $entrees = array_intersect_key(self::entrees($request, $compte), $details);

        return array_values(array_map(fn (Entree $e): array => ['nom' => $e->libelle, 'detail' => $details[$e->cle], 'url' => $e->url, 'icone' => $e->icone], $entrees));
    }

    /** @return array<string, Entree> */
    private static function entrees(Request $request, User $compte): array
    {
        $gestes = $compte->gestesInternes();
        $peut = fn (string ...$suffisants): bool => array_intersect($suffisants, $gestes) !== [];
        $ouvertes = [
            'a-traiter' => $peut('entrer'),
            'ecoles' => $peut('decider'),
            'relais' => $peut('decider', 'acces'),
            'messages' => $compte->hasAnyRole([Role::Administrateur->value, Role::Fondateur->value]),
            'publications' => $peut('relire', 'decider', 'publier'),
            'acces' => $peut('acces', 'assister'),
            'historique' => $peut('relire', 'publier'),
            'trafic' => $peut('entrer'),
        ];
        $adresses = ['a-traiter' => 'admin', 'ecoles' => 'admin.catalogue.index', 'messages' => 'admin.messages.index', 'historique' => 'admin.historique', 'trafic' => 'admin.trafic.index'];
        $entrees = [];
        // Un écran ouvert depuis le dossier d'une école reste dans « Écoles », quel que soit son sujet.
        $ecole = $ouvertes['ecoles'] && ($request->routeIs('admin.rubriques.ma-page') || Place::portee($request)?->dossier !== null);
        // La page de relecture suit ce que l'on relit : un message reste dans « Messages ».
        $relu = $request->routeIs('admin.relire') ? Relecture::lire($request, $request->route('cle')) : null;
        $duMessage = $relu !== null && Relecture::vientDesMessages($relu['action']);
        $duDossier = $relu !== null && Relecture::dossier($relu['action']) !== null;
        foreach (array_keys(array_filter($ouvertes)) as $cle) {
            [$libelle, $icone, $routes] = self::ENTREES[$cle];
            $url = isset($adresses[$cle]) ? route($adresses[$cle]) : route('admin.groupe', $cle);
            $dedans = $request->routeIs($routes) || ($request->routeIs('admin.groupe') && $request->route('groupe') === $cle);
            $dedans = $duMessage || $duDossier ? $cle === ($duMessage ? 'messages' : 'ecoles') : $dedans;
            $entrees[$cle] = new Entree($cle, $libelle, $url, $icone, $ecole ? ($cle === 'ecoles' ? 'true' : null) : Cadre::courant($request, $url, $dedans));
        }

        return $entrees;
    }
}
