import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { DatabaseSync } from 'node:sqlite';
import sharp from 'sharp';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
  ancienneAdresseConstruite,
  entetesDeToutLeSite,
  lieuConstruit,
  pageConstruite,
  ressourceConstruite,
} from '../../outils/publication.mjs';
import {
  ecoleDeLAncienneAdresse,
  formesSansNumero,
  titulairesSansNumero,
} from '../../src/modele/adresses-ecoles';
import {
  empreinteDIdentite,
  preuveDeFiche,
  identiteDeLigne,
  type LigneDIdentite,
} from '../../src/modele/identite-ressources';
import { fichesLiees } from '../../src/modele/liens-de-fiches';
import { numerosSansVersion } from '../../src/modele/version-publique';
import {
  decisionDeService,
  delaiAvantReprise,
  delaiDuReleve,
  demandeDe,
  ecartAvecLaBase,
  refusDEcriture,
  ressourceFraiche,
} from '../../src/modele/publication';
import type { EnvPublication, EtatObjet } from '../../src/publication/environnement';
import type { Manifeste } from '../../src/publication/manifeste';
import { BudgetDAppels, compterLesAppels, limiteDAppels } from '../../src/publication/budget';
import { RegistrePublication } from '../../src/publication/registre';
import type { FicheCalculee } from '../../src/publication/rendu';
import { avecLesStylesDe } from '../../src/publication/styles';
import { dimensionsWebp } from '../../src/publication/webp';
import worker from '../../src/publication/worker';

// Le calcul et le manifeste sont simulés : le registre et le Worker sont éprouvés seuls, sur une vraie base SQLite en mémoire.
const calculs: (() => Promise<FicheCalculee | null>)[] = [];
const etatManifeste = vi.hoisted(() => ({ courant: null as Manifeste | null }));
const etatBase = vi.hoisted(() => ({
  coupee: false,
  publiees: new Map<number, string | null>(),
  voisines: [] as number[],
  /** Ticket 316 : le nom de l'adresse d'aujourd'hui (`ecole` sinon), son lieu, ses noms d'avant, les fusions et chaque lecture. */
  noms: new Map<number, string>(),
  lieux: new Map<number, string[]>(),
  anciennes: [] as { numero: number; slug: string; adresse: string[] }[],
  fusions: [] as { numero: number; slug: string; adresse: string[]; vers: number }[],
  lectures: [] as string[],
  /** Lot 3c : les appels sortants qu'une recherche d'écoles proches fait (0 hors des essais du budget d'une alarme). */
  appelsVoisines: 0,
  /** Ticket 316, ressources d'identité : ce que la base dit aujourd'hui de l'identité de chaque fiche (`identiteDeLigne`). */
  identites: new Map<number, string>(),
  identitesCoupees: false,
}));
vi.mock('../../src/publication/rendu', () => ({
  base: () => ({ url: 'http://127.0.0.1:56421', cle: 'cle-essai' }),
  rendreFiche: () => (calculs.shift() ?? (() => Promise.reject(new Error('aucun calcul prévu'))))(),
  rendreLieu: async () => null,
}));
vi.mock('../../src/ui/formulaires/ouverture', () => ({ formulairesOuverts: false }));
vi.mock('../../src/infra/index', () => ({
  obtenirLecturesDeFiche: async () => ({
    lireVoisinesAuRetour: async () => {
      for (let i = 0; i < etatBase.appelsVoisines; i += 1)
        await fetch('https://base.test/voisines');
      if (etatBase.coupee) throw new Error('Lecture de la base refusée (503).');
      return etatBase.voisines;
    },
    lirePubliees: async (_base: unknown, numeros: readonly number[]) => {
      if (etatBase.coupee) throw new Error('Lecture de la base refusée (503).');
      return new Set(numeros.filter((n) => etatBase.publiees.has(n)));
    },
    lireInfosPubliees: async (_base: unknown, numeros: readonly number[]) => {
      if (etatBase.coupee) throw new Error('Lecture refusée');
      return new Map(
        numeros
          .filter((n) => etatBase.publiees.has(n))
          .map((numero) => {
            const slug = etatBase.noms.get(numero);
            return [
              numero,
              {
                numero,
                slug,
                identite: etatBase.identites.get(numero) ?? slug,
                misAJourLe: null,
                id: 'a',
                institutionId: 'b',
              },
            ];
          }),
      );
    },
    lireMediasDeFiches: async () => ({
      versions: new Map(),
      couvertures: new Set(),
      galeriePrincipale: [],
    }),
    lireAdressesPubliees: async (_base: unknown, numeros: readonly number[]) => {
      etatBase.lectures.push(`adresses ${numeros.join(',')}`);
      if (etatBase.coupee) throw new Error('Lecture de la base refusée (503).');
      return new Map(
        numeros
          .filter((n) => etatBase.publiees.has(n))
          .map((n) => [n, etatBase.noms.get(n) ?? 'ecole']),
      );
    },
    lireFusion: async (_base: unknown, numero: number) => {
      etatBase.lectures.push(`fusion ${numero}`);
      if (etatBase.coupee) throw new Error('Lecture de la base refusée (503).');
      // Comme la vue : une marche, vers une école encore publiée.
      const f = etatBase.fusions.find((x) => x.numero === numero && etatBase.publiees.has(x.vers));
      return f
        ? { deSlug: f.slug, vers: f.vers, versSlug: etatBase.noms.get(f.vers) ?? 'ecole' }
        : null;
    },
    aEuCeNom: async (_base: unknown, numero: number, slug: string) => {
      etatBase.lectures.push(`ancien ${numero} ${slug}`);
      if (etatBase.coupee) throw new Error('Lecture de la base refusée (503).');
      return (
        etatBase.publiees.has(numero) &&
        etatBase.anciennes.some((a) => a.numero === numero && a.slug === slug)
      );
    },
    lireRevendications: async (_base: unknown, titulaires: readonly number[], slug: string) => {
      etatBase.lectures.push(`revendications ${titulaires.join(',')} ${slug}`);
      if (etatBase.coupee) throw new Error('Lecture de la base refusée (503).');
      const publiee = (n: number) => etatBase.publiees.has(n);
      return {
        publiees: [...etatBase.publiees.keys()]
          .filter((n) => titulaires.includes(n) || etatBase.noms.get(n) === slug)
          .map((n) => ({
            numero: n,
            slug: etatBase.noms.get(n) ?? 'ecole',
            adresse: etatBase.lieux.get(n) ?? [],
          })),
        anciennes: etatBase.anciennes.filter((a) => a.slug === slug && publiee(a.numero)),
        fusions: etatBase.fusions
          .filter((f) => (f.slug === slug || titulaires.includes(f.numero)) && publiee(f.vers))
          .map((f) => ({ ...f, versSlug: etatBase.noms.get(f.vers) ?? 'ecole' })),
      };
    },
    lireVersionsPubliees: async (_base: unknown, numeros: readonly number[]) => {
      if (etatBase.coupee) throw new Error('Lecture de la base refusée (503).');
      const sortie = new Map<number, string | null>();
      for (const n of numeros) {
        const maj = etatBase.publiees.get(n);
        if (maj !== undefined) sortie.set(n, maj);
      }
      return sortie;
    },
    lireIdentitesPubliees: async (_base: unknown, numeros: readonly number[]) => {
      etatBase.lectures.push(`identites ${numeros.join(',')}`);
      if (etatBase.coupee || etatBase.identitesCoupees)
        throw new Error('Lecture de la base refusée (503).');
      const sortie = new Map<number, string>();
      for (const n of numeros) {
        const identite = etatBase.identites.get(n);
        if (identite !== undefined && etatBase.publiees.has(n)) sortie.set(n, identite);
      }
      return sortie;
    },
  }),
}));
// La base des intentions, en mémoire : une seule ouverte par fiche, relue tant qu'elle n'est pas close.
const source = vi.hoisted(() => {
  const toutes: {
    id: string;
    numero: number;
    rang: number;
    revision: string | null;
    genre: 'publication' | 'retrait' | 'retablissement';
    etat: string;
    erreur: string | null;
  }[] = [];
  /** Lot 3c : `appels` fait de chaque relevé et de chaque accusé un appel sortant, comme en ligne (0 hors des essais du budget). */
  return { toutes, accusesPerdus: 0, coupee: false, appels: false };
});
vi.mock('../../src/publication/source', () => ({
  sourceDe: () => ({
    lire: async () => {
      if (source.appels) await fetch('https://base.test/lire');
      if (source.coupee) throw new Error('Lecture de la base refusée (503).');
      return source.toutes.filter((i) => i.etat === 'a_faire').map((i) => ({ ...i }));
    },
    clore: async (id: string, issue: string, erreur: string | null) => {
      if (source.appels) await fetch('https://base.test/clore');
      if (source.accusesPerdus > 0) {
        source.accusesPerdus -= 1;
        throw new Error('accusé perdu');
      }
      const i = source.toutes.find((x) => x.id === id && x.etat === 'a_faire');
      if (i) Object.assign(i, { etat: issue, erreur });
    },
  }),
}));
vi.mock('../../src/publication/manifeste', () => ({
  CHEMIN_MANIFESTE: '/_publication.json',
  brancher: () => {},
  lireManifeste: async () =>
    etatManifeste.courant ?? {
      construitLe: AVANT,
      jour: '2000-01-01',
      pages: {},
      entetes: {},
      fichiers: new Set<string>(),
    },
}));

const AVANT = '2000-01-01T00:00:00.000Z';

describe('publication ciblée (ticket 311) : les adresses', () => {
  it('ne prend que les fiches, leurs photos et leurs liens courts, sous toutes leurs écritures', () => {
    const fiche = { genre: 'fiche', numero: 482913, canonique: '/ecoles/cs-2000-482913/' };
    for (const chemin of [
      '/ecoles/cs-2000-482913/',
      '/ecoles/cs-2000-482913',
      '/ecoles/cs-2000-482913/index.html',
      '/ecoles/cs-2000-482913/index',
      '/ecoles/cs-2000-482913/index/',
      '/ecoles/cs-2000-482913/index/index',
      '/ecoles/cs-2000-482913/index/index.html',
      '/ecoles/cs-2000-482913.html',
      '//ecoles//cs-2000-482913/',
      '/ecoles/cs-2000-%3482913/',
      '/%65coles/cs-2000-482913/',
    ])
      expect(demandeDe(chemin), chemin).toEqual(fiche);
    for (const fin of [
      '/',
      '',
      '/index.html',
      '/index',
      '/index/',
      '.html',
      '/index/index',
      '/index/index.html',
    ]) {
      expect(demandeDe(`/ecoles/482913${fin}`), fin).toEqual({
        genre: 'lienCourt',
        numero: 482913,
        canonique: '/ecoles/482913/',
      });
      expect(demandeDe(`/ecoles/cs-482913/photos${fin}`), fin).toEqual({
        genre: 'photos',
        numero: 482913,
        canonique: '/ecoles/cs-482913/photos/',
      });
    }
  });

  it('reconnaît la page « Les écoles » sous toutes ses écritures (ticket 316)', () => {
    for (const chemin of [
      '/ecoles/',
      '/ecoles',
      '/ecoles.html',
      '/ecoles/index',
      '/ecoles/index/',
      '/ecoles/index.html',
      '/ecoles/index/index',
      '/ecoles/index/index.html',
      '//ecoles/',
      '/ecoles%2f',
      '/%65coles/%69ndex.html',
    ])
      expect(demandeDe(chemin), chemin).toEqual({ genre: 'liste', canonique: '/ecoles/' });
  });

  it('reconnaît une adresse sans numéro sous toutes ses écritures : un lieu, peut-être (ticket 316)', () => {
    for (const lieu of [
      ...['pointe-noire', 'congo/pointe-noire/tie-tie', 'ecole-12345', 'x-1234567'],
      // Une fiche n'a qu'un segment après `/ecoles/`, plus `photos` : six chiffres ailleurs sont ceux d'un lieu.
      ...[
        'pointe-noire/secteur-123456',
        'congo/pointe-noire/secteur-123456',
        'pointe-noire/123456',
      ],
      ...['secteur-123456/quartier', 'a/secteur-123456/b', '123456/quartier', '123456/photos'],
      // Un mot réservé ne l'est qu'à sa place.
      ...[
        'photos',
        'pointe-noire/photos',
        'pointe-noire/secteur-123456/photos',
        'a-123456/photos/b',
      ],
      ...['pointe-noire/carte', 'pointe-noire/index/tie-tie', 'index/autre', 'congo'],
    ])
      for (const fin of [
        ...['/', '', '/index.html', '/index', '/index/', '.html', '/index/index'],
        ...['/index/index.html', '%2f', '//'],
      ])
        expect(demandeDe(`/ecoles/${lieu}${fin}`), lieu + fin).toEqual({
          ...{ genre: 'lieu', chemin: lieu, canonique: `/ecoles/${lieu}/` },
        });
  });

  it('laisse le reste aux fichiers construits', () => {
    for (const chemin of [
      '/ecolesx/',
      '/ecoles/Ecole-482913/',
      '/ecoles/Pointe-Noire/',
      '/ecoles/pointe-noire/.html',
      '/ecoles/%E0%A4%A/',
      '/contact/',
    ])
      expect(demandeDe(chemin), chemin).toEqual({ genre: 'passe' });
  });

  it('relève les fiches qu’une page désigne', () => {
    expect(
      fichesLiees(
        '<a href="/ecoles/a-482913/">A</a><a href="/ecoles/100000/">c</a>' +
          '<meta content="https://ntanova.com/ecoles/a-482913/"><a href="/ecoles/b-200000/photos/">p</a>' +
          '<a href="/ecoles/pointe-noire/">lieu</a><a href="/ecoles/x-1234567/">long</a>' +
          '<a href="/ecoles/pointe-noire/secteur-300000/">lieu</a><a href="/ecoles/secteur-400000/b/">b</a>',
      ),
    ).toEqual([100000, 200000, 482913]);
  });

  it('aucune page écrite sous `/ecoles/` ne sort sans contrôle, quels que soient les noms (ticket 316)', () => {
    const noms = ['a', 'a-123456', '123456', '000123', 'photos', 'carte', 'html', 'index'];
    const sous = (chemins: string[]) => chemins.flatMap((c) => noms.map((nom) => `${c}/${nom}`));
    for (const c of [...sous(['']), ...sous(sous([''])), ...sous(sous(sous([''])))])
      for (const fin of ['/', '', '.html', '/index.html'])
        expect(demandeDe(`/ecoles${c}${fin}`).genre, c + fin).not.toBe('passe');
  });
});

describe('publication ciblée (ticket 311) : ce qu’une page calculée doit montrer', () => {
  const page = (revision: string | null, servis: string, visibles: string[]) =>
    `<article${revision ? ` data-revision-horaires="${revision}"` : ''} data-horaires-servis="${servis}"><ul>${visibles
      .map((v) => `<li class="etiquette-type" data-astro-cid-x>${v}</li>`)
      .join('')}<li class="etiquette-type">Privée</li></ul></article>`;
  const attendu = { slug: 'a', horaires: ['matin'], revision: 'r2' };

  const vide = { slug: 'a', horaires: [], revision: null };

  it.each(['data-horaires-servis', 'data-horaires-servis=""'])(
    'accepte les horaires vides sans équipements avec %s',
    (attribut) => {
      expect(ecartAvecLaBase(`<article ${attribut}></article>`, vide)).toBeNull();
    },
  );

  it('refuse un attribut absent même sans horaires attendus', () => {
    expect(ecartAvecLaBase('<article></article>', vide)).toBe('horaires servis');
  });

  it('refuse deux valeurs contradictoires même si la première est exacte', () => {
    const html =
      page('r2', 'matin', ['Le matin seulement']) + '<div data-horaires-servis="soir"></div>';
    expect(ecartAvecLaBase(html, attendu)).toBe('horaires servis');
  });

  it('accepte la révision complète et les horaires visibles exacts', () => {
    expect(ecartAvecLaBase(page('r2', 'matin', ['Le matin seulement']), attendu)).toBeNull();
    // Les horaires servis gardent l'ordre de la base ; les visibles, l'ordre du référentiel.
    expect(
      ecartAvecLaBase(page(null, 'soir matin', ['Le matin', 'Le soir']), {
        slug: 'a',
        horaires: ['soir', 'matin'],
        revision: null,
      }),
    ).toBeNull();
  });

  it('refuse une autre révision, des horaires servis ou visibles différents', () => {
    expect(ecartAvecLaBase(page('r1', 'matin', ['Le matin seulement']), attendu)).toBe('révision');
    expect(ecartAvecLaBase(page(null, 'matin', ['Le matin seulement']), attendu)).toBe('révision');
    expect(ecartAvecLaBase(page('r2', 'soir', ['Le matin seulement']), attendu)).toBe(
      'horaires servis',
    );
    expect(ecartAvecLaBase(page('r2', 'matin', ['Le matin seulement', 'Le soir']), attendu)).toBe(
      'horaires visibles',
    );
  });
});

