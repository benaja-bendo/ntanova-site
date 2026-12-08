// L'adaptateur de l'espace école (lot 1 SaaS, ticket 254) : ce que le faux serveur des parcours ne rejoue pas. Se déconnecter
// sans réseau oublie quand même la session (`signOut` de Supabase la garde quand le serveur ne répond pas) ; un refus
// d'invitation ne porte ni le jeton ni le message de la base ; une session perdue prévient l'écran. Lot 2 (ticket 258) : la
// proposition part avec son identifiant et la version de départ intacte, et chaque refus garde son sens. La vraie API :
// `outils/recette/exercice-session-ecole.mjs`, `outils/recette/exercice-propositions.mjs`.
import type { SupabaseClient } from '@supabase/supabase-js';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ErreurDepart, ErreurInvitation } from '../../src/modele/espace-ecole';
import { ErreurProposition } from '../../src/modele/vitrine-ecole';
import { ErreurReseau, ErreurSession } from '../../src/modele/ports';
import { creerEspaceEcole, nomDuSiteLu } from '../../src/infra/supabase/espace-ecole';

// Le module lit la configuration de la construction ; ici, le client est fabriqué par le test.
vi.mock('astro:env/client', () => ({
  PUBLIC_SUPABASE_URL: 'http://127.0.0.1:1',
  PUBLIC_SUPABASE_PUBLISHABLE_KEY: 'cle-de-test',
}));

const JETON = 'ab'.repeat(32);

function fabriqueFausse(
  rpc: (
    nom: string,
    args?: Record<string, unknown>,
  ) => { data: unknown; error: unknown } | Promise<{ data: unknown; error: unknown }>,
  options: {
    sessionInitiale?: { user: { id: string; email: string } } | null;
    getSession?: () => Promise<{
      data: { session: { user: { id: string; email: string } } | null };
      error: unknown;
    }>;
    tables?: Record<string, { data: unknown; error: unknown }>;
  } = {},
) {
  const rappelsAuth: ((evenement: string) => void)[] = [];
  const signOut = vi.fn(async () => {
    throw new TypeError('Failed to fetch');
  });
  const dispose = vi.fn(async () => {});
  /** Lot E : ce que l'adaptateur a demandé d'écrire, table, valeurs et filtre. */
  const ecritures: { table: string; valeurs: unknown; filtre: [string, unknown] }[] = [];
  const fabrique = vi.fn(
    () =>
      ({
        auth: {
          onAuthStateChange: (cb: (e: string) => void) => {
            rappelsAuth.push(cb);
          },
          signInWithIdToken: async () => ({
            data: { user: { id: 'compte-1', email: 'rose@exemple.test' } },
            error: null,
          }),
          signOut,
          dispose,
          getSession:
            options.getSession ??
            (async () => ({
              data: { session: options.sessionInitiale ?? null },
              error: null,
            })),
        },
        from: (table: string) => ({
          select: () => ({
            eq: () => ({
              maybeSingle: async () => options.tables?.[table] ?? { data: null, error: null },
            }),
          }),
          update: (valeurs: unknown) => ({
            eq: (colonne: string, valeur: unknown) => {
              ecritures.push({ table, valeurs, filtre: [colonne, valeur] });
              return {
                select: () => ({
                  single: async () =>
                    options.tables?.[`${table}:update`] ?? { data: null, error: null },
                }),
              };
            },
          }),
        }),
        rpc: async (nom: string, args?: Record<string, unknown>) => rpc(nom, args),
      }) as unknown as SupabaseClient,
  );
  return { fabrique, dispose, rappelsAuth, signOut, ecritures };
}

function stockageMemoire(initial: Record<string, string> = {}) {
  const map = new Map(Object.entries(initial));
  return {
    map,
    getItem: (k: string) => map.get(k) ?? null,
    setItem: (k: string, v: string) => void map.set(k, v),
    removeItem: (k: string) => void map.delete(k),
  };
}

beforeEach(() => vi.stubGlobal('navigator', { onLine: true }));
afterEach(() => vi.unstubAllGlobals());

