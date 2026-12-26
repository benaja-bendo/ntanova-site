// Le pilote Laravel parle HTTP : routes, droits, et traduction des réponses en erreurs que la file d'envoi sait traiter.
// `fetch` est simulé ; aucun serveur n'est nécessaire.
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ErreurRejet, ErreurReseau, ErreurSession } from '@/domain/erreurs';
import type { PhotoPrete, ReleveAEnvoyer } from '@/domain/types';

import { creerApiLaravel } from '@/api/laravel';
import { appeler, autoriser } from '@/api/laravel/client';
import { lireLiaison, verrouiller } from '@/api/laravel/liaison';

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
  new Response(JSON.stringify(corps), {
    status: statut,
    headers: { 'Content-Type': 'application/json' },
  });

const releve = { id: 'r1', nomEnseigne: '[École 1]' } as unknown as ReleveAEnvoyer;

const moi = {
  id: 'u1',
  prenom: 'Awa',
  statut: 'actif',
  lotId: null,
  csrf: 'formulaire',
  reference: 'navigation',
  site: '/',
  compte: '/mon-compte',
};
beforeEach(async () => {
  vi.stubGlobal('navigator', { onLine: true });
  simuler([json(moi)]);
  await creerApiLaravel().session.ouvrir?.();
});
afterEach(async () => {
  vi.unstubAllGlobals();
  autoriser(null);
  const liaison = await lireLiaison();
  if (liaison) await verrouiller(liaison.reference, false);
});
describe('la session personnelle du navigateur', () => {
  it('lit le profil sur le même hôte sans secret persistant dans le profil ou la liaison', async () => {
    const appels = simuler([json(moi)]);
    const { session, relais } = creerApiLaravel();
    await session.ouvrir?.();
    expect(appels[0]?.url).toBe('/api/v1/moi');
    expect(appels[0]?.init).toMatchObject({
      credentials: 'same-origin',
      mode: 'same-origin',
      redirect: 'error',
      referrerPolicy: 'same-origin',
      cache: 'no-store',
    });
    expect(appels[0]?.init.headers).not.toHaveProperty('Authorization');
    expect(await relais.monProfil()).toEqual({
      id: 'u1',
      prenom: 'Awa',
      statut: 'actif',
      lotId: null,
    });
    expect(await lireLiaison()).toEqual({
      cle: 'courante',
      id: 'u1',
      reference: 'navigation',
      etat: 'ouverte',
    });
  });
  it('sans preuve de formulaire, aucune écriture ne part', async () => {
    autoriser(null);
    const appels = simuler([]);
    await expect(creerApiLaravel().relais.envoyerReleve(releve, 'u1')).rejects.toBeInstanceOf(
      ErreurSession,
    );
    expect(appels).toHaveLength(0);
  });
  it('refuse un auteur absent, un autre compte et un hôte externe', async () => {
    const appels = simuler([]);
    const { relais } = creerApiLaravel();
    await expect(relais.envoyerReleve(releve)).rejects.toBeInstanceOf(ErreurSession);
    await expect(relais.envoyerReleve(releve, 'u2')).rejects.toBeInstanceOf(ErreurSession);
    await expect(appeler('https://exemple.test')).rejects.toThrow();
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
    expect(await creerApiLaravel().relais.envoyerPhoto('r1', photo, 'u1')).toBe('recu');
    expect(appels[0]?.url).toBe('/api/v1/photos/r1/p1');
    expect(appels[0]?.init.method).toBe('PUT');
    expect(appels[0]?.init.body).toBe(photo.contenu);
    expect(appels[0]?.init.headers).toMatchObject({
      'Content-Type': 'image/webp',
      'X-CSRF-TOKEN': 'formulaire',
      'X-Relais-Auteur': 'u1',
      'X-Photo-Role': 'signboard',
      'X-Photo-Largeur': '800',
      'X-Photo-On-Y-Voit': 'signboard,entrance',
    });
  });
});