describe('publication ciblée (ticket 311) : l’ordre et les retraits', () => {
  const base = {
    retrait: null,
    lecture: 5,
    lectureEcrite: null,
    montre: [1],
    retirees: new Set<number>(),
  };

  it('n’écrit jamais un calcul plus ancien, ni rien sur une fiche retirée', () => {
    expect(refusDEcriture(base)).toBeNull();
    expect(refusDEcriture({ ...base, lectureEcrite: 5 })).toBe('depassee');
    expect(refusDEcriture({ ...base, retrait: { seq: 3, actif: true } })).toBe('retiree');
    expect(refusDEcriture({ ...base, retrait: { seq: 9, actif: false } })).toBe(
      'lue-avant-un-retrait',
    );
    expect(refusDEcriture({ ...base, retrait: { seq: 3, actif: false } })).toBeNull();
    expect(refusDEcriture({ ...base, retirees: new Set([1]) })).toBe('montre-une-retiree');
  });

  it('ne revient jamais au fichier construit après une page calculée plus récente', () => {
    const visite = {
      retiree: false,
      chemin: '/ecoles/a-100001/',
      construiteLe: '2026-01-01T00:00:00.000Z',
      montreDansLaConstruction: [100001],
      retirees: new Set<number>(),
    };
    const gardee = {
      chemin: '/ecoles/a-100001/',
      lueLe: '2026-02-01T00:00:00.000Z',
      avecHtml: true,
      montre: [100001],
    };
    expect(decisionDeService({ ...visite, gardee: null })).toBe('construite');
    expect(decisionDeService({ ...visite, gardee })).toBe('calculee');
    expect(decisionDeService({ ...visite, gardee: { ...gardee, avecHtml: false } })).toBe(
      'perimee',
    );
    expect(
      decisionDeService({ ...visite, gardee: { ...gardee, chemin: '/ecoles/b-100001/' } }),
    ).toBe('deplacee');
    expect(
      decisionDeService({ ...visite, gardee: { ...gardee, lueLe: '2025-01-01T00:00:00.000Z' } }),
    ).toBe('construite');
    expect(decisionDeService({ ...visite, gardee: null, retirees: new Set([100001]) })).toBe(
      'perimee',
    );
    expect(decisionDeService({ ...visite, gardee, retiree: true })).toBe('retiree');
  });

  it('borne les reprises', () => {
    expect(delaiAvantReprise(1, [2, 10])).toBe(2000);
    expect(delaiAvantReprise(2, [2, 10])).toBe(10_000);
    expect(delaiAvantReprise(3, [2, 10])).toBeNull();
  });
});

// Un objet durable de poche : SQLite en mémoire, transactions réelles, alarme que le test déclenche lui-même.
function registreDEssai(delais = '0,0,0,0', reglages: Partial<EnvPublication> = {}) {
  const db = new DatabaseSync(':memory:');
  const attentes: Promise<unknown>[] = [];
  let alarme: number | null = null;
  const etat: EtatObjet = {
    storage: {
      sql: {
        exec(requete: string, ...valeurs: unknown[]) {
          const lignes = db.prepare(requete).all(...(valeurs as never[]));
          return { toArray: () => lignes, rowsRead: 0, rowsWritten: 0 };
        },
      },
      transactionSync<T>(fn: () => T): T {
        db.exec('begin');
        try {
          const r = fn();
          db.exec('commit');
          return r;
        } catch (e) {
          db.exec('rollback');
          throw e;
        }
      },
      setAlarm: async (t: number) => void (alarme = t),
      getAlarm: async () => alarme,
      deleteAlarm: async () => void (alarme = null),
    },
    blockConcurrencyWhile: <T>(fn: () => Promise<T>) => fn(),
    waitUntil: (p: Promise<unknown>) => void attentes.push(p),
  };
  const env = { PUBLICATION_DELAIS: delais, ...reglages } as unknown as ConstructorParameters<
    typeof RegistrePublication
  >[1];
  const registre = new RegistrePublication(etat, env);
  source.toutes.length = 0;
  source.accusesPerdus = 0;
  source.coupee = false;
  source.appels = false;
  etatBase.appelsVoisines = 0;
  const appeler = async <T>(chemin: string, corps?: unknown) => {
    const r = await registre.fetch(
      new Request(`https://registre${chemin}`, {
        ...(corps === undefined ? {} : { method: 'POST', body: JSON.stringify(corps) }),
      }),
    );
    return (await r.json()) as T;
  };
  type Genre = (typeof source.toutes)[number]['genre'];
  const relever = () => appeler<{ effet: string }[]>('/relever', {});
  /** Une décision nouvelle : son intention remplace l'ouverte, au rang suivant. */
  const ajouter = (genre: Genre, numero: number, revision: string | null = null) => {
    const deLaFiche = source.toutes.filter((i) => i.numero === numero);
    for (const i of deLaFiche) if (i.etat === 'a_faire') i.etat = 'depassee';
    const intention = {
      id: `${numero}-${deLaFiche.length + 1}`,
      numero,
      rang: deLaFiche.length + 1,
      revision,
      genre,
      etat: 'a_faire',
      erreur: null,
    };
    source.toutes.push(intention);
    return intention;
  };
  const emettre = async (genre: Genre, numero: number, revision: string | null = null) => {
    const intention = ajouter(genre, numero, revision);
    const [r] = await relever();
    return { intention, effet: r?.effet };
  };
  return {
    registre,
    attentes,
    relever,
    /** L'objet évincé puis recréé sur le même stockage : ce que la mémoire seule gardait est perdu. */
    redemarrer: () => new RegistrePublication(etat, env),
    apresEviction: async () => {
      const neuf = new RegistrePublication(etat, env);
      const r = await neuf.fetch(new Request('https://registre/etat'));
      return (await r.json()) as {
        releves: { echecs: number; erreur: string | null };
        alarme: number;
      };
    },
    ajouter,
    emettre,
    releves: async () =>
      (await appeler<{ releves: { echecs: number; erreur: string | null } }>('/etat')).releves,
    publier: async (numero: number) =>
      (await emettre('publication', numero)).effet === 'retiree' ? { refus: 'retiree' } : {},
    evenement: async (genre: Genre, numero: number) => (await emettre(genre, numero)).intention,
    /** La même intention, reçue une seconde fois. */
    rejouer: async (intention: (typeof source.toutes)[number]) => {
      intention.etat = 'a_faire';
      return (await relever())[0]?.effet;
    },
    panneDEcriture: () => appeler('/essai', { panne: 'ecriture' }),
    servir: (numero: number) =>
      appeler<{ decision: string; html?: string }>('/servir', {
        numero,
        genre: 'fiche',
        chemin: `/ecoles/e-${numero}/`,
        construitLe: AVANT,
        montre: [numero],
      }),
    taches: async () =>
      (
        await appeler<{ taches: { etat: string; essais: number; erreur: string | null }[] }>(
          '/etat',
        )
      ).taches,
    finir: async () => {
      await Promise.all(attentes.splice(0));
    },
  };
}

const fiche = (numero: number, marque: string, montre: number[] = []): FicheCalculee => ({
  chemin: `/ecoles/e-${numero}/`,
  html: `<p>${marque}</p>${[numero, ...montre].map((n) => `<a href="/ecoles/e-${n}/">.</a>`).join('')}`,
  revision: null,
});
const rendre = (f: FicheCalculee | null) => calculs.push(async () => f);
const echouerLeCalcul = () =>
  calculs.push(() => Promise.reject(new Error('Lecture de la base refusée (503).')));
const retenir = () => {
  let liberer!: (f: FicheCalculee | null) => void;
  calculs.push(() => new Promise<FicheCalculee | null>((r) => (liberer = r)));
  return (f: FicheCalculee | null) => liberer(f);
};

describe('publication ciblée (ticket 311) : le registre', () => {
  beforeEach(() => {
    calculs.length = 0;
  });

  it('écarte un calcul ancien fini après un plus récent', async () => {
    const r = registreDEssai();
    const liberer = retenir();
    await r.emettre('publication', 100001, 'A');
    rendre({ ...fiche(100001, 'B'), revision: 'B' });
    await r.emettre('publication', 100001, 'B');
    await r.attentes[1];
    liberer({ ...fiche(100001, 'A'), revision: 'A' });
    await r.finir();
    expect((await r.servir(100001)).html).toContain('<p>B</p>');
    expect((await r.taches()).map((t) => t.etat)).toEqual(['faite', 'ecartee']);
  });

  it('fait passer un retrait avant le calcul en cours et refuse les suivants', async () => {
    const r = registreDEssai();
    const liberer = retenir();
    await r.publier(100001);
    await vi.waitFor(() => expect(calculs).toHaveLength(0));
    await r.evenement('retrait', 100001);
    liberer(fiche(100001, 'A'));
    await r.finir();
    expect(await r.servir(100001)).toMatchObject({ decision: 'retiree' });
    expect((await r.taches()).map((t) => t.etat)).toEqual(['annulee']);
    expect(await r.publier(100001)).toEqual({ refus: 'retiree' });
  });

  it('n’écrit pas une voisine calculée avant le retrait : elle se refait sans la retirée', async () => {
    const r = registreDEssai();
    const liberer = retenir();
    await r.publier(100001);
    await vi.waitFor(() => expect(calculs).toHaveLength(0));
    await r.evenement('retrait', 100002);
    liberer(fiche(100001, 'avec', [100002]));
    await r.finir();
    expect(await r.servir(100001)).toMatchObject({ decision: 'construite' });
    expect((await r.taches())[0]).toMatchObject({
      etat: 'attente',
      erreur: 'montre une fiche retirée',
    });
    rendre(fiche(100001, 'sans'));
    await r.registre.alarm();
    expect((await r.servir(100001)).html).toContain('<p>sans</p>');
  });

  it('vide les pages qui montrent la retirée et ne la ramène que sur rétablissement', async () => {
    const r = registreDEssai();
    rendre(fiche(100001, 'avec', [100002]));
    await r.publier(100001);
    await r.finir();
    rendre(fiche(100001, 'sans'));
    await r.evenement('retrait', 100002);
    await r.finir();
    expect((await r.servir(100001)).html).toContain('<p>sans</p>');
    expect(await r.servir(100002)).toMatchObject({ decision: 'retiree' });
    rendre(fiche(100002, 'revenue'));
    await r.evenement('retablissement', 100002);
    await r.finir();
    expect((await r.servir(100002)).html).toContain('<p>revenue</p>');
  });

  it('rétablit aussi le lien acquis après construction et remplacé au retrait', async () => {
    const r = registreDEssai();
    rendre(fiche(100001, 'avec', [100002]));
    await r.publier(100001);
    await r.finir();
    rendre(fiche(100001, 'sans'));
    await r.evenement('retrait', 100002);
    await r.finir();
    expect((await r.servir(100001)).html).toContain('<p>sans</p>');
    rendre(fiche(100002, 'revenue'));
    rendre(fiche(100001, 'retour', [100002]));
    etatBase.voisines = [100001];
    try {
      await r.evenement('retablissement', 100002);
      await r.finir();
      expect((await r.servir(100001)).html).toContain('/ecoles/e-100002/');
    } finally {
      etatBase.voisines = [];
    }
  });

  it('ferme une fiche que la base ne publie plus', async () => {
    const r = registreDEssai();
    rendre(null);
    await r.publier(100001);
    await r.finir();
    expect(await r.servir(100001)).toMatchObject({ decision: 'retiree' });
  });

  it('ignore une absence lue avant un rétablissement', async () => {
    const r = registreDEssai();
    const liberer = retenir();
    await r.publier(100001);
    await vi.waitFor(() => expect(calculs).toHaveLength(0));
    await r.evenement('retrait', 100001);
    rendre(fiche(100001, 'revenue'));
    await r.evenement('retablissement', 100001);
    await r.attentes[1];
    liberer(null);
    await r.finir();
    expect(await r.servir(100001)).toMatchObject({ decision: 'calculee' });
  });

  it('ignore l’absence d’un calcul annulé, même si celui du rétablissement échoue', async () => {
    const r = registreDEssai('0');
    const liberer = retenir();
    await r.publier(100001);
    await vi.waitFor(() => expect(calculs).toHaveLength(0));
    await r.evenement('retrait', 100001);
    for (let i = 0; i < 2; i += 1) calculs.push(() => Promise.reject(new Error('base coupée')));
    await r.evenement('retablissement', 100001);
    await r.attentes[1];
    await r.registre.alarm();
    liberer(null);
    await r.finir();
    expect(await r.servir(100001)).toMatchObject({ decision: 'perimee' });
  });

  it('ignore une absence lue avant la page plus récente déjà écrite', async () => {
    const r = registreDEssai();
    const liberer = retenir();
    await r.publier(100001);
    rendre(fiche(100001, 'B'));
    await r.publier(100001);
    await r.attentes[1];
    liberer(null);
    await r.finir();
    expect((await r.servir(100001)).html).toContain('<p>B</p>');
  });

  it('ferme sans la retirer une fiche absente qu’un calcul plus récent va relire', async () => {
    const r = registreDEssai();
    rendre(fiche(100001, 'ancienne'));
    await r.publier(100001);
    await r.finir();
    const libererA = retenir();
    await r.publier(100001);
    const libererB = retenir();
    await r.publier(100001);
    await vi.waitFor(() => expect(calculs).toHaveLength(0));
    libererA(null);
    await r.attentes[0];
    expect(await r.servir(100001)).toMatchObject({ decision: 'perimee' });
    libererB(fiche(100001, 'B'));
    await r.finir();
    expect((await r.servir(100001)).html).toContain('<p>B</p>');
  });

  it('garde la page entière si l’écriture échoue, puis la reprise écrit la nouvelle', async () => {
    const r = registreDEssai();
    rendre(fiche(100001, 'ancienne'));
    await r.publier(100001);
    await r.finir();
    await r.panneDEcriture();
    rendre(fiche(100001, 'nouvelle'));
    await r.publier(100001);
    await r.finir();
    expect((await r.servir(100001)).html).toContain('<p>ancienne</p>');
    expect((await r.taches())[0]).toMatchObject({ etat: 'attente', essais: 1 });
    rendre(fiche(100001, 'nouvelle'));
    await r.registre.alarm();
    expect((await r.servir(100001)).html).toContain('<p>nouvelle</p>');
  });

  it('abandonne après les essais prévus, l’erreur restant lisible', async () => {
    const r = registreDEssai('0,0');
    for (let i = 0; i < 3; i += 1)
      calculs.push(() => Promise.reject(new Error('Lecture de la base refusée (503).')));
    await r.publier(100001);
    await r.finir();
    await r.registre.alarm();
    await r.registre.alarm();
    expect((await r.taches())[0]).toMatchObject({
      etat: 'echec',
      essais: 3,
      erreur: 'Lecture de la base refusée (503).',
    });
  });
});

