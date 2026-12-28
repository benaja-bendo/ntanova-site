<?php

// Les dix groupes reprennent la CITE-F 2013. Le rapprochement avec le catalogue appartient à NTanova.
// « domaines » nomme chaque domaine tant qu’aucune formation publiée ne le fait.
return [
    'groupes' => [
        '01' => ['Éducation', ['education'], 'ecole'],
        '02' => ['Lettres et arts', ['lettres-langues', 'arts-mode'], 'langues'],
        '03' => ['Sciences sociales et journalisme', ['economie', 'communication', 'sciences-sociales'], 'journal'],
        '04' => ['Commerce, administration et droit', ['gestion', 'comptabilite-finance', 'commerce-marketing', 'secretariat-administration', 'droit'], 'commerce'],
        '05' => ['Sciences et mathématiques', ['sciences-technologies'], 'science'],
        '06' => ['Informatique et technologies de communication', ['informatique'], 'ordi'],
        '07' => ['Ingénierie et construction', ['btp', 'electricite-electronique', 'mecanique-maintenance', 'energie-petrole-mines'], 'plan'],
        '08' => ['Agriculture, forêt, pêche', ['agriculture-environnement'], 'plante'],
        '09' => ['Santé et action sociale', ['sante'], 'soins'],
        '10' => ['Services', ['hotellerie-tourisme', 'transport-logistique', 'sport'], 'services'],
    ],
    'domaines' => [
        'education' => 'Éducation et enseignement',
        'lettres-langues' => 'Lettres et langues',
        'arts-mode' => 'Arts, couture et mode',
        'economie' => 'Sciences économiques',
        'communication' => 'Communication et journalisme',
        'sciences-sociales' => 'Sciences sociales',
        'gestion' => 'Gestion',
        'comptabilite-finance' => 'Comptabilité et finance',
        'commerce-marketing' => 'Commerce et marketing',
        'secretariat-administration' => 'Secrétariat et administration',
        'droit' => 'Droit et sciences politiques',
        'sciences-technologies' => 'Sciences et technologies',
        'informatique' => 'Informatique',
        'btp' => 'Bâtiment et travaux publics',
        'electricite-electronique' => 'Électricité et électronique',
        'mecanique-maintenance' => 'Mécanique et maintenance',
        'energie-petrole-mines' => 'Énergie, pétrole et mines',
        'agriculture-environnement' => 'Agriculture et environnement',
        'sante' => 'Santé',
        'hotellerie-tourisme' => 'Hôtellerie et tourisme',
        'transport-logistique' => 'Transport et logistique',
        'sport' => 'Sport',
    ],
    // Quand un domaine a son propre dessin, il passe avant celui de son groupe.
    'dessins' => ['gestion' => 'gestion', 'comptabilite-finance' => 'gestion', 'mecanique-maintenance' => 'reparer'],
    // Une envie courte par domaine : « Idée au hasard » de l’accueil, puis les liens directs que les six activités n’offrent pas.
    'idees' => [
        'mecanique-maintenance' => 'Réparer une machine',
        'sante' => 'Soigner et accompagner',
        'lettres-langues' => 'Travailler avec les langues',
        'btp' => 'Imaginer et construire',
        'comptabilite-finance' => 'Organiser des comptes',
        'informatique' => 'Résoudre des problèmes sur ordinateur',
    ],
    'activites' => [
        [
            'texte' => 'Réparer un téléphone qui ne charge plus',
            'dessin' => 'reparer',
            'conseil' => 'Demandez si vous pourrez tester des circuits ou diagnostiquer une panne en atelier.',
            'pistes' => ['electricite-electronique', 'informatique'],
        ],
        [
            'texte' => 'Expliquer une leçon à un plus jeune',
            'dessin' => 'ecole',
            'conseil' => 'Demandez à quel moment les étudiants préparent puis donnent une leçon devant une classe.',
            'pistes' => ['education'],
        ],
        [
            'texte' => 'Tenir la caisse d’une boutique et compter la recette',
            'dessin' => 'commerce',
            'conseil' => 'Essayez de tenir un journal de caisse pendant une semaine et de retrouver chaque écart.',
            'pistes' => ['commerce-marketing', 'comptabilite-finance'],
        ],
        [
            'texte' => 'Dessiner les plans d’une maison',
            'dessin' => 'plan',
            'conseil' => 'Demandez à voir un plan réalisé par un élève et renseignez-vous sur les visites de chantier.',
            'pistes' => ['btp'],
        ],
        [
            'texte' => 'Chercher pourquoi une plante est malade',
            'dessin' => 'plante',
            'conseil' => 'Demandez combien de temps vous passerez sur le terrain et au laboratoire.',
            'pistes' => ['agriculture-environnement', 'sciences-technologies'],
        ],
        [
            'texte' => 'Ranger et suivre les dossiers d’inscription d’une école',
            'dessin' => 'gestion',
            'conseil' => 'Demandez quels outils vous apprendrez à utiliser pour classer des dossiers et suivre leurs échéances.',
            'pistes' => ['secretariat-administration', 'gestion'],
        ],
    ],
];
