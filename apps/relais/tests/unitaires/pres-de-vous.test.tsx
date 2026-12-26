// @vitest-environment jsdom
// « Près de vous, si vous passez devant » : rien n'est confié, rien n'est demandé sans un appui.
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Api } from '@/api';
import { base, garder, lireMemoire } from '@/db/base-locale';
import { ErreurReseau } from '@/domain/erreurs';
import { erreursEtape1, erreursEtape3, versReleve } from '@/domain/fiche';
import {
  autourDeMoi,
  dansLaVille,
  direDistance,
  phraseDuManque,
  type EcoleAVoir,
} from '@/domain/pres-de-vous';
import { EncartTaches } from '@/features/ajouter/EncartTaches';
import { PresDeVous } from '@/features/accueil/PresDeVous';
import { commencerVisiteLibre } from '@/services/actions-fiches';
import { actualiser } from '@/services/synchro';

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

const ecole = (id: string, champs: Partial<EcoleAVoir> = {}): EcoleAVoir => ({
  id,
  nom: `École ${id}`,
  etiquette: null,
  ville: 'Pointe-Noire',
  quartier: 'Tié-Tié',
  typeEcole: 'privee',
  niveaux: ['primaire'],
  repere: 'Près du marché',
  position: { latitude: -4.79, longitude: 11.9 },
  manque: ['photo'],
  ...champs,
});
const ici = { latitude: -4.79, longitude: 11.9 };
const au = (metres: number) => ({ latitude: -4.79 + metres / 111_195, longitude: 11.9 });

let boite: HTMLDivElement;
let racine: Root;
const lire = () => (boite.textContent ?? '').replace(/\u00a0/g, ' ');
const attendre = () => act(() => new Promise((r) => setTimeout(r, 60)));
const bouton = (nom: string) =>
  [...boite.querySelectorAll('button')].find((b) => b.textContent?.includes(nom)) as HTMLElement;

beforeEach(async () => {
  await base.fiches.clear();
  await base.memoire.clear();
  await garder('profil', { id: 'u1', prenom: 'Awa', statut: 'actif', lotId: null });
  boite = document.createElement('div');
  racine = createRoot(boite);
});
afterEach(() => {
  act(() => racine.unmount());
  vi.unstubAllGlobals();
});

describe('le choix des écoles', () => {
  it('cinq au plus, la plus proche d’abord, jamais à plus de 10 km', () => {
    const liste = [900, 200, 5000, 50, 12_000, 3000, 400].map((m) =>
      ecole(String(m), { position: au(m) }),
    );
    expect(autourDeMoi(liste, ici).map((e) => e.ecole.id)).toEqual([
      '50',
      '200',
      '400',
      '900',
      '3000',
    ]);
    expect(autourDeMoi([ecole('loin', { position: au(12_000) })], ici)).toEqual([]);
  });

  it('une école sans position vient après celles de sa ville, sans distance inventée', () => {
    const liste = [
      ecole('sans', { position: null, manque: ['position'] }),
      ecole('ailleurs', { position: null, ville: 'Ouesso' }),
      ecole('b', { position: au(300) }),
    ];
    expect(autourDeMoi(liste, ici).map((e) => [e.ecole.id, e.distance === null])).toEqual([
      ['b', false],
      ['sans', true],
    ]);
    expect(dansLaVille(liste, 'Ouesso').map((e) => e.ecole.id)).toEqual(['ailleurs']);
  });

  it('dit ce qui manque et la distance en mots simples', () => {
    expect(phraseDuManque(['photo'])).toBe('Il manque une photo.');
    expect(phraseDuManque(['photo', 'repere', 'position'])).toBe(
      'Il manque une photo, un repère écrit et sa position.',
    );
    expect([direDistance(4), direDistance(347), direDistance(1234)]).toEqual([
      'à 10 m',
      'à 350 m',
      'à 1,2 km',
    ]);
  });
});

