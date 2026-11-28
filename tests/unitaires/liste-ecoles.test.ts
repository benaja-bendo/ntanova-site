// Lot 4 bis (16/11/2026) : « Les écoles », l'état dans l'adresse, les filtres pilotés par les données et leurs compteurs.
import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import {
  ECRITURES_DU_PAYS,
  ecolesAffichees,
  ecrireEtat,
  etatVide,
  filtrer,
  groupesAffiches,
  lireEtat,
  nombreDeFiltres,
  rayonsComptes,
  sortiesDuVide,
  titreDeLaListe,
} from '../../src/modele/liste-ecoles';
import { normaliser, type LigneRecherche } from '../../src/modele/recherche';
import { cleDeLaSelection, selectionVide } from '../../src/modele/carte/vue-carte';

const ligne = (
  x: Partial<LigneRecherche> & { i: string; z: string; d: string; vue?: boolean },
): LigneRecherche => {
  const { vue = true, ...reste } = x;
  return {
    n: `École ${x.i}`,
    u: `/ecoles/${x.i}/`,
    c: ['primaire'],
    f: [],
    ...(vue ? { o: 1 as const } : {}),
    k: 'privee',
    ...reste,
  };
};
const PN = 'congo/pointe-noire';
const NPN = 'Congo › Pointe-Noire';
const LIGNES: LigneRecherche[] = [
  ligne({
    i: 'a',
    z: `${PN}/loandjili`,
    d: `${NPN} › Loandjili`,
    la: -4.79,
    lo: 11.86,
    t: '2026-11-06',
  }),
  ligne({
    i: 'b',
    z: `${PN}/loandjili`,
    d: `${NPN} › Loandjili`,
    c: ['college', 'lycee'],
    f: [
      { c: 'lycee', t: 'Bac C', s: 'c' },
      { c: 'lycee', t: 'Bac D', s: 'd' },
    ],
    t: '2026-11-09',
  }),
  ligne({ i: 'c', z: `${PN}/ngoyo`, d: `${NPN} › Ngoyo`, t: '2026-11-04', si: 'GSSJ' }),
  ligne({
    i: 'd',
    z: 'congo/brazzaville/bacongo',
    d: 'Congo › Brazzaville › Bacongo',
    k: 'publique',
    vue: false,
  }),
];

describe('l’adresse de la page', () => {
  it('se lit et s’écrit sans perte, les valeurs par défaut absentes', () => {
    const etat = lireEtat(
      new URLSearchParams('q=lycee&ville=pointe-noire&niveau=L,S&tri=nom&vue=carte&rayon=3000'),
    );
    expect(etat.choix.niveau).toEqual(['L', 'S']);
    expect(ecrireEtat(etat)).toBe(
      '?q=lycee&ville=pointe-noire&niveau=L%2CS&rayon=3000&tri=nom&vue=carte',
    );
    expect(ecrireEtat(lireEtat(new URLSearchParams(ecrireEtat(etat))))).toBe(ecrireEtat(etat));
    expect(ecrireEtat(etatVide())).toBe('');
  });

  it('comprend les anciennes adresses : zone, nom de niveau, cycle, autour', () => {
    const etat = lireEtat(
      new URLSearchParams('zone=congo/pointe-noire/ngoyo&niveau=primaire&cycle=C&autour=3'),
    );
    expect(etat.choix.ville).toEqual(['pointe-noire']);
    expect(etat.choix.arrondissement).toEqual(['ngoyo']);
    expect(etat.choix.niveau).toEqual(['P', 'C']);
    expect(etat.rayonM).toBe(3000);
    expect(nombreDeFiltres(etat)).toBe(5);
  });

  // Ticket 238 (fondateur, 28/11) : le filtre « Équipements » est retiré. Un lien partagé avant ne doit plus écarter les
  // écoles dont on ne sait rien, ni montrer un groupe vide.
  it('ignore un ancien `?equipement=` : toutes les écoles restent, aucun groupe « Équipements »', () => {
    const etat = lireEtat(new URLSearchParams('equipement=eau,toilettes'));
    expect(nombreDeFiltres(etat)).toBe(0);
    expect(ecrireEtat(etat)).toBe('');
    expect(filtrer(LIGNES, etat)).toHaveLength(LIGNES.length);
    expect(groupesAffiches(LIGNES, etat, null, new Map()).map((g) => g.groupe)).not.toContain(
      'equipement',
    );
  });
});