describe('publication ciblée (ticket 311) : la construction et les styles', () => {
  it('relève les en-têtes de tout le site et ce que montre une page construite', () => {
    expect(
      entetesDeToutLeSite('/*\n  X-Frame-Options: DENY\n\n/_astro/*\n  Cache-Control: x\n'),
    ).toEqual({
      'X-Frame-Options': 'DENY',
    });
    const html = '<a href="/ecoles/a-482913/">a</a><a href="/ecoles/b-200000/">b</a>';
    expect(pageConstruite('/ecoles/a-482913/index.html', html)).toEqual([
      '/ecoles/a-482913/',
      { numero: 482913, genre: 'fiche', renvoi: false, montre: [200000, 482913] },
    ]);
    expect(pageConstruite('/ecoles/pointe-noire/index.html', html)).toBeNull();
  });

  it('relève les lieux construits et leurs anciens liens, jamais une fiche ni l’adresse d’avant d’une école', () => {
    const renvoi = (vers: string) => `<meta http-equiv="refresh" content="0; url=${vers}">`;
    const fiches = new Set(['/ecoles/ecole-a-482913/']);
    for (const [chemin, html, lieu] of [
      ['/ecoles/dolisie/index.html', '', 'dolisie'],
      ['/ecoles/pointe-noire/ngoyo/index.html', '', 'pointe-noire/ngoyo'],
      ['/ecoles/ngoyo/index.html', renvoi('/ecoles/pointe-noire/ngoyo/'), 'ngoyo'],
      ['/ecoles/ngoyo/ecole-a/index.html', renvoi('/ecoles/ecole-a-482913/'), null],
      ['/ecoles/ecole-a-482913/index.html', '', null],
      ['/ecoles/ecole-a-482913/photos/index.html', '', null],
      // Un nom qui finit par six chiffres : le renvoi d'un lieu se reconnaît à sa cible, qui n'est aucune fiche construite.
      ['/ecoles/pointe-noire/bloc-123456/index.html', '', 'pointe-noire/bloc-123456'],
      [
        '/ecoles/congo/a/bloc-123456/index.html',
        renvoi('/ecoles/a/bloc-123456/'),
        'congo/a/bloc-123456',
      ],
      ['/ecoles/congo/bloc-123456/index.html', renvoi('/ecoles/bloc-123456/'), 'congo/bloc-123456'],
      ['/ecoles/congo/a/ecole-123456/index.html', renvoi('/ecoles/ecole-a-482913/'), null],
      ['/ecoles/123456/photos/index.html', '', '123456/photos'],
      ['/ecoles/bloc-123456/index.html', '', 'bloc-123456'],
      ['/ecoles/482913/index.html', renvoi('/ecoles/ecole-a-482913/'), null],
      ['/ecoles/index.html', '', null],
      ['/villes/index.html', '', null],
    ] as const)
      expect(lieuConstruit(chemin, html, fiches), chemin).toBe(lieu);
  });

  const image = (width: number, height: number) =>
    sharp({ create: { width, height, channels: 3, background: '#884422' } });

  it('lit les dimensions des trois formes du WebP', async () => {
    const avecPerte = await image(480, 320).webp({ quality: 50 }).toBuffer();
    const sansPerte = await image(300, 700).webp({ lossless: true }).toBuffer();
    const etendu = await image(641, 359).ensureAlpha(0.5).webp().toBuffer();
    expect(dimensionsWebp(avecPerte)).toEqual({ largeur: 480, hauteur: 320 });
    expect(dimensionsWebp(sansPerte)).toEqual({ largeur: 300, hauteur: 700 });
    expect(dimensionsWebp(etendu)).toEqual({ largeur: 641, hauteur: 359 });
    expect(dimensionsWebp(new Uint8Array([1, 2, 3]))).toBeNull();
  });

  it('pose les styles de la fiche construite, sans toucher au corps', () => {
    const reference =
      '<head><meta charset="utf-8"><style>.a{}</style><link rel="stylesheet" href="/_astro/base.css"><style>.b{}</style>';
    const calculee =
      '<html><head><meta charset="utf-8"><link rel="stylesheet" href="/_astro/fiche.css"></head><body><style>.c{}</style></body></html>';
    expect(avecLesStylesDe(calculee, reference)).toBe(
      '<html><head><meta charset="utf-8"><style>.a{}</style><link rel="stylesheet" href="/_astro/base.css"><style>.b{}</style></head><body><style>.c{}</style></body></html>',
    );
    expect(avecLesStylesDe(calculee, undefined)).toBe(calculee);
  });
});

describe('publication ciblée (ticket 311) : les intentions venues de la base', () => {
  beforeEach(() => void (calculs.length = 0));

  const etatDe = (numero: number) =>
    source.toutes.filter((i) => i.numero === numero).map((i) => i.etat);

  it('ignore le premier retrait rejoué après le rétablissement ; un retrait neuf gagne', async () => {
    const r = registreDEssai();
    const premier = await r.evenement('retrait', 100001);
    rendre(fiche(100001, 'B'));
    await r.evenement('retablissement', 100001);
    await r.finir();
    expect((await r.servir(100001)).html).toContain('<p>B</p>');
    expect(await r.rejouer(premier)).toBe('ancienne');
    expect((await r.servir(100001)).decision).toBe('calculee');
    await r.evenement('retrait', 100001);
    expect((await r.servir(100001)).decision).toBe('retiree');
  });

  it('ignore un ancien rétablissement reçu après un retrait plus récent', async () => {
    const r = registreDEssai();
    await r.evenement('retrait', 100001);
    rendre(fiche(100001, 'B'));
    const ancien = await r.evenement('retablissement', 100001);
    await r.finir();
    await r.evenement('retrait', 100001);
    expect(await r.rejouer(ancien)).toBe('ancienne');
    expect((await r.servir(100001)).decision).toBe('retiree');
    expect(await r.taches()).toHaveLength(1);
  });

  it('refuse un rendu cohérent mais différent de la décision, puis reprend la bonne révision', async () => {
    const r = registreDEssai();
    rendre({ ...fiche(100001, 'ancien'), revision: 'A' });
    await r.emettre('publication', 100001, 'B');
    await r.finir();
    expect(etatDe(100001)).toEqual(['a_faire']);
    expect((await r.servir(100001)).decision).toBe('construite');
    rendre({ ...fiche(100001, 'nouveau'), revision: 'B' });
    await r.registre.alarm();
    expect(etatDe(100001)).toEqual(['faite']);
    expect((await r.servir(100001)).html).toContain('<p>nouveau</p>');
  });

  it('ne refait rien après un accusé perdu, et le redonne au relevé suivant', async () => {
    const r = registreDEssai();
    source.accusesPerdus = 1;
    rendre(fiche(100001, 'B'));
    await r.publier(100001);
    await r.finir();
    expect(etatDe(100001)).toEqual(['a_faire']);
    expect((await r.relever()).map((e) => e.effet)).toEqual(['deja_vue']);
    expect(etatDe(100001)).toEqual(['faite']);
    expect(await r.taches()).toHaveLength(1);
  });

  it('ne renvoie pas les accusés perdus à chaque alarme et reprend après éviction', async () => {
    const r = registreDEssai();
    for (let n = 100001; n <= 100020; n++) r.ajouter('retrait', n);
    source.accusesPerdus = 40;
    await r.relever();
    expect(source.accusesPerdus).toBe(20);
    source.coupee = true;
    await r.registre.alarm();
    expect(source.accusesPerdus).toBe(20);
    expect(source.toutes.every((i) => i.etat === 'a_faire')).toBe(true);
    source.accusesPerdus = 0;
    source.coupee = false;
    const neuf = r.redemarrer();
    const reponse = await neuf.fetch(new Request('https://registre/relever'));
    expect(await reponse.json()).toEqual(
      Array.from({ length: 20 }, (_, i) => ({ numero: 100001 + i, rang: 1, effet: 'deja_vue' })),
    );
    expect(source.toutes.every((i) => i.etat === 'faite')).toBe(true);
  });

  it('poursuit les vingt intentions malgré deux rétablissements en panne', async () => {
    const r = registreDEssai();
    rendre(fiche(100001, 'avant'));
    await r.publier(100001);
    await r.finir();
    await r.evenement('retrait', 100002);
    const a = r.ajouter('retablissement', 100002);
    r.ajouter('publication', 100001);
    r.ajouter('retablissement', 100003);
    for (let n = 100004; n <= 100020; n++) r.ajouter('retrait', n);
    rendre(fiche(100001, 'après'));
    etatBase.coupee = true;
    try {
      expect(await r.relever()).toHaveLength(18);
      await r.finir();
      expect(await r.releves()).toMatchObject({ echecs: 1, erreur: 'intention:base' });
      expect((await r.servir(100001)).html).toContain('après');
      expect((await r.servir(100002)).decision).toBe('retiree');
      expect(source.toutes.filter((i) => i.etat === 'a_faire').map((i) => i.numero)).toEqual([
        100002, 100003,
      ]);
    } finally {
      etatBase.coupee = false;
    }
    r.ajouter('retrait', 100003);
    rendre(fiche(100002, 'retour'));
    expect(await r.relever()).toHaveLength(2);
    await r.finir();
    expect(a).toMatchObject({ rang: 2, etat: 'faite' });
    expect(etatDe(100003)).toEqual(['depassee', 'faite']);
    expect((await r.servir(100002)).html).toContain('retour');
    expect(await r.relever()).toEqual([]);
  });

  it('garde l’intention quand la base ne se lit pas, et la traite au retour', async () => {
    const r = registreDEssai();
    source.coupee = true;
    rendre(fiche(100001, 'B'));
    await r.publier(100001);
    expect(await r.releves()).toMatchObject({ echecs: 1, erreur: 'base' });
    expect(etatDe(100001)).toEqual(['a_faire']);
    source.coupee = false;
    await r.relever();
    await r.finir();
    expect(etatDe(100001)).toEqual(['faite']);
    expect(await r.releves()).toMatchObject({ echecs: 0, erreur: null });
  });

  it('garde l’échec et la pause du relevé quand l’objet est évincé entre deux battements', async () => {
    const r = registreDEssai();
    source.coupee = true;
    await r.relever();
    await r.relever();
    const debut = Date.now();
    const { releves, alarme } = await r.apresEviction();
    expect(releves).toMatchObject({ echecs: 2, erreur: 'base' });
    // Deux échecs : la pause est de 60 s ; une éviction ne la raccourcit pas.
    expect(alarme - debut).toBeGreaterThan(50_000);
  });

  it('dit l’abandon à la base, avec un code et sans le texte de l’erreur', async () => {
    const r = registreDEssai();
    for (let i = 0; i < 5; i += 1) echouerLeCalcul();
    await r.publier(100001);
    await r.finir();
    for (let i = 0; i < 4; i += 1) await r.registre.alarm();
    expect(source.toutes[0]).toMatchObject({ etat: 'abandonnee', erreur: 'base' });
    expect((await r.relever()).length).toBe(0);
  });

  it('laisse une publication neuve rouvrir une fiche fermée pour absence, pas pour retrait', async () => {
    const r = registreDEssai();
    calculs.push(async () => null);
    await r.publier(100001);
    await r.finir();
    expect((await r.servir(100001)).decision).toBe('retiree');
    rendre(fiche(100001, 'B'));
    await r.publier(100001);
    await r.finir();
    expect((await r.servir(100001)).decision).toBe('calculee');
  });

  it('espace les relevés en panne sans dépasser quatre intervalles', () => {
    expect([0, 1, 2, 9].map((n) => delaiDuReleve(n, 15_000))).toEqual([
      15_000, 30_000, 60_000, 60_000,
    ]);
  });
});

// Lot 3b (ticket 316) : les cinq ressources numérotées hors de `/ecoles/` ---------------------------------------------------

const CINQ_RESSOURCES = [
  ['le contact prérempli', '/contact/fiche/482913/', 'contact'],
  ['la donnée de contribution', '/contribuer/fiche/482913.json', 'contribution'],
  ['le code QR', '/partage/qr/482913.svg', 'qr'],
  ['l’affiche', '/partage/affiche/482913/', 'affiche'],
  ['l’image de partage', '/partage/ecoles/cs-2000-482913.png', 'imagePartage'],
] as const;

const reglageWrangler = readFileSync(
  join(import.meta.dirname, '../../wrangler.publication.jsonc'),
  'utf8',
);
const motifsWorkerFirst = [
  ...(/"run_worker_first":\s*\[([^\]]*)\]/.exec(reglageWrangler)?.[1] ?? '').matchAll(/"([^"]+)"/g),
].map(([, m]) => new RegExp(`^${m!.replace(/[.+?^${}()|[\]\\]/g, '\\$&').replaceAll('*', '.*')}$`));

