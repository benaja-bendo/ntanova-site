// Lot 2 SaaS, deuxième PR (ticket 258) : ce que l'écran de relecture et le constat calculent avant d'appeler la base (qui
// décide : `supabase/tests/lot_2_relecture.test.sql`, `outils/recette/exercice-relecture.mjs`). Le marqueur lu dans la
// fiche servie, le suivi d'une proposition remplacée, les phrases contrôlées, le délai et l'adaptateur.
import type { SupabaseClient } from '@supabase/supabase-js';
import { afterEach, describe, expect, it, vi } from 'vitest';
import {
  adressePublique,
  delaiDeMiseEnLigne,
  erreurDecision,
  ficheChangee,
  jourDeBrazzaville,
  mesuresDeMiseEnLigne,
} from '../../src/modele/relecture-vitrine';
import {
  construiteLeServie,
  erreurReponse,
  etapesDuSuivi,
  revisionServie,
} from '../../src/modele/vitrine-ecole';
import { creerRelectureVitrine } from '../../src/infra/supabase/relecture-vitrine';
import { echeanceFausse } from '../../src/infra/faux/relecture-vitrine';
import { ErreurDecision, ErreurReseau } from '../../src/modele/ports';
import {
  ATTRIBUT_CONTACT_SERVI,
  ATTRIBUT_EQUIPEMENTS_SERVIS,
  ATTRIBUT_HORAIRES_SERVIS,
  encoderContactServi,
} from '../../src/modele/page-servie';

const R1 = '0b6f8a52-3c1d-4e7f-9a20-1d2c3b4a5f60';
const R2 = '9e1d2c3b-4a5f-4607-8b1c-2d3e4f5a6b7c';

describe('la révision servie', () => {
  it('se lit sur la fiche construite, une seule fois, au format d’une révision', () => {
    expect(revisionServie(`<article class="fiche" data-revision-horaires="${R1}">`)).toBe(R1);
    expect(
      revisionServie(`<a data-revision-horaires="${R1}"></a><b data-revision-horaires="${R1}">`),
    ).toBe(R1);
  });
  it('rien de sûr : aucune, deux différentes, ou une valeur qui n’est pas une révision', () => {
    expect(revisionServie('<article class="fiche">')).toBeNull();
    expect(
      revisionServie(`<a data-revision-horaires="${R1}"></a><b data-revision-horaires="${R2}">`),
    ).toBeNull();
    expect(revisionServie('<a data-revision-horaires="x"></a>')).toBeNull();
  });
});

describe('la révision des équipements servie (lot 3)', () => {
  it('se lit sur son propre marqueur, jamais sur celui des horaires', () => {
    const html = `<article data-revision-horaires="${R1}" data-revision-equipements="${R2}">`;
    expect(revisionServie(html, 'equipements')).toBe(R2);
    expect(revisionServie(html, 'horaires')).toBe(R1);
    expect(revisionServie(`<article data-revision-horaires="${R1}">`, 'equipements')).toBeNull();
  });
  it('lot C2-a : celle du mot de la direction a aussi son marqueur', () => {
    const html = `<article data-revision-horaires="${R1}" data-revision-mot="${R2}">`;
    expect(revisionServie(html, 'mot')).toBe(R2);
    expect(revisionServie(`<article data-revision-horaires="${R1}">`, 'mot')).toBeNull();
  });
});

describe('le moment de construction servi', () => {
  it('se lit sur la fiche construite, une seule fois, au format d’une date', () => {
    expect(construiteLeServie('<article data-construite-le="2026-12-04T09:12:30.000Z">')).toBe(
      '2026-12-04T09:12:30.000Z',
    );
    expect(construiteLeServie('<article class="fiche">')).toBeNull();
    expect(
      construiteLeServie(
        '<a data-construite-le="2026-12-04T09:12:30.000Z"></a><b data-construite-le="2026-12-05T09:12:30.000Z">',
      ),
    ).toBeNull();
    expect(construiteLeServie('<a data-construite-le="hier">')).toBeNull();
  });
});