describe('les réponses d’un envoi', () => {
  it('« reçu » à la première fois, « déjà reçu » au rejeu identique', async () => {
    simuler([json({ reponse: 'recu' }, 201), json({ reponse: 'deja_recu' }, 200)]);
    const { relais } = creerApiLaravel();
    expect(await relais.envoyerReleve(releve, 'u1')).toBe('recu');
    expect(await relais.envoyerReleve(releve, 'u1')).toBe('deja_recu');
  });

  it('un conflit sur le contenu reste expliqué, une page HTML ou une réponse sans accusé laisse la fiche en attente', async () => {
    const { relais } = creerApiLaravel();
    simuler([json({}, 409), new Response('<html></html>'), json({})]);
    await expect(relais.envoyerReleve(releve, 'u1')).rejects.toBeInstanceOf(ErreurRejet);
    await expect(relais.envoyerReleve(releve, 'u1')).rejects.toThrow(/indisponible/);
    await expect(relais.envoyerReleve(releve, 'u1')).rejects.toThrow(/Accusé/);
  });
  it('un réseau qui lâche laisse la fiche en file (ErreurReseau)', async () => {
    simuler([new TypeError('Failed to fetch')]);
    await expect(creerApiLaravel().relais.envoyerReleve(releve, 'u1')).rejects.toBeInstanceOf(
      ErreurReseau,
    );
  });

  it('un refus (403, 422) sort de la file avec son message et son code', async () => {
    simuler([json({ code: '42501', message: 'Compte relais inactif.' }, 403)]);
    const erreur = await creerApiLaravel()
      .relais.envoyerReleve(releve, 'u1')
      .catch((e: unknown) => e);
    expect(erreur).toBeInstanceOf(ErreurRejet);
    expect(erreur).toMatchObject({ code: '42501', message: 'Compte relais inactif.' });
  });

  it('un 401 dit que la session est perdue', async () => {
    simuler([json({ message: 'Non authentifié.' }, 401)]);
    await expect(creerApiLaravel().relais.envoyerReleve(releve, 'u1')).rejects.toBeInstanceOf(
      ErreurSession,
    );
  });

  it('une panne du serveur (503) n’est ni un refus ni une session perdue', async () => {
    simuler([json({ message: 'maintenance' }, 503)]);
    const erreur = await creerApiLaravel()
      .relais.envoyerReleve(releve, 'u1')
      .catch((e: unknown) => e);
    expect(erreur).toBeInstanceOf(Error);
    expect(erreur).not.toBeInstanceOf(ErreurRejet);
    expect(erreur).not.toBeInstanceOf(ErreurSession);
    expect((erreur as Error).message).toContain('503');
  });
});

describe('la liaison hors ligne', () => {
  it('ne reçoit jamais l’identité de Google directement sur le téléphone', async () => {
    const appels = simuler([]);
    await expect(
      creerApiLaravel().session.connecterAvecGoogle('simulation', 'nonce'),
    ).rejects.toBeInstanceOf(ErreurSession);
    expect(appels).toHaveLength(0);
  });
  it('retrouve l’auteur sans réseau et le verrouille quand le serveur refuse la session', async () => {
    const { session } = creerApiLaravel();
    simuler([new TypeError('Failed to fetch')]);
    expect(await session.etat()).toBe('hors_ligne');
    vi.stubGlobal('navigator', { onLine: false });
    expect((await session.ouvrir?.())?.id).toBe('u1');
    vi.stubGlobal('navigator', { onLine: true });
    simuler([json({ message: 'Session terminée' }, 401)]);
    expect(await session.etat()).toBe('reconnecter');
    expect(await session.utilisateur()).toBeNull();
  });
  it('site muet : s’ouvre vite sur ce que garde le téléphone, sans rien pouvoir envoyer', async () => {
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
    vi.stubGlobal('document', { querySelector: () => ({}) });
    vi.stubGlobal('fetch', (_url: string, { signal }: RequestInit) => {
      return new Promise((_, rejeter) =>
        signal!.addEventListener('abort', () => rejeter(new DOMException('délai', 'AbortError'))),
      );
    });
    try {
      const { session, relais } = creerApiLaravel();
      const ouverture = session.ouvrir?.();
      while (vi.getTimerCount() === 0) await new Promise((r) => setImmediate(r));
      await vi.advanceTimersByTimeAsync(2500);
      expect((await ouverture)?.id).toBe('u1');
      await expect(relais.envoyerReleve(releve, 'u1')).rejects.toBeInstanceOf(ErreurSession);
    } finally {
      vi.useRealTimers();
    }
  });
  it('page du téléphone, mais un autre compte connecté : rien de l’ancien ne s’ouvre', async () => {
    vi.stubGlobal('document', { querySelector: () => ({}) });
    simuler([json({ ...moi, id: 'u2', reference: 'suivante' })]);
    expect((await creerApiLaravel().session.ouvrir?.())?.id).toBe('u2');
  });
  it('une panne du service ne verrouille pas la collecte et ne laisse rien partir', async () => {
    const { session } = creerApiLaravel();
    simuler([json({ message: 'maintenance' }, 503), new Response('<html>Portail</html>')]);
    expect(await session.etat()).toBe('hors_ligne');
    expect(await session.etat()).toBe('hors_ligne');
    expect((await session.utilisateur())?.id).toBe('u1');
    expect(await lireLiaison()).toMatchObject({ etat: 'ouverte' });
  });
  it('verrouille immédiatement, puis confirme la fermeture de cette session au retour', async () => {
    const { session } = creerApiLaravel();
    vi.stubGlobal('navigator', { onLine: false });
    await session.deconnecter();
    expect(await session.ouvrir?.()).toBeNull();
    expect(await session.utilisateur()).toBeNull();
    expect(await lireLiaison()).toEqual({
      cle: 'courante',
      etat: 'fermeture',
      reference: 'navigation',
    });
    vi.stubGlobal('navigator', { onLine: true });
    const appels = simuler([json(moi), new Response(null, { status: 204 })]);
    expect(await session.resoudreFermeture?.()).toBe(true);
    expect(appels[1]?.url).toBe('/api/v1/auth/deconnexion');
    expect(await lireLiaison()).toBeUndefined();
  });
  it('ne ferme jamais la session suivante', async () => {
    const { session } = creerApiLaravel();
    await session.deconnecter();
    const appels = simuler([json({ csrf: 'nouveau', reference: 'suivante' })]);
    expect(await session.resoudreFermeture?.()).toBe(true);
    expect(appels).toHaveLength(1);
  });
  it('un accès suspendu interrompt toute la file', async () => {
    simuler([json({ code: 'acces_inactif' }, 403)]);
    expect(await creerApiLaravel().session.etat()).toBe('reconnecter');
    expect(await lireLiaison()).toBeUndefined();
  });
  it('un refus entre la vérification et le dépôt empêche aussi la réouverture hors ligne', async () => {
    const { session, relais } = creerApiLaravel();
    simuler([json(moi), json({}, 401)]);
    expect(await session.etat()).toBe('pret');
    await expect(relais.envoyerReleve(releve, 'u1')).rejects.toBeInstanceOf(ErreurSession);
    vi.stubGlobal('navigator', { onLine: false });
    expect(await session.ouvrir?.()).toBeNull();
  });
});