describe('lot 3b (ticket 316) : les cinq ressources numérotées', () => {
  it.each(CINQ_RESSOURCES)(
    '%s : reconnue par son numéro, donc jugée par le registre et la base',
    (_, chemin, genre) => {
      expect(demandeDe(chemin)).toEqual({ genre, numero: 482913, canonique: chemin });
    },
  );

  it.each(CINQ_RESSOURCES)('%s : le Worker passe avant le fichier construit', (_, chemin) => {
    expect(
      motifsWorkerFirst.some((m) => m.test(chemin)),
      `aucun motif ne couvre ${chemin}`,
    ).toBe(true);
  });

  it('extrait le numéro exact et couvre les variantes résolues par Wrangler, sans toucher aux chemins génériques', () => {
    // Nom contenant des chiffres, y compris six chiffres dans le slug : le dernier segment est le numéro d'école.
    expect(demandeDe('/partage/ecoles/ecole-123456-482913.png')).toEqual({
      genre: 'imagePartage',
      numero: 482913,
      canonique: '/partage/ecoles/ecole-123456-482913.png',
    });
    expect(demandeDe('/partage/ecoles/2000-482913.png')).toEqual({
      genre: 'imagePartage',
      numero: 482913,
      canonique: '/partage/ecoles/2000-482913.png',
    });
    for (const chemin of [
      '/contact/fiche/482913',
      '/contact/fiche/482913/index.html',
      '/contact/fiche/482913/index',
      '/contact/fiche/482913/index/',
      '/contact/fiche/482913/index/index',
      '/contact/fiche/482913/index/index.html',
      '/contact/fiche/482913/%69ndex//index',
      '/contact/fiche/482913.html',
      '/contact/fiche/%3482913/',
      '/contact/fiche/482913%2f',
      '//contact//fiche//482913/',
    ])
      expect(demandeDe(chemin), chemin).toEqual({
        genre: 'contact',
        numero: 482913,
        canonique: '/contact/fiche/482913/',
      });
    for (const chemin of [
      '/partage/affiche/482913',
      '/partage/affiche/482913/index.html',
      '/partage/affiche/482913/index',
      '/partage/affiche/482913/index/',
      '/partage/affiche/482913/index/index',
      '/partage/affiche/482913/index/index.html',
      '/partage/affiche/482913/%69ndex//index',
      '/partage/affiche/482913.html',
      '/partage/affiche/%3482913/',
    ])
      expect(demandeDe(chemin), chemin).toEqual({
        genre: 'affiche',
        numero: 482913,
        canonique: '/partage/affiche/482913/',
      });
    expect(demandeDe('/contribuer/fiche/%3482913%2ejson')).toEqual({
      genre: 'contribution',
      numero: 482913,
      canonique: '/contribuer/fiche/482913.json',
    });
    expect(demandeDe('/partage/qr/%3482913%2esvg')).toEqual({
      genre: 'qr',
      numero: 482913,
      canonique: '/partage/qr/482913.svg',
    });
    expect(demandeDe('/partage/ecoles/cs-2000-%3482913%2epng')).toEqual({
      genre: 'imagePartage',
      numero: 482913,
      canonique: '/partage/ecoles/cs-2000-482913.png',
    });

    // Chemins génériques et écritures non résolues : restent des fichiers ordinaires (et hors run_worker_first).
    for (const chemin of [
      '/contact/',
      '/contact/liaison/',
      '/contribuer/',
      '/partage/ntanova.png',
      '/carte/style.json',
    ]) {
      expect(demandeDe(chemin), chemin).toEqual({ genre: 'passe' });
      expect(
        motifsWorkerFirst.some((m) => m.test(chemin)),
        chemin,
      ).toBe(false);
    }
    for (const chemin of [
      '/contact/fiche/082913/',
      '/contact/fiche/12345/',
      '/contact/fiche/1234567/',
      '/contribuer/fiche/482913.json/',
      '/partage/qr/482913.svg/',
      '/partage/ecoles/482913.png',
      '/partage/ecoles/Cs-2000-482913.png',
      '/partage/ecoles/cs-2000-482913.png/',
    ])
      expect(demandeDe(chemin), chemin).toEqual({ genre: 'passe' });
  });

  it('n’ouvre aucune autre suite de /index, ni de suffixe HTML sur les JSON, SVG et PNG', () => {
    for (const page of [
      '/ecoles/cs-2000-482913',
      '/ecoles/482913',
      '/ecoles/cs-2000-482913/photos',
      '/contact/fiche/482913',
      '/partage/affiche/482913',
    ])
      for (const fin of [
        '/index/index/',
        '/index/index/index',
        '/index/index/index.html',
        '/index/index.html/',
        '/index/index.html.html',
        '/index.html/index',
        '/index.html/index.html',
        '/index.html/',
        '/index/autre',
        '/indexindex',
        '/INDEX/index',
      ]) {
        const { genre } = demandeDe(`${page}${fin}`);
        // Sous `/ecoles/`, un segment de plus est peut-être un lieu, jamais la fiche (ticket 316).
        const permis = page.startsWith('/ecoles/') ? ['passe', 'lieu'] : ['passe'];
        expect(permis, `${page}${fin}`).toContain(genre);
      }
    for (const fichier of [
      '/contribuer/fiche/482913.json',
      '/partage/qr/482913.svg',
      '/partage/ecoles/cs-2000-482913.png',
    ])
      for (const fin of ['/index', '/index.html', '.html', '/index/index', '/index/index.html'])
        expect(demandeDe(`${fichier}${fin}`), `${fichier}${fin}`).toEqual({ genre: 'passe' });
  });

  it('recense exactement les cinq ressources construites au manifeste', () => {
    expect(ressourceConstruite('/contact/fiche/482913/index.html')).toBe('/contact/fiche/482913/');
    expect(ressourceConstruite('/contribuer/fiche/482913.json')).toBe(
      '/contribuer/fiche/482913.json',
    );
    expect(ressourceConstruite('/partage/qr/482913.svg')).toBe('/partage/qr/482913.svg');
    expect(ressourceConstruite('/partage/affiche/482913/index.html')).toBe(
      '/partage/affiche/482913/',
    );
    expect(ressourceConstruite('/partage/ecoles/cs-2000-482913.png')).toBe(
      '/partage/ecoles/cs-2000-482913.png',
    );
    for (const autre of [
      '/contact/index.html',
      '/contribuer/index.html',
      '/partage/ntanova.png',
      '/ecoles/cs-2000-482913/index.html',
    ])
      expect(ressourceConstruite(autre), autre).toBeNull();
  });

  it.each([
    ['même instant', '2026-12-13T09:00:00.123456+00:00', '2026-12-13T09:00:00.123456Z', true],
    ['autre fuseau', '2026-12-13T09:00:00.000001Z', '2026-12-13T10:00:00.000001+01:00', true],
    ['zéros omis', '2026-12-13T09:00:00.12+00:00', '2026-12-13T09:00:00.120000+00:00', true],
    ['une microseconde', '2026-12-13T09:00:00.000001Z', '2026-12-13T09:00:00.000002Z', false],
    ['base plus ancienne', '2026-12-13T09:00:01Z', '2026-12-13T09:00:00Z', false],
    ['absente à la construction', undefined, '2026-12-13T09:00:00Z', false],
    ['nulle dans la base', '2026-12-13T09:00:00Z', null, false],
    ['absentes des deux côtés', null, null, false],
    ['invalides et identiques', 'invalide', 'invalide', false],
    ['vides et identiques', '', '', false],
    ['infinies et identiques', 'infinity', 'infinity', false],
    ['jour impossible et identique', '2026-02-30T09:00:00Z', '2026-02-30T09:00:00Z', false],
    ['sans fuseau et identiques', '2026-12-13T09:00:00', '2026-12-13T09:00:00', false],
    ['jour seul et identique', '2026-12-13', '2026-12-13', false],
  ])('fraîcheur d’une ressource, %s', (_, majConstruite, majBase, attendu) => {
    expect(ressourceFraiche({ majConstruite, majBase })).toBe(attendu);
  });

  it('construction : chaque école des ressources recensées doit avoir une version valide', () => {
    const ressources = [
      '/contact/fiche/482913/',
      '/contribuer/fiche/482913.json',
      '/partage/affiche/731590/',
      '/partage/ecoles/ecole-123456-482913.png',
      '/partage/qr/564971.svg',
    ];
    const version = '2026-12-13T09:00:00.123456+00:00';
    const toutes = { '482913': version, '731590': version, '564971': version };
    expect(numerosSansVersion(ressources, toutes)).toEqual([]);
    expect(numerosSansVersion(ressources, {})).toEqual(['482913', '731590', '564971']);
    expect(numerosSansVersion(ressources, { ...toutes, '482913': undefined })).toEqual(['482913']);
    expect(numerosSansVersion(ressources, { ...toutes, '564971': 'invalide' })).toEqual(['564971']);
  });

  it('registre : refuse une ressource construite avant retrait ou rétablissement, sans jamais rendre le HTML de la fiche', async () => {
    const r = registreDEssai();
    const servirQr = (construitLe: string) =>
      r.registre
        .fetch(
          new Request('https://registre/servir', {
            method: 'POST',
            body: JSON.stringify({
              numero: 100001,
              genre: 'qr',
              chemin: '/partage/qr/100001.svg',
              construitLe,
              montre: [],
            }),
          }),
        )
        .then((res) => res.json() as Promise<{ decision: string; html?: string }>);

    expect(await servirQr(AVANT)).toEqual({ decision: 'construite', montre: [] });
    // Même après calcul d'une fiche, la ressource reste servie comme fichier construit, jamais comme HTML de fiche.
    rendre(fiche(100001, 'calcul-fiche'));
    await r.publier(100001);
    await r.finir();
    expect(await servirQr(AVANT)).toEqual({ decision: 'construite', montre: [] });

    await r.evenement('retrait', 100001);
    expect(await servirQr(AVANT)).toEqual({ decision: 'retiree', montre: [] });

    // Rétablissement sur ancienne construction : refus provisoire (`perimee`), jamais le fichier supprimé ni le HTML de fiche.
    rendre(fiche(100001, 'retablie'));
    await r.evenement('retablissement', 100001);
    await r.finir();
    expect(await servirQr(AVANT)).toEqual({ decision: 'perimee', montre: [] });
    // Construction à jour (postérieure au rétablissement) : à nouveau servie.
    expect(await servirQr('2999-01-01T00:00:00.000Z')).toEqual({
      decision: 'construite',
      montre: [],
    });

    // Rétablissement direct (retrait + rétablissement fusionnés avant relevé) : marque aussi l'ancienne construction périmée.
    rendre(fiche(100002, 'retablie-rapide'));
    await r.evenement('retablissement', 100002);
    await r.finir();
    const qr2 = await r.registre
      .fetch(
        new Request('https://registre/servir', {
          method: 'POST',
          body: JSON.stringify({
            numero: 100002,
            genre: 'qr',
            chemin: '/partage/qr/100002.svg',
            construitLe: AVANT,
            montre: [],
          }),
        }),
      )
      .then((res) => res.json() as Promise<{ decision: string }>);
    expect(qr2).toEqual({ decision: 'perimee', montre: [] });
  });

  it('registre : une image par les écoles qui la montrent ; une page de photos d’avant un rétablissement est périmée', async () => {
    const r = registreDEssai();
    const demander = (chemin: string, corps: unknown) =>
      r.registre
        .fetch(
          new Request(`https://registre${chemin}`, { method: 'POST', body: JSON.stringify(corps) }),
        )
        .then(async (res) => ((await res.json()) as { decision: string }).decision);
    const image = (numeros: number[], construitLe = AVANT) =>
      demander('/images', { numeros, construitLe });
    const photos = () =>
      demander('/servir', {
        numero: 100001,
        genre: 'photos',
        chemin: '/ecoles/a-100001/photos/',
        construitLe: AVANT,
        montre: [],
      });
    expect(await image([100001])).toBe('construite');
    await r.evenement('retrait', 100001);
    expect(await image([100001])).toBe('retiree');
    expect(await photos()).toBe('retiree');
    // Le logo partagé reste à l'autre site.
    expect(await image([100001, 100002])).toBe('construite');
    expect(await image([])).toBe('perimee');
    rendre(fiche(100001, 'retablie'));
    await r.evenement('retablissement', 100001);
    await r.finir();
    expect(await image([100001])).toBe('perimee');
    expect(await photos()).toBe('perimee');
    expect(await image([100001], '2999-01-01T00:00:00.000Z')).toBe('construite');
  });
});