describe('le suivi côté école', () => {
  it('une proposition remplacée est relue, jamais « sur votre page »', () => {
    expect(etapesDuSuivi({ statut: 'remplacee' }).map((e) => e.etat)).toEqual([
      'fait',
      'fait',
      'avenir',
    ]);
    expect(etapesDuSuivi({ statut: 'en_ligne' }).map((e) => e.etat)).toEqual([
      'fait',
      'fait',
      'fait',
    ]);
    expect(etapesDuSuivi({ statut: 'acceptee' }).map((e) => e.etat)).toEqual([
      'fait',
      'fait',
      'encours',
    ]);
  });
  it('une réponse vide ou trop longue ne part pas', () => {
    expect(erreurReponse('  ok ')).toMatch(/Écrivez/);
    expect(erreurReponse('x'.repeat(1001))).toMatch(/1 000/);
    expect(erreurReponse('Oui, le soir pour adultes.')).toBeNull();
  });
});

describe('la relecture', () => {
  it('préciser et refuser disent une phrase ; accepter n’en demande pas', () => {
    expect(erreurDecision('refuser', ' ')).toMatch(/phrase/);
    expect(erreurDecision('preciser', 'x'.repeat(501))).toMatch(/500/);
    expect(erreurDecision('accepter', '')).toBeNull();
  });
  it('voit qu’une fiche a changé depuis l’envoi (ni le départ, ni la proposition)', () => {
    expect(ficheChangee({ depart: ['matin'], propose: ['soir'], catalogue: ['matin'] })).toBe(
      false,
    );
    expect(ficheChangee({ depart: ['matin'], propose: ['soir'], catalogue: ['soir'] })).toBe(false);
    expect(ficheChangee({ depart: ['matin'], propose: ['soir'], catalogue: ['journee'] })).toBe(
      true,
    );
  });
  it('mot : changé si le catalogue n’est ni le texte vu à l’envoi, ni le texte proposé (retrait compris)', () => {
    const mot = (catalogue: string | null, propose: string | null = 'Nouveau.') => ({
      rubrique: 'mot' as const,
      depart: [],
      propose: [],
      catalogue: [],
      mot: {
        depart: { texte: 'Ancien.', ditLe: '2026-11-10' },
        propose,
        catalogue: { texte: catalogue, ditLe: null },
        pages: [],
      },
    });
    expect(ficheChangee(mot('Ancien.'))).toBe(false);
    expect(ficheChangee(mot('Nouveau.'))).toBe(false);
    expect(ficheChangee(mot('Saisi par NTanova.'))).toBe(true);
    expect(ficheChangee(mot(null, null))).toBe(false);
    expect(ficheChangee(mot(null))).toBe(true);
  });
  it('équipements : la fiche a changé si le catalogue n’est ni le départ, ni l’aperçu accepté (daté du jour d’envoi à Brazzaville)', () => {
    const cantine = {
      cle: 'cantine' as const,
      nom: null,
      etat: 'absent' as const,
      source: 'ecole' as const,
      ditLe: '2026-11-20',
      precision: null,
    };
    const p = {
      rubrique: 'equipements' as const,
      depart: [],
      propose: [],
      catalogue: [],
      departEquipements: [cantine],
      changements: [
        { cle: 'cantine' as const, nom: null, etat: 'present' as const, precision: null },
      ],
      // 23 h 30 UTC : déjà le lendemain à Brazzaville.
      envoyeeLe: '2026-12-03T23:30:00Z',
    };
    expect(jourDeBrazzaville(p.envoyeeLe)).toBe('2026-12-04');
    expect(ficheChangee({ ...p, catalogueEquipements: [cantine] })).toBe(false);
    expect(
      ficheChangee({
        ...p,
        catalogueEquipements: [{ ...cantine, etat: 'present', ditLe: '2026-12-04' }],
      }),
    ).toBe(false);
    expect(ficheChangee({ ...p, catalogueEquipements: [] })).toBe(true);
    expect(ficheChangee({ ...p, catalogueEquipements: [{ ...cantine, source: 'terrain' }] })).toBe(
      true,
    );
  });

  it('l’adresse publique se forme sur l’origine de l’administration', () => {
    expect(adressePublique('https://ntanova.com/', '/ecoles/a-1/')).toBe(
      'https://ntanova.com/ecoles/a-1/',
    );
  });
  it('le délai court de l’acceptation au constat, et dit le retard sur l’échéance', () => {
    const p = {
      accepteeLe: '2026-12-04T14:00:00Z',
      echeance: '2026-12-07T23:00:00Z',
      enLigneLe: null,
    };
    expect(delaiDeMiseEnLigne(p, new Date('2026-12-04T14:45:00Z'))).toEqual({
      duree: '45 min',
      enRetard: false,
    });
    expect(delaiDeMiseEnLigne({ ...p, enLigneLe: '2026-12-05T17:05:00Z' }, new Date())).toEqual({
      duree: '27 h 05',
      enRetard: false,
    });
    expect(delaiDeMiseEnLigne(p, new Date('2026-12-08T01:00:00Z'))?.enRetard).toBe(true);
    expect(delaiDeMiseEnLigne({ ...p, accepteeLe: null }, new Date())).toBeNull();
  });
  it('trois mesures séparées : envoi → acceptation, attente de la construction, construction → constat', () => {
    const p = {
      envoyeeLe: '2026-12-04T08:00:00Z',
      accepteeLe: '2026-12-04T10:05:00Z',
      construiteLe: '2026-12-07T09:00:00Z',
      enLigneLe: '2026-12-07T09:20:00Z',
    };
    expect(mesuresDeMiseEnLigne(p)).toEqual([
      { libelle: 'Envoi → acceptation', duree: '2 h 05' },
      { libelle: 'Acceptation → construction', duree: '2 j 22 h' },
      { libelle: 'Construction → constat', duree: '20 min' },
    ]);
    // Avant le constat, ou sans moment de construction lu : rien d'inventé.
    expect(mesuresDeMiseEnLigne({ ...p, construiteLe: null, enLigneLe: null })).toEqual([
      { libelle: 'Envoi → acceptation', duree: '2 h 05' },
      { libelle: 'Acceptation → construction', duree: null },
      { libelle: 'Construction → constat', duree: null },
    ]);
    // Une page construite avant l'acceptation (horaires déjà identiques) : pas de durée négative.
    expect(
      mesuresDeMiseEnLigne({ ...p, construiteLe: '2026-12-03T09:00:00Z' })[1]!.duree,
    ).toBeNull();
  });
  it('le faux serveur calcule l’échéance comme la base (fin du prochain jour ouvré, à Brazzaville)', () => {
    // Mêmes cas que `prive.echeance_mise_en_ligne` dans pgTAP.
    expect(echeanceFausse('2026-12-03T14:00:00Z')).toBe('2026-12-04T23:00:00.000Z');
    expect(echeanceFausse('2026-12-04T14:00:00Z')).toBe('2026-12-07T23:00:00.000Z');
    expect(echeanceFausse('2026-12-05T22:30:00Z')).toBe('2026-12-07T23:00:00.000Z');
  });
});