describe('filtrer et trier', () => {
  it('vues sur place d’abord, la plus récente en tête', () => {
    expect(filtrer(LIGNES, etatVide()).map((t) => t.ligne.i)).toEqual(['b', 'a', 'c', 'd']);
  });

  it('deux choix d’un groupe s’additionnent, deux groupes se croisent', () => {
    const etat = lireEtat(new URLSearchParams('ville=pointe-noire,brazzaville&type=publique'));
    expect(filtrer(LIGNES, etat).map((t) => t.ligne.i)).toEqual(['d']);
  });

  it('cherche aussi le sigle', () => {
    expect(filtrer(LIGNES, { ...etatVide(), q: 'gssj' }).map((t) => t.ligne.i)).toEqual(['c']);
  });

  it('« Près de moi » sans position retombe sur « Récemment vues »', () => {
    expect(filtrer(LIGNES, { ...etatVide(), tri: 'proches' }).map((t) => t.ligne.i)).toEqual([
      'b',
      'a',
      'c',
      'd',
    ]);
  });
});

describe('les options des filtres', () => {
  it('chaque option dit combien d’écoles elle donnerait, selon les autres choix', () => {
    const etat = lireEtat(new URLSearchParams('ville=pointe-noire'));
    const groupes = groupesAffiches(LIGNES, etat);
    const ville = groupes.find((g) => g.groupe === 'ville')!;
    expect(ville.options.map((o) => [o.libelle, o.nombre, o.choisie])).toEqual([
      ['Pointe-Noire', 3, true],
      ['Brazzaville', 1, false],
    ]);
    const arr = groupes.find((g) => g.groupe === 'arrondissement')!;
    expect(arr.options.map((o) => [o.libelle, o.nombre])).toEqual([
      ['Loandjili', 2],
      ['Ngoyo', 1],
    ]);
  });

  it('cache un groupe qui ne trie rien : Type à Pointe-Noire (toutes privées)', () => {
    const groupes = groupesAffiches(LIGNES, lireEtat(new URLSearchParams('ville=pointe-noire')));
    expect(groupes.map((g) => g.groupe)).not.toContain('type');
    expect(groupesAffiches(LIGNES, etatVide()).map((g) => g.groupe)).toContain('type');
  });

  it('une option cochée qui tombe à 0 reste, pour pouvoir revenir en arrière', () => {
    const etat = lireEtat(new URLSearchParams('ville=brazzaville&serie=c'));
    const serie = groupesAffiches(LIGNES, etat).find((g) => g.groupe === 'serie')!;
    expect(serie.options).toEqual([
      { valeur: 'c', libelle: expect.any(String), nombre: 0, choisie: true },
    ]);
  });

  it('une option à 0 non cochée disparaît ; l’arrondissement attend une seule ville', () => {
    const groupes = groupesAffiches(LIGNES, lireEtat(new URLSearchParams('niveau=L')));
    expect(groupes.find((g) => g.groupe === 'niveau')!.options.map((o) => o.valeur)).toEqual([
      'P',
      'C',
      'L',
    ]);
    expect(groupes.map((g) => g.groupe)).not.toContain('arrondissement');
  });

  it('les rayons se comptent autour de la position', () => {
    const r = rayonsComptes(LIGNES, etatVide(), { latitude: -4.79, longitude: 11.86 });
    expect(r.map((x) => x.nombre)).toEqual([1, 1, 1]);
  });
});