describe('lot 3b (ticket 316) : le Worker sur les cinq ressources', () => {
  const U0 = '2026-12-13T10:00:00.123456+00:00';
  const U1 = '2026-12-13T10:05:00.654321+00:00';
  const FICHIERS: Record<
    string,
    { corps: string | Uint8Array; type: string; etag: string; extra?: Record<string, string> }
  > = {
    '/contact/fiche/482913/': {
      corps: '<html><title>Contact · École A</title></html>',
      type: 'text/html; charset=utf-8',
      etag: '"etag-contact-a"',
    },
    '/contribuer/fiche/482913.json': {
      corps: '{"numero":"482913","nom":"École A"}',
      type: 'application/json; charset=utf-8',
      etag: '"etag-contrib-a"',
      extra: { 'X-Robots-Tag': 'noindex' },
    },
    '/partage/qr/482913.svg': {
      corps: '<svg><title>QR École A</title></svg>',
      type: 'image/svg+xml; charset=utf-8',
      etag: '"etag-qr-a"',
    },
    '/partage/affiche/482913/': {
      corps: '<html><title>Affiche · École A</title></html>',
      type: 'text/html; charset=utf-8',
      etag: '"etag-affiche-a"',
    },
    '/partage/ecoles/cs-2000-482913.png': {
      corps: new Uint8Array([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]),
      type: 'image/png',
      etag: '"etag-png-a"',
    },
    '/contact/': {
      corps: '<html><title>Contact générique</title></html>',
      type: 'text/html; charset=utf-8',
      etag: '"etag-contact-gen"',
    },
    '/contribuer/': {
      corps: '<html><title>Contribuer générique</title></html>',
      type: 'text/html; charset=utf-8',
      etag: '"etag-contrib-gen"',
    },
    '/partage/ntanova.png': {
      corps: new Uint8Array([0x89, 0x50, 0x4e, 0x47]),
      type: 'image/png',
      etag: '"etag-partage-gen"',
    },
  };

  function monterWorker() {
    const r = registreDEssai();
    const lecturesAssets: string[] = [];
    etatBase.coupee = false;
    etatBase.publiees = new Map([
      [482913, U0],
      [731590, U0],
    ]);
    etatManifeste.courant = {
      construitLe: '2026-12-13T10:01:00.000Z',
      jour: '2026-12-13',
      entetes: { 'X-Content-Type-Options': 'nosniff', 'X-Frame-Options': 'DENY' },
      fichiers: new Set(['/partage/ecoles/cs-2000-482913.png']),
      // Même si la fiche avait une entrée de renvoi (fusion), les cinq ressources ne la réutilisent jamais.
      pages: {
        '/ecoles/cs-2000-482913/': {
          numero: 482913,
          genre: 'fiche',
          renvoi: true,
          montre: [731590],
        },
      },
      ressources: new Set([
        '/contact/fiche/482913/',
        '/contribuer/fiche/482913.json',
        '/partage/qr/482913.svg',
        '/partage/affiche/482913/',
        '/partage/ecoles/cs-2000-482913.png',
      ]),
      affichesLogo: { '482913': null },
      versions: { '482913': U0, '731590': U0 },
    };
    const env = {
      PUBLICATION_DROITS: 'base',
      PUBLICATION_PERIMETRE: 'tout',
      REGISTRE: {
        idFromName: () => 'publication',
        get: () => ({
          fetch: (entree: string | Request, init?: RequestInit) =>
            r.registre.fetch(typeof entree === 'string' ? new Request(entree, init) : entree),
        }),
      },
      ASSETS: {
        fetch: async (entree: string | Request, init?: RequestInit) => {
          const req = typeof entree === 'string' ? new Request(entree, init) : entree;
          const chemin = new URL(req.url).pathname;
          lecturesAssets.push(`${req.method} ${chemin}`);
          if (chemin === '/__fiche-absente__')
            return new Response(
              req.method === 'HEAD'
                ? null
                : '<html><title>Page introuvable · NTanova</title></html>',
              {
                status: 404,
                headers: { 'Content-Type': 'text/html; charset=utf-8', ETag: '"etag-404"' },
              },
            );
          // Comme Cloudflare (`auto-trailing-slash`) : le double index d'une page construite y renvoie.
          const double = /^(.+\/)index\/index(?:\.html)?$/.exec(chemin)?.[1];
          if (double && FICHIERS[double])
            return new Response(null, { status: 307, headers: { Location: `${double}index` } });
          const f = FICHIERS[chemin];
          if (!f)
            return new Response('<html><title>Page introuvable · NTanova</title></html>', {
              status: 404,
              headers: { 'Content-Type': 'text/html; charset=utf-8' },
            });
          const headers: Record<string, string> = {
            'Content-Type': f.type,
            'Cache-Control': 'public, max-age=0, must-revalidate',
            ETag: f.etag,
            'X-Content-Type-Options': 'nosniff',
            ...f.extra,
          };
          if (req.headers.get('If-None-Match') === f.etag)
            return new Response(null, { status: 304, headers });
          return new Response(req.method === 'HEAD' ? null : (f.corps as BodyInit), {
            status: 200,
            headers,
          });
        },
      },
    } as unknown as EnvPublication;
    const demander = (chemin: string, init?: RequestInit) =>
      worker.fetch(new Request(`https://ntanova.com${chemin}`, init), env, {
        waitUntil: () => {},
      });
    return { r, env, demander, lecturesAssets };
  }

  it('préserve le format, le contenu, le type MIME, HEAD, 304 et les variantes quand la ressource est autorisée', async () => {
    const { demander } = monterWorker();
    for (const [, chemin] of CINQ_RESSOURCES) {
      const f = FICHIERS[chemin]!;
      const get = await demander(chemin);
      expect(get.status, chemin).toBe(200);
      expect(get.headers.get('Content-Type'), chemin).toBe(f.type);
      expect(get.headers.get('X-NTanova-Fiche'), chemin).toBe('construite');
      const octets = new Uint8Array(await get.arrayBuffer());
      const attendu = typeof f.corps === 'string' ? new TextEncoder().encode(f.corps) : f.corps;
      expect(octets, chemin).toEqual(attendu);
      if (chemin === '/contribuer/fiche/482913.json')
        expect(get.headers.get('X-Robots-Tag')).toBe('noindex');

      const head = await demander(chemin, { method: 'HEAD' });
      expect(head.status, `HEAD ${chemin}`).toBe(200);
      expect(head.headers.get('Content-Type'), `HEAD ${chemin}`).toBe(f.type);
      expect((await head.arrayBuffer()).byteLength, `HEAD ${chemin}`).toBe(0);

      const cond = await demander(chemin, { headers: { 'If-None-Match': f.etag } });
      expect(cond.status, `304 ${chemin}`).toBe(304);
      expect(cond.headers.get('X-NTanova-Fiche'), `304 ${chemin}`).toBe('construite');
    }

    // Variante d'URL d'une ressource présente : 307 vers la canonique en conservant les paramètres.
    const varContact = await demander('/contact/fiche/482913?sujet=ecole');
    expect(varContact.status).toBe(307);
    expect(varContact.headers.get('Location')).toBe('/contact/fiche/482913/?sujet=ecole');
    expect(varContact.headers.get('Cache-Control')).toBe('no-store');

    // Un fichier absent reste absent (y compris sans barre finale) : jamais de 307 ni de 503.
    for (const absent of [
      '/partage/affiche/731590/',
      '/partage/affiche/731590',
      '/partage/affiche/731590/index.html',
      '/partage/ecoles/mauvais-slug-482913.png',
    ]) {
      const r = await demander(absent);
      expect(r.status, absent).toBe(404);
      expect(r.headers.get('Location'), absent).toBeNull();
      expect(r.headers.get('Cache-Control'), absent).toBe('no-store');
    }
  });

  it('ferme les cinq ressources en 404 neutre dès le retrait (avant relevé), y compris HEAD, 304 et variantes', async () => {
    const { demander, lecturesAssets } = monterWorker();
    etatBase.publiees.delete(482913);
    const variantes = [
      ...CINQ_RESSOURCES.map(([, c]) => c),
      '/contact/fiche/482913',
      '/contact/fiche/482913/index.html',
      '/contact/fiche/482913/index',
      '/contact/fiche/482913.html',
      '/contact/fiche/%3482913/?sujet=ecole',
      '/contribuer/fiche/482913%2ejson',
      '/partage/qr/%3482913.svg',
      '/partage/affiche/482913',
      '/partage/affiche/482913/index',
      '/partage/ecoles/cs-2000-%3482913.png',
    ];
    for (const chemin of variantes) {
      const etag =
        FICHIERS[
          demandeDe(chemin).genre !== 'passe'
            ? (demandeDe(chemin) as { canonique: string }).canonique
            : ''
        ]?.etag;
      const r = await demander(chemin, etag ? { headers: { 'If-None-Match': etag } } : undefined);
      expect(r.status, chemin).toBe(404);
      expect(r.headers.get('Location'), chemin).toBeNull();
      expect(r.headers.get('ETag'), chemin).toBeNull();
      expect(r.headers.get('Cache-Control'), chemin).toBe('no-store');
      expect(r.headers.get('X-NTanova-Fiche'), chemin).toBe('absente');
      const corps = await r.text();
      expect(corps, chemin).toContain('Page introuvable');
      expect(corps, chemin).not.toContain('École A');
      expect(corps, chemin).not.toContain('482913');

      const h = await demander(chemin, { method: 'HEAD' });
      expect(h.status, `HEAD ${chemin}`).toBe(404);
      expect((await h.arrayBuffer()).byteLength, `HEAD ${chemin}`).toBe(0);
    }
    // Seul `/__fiche-absente__` a été lu dans ASSETS, jamais aucun des cinq fichiers de l'école retirée.
    expect(lecturesAssets.every((l) => l.endsWith(' /__fiche-absente__'))).toBe(true);
  });

  it('double index du contact et de l’affiche : refus dès le premier saut, renvoi en un saut si autorisé', async () => {
    const { demander, lecturesAssets } = monterWorker();
    const complet = {
      ...etatManifeste.courant!,
      ressources: new Set([...etatManifeste.courant!.ressources!, '/contact/fiche/731590/']),
    };
    etatManifeste.courant = complet;
    const A = ['/contact/fiche/482913/', '/partage/affiche/482913/'];
    const TEMOIN = '/contact/fiche/731590/';
    const INCONNUES = ['/contact/fiche/999999/', '/partage/affiche/999999/'];
    /** Le statut attendu, sous toutes les formes de la demande ; un renvoi mène droit à la canonique. */
    const verifier = async (pages: string[], statut: 307 | 404 | 503) => {
      for (const page of pages)
        for (const fin of ['index/index', 'index/index.html'])
          for (const init of [
            {},
            { method: 'HEAD' },
            { headers: { 'If-None-Match': '*' } },
            { headers: { Range: 'bytes=0-9' } },
          ]) {
            const rep = await demander(`${page}${fin}?sujet=ecole`, init);
            const nom = `${JSON.stringify(init)} ${page}${fin}`;
            expect(rep.status, nom).toBe(statut);
            expect(rep.headers.get('Location'), nom).toBe(
              statut === 307 ? `${page}?sujet=ecole` : null,
            );
            expect(rep.headers.get('Cache-Control'), nom).toBe('no-store');
            for (const entete of ['ETag', 'Content-Range'])
              expect(rep.headers.get(entete), nom).toBeNull();
            expect(await rep.text(), nom).not.toMatch(/École A|482913/);
          }
    };
    await verifier([...A, TEMOIN], 307);

    etatBase.publiees.delete(482913);
    await verifier([...A, ...INCONNUES], 404);
    await verifier([TEMOIN], 307);

    etatBase.publiees.set(482913, U1);
    await verifier(A, 503);
    await verifier([TEMOIN], 307);

    etatBase.coupee = true;
    await verifier([...A, TEMOIN], 503);

    etatBase.coupee = false;
    etatBase.publiees.set(482913, U0);
    await verifier([...A, TEMOIN], 307);
    expect(lecturesAssets.filter((l) => l.includes('/index'))).toEqual([]);
  });

  it('distingue panne générale (503) et retrait connu (404), sans bloquer les chemins génériques', async () => {
    const { r, demander } = monterWorker();
    await r.evenement('retrait', 482913);
    etatBase.publiees.delete(482913);
    etatBase.coupee = true;

    // Retrait connu du registre : 404 neutre même pendant la panne de la base.
    for (const [, chemin] of CINQ_RESSOURCES) {
      const rep = await demander(chemin, { headers: { 'If-None-Match': FICHIERS[chemin]!.etag } });
      expect(rep.status, `retrait en panne ${chemin}`).toBe(404);
      expect(rep.headers.get('X-NTanova-Fiche')).toBe('absente');
    }

    // École témoin publiée (droit inconnu en panne) : 503 neutre.
    const temoin = await demander('/contact/fiche/731590/');
    expect(temoin.status).toBe(503);
    expect(temoin.headers.get('Cache-Control')).toBe('no-store');
    expect(temoin.headers.get('Retry-After')).toBe('30');
    expect(temoin.headers.get('X-NTanova-Fiche')).toBe('indisponible');
    const hTemoin = await demander('/contact/fiche/731590/', { method: 'HEAD' });
    expect(hTemoin.status).toBe(503);
    expect((await hTemoin.arrayBuffer()).byteLength).toBe(0);

    // Chemins génériques : servis par ASSETS sans blocage.
    for (const gen of ['/contact/', '/contribuer/', '/partage/ntanova.png']) {
      const rep = await demander(gen);
      expect(rep.status, gen).toBe(200);
      expect(rep.headers.get('X-NTanova-Fiche'), gen).toBeNull();
    }
  });

  it('refuse provisoirement (503) une version supprimée après rétablissement rapide avec modification, jusqu’à construction à jour', async () => {
    const { demander } = monterWorker();
    // Retrait, modification puis rétablissement avant le prochain relevé : le numéro est de nouveau public, mais `updated_at` a changé.
    etatBase.publiees.set(482913, U1);
    for (const [, chemin] of CINQ_RESSOURCES) {
      const f = FICHIERS[chemin]!;
      const rep = await demander(chemin, { headers: { 'If-None-Match': f.etag } });
      expect(rep.status, `périmée ${chemin}`).toBe(503);
      expect(rep.headers.get('Cache-Control'), chemin).toBe('no-store');
      expect(rep.headers.get('X-NTanova-Fiche'), chemin).toBe('indisponible');
      const corps = await rep.text();
      expect(corps, chemin).not.toContain('École A');
      expect(corps, chemin).not.toContain('482913');
    }

    // Nouvelle construction à jour portant U1 : les cinq ressources redeviennent servies en 200.
    etatManifeste.courant = {
      ...etatManifeste.courant!,
      construitLe: '2026-12-13T10:06:00.000Z',
      versions: { '482913': U1, '731590': U0 },
    };
    for (const [, chemin] of CINQ_RESSOURCES) {
      const rep = await demander(chemin);
      expect(rep.status, `à jour ${chemin}`).toBe(200);
      expect(rep.headers.get('Content-Type'), chemin).toBe(FICHIERS[chemin]!.type);
    }
  });

  const sans = (m: Manifeste, ...champs: (keyof Manifeste)[]) =>
    Object.fromEntries(
      Object.entries(m).filter(([c]) => !champs.includes(c as keyof Manifeste)),
    ) as unknown as Manifeste;
  it.each<[string, (m: Manifeste) => Manifeste, string | null]>([
    ['manifeste d’avant les versions', (m) => sans(m, 'versions'), U0],
    ['manifeste d’avant le ticket 316', (m) => sans(m, 'versions', 'ressources'), U0],
    ['manifeste partiel', (m) => ({ ...m, versions: { '731590': U0 } }), U0],
    ['version construite invalide', (m) => ({ ...m, versions: { '482913': 'invalide' } }), U0],
    [
      'versions invalides et identiques',
      (m) => ({ ...m, versions: { '482913': 'invalide' } }),
      'invalide',
    ],
    ['ligne publiée sans version', (m) => m, null],
    ['une microseconde d’écart', (m) => m, '2026-12-13T10:00:00.123457+00:00'],
  ])(
    'fraîcheur non prouvée, %s : 503 neutre, jamais 200, 304 ni renvoi ; un retrait reste 404',
    async (_, changer, majBase) => {
      const { demander, lecturesAssets } = monterWorker();
      const complet = etatManifeste.courant!;
      etatManifeste.courant = changer(complet);
      etatBase.publiees.set(482913, majBase);
      const demandes = CINQ_RESSOURCES.flatMap(([, chemin]): [string, RequestInit?][] => {
        const conditionnelle = { headers: { 'If-None-Match': FICHIERS[chemin]!.etag } };
        return [
          [chemin],
          [chemin, { method: 'HEAD' }],
          [chemin, conditionnelle],
          [chemin, { method: 'HEAD', ...conditionnelle }],
        ];
      });
      const tous: [string, RequestInit?][] = [
        ...demandes,
        ['/contact/fiche/482913'],
        ['/partage/affiche/482913/index.html'],
      ];
      const verifier = async (statut: number) => {
        for (const [chemin, init] of tous) {
          const nom = `${init?.method ?? 'GET'} ${chemin}`;
          const rep = await demander(chemin, init);
          expect(rep.status, nom).toBe(statut);
          expect(rep.headers.get('Cache-Control'), nom).toBe('no-store');
          expect(rep.headers.get('Location'), nom).toBeNull();
          expect(rep.headers.get('ETag'), nom).toBeNull();
          const corps = await rep.text();
          expect(corps, nom).not.toContain('École A');
          expect(corps, nom).not.toContain('482913');
        }
      };
      await verifier(503);
      // Aucun des cinq fichiers n'est lu ; au plus, un manifeste sans recensement fait vérifier leur présence, sans corps.
      expect(lecturesAssets.filter((l) => l.startsWith('GET ') && l.includes('482913'))).toEqual(
        [],
      );
      // Un fichier absent reste absent, les chemins génériques restent servis.
      expect((await demander('/partage/ecoles/mauvais-slug-482913.png')).status).toBe(404);
      expect((await demander('/contact/')).status).toBe(200);

      // Retrait confirmé par la base : 404, pas 503.
      etatBase.publiees.delete(482913);
      await verifier(404);

      // Les deux versions redeviennent valides et identiques : les ressources reviennent.
      etatManifeste.courant = complet;
      etatBase.publiees.set(482913, U0);
      for (const [, chemin] of CINQ_RESSOURCES)
        expect((await demander(chemin)).status, `retour ${chemin}`).toBe(200);
    },
  );

  // Ticket 316, ressources associées : un changement d'horaires (ou de numéro public de contact, d'équipements, de logo) fait avancer
  // `updated_at` sans toucher à ce que disent le contact prérempli, la donnée de contribution et le QR. Seule leur identité les juge ;
  // l'image de partage et l'affiche, qui disent bien davantage, restent jugées par la seule date.
  const LIGNE: LigneDIdentite = {
    id: 'campus-a',
    public_number: 482913,
    institution_name: 'École A',
    label: null,
    slug: 'cs-2000',
    neighbourhood: 'Quartier exemple',
    division_id: 'division-a',
    division_names: ['Congo', 'Pointe-Noire', 'Tié-Tié'],
    verification_state: 'verifiee',
  };
  const D_IDENTITE = CINQ_RESSOURCES.filter(([, , genre]) =>
    ['contact', 'contribution', 'qr'].includes(genre),
  ).map(([, chemin]) => chemin);
  const DE_DATE = CINQ_RESSOURCES.filter(
    ([, , genre]) => !['contact', 'contribution', 'qr'].includes(genre),
  ).map(([, chemin]) => chemin);
  const lecturesDIdentite = () => etatBase.lectures.filter((l) => l.startsWith('identites'));
  /** Le Worker de `monterWorker`, la construction ayant écrit l'identité de `LIGNE` et la base la disant encore. */
  async function monterAvecIdentite() {
    const monte = monterWorker();
    etatManifeste.courant = {
      ...etatManifeste.courant!,
      identites: { '482913': await empreinteDIdentite(identiteDeLigne(LIGNE)) },
    };
    etatBase.identites = new Map([[482913, identiteDeLigne(LIGNE)]]);
    etatBase.identitesCoupees = false;
    etatBase.lectures = [];
    return monte;
  }
  /** Le refus attendu : 503 neutre, sans cache, sans validateur, sans rien de l'école. */
  async function verifierRefus(
    demander: ReturnType<typeof monterWorker>['demander'],
    chemin: string,
    init?: RequestInit,
  ) {
    const nom = `${init?.method ?? 'GET'}${init?.headers ? ' conditionnelle' : ''} ${chemin}`;
    const rep = await demander(chemin, init);
    expect(rep.status, nom).toBe(503);
    expect(rep.headers.get('Cache-Control'), nom).toBe('no-store');
    expect(rep.headers.get('Location'), nom).toBeNull();
    expect(rep.headers.get('ETag'), nom).toBeNull();
    expect(rep.headers.get('X-NTanova-Fiche'), nom).toBe('indisponible');
    const corps = await rep.text();
    expect(corps, nom).not.toContain('École A');
    expect(corps, nom).not.toContain('482913');
  }

  it('rien n’a bougé depuis la construction : les cinq ressources sont servies, sans lecture d’identité', async () => {
    const { demander } = await monterAvecIdentite();
    for (const [, chemin] of CINQ_RESSOURCES)
      expect((await demander(chemin)).status, chemin).toBe(200);
    expect(lecturesDIdentite()).toEqual([]);
  });

  it('des horaires changés font avancer `updated_at` seul : contact, contribution et QR restent servis ; l’image de partage et l’affiche attendent la construction', async () => {
    const { demander } = await monterAvecIdentite();
    etatBase.publiees.set(482913, U1);
    for (const chemin of D_IDENTITE) {
      const f = FICHIERS[chemin]!;
      const get = await demander(chemin);
      expect(get.status, chemin).toBe(200);
      expect(get.headers.get('X-NTanova-Fiche'), chemin).toBe('construite');
      expect(get.headers.get('Content-Type'), chemin).toBe(f.type);
      expect(get.headers.get('ETag'), chemin).toBe(f.etag);
      expect(await get.text(), chemin).toBe(f.corps);
      const head = await demander(chemin, { method: 'HEAD' });
      expect(head.status, `HEAD ${chemin}`).toBe(200);
      expect((await head.arrayBuffer()).byteLength, `HEAD ${chemin}`).toBe(0);
      const cond = await demander(chemin, { headers: { 'If-None-Match': f.etag } });
      expect(cond.status, `304 ${chemin}`).toBe(304);
      const condHead = await demander(chemin, {
        method: 'HEAD',
        headers: { 'If-None-Match': f.etag },
      });
      expect(condHead.status, `304 HEAD ${chemin}`).toBe(304);
    }
    // Une seule lecture, bornée à l'identité, par demande : quatre variantes de chacune des trois.
    expect(lecturesDIdentite()).toEqual(Array(12).fill('identites 482913'));
    for (const chemin of DE_DATE) {
      await verifierRefus(demander, chemin);
      await verifierRefus(demander, chemin, { method: 'HEAD' });
      await verifierRefus(demander, chemin, {
        headers: { 'If-None-Match': FICHIERS[chemin]!.etag },
      });
    }
    // Les deux autres n'ouvrent aucune lecture d'identité : elles ne s'y jugent jamais.
    expect(lecturesDIdentite()).toHaveLength(12);
  });

  it.each<[string, Partial<LigneDIdentite>]>([
    ['nom', { institution_name: 'École A renommée' }],
    ['étiquette', { label: 'Annexe' }],
    ['quartier', { neighbourhood: 'Autre quartier' }],
    ['adresse de la fiche', { slug: 'cs-2000-renommee' }],
    ['division', { division_id: 'division-b' }],
    ['noms de la division', { division_names: ['Congo', 'Pointe-Noire', 'Ngoyo'] }],
    ['identifiant du campus', { id: 'campus-b' }],
    ['état de la fiche, donc motif de Contact', { verification_state: 'relevee' }],
  ])(
    'identité changée (%s) avec `updated_at` : les cinq ressources restent fermées (503), jamais servies',
    async (_, changement) => {
      const { demander } = await monterAvecIdentite();
      etatBase.publiees.set(482913, U1);
      etatBase.identites.set(482913, identiteDeLigne({ ...LIGNE, ...changement }));
      for (const [, chemin] of CINQ_RESSOURCES) {
        await verifierRefus(demander, chemin);
        await verifierRefus(demander, chemin, { method: 'HEAD' });
        await verifierRefus(demander, chemin, {
          headers: { 'If-None-Match': FICHIERS[chemin]!.etag },
        });
      }
    },
  );

  it('lecture d’identité refusée, ou fiche disparue entre les deux lectures : 503 neutre, jamais le fichier ; elle revient avec la base', async () => {
    const { demander } = await monterAvecIdentite();
    etatBase.publiees.set(482913, U1);
    etatBase.identitesCoupees = true;
    for (const chemin of D_IDENTITE) await verifierRefus(demander, chemin);
    etatBase.identitesCoupees = false;
    etatBase.identites.delete(482913);
    for (const chemin of D_IDENTITE) await verifierRefus(demander, chemin);
    etatBase.identites.set(482913, identiteDeLigne(LIGNE));
    for (const chemin of D_IDENTITE) expect((await demander(chemin)).status, chemin).toBe(200);
  });

  it.each<[string, (m: Manifeste) => Manifeste]>([
    ['manifeste d’avant les identités', (m) => sans(m, 'identites')],
    [
      'manifeste sans l’identité de cette école',
      (m) => ({ ...m, identites: { '731590': 'a'.repeat(32) } }),
    ],
    ['identité construite vide', (m) => ({ ...m, identites: { '482913': '' } })],
  ])(
    '%s : seule la date juge, jamais d’assouplissement ni de lecture d’identité inutile',
    async (_, changer) => {
      const { demander } = await monterAvecIdentite();
      etatManifeste.courant = changer(etatManifeste.courant!);
      etatBase.publiees.set(482913, U1);
      for (const chemin of D_IDENTITE) await verifierRefus(demander, chemin);
      expect(lecturesDIdentite()).toEqual([]);
    },
  );

  it.each<[string, string | null, (m: Manifeste) => Manifeste]>([
    ['ligne publiée sans version', null, (m) => m],
    ['version de la base invalide', 'invalide', (m) => m],
    ['version construite invalide', U1, (m) => ({ ...m, versions: { '482913': 'invalide' } })],
    ['version construite absente', U1, (m) => ({ ...m, versions: {} })],
  ])('%s : l’identité inchangée ne prouve rien (503)', async (_, majBase, changer) => {
    const { demander } = await monterAvecIdentite();
    etatManifeste.courant = changer(etatManifeste.courant!);
    etatBase.publiees.set(482913, majBase);
    for (const chemin of D_IDENTITE) await verifierRefus(demander, chemin);
  });

  it('retrait confirmé : 404 ; base injoignable : 503 ; dans les deux cas, l’identité n’est jamais lue', async () => {
    const { demander } = await monterAvecIdentite();
    etatBase.publiees.delete(482913);
    for (const chemin of D_IDENTITE) {
      for (const init of [{}, { method: 'HEAD' }]) {
        const rep = await demander(chemin, init);
        expect(rep.status, chemin).toBe(404);
        expect(rep.headers.get('X-NTanova-Fiche'), chemin).toBe('absente');
      }
    }
    etatBase.publiees.set(482913, U1);
    etatBase.coupee = true;
    for (const chemin of D_IDENTITE) await verifierRefus(demander, chemin);
    expect(lecturesDIdentite()).toEqual([]);
  });
});