describe('la session de l’école', () => {
  it('se déconnecter sans réponse du serveur oublie quand même la session et vide le stockage sans détruire le client partagé', async () => {
    const brut = JSON.stringify({ user: { id: 'compte-1', email: 'rose@exemple.test' } });
    const stockage = stockageMemoire({ 'ntanova-session': brut });
    const f = fabriqueFausse(() => ({ data: [], error: null }));
    const port = creerEspaceEcole(f.fabrique, stockage);
    await port.session.connecterAvecGoogle('jeton-google', 'nonce');
    expect(port.compte()?.email).toBe('rose@exemple.test');

    await port.session.deconnecter();
    expect(f.signOut).toHaveBeenCalledWith({ scope: 'local' });
    expect(port.compte()).toBeNull();
    expect(stockage.map.has('ntanova-session')).toBe(false);
    // Le client partagé de l'appareil n'est jamais détruit (`dispose`) : le même client sert la connexion suivante.
    expect(f.dispose).not.toHaveBeenCalled();

    await port.session.connecterAvecGoogle('jeton-google', 'nonce');
    expect(f.fabrique).toHaveBeenCalledTimes(1);
  });

  it('une fin de session venue du serveur prévient l’écran ; une déconnexion voulue, non', async () => {
    const f = fabriqueFausse(() => ({ data: [], error: null }));
    const port = creerEspaceEcole(f.fabrique, stockageMemoire());
    const fin = vi.fn();
    port.surFinDeSession(fin);
    await port.session.connecterAvecGoogle('g', 'n');
    f.rappelsAuth[0]!('SIGNED_OUT');
    expect(fin).toHaveBeenCalledTimes(1);
    expect(port.compte()).toBeNull();

    await port.session.connecterAvecGoogle('g', 'n');
    await port.session.deconnecter();
    expect(fin).toHaveBeenCalledTimes(1);
  });

  it('un refus tardif de l’ancienne session ne ferme pas la nouvelle session du même compte', async () => {
    const reponse = Promise.withResolvers<{
      data: null;
      error: { code: string; message: string };
    }>();
    const f = fabriqueFausse(() => reponse.promise);
    const port = creerEspaceEcole(f.fabrique, stockageMemoire());
    const fin = vi.fn();
    port.surFinDeSession(fin);
    await port.session.connecterAvecGoogle('g', 'n');
    const ancienneLecture = port.mesMandats();
    port.oublier();
    const compte = await port.session.connecterAvecGoogle('g', 'n');
    reponse.resolve({ data: null, error: { code: 'PGRST301', message: 'JWT expired' } });
    await expect(ancienneLecture).rejects.toBeInstanceOf(ErreurSession);
    expect(port.compte()).toBe(compte);
    expect(fin).not.toHaveBeenCalled();
  });

  it('oublier() ne vide que la mémoire de l’onglet et ne touche jamais le stockage partagé', async () => {
    const brut = JSON.stringify({ user: { id: 'compte-2', email: 'paul@exemple.test' } });
    const stockage = stockageMemoire({ 'ntanova-session': brut });
    const f = fabriqueFausse(() => ({ data: [], error: null }));
    const port = creerEspaceEcole(f.fabrique, stockage);
    await port.session.connecterAvecGoogle('g', 'n');
    port.oublier();
    expect(port.compte()).toBeNull();
    expect(stockage.map.get('ntanova-session')).toBe(brut);
  });

  it('un jeton refusé par l’API (session perdue) vide la session et prévient l’écran', async () => {
    const f = fabriqueFausse(() => ({
      data: null,
      error: { code: 'PGRST301', message: 'JWT expired' },
    }));
    const port = creerEspaceEcole(f.fabrique, stockageMemoire());
    const fin = vi.fn();
    port.surFinDeSession(fin);
    await port.session.connecterAvecGoogle('g', 'n');
    await expect(port.mesMandats()).rejects.toBeInstanceOf(ErreurSession);
    expect(fin).toHaveBeenCalledTimes(1);
    expect(port.compte()).toBeNull();
  });

  it('restaure une session présente dans le stockage de l’appareil, et l’efface hors ligne à la déconnexion', async () => {
    const brut = JSON.stringify({ user: { id: 'compte-1', email: 'rose@exemple.test' } });
    const stockage = stockageMemoire({ 'ntanova-session': brut });
    const f = fabriqueFausse(() => ({ data: [], error: null }), {
      sessionInitiale: { user: { id: 'compte-1', email: 'rose@exemple.test' } },
    });
    const port = creerEspaceEcole(f.fabrique, stockage);
    expect(await port.restaurer()).toEqual({ id: 'compte-1', email: 'rose@exemple.test' });
    expect(port.compte()?.email).toBe('rose@exemple.test');

    // Hors ligne : déconnecter vide aussitôt le stockage sans attendre le réseau.
    vi.stubGlobal('navigator', { onLine: false });
    await port.session.deconnecter();
    expect(port.compte()).toBeNull();
    expect(stockage.map.has('ntanova-session')).toBe(false);
    expect(f.signOut).not.toHaveBeenCalled();
  });

  it('un réseau lent ou une panne réseau à la restauration garde la session au lieu de la détruire', async () => {
    const brut = JSON.stringify({ user: { id: 'compte-1', email: 'rose@exemple.test' } });
    for (const panne of [
      () => Promise.reject(new ErreurReseau('délai dépassé')),
      () => Promise.reject(new TypeError('Failed to fetch')),
      async () => ({
        data: { session: null },
        error: Object.assign(new Error('Failed to fetch'), {
          __isAuthError: true,
          name: 'AuthRetryableFetchError',
        }),
      }),
    ]) {
      const stockage = stockageMemoire({ 'ntanova-session': brut });
      const f = fabriqueFausse(() => ({ data: [], error: null }), { getSession: panne });
      const port = creerEspaceEcole(f.fabrique, stockage);
      expect(await port.restaurer()).toEqual({ id: 'compte-1', email: 'rose@exemple.test' });
      expect(port.compte()?.email).toBe('rose@exemple.test');
      expect(stockage.map.get('ntanova-session')).toBe(brut);
    }
  });

  it('relit le stockage quand un autre onglet vient de renouveler le jeton (AuthRefreshDiscardedError)', async () => {
    const ancien = JSON.stringify({ user: { id: 'compte-1', email: 'rose@exemple.test' } });
    const frais = JSON.stringify({
      user: { id: 'compte-1', email: 'rose@exemple.test' },
      access_token: 'nouveau',
    });
    const stockage = stockageMemoire({ 'ntanova-session': ancien });
    const f = fabriqueFausse(() => ({ data: [], error: null }), {
      getSession: async () => {
        stockage.setItem('ntanova-session', frais);
        return {
          data: { session: null },
          error: Object.assign(new Error('discarded'), { name: 'AuthRefreshDiscardedError' }),
        };
      },
    });
    const port = creerEspaceEcole(f.fabrique, stockage);
    expect(await port.restaurer()).toEqual({ id: 'compte-1', email: 'rose@exemple.test' });
    expect(stockage.map.get('ntanova-session')).toBe(frais);
  });

  it('lit le profil neutre et les accès réels (relais, admin) dans monCompte()', async () => {
    const f = fabriqueFausse(
      (nom) =>
        nom === 'mon_acces_admin'
          ? { data: { administrateur: false }, error: null }
          : { data: [], error: null },
      {
        tables: {
          profiles: {
            data: { display_name: 'Rose', created_at: '2026-12-03T09:15:00+00:00' },
            error: null,
          },
          relais: { data: null, error: null },
        },
      },
    );
    const port = creerEspaceEcole(f.fabrique, stockageMemoire());
    await port.session.connecterAvecGoogle('g', 'n');
    expect(await port.monCompte()).toEqual({
      nom: 'Rose',
      relais: null,
      admin: false,
      creeLe: '2026-12-03T09:15:00+00:00',
    });
  });

  it('change le seul nom affiché, sur le seul profil du compte, et rend le nom écrit par la base (lot E)', async () => {
    const f = fabriqueFausse(() => ({ data: null, error: null }), {
      tables: { 'profiles:update': { data: { display_name: 'Rose M.' }, error: null } },
    });
    const port = creerEspaceEcole(f.fabrique, stockageMemoire());
    await port.session.connecterAvecGoogle('g', 'n');
    expect(await port.changerNom('Rose  M.')).toBe('Rose M.');
    expect(f.ecritures).toEqual([
      { table: 'profiles', valeurs: { display_name: 'Rose  M.' }, filtre: ['id', 'compte-1'] },
    ]);
  });

  it('un refus de la base au changement de nom ne passe jamais pour un succès', async () => {
    const f = fabriqueFausse(() => ({ data: null, error: null }), {
      tables: {
        'profiles:update': {
          data: null,
          error: { code: '23514', message: 'violates check constraint "profiles_display_name"' },
        },
      },
    });
    const port = creerEspaceEcole(f.fabrique, stockageMemoire());
    await port.session.connecterAvecGoogle('g', 'n');
    await expect(port.changerNom('x'.repeat(81))).rejects.toBeTruthy();
  });
});

