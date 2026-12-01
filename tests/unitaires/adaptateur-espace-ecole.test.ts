// L'adaptateur de l'espace école (lot 1 SaaS, ticket 254) : ce que le faux serveur des parcours ne rejoue pas. Se déconnecter
// sans réseau oublie quand même la session (`signOut` de Supabase la garde quand le serveur ne répond pas) ; un refus
// d'invitation ne porte ni le jeton ni le message de la base ; une session perdue prévient l'écran. La vraie API :
// `outils/recette/exercice-session-ecole.mjs`.
import type { SupabaseClient } from '@supabase/supabase-js';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ErreurInvitation } from '../../src/modele/espace-ecole';
import { ErreurSession } from '../../src/modele/ports';
import { creerEspaceEcole } from '../../src/infra/supabase/espace-ecole';

// Le module lit la configuration de la construction ; ici, le client est fabriqué par le test.
vi.mock('astro:env/client', () => ({
  PUBLIC_SUPABASE_URL: 'http://127.0.0.1:1',
  PUBLIC_SUPABASE_PUBLISHABLE_KEY: 'cle-de-test',
}));

const JETON = 'ab'.repeat(32);

function fabriqueFausse(
  rpc: (
    nom: string,
  ) => { data: unknown; error: unknown } | Promise<{ data: unknown; error: unknown }>,
) {
  const rappelsAuth: ((evenement: string) => void)[] = [];
  const signOut = vi.fn(async () => {
    throw new TypeError('Failed to fetch');
  });
  const dispose = vi.fn(async () => {});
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
          getSession: async () => ({ data: { session: null }, error: null }),
        },
        rpc: async (nom: string) => rpc(nom),
      }) as unknown as SupabaseClient,
  );
  return { fabrique, dispose, rappelsAuth, signOut };
}

beforeEach(() => vi.stubGlobal('navigator', { onLine: true }));
afterEach(() => vi.unstubAllGlobals());

describe('la session de l’école', () => {
  it('se déconnecter sans réponse du serveur oublie quand même la session, et un nouveau client sert la suivante', async () => {
    const f = fabriqueFausse(() => ({ data: [], error: null }));
    const port = creerEspaceEcole(f.fabrique);
    await port.session.connecterAvecGoogle('jeton-google', 'nonce');
    expect(port.compte()?.email).toBe('rose@exemple.test');

    await port.session.deconnecter();
    expect(f.signOut).toHaveBeenCalledWith({ scope: 'local' });
    expect(port.compte()).toBeNull();
    expect(f.dispose).toHaveBeenCalledTimes(1);

    await port.session.connecterAvecGoogle('jeton-google', 'nonce');
    expect(f.fabrique).toHaveBeenCalledTimes(2);
  });

  it('une fin de session venue du serveur prévient l’écran ; une déconnexion voulue, non', async () => {
    const f = fabriqueFausse(() => ({ data: [], error: null }));
    const port = creerEspaceEcole(f.fabrique);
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
    const port = creerEspaceEcole(f.fabrique);
    const fin = vi.fn();
    port.surFinDeSession(fin);
    await port.session.connecterAvecGoogle('g', 'n');
    const ancienneLecture = port.mesMandats();
    port.oublier();
    const compte = await port.session.connecterAvecGoogle('g', 'n');
    f.rappelsAuth[0]!('SIGNED_OUT');
    reponse.resolve({ data: null, error: { code: 'PGRST301', message: 'JWT expired' } });
    await expect(ancienneLecture).rejects.toBeInstanceOf(ErreurSession);
    expect(port.compte()).toBe(compte);
    expect(fin).not.toHaveBeenCalled();
  });

  it('un jeton refusé par l’API (session perdue) vide la session et prévient l’écran', async () => {
    const f = fabriqueFausse(() => ({
      data: null,
      error: { code: 'PGRST301', message: 'JWT expired' },
    }));
    const port = creerEspaceEcole(f.fabrique);
    const fin = vi.fn();
    port.surFinDeSession(fin);
    await port.session.connecterAvecGoogle('g', 'n');
    await expect(port.mesMandats()).rejects.toBeInstanceOf(ErreurSession);
    expect(fin).toHaveBeenCalledTimes(1);
    expect(port.compte()).toBeNull();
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
