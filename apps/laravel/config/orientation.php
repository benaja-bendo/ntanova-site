<?php

// Les dix groupes reprennent la CITE-F 2013. Le rapprochement avec le catalogue appartient à NTanova.
// Le titre de repli sert lorsqu’aucune formation publique ne documente encore le domaine.
return [
    'groupes' => [
        '01' => ['Éducation', 'Instituteur, professeur, petite enfance', ['education']],
        '02' => ['Lettres et arts', 'Langues, musique, arts plastiques, design', ['lettres-langues', 'arts-mode']],
        '03' => ['Sciences sociales et journalisme', 'Économie, journalisme', ['economie', 'communication', 'sciences-sociales']],
        '04' => ['Commerce, administration et droit', 'Gestion, comptabilité, banque, droit', ['gestion', 'comptabilite-finance', 'commerce-marketing', 'secretariat-administration', 'droit']],
        '05' => ['Sciences et mathématiques', 'Biologie, chimie, physique', ['sciences-technologies']],
        '06' => ['Informatique et technologies de communication', 'Réseaux, développement', ['informatique']],
        '07' => ['Ingénierie et construction', 'BTP, électricité, mécanique, mines et pétrole', ['btp', 'electricite-electronique', 'mecanique-maintenance', 'energie-petrole-mines']],
        '08' => ['Agriculture, forêt, pêche', 'Agronomie, forêt, élevage', ['agriculture-environnement']],
        '09' => ['Santé et action sociale', 'Soins infirmiers, sage-femme', ['sante']],
        '10' => ['Services', 'Transport, logistique, hôtellerie, tourisme, sport', ['hotellerie-tourisme', 'transport-logistique', 'sport']],
    ],
    'activites' => [
        [
            'texte' => 'Réparer un téléphone qui ne charge plus',
            'dessin' => 'activite-reparer',
            'conseil' => 'Demandez si vous pourrez tester des circuits ou diagnostiquer une panne en atelier.',
            'pistes' => ['electricite-electronique' => 'Électricité et électronique', 'informatique' => 'Informatique'],
        ],
        [
            'texte' => 'Expliquer une leçon à un plus jeune',
            'dessin' => 'activite-expliquer',
            'conseil' => 'Demandez à quel moment les étudiants préparent puis donnent une leçon devant une classe.',
            'pistes' => ['education' => 'Éducation et enseignement'],
        ],
        [
            'texte' => 'Tenir la caisse d’une boutique et compter la recette',
            'dessin' => 'activite-caisse',
            'conseil' => 'Essayez de tenir un journal de caisse pendant une semaine et de retrouver chaque écart.',
            'pistes' => ['commerce-marketing' => 'Commerce et marketing', 'comptabilite-finance' => 'Comptabilité et finance'],
        ],
        [
            'texte' => 'Dessiner les plans d’une maison',
            'dessin' => 'activite-plans',
            'conseil' => 'Demandez à voir un plan réalisé par un élève et renseignez-vous sur les visites de chantier.',
            'pistes' => ['btp' => 'Bâtiment et travaux publics'],
        ],
        [
            'texte' => 'Chercher pourquoi une plante est malade',
            'dessin' => 'activite-plante',
            'conseil' => 'Demandez combien de temps vous passerez sur le terrain et au laboratoire.',
            'pistes' => ['agriculture-environnement' => 'Agriculture et environnement', 'sciences-technologies' => 'Sciences et technologies'],
        ],
        [
            'texte' => 'Ranger et suivre les dossiers d’inscription d’une école',
            'dessin' => 'repere-demande',
            'conseil' => 'Demandez quels outils vous apprendrez à utiliser pour classer des dossiers et suivre leurs échéances.',
            'pistes' => ['secretariat-administration' => 'Secrétariat et administration', 'gestion' => 'Gestion'],
        ],
    ],
];
