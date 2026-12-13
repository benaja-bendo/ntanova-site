import { DatabaseSync } from 'node:sqlite';
import sharp from 'sharp';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { entetesDeToutLeSite, pageConstruite } from '../../outils/publication.mjs';
import { fichesLiees } from '../../src/modele/liens-de-fiches';
import {
  aConfirmer,
  decisionDeService,
  delaiAvantReprise,
  delaiDuReleve,
  demandeDe,
  ecartAvecLaBase,
  refusDEcriture,
} from '../../src/modele/publication';
import type { EtatObjet } from '../../src/publication/environnement';
import { RegistrePublication } from '../../src/publication/registre';
import type { FicheCalculee } from '../../src/publication/rendu';
import { avecLesStylesDe } from '../../src/publication/styles';
import { dimensionsWebp } from '../../src/publication/webp';

// Le calcul et le manifeste sont simulés : le registre est éprouvé seul, sur une vraie base SQLite en mémoire.
const calculs: (() => Promise<FicheCalculee | null>)[] = [];
vi.mock('../../src/publication/rendu', () => ({
  rendreFiche: () => (calculs.shift() ?? (() => Promise.reject(new Error('aucun calcul prévu'))))(),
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
  return { toutes, accusesPerdus: 0, coupee: false };
});
vi.mock('../../src/publication/source', () => ({
  sourceDe: () => ({
    lire: async () => {
      if (source.coupee) throw new Error('Lecture de la base refusée (503).');
      return source.toutes.filter((i) => i.etat === 'a_faire').map((i) => ({ ...i }));
    },
    clore: async (id: string, issue: string, erreur: string | null) => {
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
  brancher: () => {},
  lireManifeste: async () => ({ construitLe: AVANT, pages: {}, entetes: {} }),
}));

const AVANT = '2000-01-01T00:00:00.000Z';

describe('publication ciblée (ticket 311) : les adresses', () => {
  it('ne prend que les fiches, leurs photos et leurs liens courts, sous toutes leurs écritures', () => {
    const fiche = { genre: 'fiche', numero: 482913, canonique: '/ecoles/cs-2000-482913/' };
    for (const chemin of [
      '/ecoles/cs-2000-482913/',
      '/ecoles/cs-2000-482913',
      '/ecoles/cs-2000-482913/index.html',
      '//ecoles//cs-2000-482913/',
      '/ecoles/cs-2000-%3482913/',
      '/%65coles/cs-2000-482913/',
    ])
      expect(demandeDe(chemin), chemin).toEqual(fiche);
    expect(demandeDe('/ecoles/482913/')).toEqual({
      genre: 'lienCourt',
      numero: 482913,
      canonique: '/ecoles/482913/',
    });
    expect(demandeDe('/ecoles/cs-482913/photos/')).toMatchObject({ genre: 'photos' });
  });

  it('laisse la liste, les lieux et le reste aux fichiers construits', () => {
    for (const chemin of [
      '/ecoles/',
      '/ecoles/pointe-noire/tie-tie/',
      '/ecoles/ecole-12345/',
      '/ecoles/ecole-1234567/',
      '/ecoles/Ecole-482913/',
      '/ecoles/482913/photos/',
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
          '<a href="/ecoles/pointe-noire/">lieu</a><a href="/ecoles/x-1234567/">long</a>',
      ),
    ).toEqual([100000, 200000, 482913]);
  });
});

describe('publication ciblée (ticket 311) : ce qu’une page calculée doit montrer', () => {
  const page = (revision: string | null, servis: string, visibles: string[]) =>
    `<article${revision ? ` data-revision-horaires="${revision}"` : ''} data-horaires-servis="${servis}"><ul>${visibles
      .map((v) => `<li class="etiquette-type" data-astro-cid-x>${v}</li>`)
      .join('')}<li class="etiquette-type">Privée</li></ul></article>`;
  const attendu = { slug: 'a', horaires: ['matin'], revision: 'r2' };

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

  it('confirme la fiche et celles qu’elle montre ; un renvoi, par sa cible', () => {
    expect(aConfirmer(1, false, [1, 2])).toEqual([1, 2]);
    expect(aConfirmer(1, true, [1, 2])).toEqual([2]);
    expect(aConfirmer(1, true, [1])).toEqual([1]);
  });

  it('borne les reprises', () => {
    expect(delaiAvantReprise(1, [2, 10])).toBe(2000);
    expect(delaiAvantReprise(2, [2, 10])).toBe(10_000);
    expect(delaiAvantReprise(3, [2, 10])).toBeNull();
  });
});

// Un objet durable de poche : SQLite en mémoire, transactions réelles, alarme que le test déclenche lui-même.
function registreDEssai(delais = '0,0,0,0') {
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
  const env = { PUBLICATION_DELAIS: delais } as unknown as ConstructorParameters<
    typeof RegistrePublication
  >[1];
  const registre = new RegistrePublication(etat, env);
  source.toutes.length = 0;
  source.accusesPerdus = 0;
  source.coupee = false;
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
  const emettre = async (genre: Genre, numero: number, revision: string | null = null) => {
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
    const [r] = await relever();
    return { intention, effet: r?.effet };
  };
  return {
    registre,
    attentes,
    relever,
    /** L'objet évincé puis recréé sur le même stockage : ce que la mémoire seule gardait est perdu. */
    apresEviction: async () => {
      const neuf = new RegistrePublication(etat, env);
      const r = await neuf.fetch(new Request('https://registre/etat'));
      return (await r.json()) as {
        releves: { echecs: number; erreur: string | null };
        alarme: number;
      };
    },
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