describe('les mots de la page', () => {
  it('le titre dit ce qu’on a cherché', () => {
    expect(
      titreDeLaListe(lireEtat(new URLSearchParams('ville=pointe-noire&niveau=P')), LIGNES),
    ).toBe('Écoles primaires à Pointe-Noire');
    expect(titreDeLaListe(lireEtat(new URLSearchParams('niveau=L,S')), LIGNES)).toBe(
      'Lycées et supérieur',
    );
    expect(titreDeLaListe(etatVide(), LIGNES)).toBe('Les écoles');
  });

  // Lot A (26/11/2026) : « 1 sur 1 école écoles affichées » quand la liste ne trouvait qu'une école.
  it('la ligne sous la liste s’accorde au nombre d’écoles trouvées', () => {
    expect(ecolesAffichees(1, 1)).toBe('1 sur 1 école affichée');
    expect(ecolesAffichees(20, 35)).toBe('20 sur 35 écoles affichées');
    expect(ecolesAffichees(20, 1234)).toBe('20 sur 1\u202f234 écoles affichées');
  });

  it('un résultat vide propose des sorties, la plus utile d’abord', () => {
    const etat = lireEtat(new URLSearchParams('ville=brazzaville&niveau=L'));
    const sorties = sortiesDuVide(LIGNES, etat, null);
    expect(sorties.map((s) => [s.libelle, s.nombre])).toEqual([
      ['Retirer Brazzaville', 1],
      ['Retirer Lycée', 1],
    ]);
  });
});

