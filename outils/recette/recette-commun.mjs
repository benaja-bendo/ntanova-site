// Ce que partagent les données fictives de la migration Laravel (`donnees-laravel.mjs`) et la recette à la main
// (`recette-laravel.mjs`) : les personnes fictives et le fichier de leurs identifiants. Les codes TOTP : `totp.mjs`.

// Le dossier de la pile éphémère `source` (`pile-ephemere.sh`) : « liberer » l'efface, avec les identifiants.
export const IDENTIFIANTS = '/tmp/ntanova-recette-source/identifiants-recette.json';

// Les personnes fictives : identifiants fixes, adresses `@recette.invalid`, mots de passe tirés à chaque pile.
export const PERSONNES = {
  ada: {
    id: 'c7000000-0000-4000-8000-0000000000a1',
    role: 'Administratrice : second facteur exigé (code TOTP)',
  },
  remi: {
    id: 'c7000000-0000-4000-8000-0000000000a2',
    role: 'Relais actif (Tié-Tié), aucun mandat',
  },
  rose: {
    id: 'c7000000-0000-4000-8000-0000000000a3',
    role: 'Directrice responsable aux Palmiers, secrétaire qui tient la page de Mpita aux Manguiers',
  },
  paul: {
    id: 'c7000000-0000-4000-8000-0000000000a4',
    role: 'Proviseur responsable de tout le lycée les Manguiers',
  },
  theo: {
    id: 'c7000000-0000-4000-8000-0000000000a5',
    role: 'Surveillant qui tient la page du seul site Centre des Manguiers',
  },
  nina: { id: 'c7000000-0000-4000-8000-0000000000a6', role: 'Compte sans mandat ni relais actif' },
};