describe('course entre onglets', () => {
  it('un refus tardif de lecture ne supprime pas la révocation en attente', async () => {
    const { session } = creerApiLaravel();
    let refuser!: (rep: Response) => void;
    const lecture = vi.fn(
      () =>
        new Promise<Response>((ok) => {
          refuser = ok;
        }),
    );
    vi.stubGlobal('fetch', lecture);
    const attente = session.etat();
    await vi.waitFor(() => expect(lecture).toHaveBeenCalledOnce());
    await session.deconnecter();
    refuser(json({}, 419));
    expect(await attente).toBe('reconnecter');
    expect(await lireLiaison()).toMatchObject({ etat: 'fermeture', reference: 'navigation' });
  });
  it('un ancien onglet ne ferme pas la liaison suivante', async () => {
    const { session } = creerApiLaravel();
    const { ouvrirLiaison } = await import('@/api/laravel/liaison');
    await ouvrirLiaison('u2', 'autre', await lireLiaison());
    await session.fermerSiOuverte?.(moi.reference);
    expect(await lireLiaison()).toMatchObject({ etat: 'ouverte', id: 'u2' });
    await session.deconnecter();
    expect(await lireLiaison()).toMatchObject({ etat: 'ouverte', id: 'u2' });
    expect(await session.utilisateur()).toBeNull();
  });
  it('une lecture en retard ne réintroduit pas une liaison verrouillée', async () => {
    const { session } = creerApiLaravel();
    let livrer!: (rep: Response) => void;
    const reponse = new Promise<Response>((resoudre) => {
      livrer = resoudre;
    });
    const lecture = vi.fn(() => reponse);
    vi.stubGlobal('fetch', lecture);
    const demarrage = session.ouvrir?.();
    await vi.waitFor(() => expect(lecture).toHaveBeenCalledOnce());
    await session.deconnecter();
    livrer(json(moi));
    expect(await demarrage).toBeNull();
    expect(await lireLiaison()).toMatchObject({ etat: 'fermeture' });
  });
  it('une erreur de formulaire à la fermeture maintient la demande de révocation', async () => {
    const { session } = creerApiLaravel();
    await session.deconnecter();
    simuler([json(moi), json({}, 419)]);
    expect(await session.resoudreFermeture?.()).toBe(false);
    expect((await lireLiaison())?.etat).toBe('fermeture');
  });
});
