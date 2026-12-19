// Le pilote Laravel parle HTTP : routes, jeton, et traduction des réponses en erreurs que la file d'envoi sait traiter.
// `fetch` est simulé ; aucun serveur n'est nécessaire.
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ErreurRejet, ErreurReseau, ErreurSession } from '@/domain/erreurs';
import type { PhotoPrete, ReleveAEnvoyer } from '@/domain/types';

vi.mock('@/config/env', () => ({
  env: {
    pilote: 'laravel',
    laravelUrl: 'https://api.exemple.test/',
    supabaseUrl: undefined,
    supabaseCle: undefined,
    googleClientId: undefined,
    guideUrl: 'https://exemple.test/guide/',
  },
}));

const { creerApiLaravel } = await import('@/api/laravel');
const { ecrireSessionLaravel, effacerSessionLaravel } = await import('@/api/laravel/client');

interface Appel {
  url: string;
  init: RequestInit;
}

function simuler(reponses: (Response | Error)[]) {
  const appels: Appel[] = [];
  vi.stubGlobal(
    'fetch',
    vi.fn(async (url: string, init: RequestInit) => {
      appels.push({ url, init });
      const suivante = reponses.shift();
      if (!suivante) throw new Error('pas de réponse prévue');
      if (suivante instanceof Error) throw suivante;
      return suivante;
    }),
  );
  return appels;
}

const json = (corps: unknown, statut = 200) =>
  new Response(JSON.stringify(corps), { status: statut });

const releve = { id: 'r1', nomEnseigne: '[École 1]' } as unknown as ReleveAEnvoyer;

beforeEach(async () => {
  vi.stubGlobal('navigator', { onLine: true });
  await ecrireSessionLaravel({ jeton: 'jeton-api', utilisateur: { id: 'u1', email: null } });
});

afterEach(async () => {
  vi.unstubAllGlobals();
  await effacerSessionLaravel();
});

describe('les routes et le jeton', () => {
  it('lit le profil sur /api/v1/moi avec le jeton de la session', async () => {
    const appels = simuler([json({ id: 'u1', prenom: 'Awa', statut: 'actif', lotId: null })]);
    const profil = await creerApiLaravel().relais.monProfil();
    expect(profil.prenom).toBe('Awa');
    expect(appels[0]?.url).toBe('https://api.exemple.test/api/v1/moi');
    expect(appels[0]?.init.headers).toMatchObject({ Authorization: 'Bearer jeton-api' });
  });

  it('sans session, aucun appel ne part : la session est perdue', async () => {
    await effacerSessionLaravel();
    const appels = simuler([]);
    await expect(creerApiLaravel().relais.monProfil()).rejects.toBeInstanceOf(ErreurSession);
    expect(appels).toHaveLength(0);
  });

  it('envoie une photo en corps brut avec ses métadonnées en en-têtes', async () => {
    const appels = simuler([json({ reponse: 'recu' }, 201)]);
    const photo = {
      id: 'p1',
      role: 'signboard',
      mime: 'image/webp',
      contenu: new ArrayBuffer(8),
      largeur: 800,
      hauteur: 600,
      prisLe: '2026-12-01T10:00:00.000Z',
      onYVoit: ['signboard', 'entrance'],
    } as unknown as PhotoPrete;
    expect(await creerApiLaravel().relais.envoyerPhoto('r1', photo)).toBe('recu');
    expect(appels[0]?.url).toBe('https://api.exemple.test/api/v1/photos/r1/p1');
    expect(appels[0]?.init.method).toBe('PUT');
    expect(appels[0]?.init.body).toBe(photo.contenu);
    expect(appels[0]?.init.headers).toMatchObject({
      'Content-Type': 'image/webp',
      'X-Photo-Role': 'signboard',
      'X-Photo-Largeur': '800',
      'X-Photo-On-Y-Voit': 'signboard,entrance',
    });
  });
});

describe('les réponses d’un envoi', () => {
  it('« reçu » à la première fois, « déjà reçu » au rejeu (409)', async () => {
    simuler([json({ reponse: 'recu' }, 201), json({ message: 'déjà là' }, 409)]);
    const { relais } = creerApiLaravel();
    expect(await relais.envoyerReleve(releve)).toBe('recu');
    expect(await relais.envoyerReleve(releve)).toBe('deja_recu');
  });

  it('un réseau qui lâche laisse la fiche en file (ErreurReseau)', async () => {
    simuler([new TypeError('Failed to fetch')]);
    await expect(creerApiLaravel().relais.envoyerReleve(releve)).rejects.toBeInstanceOf(
      ErreurReseau,
    );
  });

  it('un refus (403, 422) sort de la file avec son message et son code', async () => {
    simuler([json({ code: '42501', message: 'Compte relais inactif.' }, 403)]);
    const erreur = await creerApiLaravel()
      .relais.envoyerReleve(releve)
      .catch((e: unknown) => e);
    expect(erreur).toBeInstanceOf(ErreurRejet);
    expect(erreur).toMatchObject({ code: '42501', message: 'Compte relais inactif.' });
  });

  it('un 401 dit que la session est perdue', async () => {
    simuler([json({ message: 'Non authentifié.' }, 401)]);
    await expect(creerApiLaravel().relais.envoyerReleve(releve)).rejects.toBeInstanceOf(
      ErreurSession,
    );
  });

  it('une panne du serveur (503) n’est ni un refus ni une session perdue', async () => {
    simuler([json({ message: 'maintenance' }, 503)]);
    const erreur = await creerApiLaravel()
      .relais.envoyerReleve(releve)
      .catch((e: unknown) => e);
    expect(erreur).toBeInstanceOf(Error);
    expect(erreur).not.toBeInstanceOf(ErreurRejet);
    expect(erreur).not.toBeInstanceOf(ErreurSession);
    expect((erreur as Error).message).toContain('503');
  });
});

describe('la session', () => {
  it('se connecte avec Google, garde le jeton sur le téléphone et se relit sans réseau', async () => {
    await effacerSessionLaravel();
    const appels = simuler([
      json({ jeton: 'nouveau-jeton', utilisateur: { id: 'u2', email: 'a@exemple.test' } }),
    ]);
    const { session } = creerApiLaravel();
    expect(await session.utilisateur()).toBeNull();
    await session.connecterAvecGoogle('jeton-google', 'nonce');
    expect(JSON.parse(String(appels[0]?.init.body))).toEqual({
      jeton: 'jeton-google',
      nonce: 'nonce',
    });
    expect(appels[0]?.init.headers).not.toHaveProperty('Authorization');
    expect(await session.utilisateur()).toEqual({ id: 'u2', email: 'a@exemple.test' });
  });

  it('un jeton refusé par le serveur (401) demande de se reconnecter, un réseau coupé non', async () => {
    const { session } = creerApiLaravel();
    simuler([new TypeError('Failed to fetch')]);
    expect(await session.etat()).toBe('hors_ligne');
    simuler([json({ message: 'expiré' }, 401)]);
    expect(await session.etat()).toBe('reconnecter');
    expect(await session.utilisateur()).toBeNull();
  });

  it('se déconnecter efface la session locale même si le réseau échoue', async () => {
    const { session } = creerApiLaravel();
    simuler([new TypeError('Failed to fetch')]);
    await session.deconnecter();
    expect(await session.utilisateur()).toBeNull();
  });
});
