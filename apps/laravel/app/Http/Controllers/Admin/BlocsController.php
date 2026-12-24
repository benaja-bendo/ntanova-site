<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\Demandes\Demande;
use App\Support\Demandes\Geste;
use App\Support\Demandes\MotsDEtat;
use Illuminate\Contracts\View\View;

/** Tous les blocs d'écran côte à côte, avec des exemples inventés : aucune école ni aucune personne réelle. */
final class BlocsController extends Controller
{
    public function __invoke(): View
    {
        $comparaison = fn (string $avant, string $apres): array => ['sens' => 'changer', 'dates' => null, 'notes' => [],
            'titres' => ['avant' => 'Aujourd’hui sur la page', 'apres' => 'Proposé'], 'lignes' => [['champ' => 'Repère', 'avant' => $avant, 'apres' => $apres]]];
        $exemple = fn (string $etat, string $pastille, ?Geste $principal = null, bool $ouverte = true, ?string $urgence = null, bool $ecole = false): Demande => new Demande(
            id: 'exemple-'.$etat.($ecole ? '-ecole' : ''), titre: 'Localisation et repère', etat: MotsDEtat::mot($etat, $ecole), pastille: $pastille,
            depuis: ($ecole ? 'Envoyée' : 'Reçue').' le 2 janvier 2026'.($ouverte ? ', il y a 3 jours' : ''), origine: 'Proposée par l’établissement',
            ecole: $ecole ? null : 'École inventée des Exemples', lieu: $ecole ? null : 'Quartier inventé · nº 000000',
            comparaison: $comparaison('Portail vert', 'Portail bleu, face à la fontaine'), ouverte: $ouverte, urgence: $urgence, principal: $principal);
        // Les boutons d'exemple ramènent ici : aucun n'agit.
        $bouton = fn (string $libelle, ?string $annonce = null): Geste => new Geste($libelle, '#demandes', annonce: $annonce, lien: true);

        return view('admin.blocs', [
            'mots' => MotsDEtat::MOTS,
            'demandes' => [
                $exemple('envoyee', 'pastille-attente', $bouton('Approuver')),
                $exemple('acceptee', 'pastille-attente', $bouton('Publier sur la page publique', 'Accepté, pas encore en ligne.'), urgence: 'Prioritaire · Retrait urgent'),
                $exemple('a_confirmer', 'pastille-attente'),
                $exemple('refusee', 'pastille-urgent', ouverte: false),
                $exemple('envoyee', 'pastille-attente', ecole: true),
            ],
        ]);
    }
}