// Refonte publique, lot 1 (24/11/2026) : « Où ? », un lieu écrit librement, cherché dans les seuls lieux documentés de l'école.
describe('« Où ? » : le lieu de la recherche de l’accueil', () => {
  const LIEUX: LigneRecherche[] = [
    ...LIGNES,
    ligne({ i: 'e', n: 'Lycée Bacongo', z: `${PN}/tie-tie`, d: `${NPN} › Tié-Tié` }),
    ligne({ i: 'f', z: `${PN}/ngoyo`, d: `${NPN} › Ngoyo`, q: 'Mpaka' }),
    ligne({ i: 'g', z: 'congo/brazzaville/mfilou', d: 'Congo › Brazzaville › Mfilou', q: 'Mpaka' }),
    ligne({ i: 'h', z: `${PN}/mvou-mvou`, d: `${NPN} › Mvou-Mvou`, a: 'Mvoumvou' }),
  ];
  const ids = (requete: string) =>
    filtrer(LIEUX, lireEtat(new URLSearchParams(requete)))
      .map((t) => t.ligne.i)
      .sort();

  it('se lit, s’écrit après le quoi et revient intact', () => {
    const etat = lireEtat(new URLSearchParams('ou=%20Tié-Tié%20&q=lycee&niveau=L'));
    expect(etat.ou).toBe('Tié-Tié');
    expect(ecrireEtat(etat)).toBe('?q=lycee&ou=Ti%C3%A9-Ti%C3%A9&niveau=L');
    expect(lireEtat(new URLSearchParams(ecrireEtat(etat))).ou).toBe('Tié-Tié');
    expect(lireEtat(new URLSearchParams('')).ou).toBe('');
  });

  it('un lieu seul limite la liste à ce lieu, sans accents ni majuscules', () => {
    expect(ids('ou=loandjili')).toEqual(['a', 'b']);
    expect(ids('ou=LOANDJILI')).toEqual(['a', 'b']);
    expect(ids('ou=tie tie')).toEqual(['e']);
    expect(ids('ou=Brazzaville')).toEqual(['d', 'g']);
  });

  it('le nom entier du pays, sous chacune de ses écritures, ne retire aucune école', () => {
    for (const nom of ['Congo', 'congo-brazzaville', 'République du Congo'])
      expect(ids(`ou=${encodeURIComponent(nom)}`)).toHaveLength(LIEUX.length);
    expect(ids('ou=Congo-Brazzaville&q=gssj')).toEqual(['c']);
    // Un seul de ses mots reste un lieu : Brazzaville est une ville.
    expect(ids('ou=brazzaville')).toEqual(['d', 'g']);
  });

  it('les écritures du pays sont celles de la base', () => {
    const sql = readFileSync('supabase/migrations/20261101200200_geo_amorcage_congo.sql', 'utf8');
    const [, nom, alias] =
      /values \(0, 'country', 'CG', 'CG', '([^']+)', 'congo', '\{([^}]+)\}'/.exec(sql) ?? [];
    const deLaBase = [nom!, ...[...alias!.matchAll(/"([^"]+)"/g)].map((m) => m[1]!)];
    expect([...ECRITURES_DU_PAYS].sort()).toEqual(deLaBase.map(normaliser).sort());
  });

  it('cherche aussi les autres écritures d’une zone et le quartier dit sur place', () => {
    expect(ids('ou=mvoumvou')).toEqual(['h']);
    expect(ids('ou=mvou mvou')).toEqual(['h']);
  });

  it('deux quartiers du même nom dans deux villes : les deux, jamais un choix à la place du visiteur', () => {
    expect(ids('ou=mpaka')).toEqual(['f', 'g']);
    expect(ids('ou=mpaka brazzaville')).toEqual(['g']);
  });

  it('le nom d’une école n’est pas un lieu : « Bacongo » ne trouve pas le lycée de ce nom à Tié-Tié', () => {
    expect(ids('ou=bacongo')).toEqual(['d']);
    expect(ids('q=bacongo')).toEqual(['d', 'e']);
  });

  it('quoi et où se croisent, et s’ajoutent aux filtres de la liste', () => {
    expect(ids('q=lycee&ou=tie')).toEqual(['e']);
    expect(ids('ou=pointe-noire&niveau=L')).toEqual(['b']);
    expect(ids('ou=pointe&q=gssj')).toEqual(['c']);
  });

  it('les deux champs vides : toutes les écoles ; un lieu inconnu : aucune, et une sortie qui retire le lieu', () => {
    expect(ids('q=&ou=')).toHaveLength(LIEUX.length);
    expect(ids('ou=dolisie')).toEqual([]);
    const etat = lireEtat(new URLSearchParams('ou=dolisie&niveau=P'));
    const sorties = sortiesDuVide(LIEUX, etat, null);
    expect(sorties[0]?.libelle).toBe('Retirer le lieu « dolisie »');
    // Retirer le lieu garde les autres choix.
    expect(sorties[0]?.etat.choix.niveau).toEqual(['P']);
    expect(sorties[0]?.etat.ou).toBe('');
  });

  // Retour d'un relais (26/11/2026) : « j'écris le nom, j'écris le quartier », et rien. Chaque mot doit se trouver dans la
  // même école ; un quartier dit autrement que sur la fiche vide la liste. La première sortie garde les premiers mots (le
  // nom, d'ordinaire), la dernière retire tout le texte.
  it('un nom et un quartier qui ne vont pas ensemble : la première sortie garde le nom', () => {
    const etat = lireEtat(new URLSearchParams('q=Bacongo%20Loandjili'));
    expect(filtrer(LIEUX, etat)).toEqual([]);
    const sorties = sortiesDuVide(LIEUX, etat, null);
    expect(sorties.map((s) => [s.libelle, s.nombre])).toEqual([
      ['Chercher « Bacongo »', 2],
      ['Chercher « Loandjili »', 2],
      ['Retirer « Bacongo Loandjili »', LIEUX.length],
    ]);
    expect(sorties[0]?.etat.q).toBe('Bacongo');
    // Trois mots dont un seul de trop : on garde les deux qui vont ensemble.
    const trois = sortiesDuVide(
      LIEUX,
      lireEtat(new URLSearchParams('q=Lycée Bacongo Mpita')),
      null,
    );
    expect(trois[0]?.libelle).toBe('Chercher « Lycée Bacongo »');
  });

  it('la carte se recadre quand le lieu change, et ne montre plus le pays entier', () => {
    const sans = etatVide();
    const avec = { ...etatVide(), ou: 'ngoyo' };
    expect(cleDeLaSelection(avec)).not.toBe(cleDeLaSelection(sans));
    expect(selectionVide(sans)).toBe(true);
    expect(selectionVide(avec)).toBe(false);
  });
});