describe('à l’écran', () => {
  const montrer = async (ecoles?: EcoleAVoir[]) => {
    if (ecoles) await garder('ecolesAVoir', ecoles);
    act(() => racine.render(<PresDeVous surChoisir={() => {}} />));
    await attendre();
  };

  it('ne demande la position que sur un appui, puis montre la plus proche', async () => {
    const watchPosition = vi.fn((recu: PositionCallback) => {
      setTimeout(
        () =>
          recu({ coords: { ...ici, accuracy: 12 }, timestamp: Date.now() } as GeolocationPosition),
        0,
      );
      return 1;
    });
    vi.stubGlobal('navigator', {
      geolocation: { watchPosition, clearWatch: vi.fn(), getCurrentPosition: vi.fn() },
    });
    await montrer([ecole('loin', { position: au(800) }), ecole('pres', { position: au(120) })]);
    expect(watchPosition).not.toHaveBeenCalled();
    expect(lire()).toContain('Sans obligation');
    act(() => bouton('Voir près de moi').click());
    await attendre();
    expect(watchPosition).toHaveBeenCalledOnce();
    expect(lire()).toContain('à 120 m');
    expect(lire().indexOf('École pres')).toBeLessThan(lire().indexOf('École loin'));
    expect(lire().match(/Sans obligation/g)).toHaveLength(1);
    expect(lire()).not.toMatch(/à faire|mission|avant le|réserv|paie|FCFA/i);

    // Le relais a bougé, ou préfère une ville : tout reste possible sans recharger.
    act(() => bouton('Reprendre ma position').click());
    await attendre();
    expect(watchPosition).toHaveBeenCalledTimes(2);
    const villes = boite.querySelector('select') as HTMLSelectElement;
    expect(villes.value).toBe('');
    act(() => {
      villes.value = 'Pointe-Noire';
      villes.dispatchEvent(new Event('change', { bubbles: true }));
    });
    await attendre();
    expect(await lireMemoire('villeAVoir')).toBe('Pointe-Noire');
    expect(lire()).not.toContain('à 120 m');
    expect(lire()).toContain('École pres');
  });

  it('position refusée : elle le dit, et la ville choisie se garde', async () => {
    const watchPosition = vi.fn((_: PositionCallback, echec: PositionErrorCallback) => {
      setTimeout(() => echec({ code: 1 } as GeolocationPositionError), 0);
      return 1;
    });
    vi.stubGlobal('navigator', {
      geolocation: { watchPosition, clearWatch: vi.fn(), getCurrentPosition: vi.fn() },
    });
    await montrer([ecole('a'), ecole('b', { ville: 'Ouesso' })]);
    act(() => bouton('Voir près de moi').click());
    await attendre();
    expect(lire()).toContain('Choisissez une ville');
    await garder('villeAVoir', 'Ouesso');
    await attendre();
    expect(lire()).toContain('École b');
    expect(lire()).not.toContain('École a');
  });

  it('liste vide : une phrase honnête ; liste jamais lue : rien', async () => {
    await montrer();
    expect(lire()).toBe('');
    await garder('ecolesAVoir', []);
    await attendre();
    expect(lire()).toContain('Rien à compléter pour le moment.');
    expect(boite.querySelector('button')).toBeNull();
  });

  it('une école déjà en cours sur ce téléphone ne se propose plus', async () => {
    await commencerVisiteLibre(ecole('a', { ville: 'Ouesso' }));
    await garder('villeAVoir', 'Ouesso');
    await montrer([ecole('a', { ville: 'Ouesso' }), ecole('b', { ville: 'Ouesso' })]);
    expect(lire()).toContain('École b');
    expect(lire()).not.toContain('École a');
  });
});

describe('la fiche ouverte', () => {
  it('une contre-visite, école déjà reconnue, sans consigne ni rencontre imposée', async () => {
    expect(await commencerVisiteLibre(ecole('a', { manque: ['repere'], repere: null }))).toBe('ok');
    const [fiche] = await base.fiches.toArray();
    if (!fiche) throw new Error('pas de fiche');
    expect(fiche).toMatchObject({
      type: 'contre_visite',
      etat: 'brouillon',
      compteId: 'u1',
      nomEnseigne: 'École a',
    });
    expect(versReleve(fiche)).toMatchObject({
      type: 'contre_visite',
      doublonDe: 'a',
      reponseDoublon: 'la_meme',
    });
    // La photo est déjà en ligne, et le relais n'a pas à entrer dans l'école.
    expect(erreursEtape1(fiche)).toEqual({});
    expect(erreursEtape3(fiche)).toEqual({});
    expect(fiche.taches).toMatchObject({ photo: false, position: true, direction: false });
    act(() => racine.render(<EncartTaches fiche={fiche} />));
    expect(lire()).toContain('Il manque un repère écrit.');
    expect(boite.innerHTML).not.toMatch(/À faire/i);
    expect(await commencerVisiteLibre(ecole('b'))).toBe('brouillon_existant');
  });
});

describe('la lecture', () => {
  const api = (ecolesAVoir: () => Promise<EcoleAVoir[]>) =>
    ({
      nom: 'laravel',
      session: { etat: async () => 'pret', utilisateur: async () => ({ id: 'u1' }) },
      relais: {
        monProfil: async () => ({ id: 'u1', prenom: 'Awa', statut: 'actif', lotId: null }),
        monLot: async () => null,
        lieuxConnus: async () => [],
        mesReleves: async () => [],
        mesMissions: async () => [],
        zonesOuvertes: async () => [],
        ecolesDuPays: async () => [],
        ecolesAVoir,
      },
    }) as unknown as Api;

  it('la liste se garde, et une coupure ou une panne laisse la dernière', async () => {
    expect(await actualiser(api(async () => [ecole('a')]))).toBe('pret');
    expect(await actualiser(api(() => Promise.reject(new Error('panne'))))).toBe('pret');
    expect(await actualiser(api(() => Promise.reject(new ErreurReseau('coupé'))))).toBe(
      'hors_ligne',
    );
    expect((await lireMemoire('ecolesAVoir'))?.map((e) => e.id)).toEqual(['a']);
  });
});