// Les anciennes adresses d'une école se jugent de même au périmètre `fiches` et au périmètre `tout` : la base, jamais le renvoi construit.
describe.each(['tout', 'fiches'] as const)(
  'lot 3b (ticket 316) : les anciennes adresses des écoles, périmètre %s',
  (perimetre) => {
    const T = 400001; // témoin
    const A = 400002; // renommée après la construction ; « complexe-ancien » était déjà une adresse d'avant
    const B = 400006; // reprend un nom d'avant de A
    const D = 400010; // doublon fusionné dans K
    const K = 400011;
    const L = 400012;
    const TT = ['congo', 'pointe-noire', 'tie-tie'];
    const NG = ['congo', 'pointe-noire', 'ngoyo'];
    const page = (titre: string, chemin: string) =>
      `<html><head><title>${titre} · NTanova</title><link rel="canonical" href="${chemin}"></head><body><a href="${chemin}">${titre}</a></body></html>`;
    const renvoi = (vers: string) =>
      `<html><head><meta http-equiv="refresh" content="0; url=${vers}"><link rel="canonical" href="${vers}"></head><body><a href="${vers}">Voir la page</a></body></html>`;
    const FICHIERS: Record<string, string> = {
      '/ecoles/temoin-400001/': page('Témoin', '/ecoles/temoin-400001/'),
      '/ecoles/400001/': renvoi('/ecoles/temoin-400001/'),
      '/ecoles/complexe-beta-400002/': page('Complexe Beta', '/ecoles/complexe-beta-400002/'),
      '/ecoles/400002/': renvoi('/ecoles/complexe-beta-400002/'),
      '/ecoles/complexe-ancien-400002/': renvoi('/ecoles/complexe-beta-400002/'),
      '/ecoles/doublon-400010/': page('École Doublon', '/ecoles/doublon-400010/'),
      '/ecoles/400010/': renvoi('/ecoles/doublon-400010/'),
      '/ecoles/gardee-400011/': page('École Gardée', '/ecoles/gardee-400011/'),
      '/ecoles/400011/': renvoi('/ecoles/gardee-400011/'),
      '/ecoles/congo/pointe-noire/tie-tie/complexe-beta/': renvoi('/ecoles/complexe-beta-400002/'),
      '/ecoles/tie-tie/complexe-beta/': renvoi('/ecoles/complexe-beta-400002/'),
      '/ecoles/tie-tie/doublon/': renvoi('/ecoles/doublon-400010/'),
      // Comme le site statique, qui donne au nom repris l'école qui le porte aujourd'hui (B1, contre-vérification du pilote).
      '/ecoles/congo/pointe-noire/tie-tie/ecole-six/': renvoi('/ecoles/ecole-six-400006/'),
      '/ecoles/tie-tie/ecole-six/': renvoi('/ecoles/ecole-six-400006/'),
      // Un doublon déjà fusionné à la construction : son adresse d'avant renvoie à l'école gardée (B2).
      '/ecoles/congo/pointe-noire/tie-tie/doublon/': renvoi('/ecoles/gardee-400011/'),
    };
    // Les écoles qui revendiquaient chacune à la construction, chacune par son numéro.
    const ANCIENNES: Record<string, number[]> = {
      'congo/pointe-noire/tie-tie/complexe-beta': [A],
      'tie-tie/complexe-beta': [A],
      'tie-tie/doublon': [D],
    };

    function monterFiches({ anciennes = true } = {}) {
      const r = registreDEssai();
      const attentes: Promise<unknown>[] = [];
      calculs.length = 0;
      etatBase.coupee = false;
      etatBase.publiees = new Map([T, A, D, K, L].map((n) => [n, null]));
      etatBase.noms = new Map([
        [T, 'temoin'],
        [A, 'complexe-beta'],
        [D, 'doublon'],
        [K, 'gardee'],
        [L, 'autre-gardee'],
      ]);
      etatBase.lieux = new Map([T, A, D, K, L].map((n) => [n, TT]));
      etatBase.anciennes = [{ numero: A, slug: 'complexe-ancien', adresse: TT }];
      etatBase.fusions = [];
      etatBase.lectures = [];
      const pages: Manifeste['pages'] = {};
      for (const [chemin, html] of Object.entries(FICHIERS)) {
        const p = pageConstruite(`${chemin}index.html`, html);
        if (p) (pages as Record<string, (typeof pages)[string]>)[p[0]] = p[1];
      }
      etatManifeste.courant = {
        construitLe: AVANT,
        jour: '2026-12-14',
        entetes: { 'X-Content-Type-Options': 'nosniff' },
        fichiers: new Set<string>(),
        pages,
        lieux: new Set(['congo/pointe-noire/tie-tie', 'tie-tie']),
        ...(anciennes ? { anciennes: ANCIENNES } : {}),
      };
      const env = {
        PUBLICATION_DROITS: 'base',
        PUBLICATION_PERIMETRE: perimetre,
        REGISTRE: {
          idFromName: () => 'publication',
          get: () => ({
            fetch: (entree: string | Request, init?: RequestInit) =>
              r.registre.fetch(typeof entree === 'string' ? new Request(entree, init) : entree),
          }),
        },
        ASSETS: {
          fetch: async (entree: string | Request, init?: RequestInit) => {
            const req = typeof entree === 'string' ? new Request(entree, init) : entree;
            const chemin = new URL(req.url).pathname;
            const corps = FICHIERS[chemin];
            if (!corps)
              return new Response('<html><title>Page introuvable · NTanova</title></html>', {
                status: 404,
                headers: { 'Content-Type': 'text/html; charset=utf-8', ETag: '"etag-404"' },
              });
            const headers = {
              'Content-Type': 'text/html; charset=utf-8',
              'Cache-Control': 'public, max-age=0, must-revalidate',
              ETag: `"f${chemin.length}"`,
            };
            if (req.headers.get('If-None-Match') === headers.ETag)
              return new Response(null, { status: 304, headers });
            return new Response(req.method === 'HEAD' ? null : corps, { headers });
          },
        },
      } as unknown as EnvPublication;
      const demander = (chemin: string, init?: RequestInit) =>
        worker.fetch(new Request(`https://ntanova.com${chemin}`, init), env, {
          waitUntil: (p: Promise<unknown>) => void attentes.push(p),
        });
      const finir = async () => {
        await Promise.all(attentes.splice(0));
        await r.finir();
      };
      return { r, demander, finir };
    }
    /** Un renvoi d'un saut, sans stockage ni ETag, qui garde les paramètres. */
    async function renvoieVers(reponse: Response, vers: string) {
      expect(
        [reponse.status, reponse.headers.get('Location'), reponse.headers.get('Cache-Control')],
        vers,
      ).toEqual([307, vers, 'no-store']);
      expect(reponse.headers.get('ETag')).toBeNull();
      expect(await reponse.text()).toBe('');
    }
    /** Un refus neutre : rien de la page d'avant, rien qui nomme l'école. */
    async function refuse(reponse: Response, statut: 404 | 503, interdits: string[] = []) {
      expect([
        reponse.status,
        reponse.headers.get('Cache-Control'),
        reponse.headers.get('ETag'),
      ]).toEqual([statut, 'no-store', null]);
      expect(reponse.headers.get('Location')).toBeNull();
      const corps = await reponse.text();
      for (const mot of interdits) expect(corps).not.toContain(mot);
    }

    beforeEach(() => {
      calculs.length = 0;
    });

    it('sert la construction telle quelle quand rien n’a changé : fiche, lien court, adresse d’avant en un saut', async () => {
      const { demander } = monterFiches();
      const fiche = await demander('/ecoles/complexe-beta-400002/');
      expect([fiche.status, fiche.headers.get('X-NTanova-Fiche')]).toEqual([200, 'construite']);
      expect(await fiche.text()).toContain('Complexe Beta');
      const court = await demander('/ecoles/400002/');
      expect([court.status, court.headers.get('X-NTanova-Fiche')]).toEqual([200, 'construite']);
      await renvoieVers(
        await demander('/ecoles/complexe-ancien-400002/?depuis=qr&utm_source=affiche'),
        '/ecoles/complexe-beta-400002/?depuis=qr&utm_source=affiche',
      );
      // Une autre écriture du lien court renvoie d'abord au lien court, comme les fichiers.
      await renvoieVers(
        await demander('/ecoles/400002/index.html?depuis=qr'),
        '/ecoles/400002/?depuis=qr',
      );
      await renvoieVers(
        await demander('/ecoles/tie-tie/complexe-beta/?depuis=qr'),
        '/ecoles/complexe-beta-400002/?depuis=qr',
      );
      // Un nom jamais porté par cette fiche, ni construit pour elle : aucune adresse.
      await refuse(await demander('/ecoles/complexe-inconnu-400002/'), 404);
    });

    const copie = async (titre: string, slug: string, identite = slug) =>
      page(titre, `/ecoles/${slug}-400002/`).replace(
        '<body>',
        `<body><span hidden data-preuve-fiche="${await preuveDeFiche(identite, null, false)}"></span>`,
      );

    it('répare la copie à slug constant avant de juger les ETag de GET et HEAD', async () => {
      const { demander, finir } = monterFiches();
      etatManifeste.courant = { ...etatManifeste.courant!, images: {} };
      const slug = 'complexe-delta';
      const chemin = `/ecoles/${slug}-400002/`;
      etatBase.noms.set(A, slug);
      etatBase.identites.delete(A);
      rendre({ chemin, html: await copie('Ancien titre', slug), revision: null });
      await refuse(await demander(chemin), 503);
      await finir();
      let etag = (await demander(chemin)).headers.get('ETag')!;
      expect(etag).toBeTruthy();
      for (const method of ['GET', 'HEAD']) {
        const titre = 'Correction ' + method;
        etatBase.identites.set(A, titre);
        rendre({ chemin, html: await copie(titre, slug, titre), revision: null });
        const r = await demander(chemin, { method, headers: { 'If-None-Match': etag } });
        expect(r.status).toBe(200);
        expect(r.headers.get('ETag')).not.toBe(etag);
        etag = r.headers.get('ETag')!;
        expect(await (await demander(chemin)).text()).toContain(titre);
        expect(
          (await demander(chemin, { method, headers: { 'If-None-Match': etag } })).status,
        ).toBe(304);
      }
      etatBase.identites.delete(A);
    });

    it('renommée après la construction, deux fois : chaque ancienne adresse mène en un saut au nom d’aujourd’hui, jamais à la page d’avant', async () => {
      const { demander, finir } = monterFiches();
      etatManifeste.courant = { ...etatManifeste.courant!, images: {} };
      const avant = await demander('/ecoles/complexe-beta-400002/');
      const etag = avant.headers.get('ETag')!;
      etatBase.noms.set(A, 'complexe-gamma');
      etatBase.anciennes.push({ numero: A, slug: 'complexe-beta', adresse: TT });
      etatBase.noms.set(A, 'complexe-delta');
      etatBase.anciennes.push({ numero: A, slug: 'complexe-gamma', adresse: TT });
      const ici = '/ecoles/complexe-delta-400002/';
      for (const ancienne of [
        '/ecoles/complexe-beta-400002/',
        '/ecoles/complexe-beta-400002/index.html',
        '/ecoles/complexe-ancien-400002/',
        '/ecoles/complexe-gamma-400002/',
        '/ecoles/400002/',
        '/ecoles/congo/pointe-noire/tie-tie/complexe-beta/',
        '/ecoles/tie-tie/complexe-beta/',
      ])
        await renvoieVers(await demander(`${ancienne}?depuis=qr`), `${ici}?depuis=qr`);
      // L'ancienne copie, ses ETag fort et faible, HEAD : jamais un 304 ni la page d'avant.
      for (const init of [
        { headers: { 'If-None-Match': etag } },
        { headers: { 'If-None-Match': `W/${etag}` } },
        { method: 'HEAD', headers: { 'If-None-Match': etag } },
      ])
        await renvoieVers(await demander('/ecoles/complexe-beta-400002/', init), ici);
      // La nouvelle adresse n'a pas de page construite : 503 le temps d'un calcul, puis la page d'aujourd'hui.
      rendre({
        chemin: ici,
        html: await copie('Complexe Delta', 'complexe-delta'),
        revision: null,
      });
      await refuse(await demander(ici), 503, ['Complexe Beta']);
      await finir();
      const calculee = await demander(ici);
      expect([calculee.status, calculee.headers.get('X-NTanova-Fiche')]).toEqual([200, 'calculee']);
      expect(await calculee.text()).toContain('Complexe Delta');
      // Renommée de nouveau sous un nom construit en renvoi : jamais ce renvoi vers soi-même.
      etatBase.noms.set(A, 'complexe-ancien');
      etatBase.anciennes.push({ numero: A, slug: 'complexe-delta', adresse: TT });
      await renvoieVers(await demander(ici), '/ecoles/complexe-ancien-400002/');
      rendre({
        chemin: '/ecoles/complexe-ancien-400002/',
        html: await copie('Complexe Ancien', 'complexe-ancien'),
        revision: null,
      });
      await refuse(await demander('/ecoles/complexe-ancien-400002/'), 503);
      await finir();
      expect(await (await demander('/ecoles/complexe-ancien-400002/')).text()).toContain(
        'Complexe Ancien',
      );
    });

    it('homonymes et nom repris : une adresse sans numéro revendiquée par une autre école ne mène plus nulle part, jamais à l’autre', async () => {
      const { demander } = monterFiches();
      // Un homonyme d'un autre arrondissement ne revendique pas l'adresse de Tié-Tié.
      etatBase.publiees.set(B, null);
      etatBase.noms.set(B, 'complexe-beta');
      etatBase.lieux.set(B, NG);
      await renvoieVers(
        await demander('/ecoles/tie-tie/complexe-beta/'),
        '/ecoles/complexe-beta-400002/',
      );
      await renvoieVers(
        await demander('/ecoles/congo/pointe-noire/tie-tie/complexe-beta/'),
        '/ecoles/complexe-beta-400002/',
      );
      // A renommée, B reprend son ancien nom à Tié-Tié : les deux le revendiquent.
      etatBase.noms.set(A, 'complexe-gamma');
      etatBase.anciennes.push({ numero: A, slug: 'complexe-beta', adresse: TT });
      etatBase.lieux.set(B, TT);
      for (const chemin of [
        '/ecoles/tie-tie/complexe-beta/',
        '/ecoles/congo/pointe-noire/tie-tie/complexe-beta/',
      ])
        await refuse(await demander(chemin), 404, ['complexe-gamma', '400006']);
      // Les adresses numérotées, elles, ne changent jamais d'école.
      await renvoieVers(
        await demander('/ecoles/complexe-beta-400002/'),
        '/ecoles/complexe-gamma-400002/',
      );
      await refuse(await demander('/ecoles/complexe-beta-400006/'), 503);
    });

    it('fusion : le doublon mène à l’école gardée par la relation de la base, sous son nom d’aujourd’hui ; plus rien si elle part', async () => {
      const { r, demander } = monterFiches();
      etatBase.publiees.delete(D);
      etatBase.fusions = [{ numero: D, slug: 'doublon', adresse: TT, vers: K }];
      await r.emettre('retrait', D);
      for (const ancienne of [
        '/ecoles/400010/',
        '/ecoles/doublon-400010/',
        '/ecoles/doublon-400010/index.html',
        '/ecoles/tie-tie/doublon/',
      ])
        await renvoieVers(
          await demander(`${ancienne}?depuis=qr`),
          '/ecoles/gardee-400011/?depuis=qr',
        );
      // Un nom que le doublon n'a jamais porté n'est pas une de ses adresses.
      await refuse(await demander('/ecoles/autre-400010/'), 404);
      // La cible renommée : on suit son nom d'aujourd'hui.
      etatBase.noms.set(K, 'gardee-renommee');
      await renvoieVers(await demander('/ecoles/400010/'), '/ecoles/gardee-renommee-400011/');
      // La cible retirée : la fusion ne mène plus nulle part, ni elle ni son nom ne paraissent.
      etatBase.publiees.delete(K);
      await r.emettre('retrait', K);
      for (const chemin of [
        '/ecoles/400010/',
        '/ecoles/doublon-400010/',
        '/ecoles/tie-tie/doublon/',
        '/ecoles/400011/',
        '/ecoles/gardee-400011/',
      ])
        await refuse(await demander(chemin), 404, ['gardee', '400011']);
      // Rétablie : la fusion reprend.
      etatBase.publiees.set(K, null);
      await r.emettre('retablissement', K);
      await renvoieVers(
        await demander('/ecoles/doublon-400010/'),
        '/ecoles/gardee-renommee-400011/',
      );
      // K fusionnée à son tour dans L : la base ne suit qu'une marche ; le premier doublon ne mène plus nulle part.
      etatBase.publiees.delete(K);
      etatBase.fusions.push({ numero: K, slug: 'gardee-renommee', adresse: TT, vers: L });
      await r.emettre('retrait', K);
      await renvoieVers(await demander('/ecoles/400011/'), '/ecoles/autre-gardee-400012/');
      await refuse(await demander('/ecoles/400010/'), 404);
    });

    /** Chaque écriture, en GET et en HEAD, avec l'ETag fort puis faible de son fichier construit : la même réponse. */
    async function partout(
      demander: (chemin: string, init?: RequestInit) => Promise<Response>,
      chemins: string[],
      juger: (reponse: Response, chemin: string) => Promise<void>,
    ) {
      for (const chemin of chemins)
        for (const method of ['GET', 'HEAD'])
          for (const etag of [`"f${chemin.length}"`, `W/"f${chemin.length}"`])
            await juger(
              await demander(`${chemin}?depuis=qr`, { method, headers: { 'If-None-Match': etag } }),
              chemin,
            );
    }

    it('B1 : une adresse disputée à la construction ne change jamais de titulaire quand l’autre école est retirée puis rétablie', async () => {
      const { r, demander } = monterFiches();
      // À la construction, A a déjà porté le nom de B à Tié-Tié : les deux revendiquent ses adresses sans numéro.
      etatBase.publiees.set(B, null);
      etatBase.noms.set(B, 'ecole-six');
      etatBase.anciennes.push({ numero: A, slug: 'ecole-six', adresse: TT });
      const titulaires = titulairesSansNumero({
        ecoles: [
          { adresse: TT, slug: 'complexe-beta', numero: String(A) },
          { adresse: TT, slug: 'ecole-six', numero: String(B) },
        ],
        redirections: [],
        anciennesAdresses: [{ chemin: TT, slug: 'ecole-six', numero: String(A) }],
      });
      const disputees = ['congo/pointe-noire/tie-tie/ecole-six', 'tie-tie/ecole-six'];
      for (const d of disputees) expect(titulaires.get(d)).toEqual([A, B]);
      etatManifeste.courant = {
        ...etatManifeste.courant!,
        anciennes: {
          ...ANCIENNES,
          ...Object.fromEntries(disputees.map((d) => [d, titulaires.get(d)!])),
        },
      };
      const chemins = disputees.map((d) => `/ecoles/${d}/`);
      const neutre = (reponse: Response) =>
        refuse(reponse, 404, ['ecole-six', 'complexe-beta', '400002', '400006']);
      await partout(demander, chemins, neutre);
      // A retirée : son nom d'avant quitte la base, pas le manifeste ; l'adresse ne passe pas à B.
      etatBase.publiees.delete(A);
      await r.emettre('retrait', A);
      await partout(demander, chemins, neutre);
      // A rétablie.
      etatBase.publiees.set(A, null);
      await r.emettre('retablissement', A);
      await partout(demander, chemins, neutre);
      // Une seule lecture groupée, bornée à ce nom et à ses deux titulaires ; aucune pour une adresse sans titulaire.
      etatBase.lectures = [];
      await demander(chemins[0]!);
      expect(etatBase.lectures).toEqual([`revendications ${A},${B} ecole-six`]);
      etatManifeste.courant = {
        ...etatManifeste.courant!,
        anciennes: { ...etatManifeste.courant!.anciennes, [disputees[0]!]: [] },
      };
      etatBase.lectures = [];
      await neutre(await demander(chemins[0]!));
      expect(etatBase.lectures).toEqual([]);
      // Panne : rien non plus, sans 404 qui fasse croire à une absence.
      etatBase.coupee = true;
      await refuse(await demander(chemins[1]!), 503, ['ecole-six', '400006']);
    });

    it('B2 : un doublon fusionné avant la construction garde son identité ; seule sa fusion directe vers une école publiée mène ailleurs', async () => {
      const { r, demander } = monterFiches();
      etatBase.publiees.delete(D);
      etatBase.fusions = [{ numero: D, slug: 'doublon', adresse: TT, vers: K }];
      await r.emettre('retrait', D);
      // Ses adresses sans numéro sont à lui, non à l'école où menait le renvoi construit.
      const titulaires = titulairesSansNumero({
        ecoles: [{ adresse: TT, slug: 'gardee', numero: String(K) }],
        redirections: [
          { de: { chemin: TT, slug: 'doublon', numero: String(D) }, versNumero: String(K) },
        ],
        anciennesAdresses: [],
      });
      expect(titulaires.get('congo/pointe-noire/tie-tie/doublon')).toEqual([D]);
      etatManifeste.courant = {
        ...etatManifeste.courant!,
        anciennes: {
          ...ANCIENNES,
          'congo/pointe-noire/tie-tie/doublon': titulaires.get(
            'congo/pointe-noire/tie-tie/doublon',
          )!,
        },
      };
      const trois = [
        '/ecoles/congo/pointe-noire/tie-tie/doublon/',
        '/ecoles/400010/',
        '/ecoles/doublon-400010/',
      ];
      const versK = (reponse: Response) => renvoieVers(reponse, '/ecoles/gardee-400011/?depuis=qr');
      const nulle = (reponse: Response) =>
        refuse(reponse, 404, ['gardee', '400011', '400012', '400013', 'doublon']);
      await partout(demander, trois, versK);
      // La fusion change vers une école non publiée : les trois écritures ne mènent plus nulle part.
      etatBase.fusions = [{ numero: D, slug: 'doublon', adresse: TT, vers: 400013 }];
      await partout(demander, trois, nulle);
      // De nouveau dans K, puis K fusionnée dans L : une chaîne, sans fusion directe confirmée.
      etatBase.fusions = [
        { numero: D, slug: 'doublon', adresse: TT, vers: K },
        { numero: K, slug: 'gardee', adresse: TT, vers: L },
      ];
      etatBase.publiees.delete(K);
      await r.emettre('retrait', K);
      await partout(demander, trois, nulle);
      // K rétablie : la fusion directe vaut de nouveau, pour les trois.
      etatBase.publiees.set(K, null);
      etatBase.fusions = [{ numero: D, slug: 'doublon', adresse: TT, vers: K }];
      await r.emettre('retablissement', K);
      await partout(demander, trois, versK);
    });

    it('retrait, brouillon, panne : rien de l’école, ni par son nom, ni par une adresse d’avant ; 404 si le retrait est connu, sinon 503', async () => {
      const { r, demander } = monterFiches();
      const interdits = ['complexe-beta', 'Complexe Beta', '400002'];
      etatBase.noms.set(A, 'complexe-gamma');
      etatBase.anciennes.push({ numero: A, slug: 'complexe-beta', adresse: TT });
      etatBase.publiees.delete(A);
      // Avant que le registre ne le sache : la base suffit.
      for (const chemin of [
        '/ecoles/complexe-beta-400002/',
        '/ecoles/complexe-gamma-400002/',
        '/ecoles/complexe-ancien-400002/',
        '/ecoles/400002/',
        '/ecoles/tie-tie/complexe-beta/',
        '/ecoles/congo/pointe-noire/tie-tie/complexe-beta/',
      ])
        await refuse(await demander(chemin), 404, interdits);
      await r.emettre('retrait', A);
      etatBase.coupee = true;
      for (const chemin of [
        '/ecoles/complexe-beta-400002/',
        '/ecoles/400002/',
        '/ecoles/complexe-ancien-400002/',
      ])
        await refuse(await demander(chemin), 404, interdits);
      // La panne seule ne dit rien du droit de servir : 503, sans contenu, même pour une école publiée.
      for (const chemin of [
        '/ecoles/temoin-400001/',
        '/ecoles/400001/',
        '/ecoles/tie-tie/complexe-beta/',
      ])
        for (const init of [{}, { method: 'HEAD' }, { headers: { 'If-None-Match': '"f22"' } }])
          await refuse(await demander(chemin, init), 503, [...interdits, 'Témoin']);
    });

    it('une construction sans la liste des adresses d’avant laisse leurs renvois tels quels', async () => {
      const { demander } = monterFiches({ anciennes: false });
      const r = await demander('/ecoles/tie-tie/complexe-beta/');
      expect(r.status).toBe(200);
      expect(await r.text()).toContain('url=/ecoles/complexe-beta-400002/');
    });

    it('lit la base par numéro et par nom, jamais tout le catalogue : autant de lectures quel que soit le nombre d’écoles', async () => {
      const { demander } = monterFiches();
      etatBase.publiees.delete(D);
      etatBase.fusions = [{ numero: D, slug: 'doublon', adresse: TT, vers: K }];
      const lectures = async (chemin: string) => {
        etatBase.lectures = [];
        await demander(chemin);
        return etatBase.lectures;
      };
      expect(await lectures('/ecoles/complexe-beta-400002/')).toEqual(['adresses 400002']);
      expect(await lectures('/ecoles/400002/')).toEqual(['adresses 400002']);
      expect(await lectures('/ecoles/complexe-ancien-400002/')).toEqual(['adresses 400002']);
      expect(await lectures('/ecoles/complexe-inconnu-400002/')).toEqual([
        'adresses 400002',
        'ancien 400002 complexe-inconnu',
      ]);
      expect(await lectures('/ecoles/doublon-400010/')).toEqual([
        'adresses 400010',
        'fusion 400010',
      ]);
      expect(await lectures('/ecoles/tie-tie/complexe-beta/')).toEqual([
        'revendications 400002 complexe-beta',
      ]);
    });
  },
);