describe('l’adaptateur de la relecture', () => {
  afterEach(() => vi.unstubAllGlobals());

  const client = (
    rpc: (nom: string, args: Record<string, unknown>) => { data: unknown; error: unknown },
  ) =>
    (() => ({
      rpc: async (nom: string, args: Record<string, unknown>) => rpc(nom, args),
    })) as unknown as () => SupabaseClient;

  it('le constat lit la page sans cache, puis donne à la base l’adresse exacte et la révision lue', async () => {
    const lu: [string, RequestInit | undefined][] = [];
    vi.stubGlobal('fetch', async (url: string, init?: RequestInit) => {
      lu.push([url, init]);
      return new Response(
        `<article data-revision-horaires="${R1}" data-construite-le="2026-12-04T09:12:30.000Z">`,
        { status: 200 },
      );
    });
    const appels: [string, Record<string, unknown>][] = [];
    const port = creerRelectureVitrine(
      client((nom, args) => {
        appels.push([nom, args]);
        return { data: [{ proposal_id: 'p', status: 'en_ligne', online_at: 'x' }], error: null };
      }),
    );
    const r = await port.constaterMiseEnLigne('s', 'https://ntanova.com/ecoles/a-1/');
    expect(r).toEqual({
      revisionVue: R1,
      construiteLe: '2026-12-04T09:12:30.000Z',
      resultats: [{ propositionId: 'p', statut: 'en_ligne' }],
    });
    expect(lu[0]?.[0]).toMatch(/^https:\/\/ntanova\.com\/ecoles\/a-1\/\?constat=\d+$/);
    expect(lu[0]?.[1]?.cache).toBe('no-store');
    expect(appels).toEqual([
      [
        'record_public_revision',
        {
          p_campus: 's',
          p_rubric: 'horaires',
          p_url: 'https://ntanova.com/ecoles/a-1/',
          p_revision_seen: R1,
          p_built_at: '2026-12-04T09:12:30.000Z',
        },
      ],
    ]);
  });

  it('le constat des équipements lit leur marqueur et le dit à la base (rubrique « equipements »)', async () => {
    vi.stubGlobal(
      'fetch',
      async () =>
        new Response(`<article data-revision-horaires="${R1}" data-revision-equipements="${R2}">`, {
          status: 200,
        }),
    );
    const appels: [string, Record<string, unknown>][] = [];
    const port = creerRelectureVitrine(
      client((nom, args) => {
        appels.push([nom, args]);
        return { data: [], error: null };
      }),
    );
    const r = await port.constaterMiseEnLigne(
      's',
      'https://ntanova.com/ecoles/a-1/',
      'equipements',
    );
    expect(r.revisionVue).toBe(R2);
    expect(appels[0]?.[1]).toMatchObject({ p_rubric: 'equipements', p_revision_seen: R2 });
  });

  it('le constat du contact lit l’échéance effectivement affichée dans la fiche servie, et signale une ancienne fiche sans `v=`', async () => {
    const deuxDates = [
      { anneeScolaire: '2026-2027', limite: '2026-12-30' },
      { anneeScolaire: '2027-2028', limite: '2027-09-30' },
    ];
    const html = `<article data-revision-contact="${R2}" ${ATTRIBUT_HORAIRES_SERVIS}="" ${ATTRIBUT_EQUIPEMENTS_SERVIS}="" ${ATTRIBUT_CONTACT_SERVI}="${encoderContactServi(
      {
        telephonePublic: '242066002222',
        numeroEnseigne: null,
        confirme: true,
        inscriptions: deuxDates,
        inscriptionAffichee: { anneeScolaire: '2026-2027', limite: '2026-12-30' },
      },
    )}">`;
    vi.stubGlobal('fetch', async () => new Response(html, { status: 200 }));
    const port = creerRelectureVitrine(
      client(() => ({ data: [{ proposal_id: 'p', status: 'en_ligne' }], error: null })),
    );
    const r = await port.constaterMiseEnLigne('s', 'https://ntanova.com/ecoles/a-1/', 'contact');
    expect(r.contactServi?.inscriptionAffichee).toEqual({
      anneeScolaire: '2026-2027',
      limite: '2026-12-30',
    });

    // Ancienne fiche sans `v=` : `inscriptionAffichee` reste absent (`undefined`).
    const htmlAncienne = `<article data-revision-contact="${R2}" ${ATTRIBUT_HORAIRES_SERVIS}="" ${ATTRIBUT_EQUIPEMENTS_SERVIS}="" ${ATTRIBUT_CONTACT_SERVI}="${encoderContactServi(
      {
        telephonePublic: '242066002222',
        numeroEnseigne: null,
        confirme: true,
        inscriptions: deuxDates,
      },
    )}">`;
    vi.stubGlobal('fetch', async () => new Response(htmlAncienne, { status: 200 }));
    const rAncien = await port.constaterMiseEnLigne(
      's',
      'https://ntanova.com/ecoles/a-1/',
      'contact',
    );
    expect(rAncien.contactServi).toBeDefined();
    expect(rAncien.contactServi?.inscriptionAffichee).toBeUndefined();
  });

  it('une fiche qui ne se lit pas est une erreur réseau, sans appel à la base', async () => {
    vi.stubGlobal('fetch', async () => new Response('', { status: 404 }));
    const rpc = vi.fn(() => ({ data: [], error: null }));
    const port = creerRelectureVitrine(client(rpc));
    await expect(
      port.constaterMiseEnLigne('s', 'https://ntanova.com/ecoles/a-1/'),
    ).rejects.toBeInstanceOf(ErreurReseau);
    expect(rpc).not.toHaveBeenCalled();
  });

  it('une décision sur une proposition changée (PT409) garde le message de la base', async () => {
    const port = creerRelectureVitrine(
      client(() => ({
        data: null,
        error: { code: 'PT409', message: 'La proposition a changé depuis ta lecture : relis-la.' },
      })),
    );
    const e = await port.deciderProposition('p', 1, 'accepter', null).catch((x: unknown) => x);
    expect(e).toBeInstanceOf(ErreurDecision);
    expect((e as Error).message).toMatch(/relis-la/);
  });
});