describe('l’acceptation d’une invitation', () => {
  it('un refus de la base devient un refus de l’écran, sans le jeton ni le message de la base', async () => {
    const f = fabriqueFausse(() => ({
      data: null,
      error: { code: 'PT410', message: `Cette invitation a expiré (${JETON})` },
    }));
    const port = creerEspaceEcole(f.fabrique);
    await port.session.connecterAvecGoogle('g', 'n');
    const erreur = await port.accepterInvitation(JETON).catch((e: unknown) => e);
    expect(erreur).toBeInstanceOf(ErreurInvitation);
    expect((erreur as ErreurInvitation).refus).toBe('close');
    expect(String((erreur as Error).message)).not.toContain(JETON);
    expect(String((erreur as Error).stack)).not.toContain(JETON);
  });

  it('rend le mandat ouvert', async () => {
    const f = fabriqueFausse(() => ({
      data: [
        {
          membership_id: 'm',
          institution_id: 'e',
          campus_id: 's',
          role: 'responsable',
          status: 'actif',
        },
      ],
      error: null,
    }));
    const port = creerEspaceEcole(f.fabrique);
    await port.session.connecterAvecGoogle('g', 'n');
    expect(await port.accepterInvitation(JETON)).toEqual({
      mandatId: 'm',
      etablissementId: 'e',
      siteId: 's',
      role: 'responsable',
    });
  });
});