describe('lot 3b (ticket 316) : les adresses sans numéro', () => {
  const TT = ['congo', 'pointe-noire', 'tie-tie'];
  const ici = (numero: number, slug: string) => ({ numero, slug, adresse: TT });

  it('relève à la construction chaque école qui revendique une adresse, par son propre numéro', () => {
    const t = titulairesSansNumero({
      ecoles: [
        { adresse: TT, slug: 'ecole-a', numero: '400001' },
        { adresse: TT, slug: 'ecole-b', numero: '400002' },
        { adresse: ['congo', 'brazzaville', 'poto-poto'], slug: 'ecole-a', numero: '400003' },
      ],
      anciennesAdresses: [{ chemin: TT, slug: 'ecole-b', numero: '400001' }],
      redirections: [
        { de: { chemin: TT, slug: 'ecole-c', numero: '400009' }, versNumero: '400001' },
      ],
    });
    expect(Object.fromEntries(t)).toEqual({
      'congo/pointe-noire/tie-tie/ecole-a': [400001],
      'tie-tie/ecole-a': [400001],
      'congo/pointe-noire/tie-tie/ecole-b': [400001, 400002],
      'tie-tie/ecole-b': [400001, 400002],
      // Le doublon, jamais l'école gardée à sa place.
      'congo/pointe-noire/tie-tie/ecole-c': [400009],
      'tie-tie/ecole-c': [400009],
      'congo/brazzaville/poto-poto/ecole-a': [400003],
    });
  });

  it('ne mène qu’à une école où tous les titulaires mènent, par elle-même ou une fusion directe, et que nul autre ne revendique', () => {
    const chemin = 'congo/pointe-noire/tie-tie/ecole-b';
    const vide = { publiees: [], anciennes: [], fusions: [] };
    const versX = { ...ici(400010, 'ecole-b'), vers: 400001, versSlug: 'ecole-x' };
    // Disputée : chacune mène à elle-même.
    expect(
      ecoleDeLAncienneAdresse({
        ...vide,
        chemin,
        titulaires: [400001, 400002],
        publiees: [ici(400001, 'ecole-x'), ici(400002, 'ecole-b')],
        anciennes: [ici(400001, 'ecole-b')],
      }),
    ).toBeNull();
    // L'une a disparu de la base : toujours disputée.
    expect(
      ecoleDeLAncienneAdresse({
        ...vide,
        chemin,
        titulaires: [400001, 400002],
        publiees: [ici(400002, 'ecole-b')],
      }),
    ).toBeNull();
    // Un doublon fusionné directement dans l'autre titulaire : les deux mènent à la même école.
    expect(
      ecoleDeLAncienneAdresse({
        ...vide,
        chemin,
        titulaires: [400001, 400010],
        publiees: [ici(400001, 'ecole-x')],
        anciennes: [ici(400001, 'ecole-b')],
        fusions: [versX],
      }),
    ).toEqual({ numero: 400001, slug: 'ecole-x' });
    // Deux fusions du même doublon vers deux écoles : aucune.
    expect(
      ecoleDeLAncienneAdresse({
        ...vide,
        chemin,
        titulaires: [400010],
        publiees: [ici(400001, 'ecole-x')],
        fusions: [versX, { ...versX, vers: 400002, versSlug: 'ecole-y' }],
      }),
    ).toBeNull();
    // Aucun titulaire : aucune.
    expect(ecoleDeLAncienneAdresse({ ...vide, chemin, titulaires: [] })).toBeNull();
  });

  it('écrit celles que la construction pose : d’avant le 08/11 et, à Tié-Tié et Ngoyo, sans la ville', () => {
    expect(formesSansNumero(['congo', 'pointe-noire', 'tie-tie', 'mbota'], 'ecole-a')).toEqual([
      'congo/pointe-noire/tie-tie/mbota/ecole-a',
      'tie-tie/ecole-a',
    ]);
    expect(formesSansNumero(['congo', 'brazzaville', 'poto-poto'], 'ecole-a')).toEqual([
      'congo/brazzaville/poto-poto/ecole-a',
    ]);
  });

  it('relève à la construction celles qui renvoient à une fiche, avec son numéro ; ni un lieu, ni une fiche, ni un renvoi ailleurs', () => {
    const fiches = new Set(['/ecoles/ecole-a-482913/']);
    const vers = (c: string) => `<meta http-equiv="refresh" content="0; url=${c}">`;
    expect(
      ancienneAdresseConstruite(
        '/ecoles/tie-tie/ecole-a/index.html',
        vers('/ecoles/ecole-a-482913/'),
        fiches,
      ),
    ).toEqual(['tie-tie/ecole-a', 482913]);
    expect(
      ancienneAdresseConstruite(
        '/ecoles/tie-tie/index.html',
        vers('/ecoles/pointe-noire/tie-tie/'),
        fiches,
      ),
    ).toBeNull();
    expect(
      ancienneAdresseConstruite(
        '/ecoles/tie-tie/ecole-b/index.html',
        vers('/ecoles/ecole-b-731590/'),
        fiches,
      ),
    ).toBeNull();
    expect(
      ancienneAdresseConstruite(
        '/ecoles/ancien-482913/index.html',
        vers('/ecoles/ecole-a-482913/'),
        fiches,
      ),
    ).toBeNull();
    expect(
      ancienneAdresseConstruite('/ecoles/pointe-noire/index.html', '<h1>Pointe-Noire</h1>', fiches),
    ).toBeNull();
  });
});

// Lot 3c (ticket 316) : une alarme reste petite. Le forfait gratuit de Cloudflare compte 50 sous-requêtes par invocation ; avant ce
// lot, une alarme qui relevait vingt demandes recalculait toutes les pages d'un coup (plus de 500 appels), et un rétablissement avec
// trois écoles proches en faisait 83 (mesures de la clôture 3b). Ici, chaque calcul fait 28 appels et chaque rétablissement 5.
describe('lot 3c (ticket 316) : une alarme reste petite', () => {
  const APPELS_D_UNE_PAGE = 28;
  const LIMITE = 45;
  /** Les appels sortants vus par le test lui-même, sans passer par ce que le registre en dit. */
  let appelsVus = 0;
  beforeEach(() => {
    calculs.length = 0;
    appelsVus = 0;
    vi.stubGlobal('fetch', async () => {
      appelsVus += 1;
      return new Response('{}');
    });
  });
  afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
  });

  /** Une page qui coûte `APPELS_D_UNE_PAGE` appels, comme la fiche d'un site de la clôture 3b. */
  const pageChere = (numero: number, marque: string) =>
    calculs.push(async () => {
      for (let i = 0; i < APPELS_D_UNE_PAGE; i += 1) await fetch('https://base.test/lecture');
      return fiche(numero, marque);
    });
  type Etat = {
    alarmes: { appels: number; taches: number; intentions: number; accuses: number }[];
    alarmesMax: { appels: number; nombre: number };
    taches: { etat: string }[];
  };
  const etat = (r: ReturnType<typeof registreDEssai>) =>
    r.registre.fetch(new Request('https://registre/etat')).then((x) => x.json() as Promise<Etat>);
  /** Fait tourner les alarmes une à une, comme le ferait Cloudflare, jusqu'à ce que rien ne reste. */
  async function viderParAlarmes(r: ReturnType<typeof registreDEssai>, maximum = 200) {
    let alarmes = 0;
    let plusGrosse = 0;
    for (; alarmes < maximum; alarmes += 1) {
      const { taches } = await etat(r);
      const restent =
        taches.some((t) => ['attente', 'en_cours'].includes(t.etat)) ||
        source.toutes.some((i) => i.etat === 'a_faire');
      if (!restent) break;
      const avant = appelsVus;
      await r.registre.alarm();
      await r.finir();
      plusGrosse = Math.max(plusGrosse, appelsVus - avant);
    }
    return { alarmes, plusGrosse };
  }

  it('vingt demandes de publication passent toutes, une page par alarme, sous le budget', async () => {
    const r = registreDEssai();
    source.appels = true;
    for (let n = 1; n <= 20; n += 1) {
      r.ajouter('publication', 100000 + n);
      pageChere(100000 + n, `page ${n}`);
    }
    const { alarmes, plusGrosse } = await viderParAlarmes(r);
    const { alarmes: lignes, alarmesMax } = await etat(r);
    // Chaque alarme : le relevé (1), une page (28) et ce qu'elle peut clore ; jamais plus que le budget.
    expect(plusGrosse).toBeLessThanOrEqual(LIMITE);
    expect(Math.max(...lignes.map((a) => a.appels))).toBeLessThanOrEqual(LIMITE);
    expect(alarmesMax.appels).toBeLessThanOrEqual(LIMITE);
    expect(Math.max(...lignes.map((a) => a.taches))).toBe(1);
    // Rien n'est perdu : les vingt pages sont calculées, les vingt intentions closes, les accusés tous reçus.
    expect(alarmes).toBeGreaterThanOrEqual(20);
    for (let n = 1; n <= 20; n += 1)
      expect((await r.servir(100000 + n)).html).toContain(`page ${n}`);
    expect(source.toutes.filter((i) => i.etat === 'faite')).toHaveLength(20);
    expect(calculs).toHaveLength(0);
  });

  it('sans budget compté (relevé demandé, visite), rien n’est différé : le comportement d’avant', async () => {
    const r = registreDEssai();
    for (let n = 1; n <= 3; n += 1) {
      r.ajouter('publication', 100000 + n);
      rendre(fiche(100000 + n, `page ${n}`));
    }
    await r.relever();
    await r.finir();
    for (let n = 1; n <= 3; n += 1) expect((await r.servir(100000 + n)).decision).toBe('calculee');
  });

  it('pose un retrait dès le relevé, sans attendre les pages déjà en attente', async () => {
    vi.useFakeTimers({ toFake: ['Date'] });
    vi.setSystemTime(new Date('2026-12-20T10:00:00Z'));
    const r = registreDEssai();
    for (let n = 1; n <= 10; n += 1) {
      r.ajouter('publication', 100000 + n);
      pageChere(100000 + n, `page ${n}`);
    }
    await r.registre.alarm(); // le relevé, puis une page : neuf restent en attente
    expect((await etat(r)).taches.filter((t) => t.etat === 'attente')).toHaveLength(9);
    // Plus tard, une école est retirée : son intention arrive avec ses neuf voisines déjà en attente.
    vi.setSystemTime(new Date('2026-12-20T10:00:20Z'));
    r.ajouter('retrait', 100050);
    await r.registre.alarm();
    await r.finir();
    expect((await r.servir(100050)).decision).toBe('retiree');
    // L'alarme qui l'a posé n'a calculé qu'une page, et lui n'a rien coûté.
    expect((await etat(r)).alarmes.at(0)!.taches).toBeLessThanOrEqual(1);
    // Les pages en attente n'ont pas bougé de rang : elles avancent d'une par alarme.
    expect(
      (await etat(r)).taches.filter((t) => t.etat === 'attente').length,
    ).toBeGreaterThanOrEqual(7);
  });

  it('un rétablissement avec trois écoles proches : relevé, recherche, pages et accusés restent sous le budget', async () => {
    vi.useFakeTimers({ toFake: ['Date'] });
    vi.setSystemTime(new Date('2026-12-20T10:00:00Z'));
    const r = registreDEssai();
    source.appels = true;
    // Quatre pages déjà calculées : la retirée et ses trois voisines.
    for (const n of [100001, 100002, 100003, 100004]) {
      etatBase.publiees.set(n, null);
      calculs.push(async () => fiche(n, `avant ${n}`));
      await r.publier(n);
    }
    await r.finir();
    await r.evenement('retrait', 100001);
    await r.finir();
    // Le rétablissement : la recherche des voisines coûte cinq appels, puis quatre pages de 28.
    etatBase.voisines = [100002, 100003, 100004];
    etatBase.appelsVoisines = 5;
    r.ajouter('retablissement', 100001);
    for (const n of [100001, 100002, 100003, 100004]) pageChere(n, `retour ${n}`);
    vi.setSystemTime(new Date('2026-12-20T10:01:00Z'));
    const { alarmes, plusGrosse } = await viderParAlarmes(r);
    const { alarmes: lignes } = await etat(r);
    expect(alarmes).toBeGreaterThanOrEqual(4);
    expect(plusGrosse).toBeLessThanOrEqual(LIMITE);
    expect(Math.max(...lignes.map((a) => a.appels))).toBeLessThanOrEqual(LIMITE);
    for (const n of [100001, 100002, 100003, 100004])
      expect((await r.servir(n)).html).toContain(`retour ${n}`);
    expect(source.toutes.every((i) => i.etat === 'faite' || i.etat === 'depassee')).toBe(true);
    etatBase.voisines = [];
    etatBase.publiees.clear();
  });

  it('borne aussi les accusés : pas plus d’appels que le budget n’en laisse, le reste à l’alarme suivante', async () => {
    const r = registreDEssai('0,0,0,0', { PUBLICATION_APPELS_ALARME: '12' });
    source.appels = true;
    for (let n = 1; n <= 30; n += 1) r.ajouter('retrait', 100000 + n);
    const { alarmes, plusGrosse } = await viderParAlarmes(r);
    const { alarmes: lignes } = await etat(r);
    expect(plusGrosse).toBeLessThanOrEqual(12);
    expect(Math.max(...lignes.map((a) => a.appels))).toBeLessThanOrEqual(12);
    expect(alarmes).toBeGreaterThanOrEqual(3);
    // Les trente retraits sont posés et leurs accusés tous reçus.
    expect(source.toutes.filter((i) => i.etat === 'faite')).toHaveLength(30);
    for (let n = 1; n <= 30; n += 1) expect((await r.servir(100000 + n)).decision).toBe('retiree');
  });

  it('une page seule qui dépasse le budget part quand même, au début d’une alarme : jamais de famine', async () => {
    const r = registreDEssai('0,0,0,0', { PUBLICATION_APPELS_ALARME: '10' });
    r.ajouter('publication', 100001);
    pageChere(100001, 'grosse page');
    const { plusGrosse } = await viderParAlarmes(r);
    expect((await r.servir(100001)).html).toContain('grosse page');
    expect(plusGrosse).toBeGreaterThan(10);
  });

  it('range la limite : un réglage absent, non entier ou trop petit vaut les 45 appels du forfait gratuit', () => {
    expect(limiteDAppels({})).toBe(45);
    expect(limiteDAppels({ PUBLICATION_APPELS_ALARME: '' })).toBe(45);
    expect(limiteDAppels({ PUBLICATION_APPELS_ALARME: 'beaucoup' })).toBe(45);
    expect(limiteDAppels({ PUBLICATION_APPELS_ALARME: '4' })).toBe(45);
    expect(limiteDAppels({ PUBLICATION_APPELS_ALARME: '900' })).toBe(900);
  });

  it('rend le vrai fetch à la fin, même quand le travail échoue', async () => {
    const avant = globalThis.fetch;
    const budget = new BudgetDAppels(45);
    await expect(
      compterLesAppels(budget, async () => {
        await fetch('https://base.test/x');
        throw new Error('panne');
      }),
    ).rejects.toThrow('panne');
    expect(globalThis.fetch).toBe(avant);
    expect(budget.appels).toBe(1);
  });
});

// Lot 3c (ticket 316) : le Worker d'essai séparé n'est pour aucun moteur de recherche ; la production, elle, ne change pas.
describe('lot 3c (ticket 316) : le Worker d’essai hors des moteurs de recherche', () => {
  const assets = {
    fetch: async (entree: string | Request) => {
      const chemin = new URL(typeof entree === 'string' ? entree : entree.url).pathname;
      if (chemin === '/robots.txt')
        return new Response('User-agent: *\nAllow: /\n', {
          headers: { 'Content-Type': 'text/plain' },
        });
      if (chemin === '/ancien/') return Response.redirect('https://ntanova.com/nouveau/', 307);
      if (chemin === '/a-propos/')
        return new Response('<html><title>À propos</title></html>', {
          headers: { 'Content-Type': 'text/html; charset=utf-8', ETag: '"a"' },
        });
      return new Response('<html><title>Page introuvable</title></html>', {
        status: 404,
        headers: { 'Content-Type': 'text/html; charset=utf-8' },
      });
    },
  };
  const monter = (reglages: Partial<EnvPublication>) => {
    const env = {
      PUBLICATION_SECRET: 'secret-de-la-recette',
      REGISTRE: { idFromName: () => 'p', get: () => ({ fetch: async () => Response.json({}) }) },
      ASSETS: assets,
      ...reglages,
    } as unknown as EnvPublication;
    return (chemin: string, init?: RequestInit) =>
      worker.fetch(new Request(`https://publication-essai.ntanova.com${chemin}`, init), env, {
        waitUntil: () => {},
      });
  };

  it('ferme toute réponse aux moteurs : page, 404, redirection, administration refusée', async () => {
    const demander = monter({ PUBLICATION_SANS_MOTEURS: 'oui' });
    for (const [chemin, statut] of [
      ['/a-propos/', 200],
      ['/n-existe-pas/', 404],
      ['/ancien/', 307],
      ['/_publication/etat', 401],
    ] as const) {
      const r = await demander(chemin);
      expect(r.status, chemin).toBe(statut);
      expect(r.headers.get('X-Robots-Tag'), chemin).toBe('noindex, nofollow');
    }
    // Le contenu et l'étiquette ne changent pas : seul l'en-tête s'ajoute.
    const page = await demander('/a-propos/');
    expect(await page.text()).toContain('À propos');
    expect(page.headers.get('ETag')).toBe('"a"');
    expect((await demander('/ancien/')).headers.get('Location')).toBe(
      'https://ntanova.com/nouveau/',
    );
  });

  it('interdit tout dans /robots.txt, en GET comme en HEAD, sans jamais le cacher', async () => {
    const demander = monter({ PUBLICATION_SANS_MOTEURS: 'oui' });
    const r = await demander('/robots.txt');
    expect(await r.text()).toBe('User-agent: *\nDisallow: /\n');
    expect(r.headers.get('Cache-Control')).toBe('no-store');
    expect(r.headers.get('X-Robots-Tag')).toBe('noindex, nofollow');
    const h = await demander('/robots.txt', { method: 'HEAD' });
    expect(h.status).toBe(200);
    expect(await h.text()).toBe('');
  });

  it('ne change rien tant que le réglage n’est pas « oui » : la production garde son robots.txt et ses en-têtes', async () => {
    for (const reglage of [undefined, '', 'non', 'Oui', 'true']) {
      const demander = monter(reglage === undefined ? {} : { PUBLICATION_SANS_MOTEURS: reglage });
      const robots = await demander('/robots.txt');
      expect(await robots.text()).toBe('User-agent: *\nAllow: /\n');
      expect(robots.headers.get('X-Robots-Tag')).toBeNull();
      expect((await demander('/a-propos/')).headers.get('X-Robots-Tag')).toBeNull();
    }
  });
});