describe('les invitations reçues (retours d’essai, session 3)', () => {
  it('accepter par l’identifiant et regarder un lien gardent les mêmes refus que le lien', async () => {
    const appels: [string, unknown][] = [];
    const f = fabriqueFausse((nom, args) => {
      appels.push([nom, args]);
      return { data: null, error: { code: '42501', message: `nominative (${JETON})` } };
    });
    const port = creerEspaceEcole(f.fabrique);
    await port.session.connecterAvecGoogle('g', 'n');
    const parId = await port.accepterMonInvitation('i-1').catch((e: unknown) => e);
    const apercu = await port.apercuInvitation(JETON).catch((e: unknown) => e);
    for (const e of [parId, apercu]) {
      expect(e).toBeInstanceOf(ErreurInvitation);
      expect((e as ErreurInvitation).refus).toBe('autre_compte');
      expect(String((e as Error).stack)).not.toContain(JETON);
    }
    expect(appels).toEqual([
      ['accept_my_school_invitation', { p_invitation: 'i-1' }],
      ['preview_school_invitation', { p_token: JETON }],
    ]);
  });

  it('refuser (par l’identifiant ou le lien) garde le sens de chaque refus, sans le jeton (lot B des retours du 03/12)', async () => {
    const appels: [string, unknown][] = [];
    const codes = ['PT409', 'PT410'];
    const f = fabriqueFausse((nom, args) => {
      appels.push([nom, args]);
      return { data: null, error: { code: codes.shift() ?? null, message: `refus (${JETON})` } };
    });
    const port = creerEspaceEcole(f.fabrique);
    await port.session.connecterAvecGoogle('g', 'n');
    const deja = await port.refuserMonInvitation('i-1').catch((e: unknown) => e);
    const close = await port.refuserInvitation(JETON).catch((e: unknown) => e);
    expect((deja as ErreurInvitation).refus).toBe('acceptee');
    expect((close as ErreurInvitation).refus).toBe('close');
    expect(String((close as Error).stack)).not.toContain(JETON);
    expect(appels).toEqual([
      ['decline_my_school_invitation', { p_invitation: 'i-1' }],
      ['decline_school_invitation', { p_token: JETON }],
    ]);
  });

  it('quitter rend le départ, rejoué compris ; sans accès, un refus que l’écran lit (lot B)', async () => {
    const reponses = [
      {
        data: [
          {
            institution_id: 'e',
            institution_name: '[Exemple] Lycée',
            memberships_closed: 0,
            already_left: true,
            takeover: false,
          },
        ],
        error: null,
      },
      { data: null, error: { code: 'PT404', message: 'Aucun accès' } },
    ];
    const f = fabriqueFausse(() => reponses.shift() ?? { data: null, error: null });
    const port = creerEspaceEcole(f.fabrique);
    await port.session.connecterAvecGoogle('g', 'n');
    expect(await port.quitterEcole('e')).toEqual({
      etablissement: '[Exemple] Lycée',
      accesFermes: 0,
      dejaParti: true,
    });
    expect(await port.quitterEcole('e').catch((e: unknown) => e)).toBeInstanceOf(ErreurDepart);
  });

  it('lit les invitations à l’adresse du compte, et ce qu’un lien ouvrirait', async () => {
    const f = fabriqueFausse((nom) =>
      nom === 'my_school_invitations'
        ? {
            data: [
              {
                invitation_id: 'i-1',
                institution_id: 'e',
                institution_name: 'Collège',
                campus_id: null,
                campus_name: null,
                role: 'responsable',
                created_at: '2026-12-02T10:00:00Z',
                expires_at: '2026-12-09T10:00:00Z',
              },
            ],
            error: null,
          }
        : {
            data: [
              {
                invitation_id: 'i-2',
                institution_name: 'Lycée',
                campus_name: 'Centre',
                role: 'tient_la_page',
                expires_at: '2026-12-09T10:00:00Z',
                accepted: false,
              },
            ],
            error: null,
          },
    );
    const port = creerEspaceEcole(f.fabrique);
    await port.session.connecterAvecGoogle('g', 'n');
    expect(await port.mesInvitations()).toEqual([
      {
        id: 'i-1',
        etablissementId: 'e',
        etablissement: 'Collège',
        siteId: null,
        site: null,
        role: 'responsable',
        creeeLe: '2026-12-02T10:00:00Z',
        expireLe: '2026-12-09T10:00:00Z',
      },
    ]);
    expect(await port.apercuInvitation(JETON)).toEqual({
      id: 'i-2',
      etablissement: 'Lycée',
      site: 'Centre',
      role: 'tient_la_page',
      expireLe: '2026-12-09T10:00:00Z',
      dejaAcceptee: false,
    });
  });
});

describe('la page de l’école (lot 2)', () => {
  const BASE = { shifts: ['matin'], source: 'ecole', declared_on: '2026-11-20' };

  it('lit les horaires dans l’ordre de la journée et rend la version de départ telle quelle', async () => {
    const f = fabriqueFausse(() => ({
      data: [
        {
          campus_id: 's',
          institution_name: 'É',
          campus_name: 'Centre',
          public_number: '000123',
          published: true,
          shifts: ['soir', 'matin', 'nuit'],
          shifts_source: 'ecole',
          shifts_declared_on: '2026-11-20',
          base: BASE,
          entries_open: true,
        },
      ],
      error: null,
    }));
    const port = creerEspaceEcole(f.fabrique);
    await port.session.connecterAvecGoogle('g', 'n');
    const page = await port.pageHoraires('s');
    expect(page.horaires).toEqual(['matin', 'soir']);
    expect(page.base).toBe(BASE);
  });

  it('envoie l’identifiant tiré par l’écran, la version de départ intacte et les seuls horaires', async () => {
    const appels: [string, Record<string, unknown> | undefined][] = [];
    const f = fabriqueFausse((nom, args) => {
      appels.push([nom, args]);
      return { data: [{ proposal_id: 'p-1', status: 'envoyee', replayed: true }], error: null };
    });
    const port = creerEspaceEcole(f.fabrique);
    await port.session.connecterAvecGoogle('g', 'n');
    expect(
      await port.proposerHoraires({
        id: 'p-1',
        siteId: 's',
        base: BASE,
        horaires: ['matin', 'soir'],
      }),
    ).toEqual({
      id: 'p-1',
      statut: 'envoyee',
      rejouee: true,
    });
    expect(appels).toEqual([
      [
        'submit_page_proposal',
        {
          p_id: 'p-1',
          p_campus: 's',
          p_rubric: 'horaires',
          p_base: BASE,
          p_proposed: { shifts: ['matin', 'soir'] },
        },
      ],
    ]);
  });

  it('une proposition déjà en attente (23505) est un refus, jamais un « déjà reçu » silencieux', async () => {
    const codes = {
      '23505': 'deja_en_attente',
      PT423: 'suspendu',
      PT409: 'a_relire',
      '42501': 'sans_mandat',
    } as const;
    for (const [code, refus] of Object.entries(codes)) {
      const f = fabriqueFausse(() => ({
        data: null,
        error: { code, message: 'refus de la base' },
      }));
      const port = creerEspaceEcole(f.fabrique);
      await port.session.connecterAvecGoogle('g', 'n');
      const erreur = await port
        .proposerHoraires({ id: 'p', siteId: 's', base: BASE, horaires: ['soir'] })
        .catch((e: unknown) => e);
      expect(erreur).toBeInstanceOf(ErreurProposition);
      expect((erreur as ErreurProposition).refus).toBe(refus);
    }
  });

  it('une session perdue pendant un envoi prévient l’écran, comme ailleurs', async () => {
    const f = fabriqueFausse(() => ({
      data: null,
      error: { code: 'PGRST301', message: 'JWT expired' },
    }));
    const port = creerEspaceEcole(f.fabrique);
    const fin = vi.fn();
    port.surFinDeSession(fin);
    await port.session.connecterAvecGoogle('g', 'n');
    await expect(
      port.proposerHoraires({ id: 'p', siteId: 's', base: BASE, horaires: ['soir'] }),
    ).rejects.toBeInstanceOf(ErreurSession);
    expect(fin).toHaveBeenCalledTimes(1);
  });

  it('lit le dialogue sans identifiant de compte, et répond avec l’identifiant de la réponse et la version lue', async () => {
    const appels: [string, Record<string, unknown> | undefined][] = [];
    const f = fabriqueFausse((nom, args) => {
      appels.push([nom, args]);
      if (nom === 'my_page_proposals')
        return {
          data: [
            {
              proposal_id: 'p-1',
              rubric: 'horaires',
              status: 'precision_demandee',
              base: { shifts: ['matin'] },
              proposed: { shifts: ['soir', 'matin'] },
              submitted_at: '2026-12-02T08:00:00Z',
              status_changed_at: '2026-12-02T09:00:00Z',
              status_reason: 'Le soir ?',
              mine: true,
              row_version: 2,
              accepted_at: null,
              online_at: null,
              messages: [
                {
                  id: 'm',
                  at: '2026-12-02T09:00:00Z',
                  auteur: 'ntanova',
                  genre: 'precision',
                  texte: 'Le soir ?',
                },
              ],
            },
          ],
          error: null,
        };
      return { data: [{ status: 'envoyee', row_version: 3, replayed: false }], error: null };
    });
    const port = creerEspaceEcole(f.fabrique);
    await port.session.connecterAvecGoogle('g', 'n');
    const [p] = await port.propositions('s');
    expect(p?.propose).toEqual(['matin', 'soir']);
    expect(p?.dialogue).toEqual([
      {
        id: 'm',
        le: '2026-12-02T09:00:00Z',
        auteur: 'ntanova',
        genre: 'precision',
        texte: 'Le soir ?',
      },
    ]);
    expect(
      await port.repondreProposition({
        id: 'r-1',
        propositionId: 'p-1',
        version: 2,
        texte: 'Oui.',
      }),
    ).toEqual({ statut: 'envoyee', version: 3, rejouee: false });
    expect(appels.at(-1)).toEqual([
      'answer_page_proposal',
      { p_id: 'p-1', p_row_version: 2, p_reply_id: 'r-1', p_message: 'Oui.' },
    ]);
  });

  it('une réponse sur une proposition changée (PT409) ou sans mandat (42501) garde son sens', async () => {
    for (const [code, refus] of [
      ['PT409', 'a_relire'],
      ['42501', 'sans_mandat'],
    ] as const) {
      const f = fabriqueFausse(() => ({ data: null, error: { code, message: 'refus' } }));
      const port = creerEspaceEcole(f.fabrique);
      await port.session.connecterAvecGoogle('g', 'n');
      const erreur = await port
        .repondreProposition({ id: 'r', propositionId: 'p', version: 1, texte: 'Oui.' })
        .catch((e: unknown) => e);
      expect((erreur as ErreurProposition).refus).toBe(refus);
    }
  });
});

describe('les équipements de l’école (lot 3)', () => {
  const BASE = {
    facts: [
      {
        key: 'cloture',
        label: null,
        value: 'present',
        source: 'terrain',
        observed_on: '2026-11-10',
        note: null,
      },
      {
        key: 'cantine',
        label: null,
        value: 'absent',
        source: 'ecole',
        observed_on: '2026-11-20',
        note: ' Repas apportés ',
      },
      {
        key: 'piscine',
        label: null,
        value: 'present',
        source: 'ecole',
        observed_on: '2026-11-20',
        note: null,
      },
    ],
  };

  it('lit la rubrique dans l’ordre de la base, ignore une ligne illisible et rend la version de départ intacte', async () => {
    const appels: [string, Record<string, unknown> | undefined][] = [];
    const f = fabriqueFausse((nom, args) => {
      appels.push([nom, args]);
      return {
        data: [
          {
            campus_id: 's',
            institution_name: 'É',
            campus_name: 'Centre',
            public_number: '000123',
            published: true,
            base: BASE,
            entries_open: true,
          },
        ],
        error: null,
      };
    });
    const port = creerEspaceEcole(f.fabrique);
    await port.session.connecterAvecGoogle('g', 'n');
    const page = await port.pageEquipements('s');
    expect(appels.at(-1)).toEqual(['my_campus_page', { p_campus: 's', p_rubric: 'equipements' }]);
    expect(page.base).toBe(BASE);
    expect(page.lignes).toEqual([
      {
        cle: 'cantine',
        nom: null,
        etat: 'absent',
        source: 'ecole',
        ditLe: '2026-11-20',
        precision: 'Repas apportés',
      },
      {
        cle: 'cloture',
        nom: null,
        etat: 'present',
        source: 'terrain',
        ditLe: '2026-11-10',
        precision: null,
      },
    ]);
  });

  it('envoie l’identifiant, la version de départ intacte et les seuls changements, nettoyés', async () => {
    const appels: [string, Record<string, unknown> | undefined][] = [];
    const f = fabriqueFausse((nom, args) => {
      appels.push([nom, args]);
      return { data: [{ proposal_id: 'p-1', status: 'envoyee', replayed: false }], error: null };
    });
    const port = creerEspaceEcole(f.fabrique);
    await port.session.connecterAvecGoogle('g', 'n');
    expect(
      await port.proposerEquipements({
        id: 'p-1',
        siteId: 's',
        base: BASE,
        changements: [
          { cle: 'cantine', nom: 'ignoré', etat: 'present', precision: '  Repas chauds ' },
          { cle: 'autre', nom: ' Infirmerie ', etat: 'present', precision: '' },
          { cle: 'cloture', nom: null, etat: 'non_precise', precision: 'ignorée' },
        ],
      }),
    ).toEqual({ id: 'p-1', statut: 'envoyee', rejouee: false });
    expect(appels).toEqual([
      [
        'submit_page_proposal',
        {
          p_id: 'p-1',
          p_campus: 's',
          p_rubric: 'equipements',
          p_base: BASE,
          p_proposed: {
            changes: [
              { key: 'autre', label: 'Infirmerie', value: 'present', note: null },
              { key: 'cantine', label: null, value: 'present', note: 'Repas chauds' },
              { key: 'cloture', label: null, value: 'non_precise', note: null },
            ],
          },
        },
      ],
    ]);
  });

  it('sépare les rubriques : les horaires d’un côté, les équipements de l’autre', async () => {
    const ligne = (id: string, rubric: string, proposed: unknown) => ({
      proposal_id: id,
      rubric,
      status: 'envoyee',
      base: rubric === 'horaires' ? { shifts: ['matin'] } : BASE,
      proposed,
      submitted_at: '2026-12-02T08:00:00Z',
      status_changed_at: '2026-12-02T08:00:00Z',
      status_reason: null,
      mine: true,
      row_version: 1,
      accepted_at: null,
      online_at: null,
      messages: [],
    });
    const f = fabriqueFausse(() => ({
      data: [
        ligne('e', 'equipements', {
          changes: [{ key: 'cantine', label: null, value: 'present', note: null }],
        }),
        ligne('h', 'horaires', { shifts: ['soir'] }),
      ],
      error: null,
    }));
    const port = creerEspaceEcole(f.fabrique);
    await port.session.connecterAvecGoogle('g', 'n');
    expect((await port.propositions('s')).map((p) => p.id)).toEqual(['h']);
    const [e] = await port.propositionsEquipements('s');
    expect(e?.id).toBe('e');
    expect(e?.depart.map((l) => l.cle)).toEqual(['cantine', 'cloture']);
    expect(e?.changements).toEqual([
      { cle: 'cantine', nom: null, etat: 'present', precision: null },
    ]);
  });

  it('un refus de la base garde son sens pour les équipements aussi', async () => {
    for (const [code, refus] of [
      ['23505', 'deja_en_attente'],
      ['PT409', 'a_relire'],
      ['42501', 'sans_mandat'],
      ['22023', 'saisie'],
    ] as const) {
      const f = fabriqueFausse(() => ({ data: null, error: { code, message: 'refus' } }));
      const port = creerEspaceEcole(f.fabrique);
      await port.session.connecterAvecGoogle('g', 'n');
      const erreur = await port
        .proposerEquipements({
          id: 'p',
          siteId: 's',
          base: BASE,
          changements: [{ cle: 'eau', nom: null, etat: 'present', precision: null }],
        })
        .catch((x: unknown) => x);
      expect((erreur as ErreurProposition).refus).toBe(refus);
    }
  });
});

describe('le nom du site lu dans la base (ticket 291, revue de la PR 293)', () => {
  it('lit le libellé brut : un vrai nom en minuscules reste, un libellé absent arrive vide ; sans la colonne, le nom d’avant', () => {
    expect(nomDuSiteLu({ campus_name: 'annexe', campus_label: 'annexe' })).toBe('annexe');
    expect(nomDuSiteLu({ campus_name: 'bicala-plateau', campus_label: null })).toBe('');
    // Base pas encore migrée : la colonne manque, l'affichage d'avant reste.
    expect(nomDuSiteLu({ campus_name: 'bicala-plateau' })).toBe('bicala-plateau');
  });
});
