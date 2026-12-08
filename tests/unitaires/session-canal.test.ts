import { afterEach, describe, expect, it, vi } from 'vitest';
import {
  CANAL_SESSION,
  diffuserSession,
  ecouterSession,
  type EvenementSession,
} from '../../src/modele/session-canal';

class FauxBroadcastChannel {
  static ouverts = new Set<FauxBroadcastChannel>();
  readonly nom: string;
  onmessage: ((ev: MessageEvent) => void) | null = null;
  ferme = false;

  constructor(nom: string) {
    this.nom = nom;
    FauxBroadcastChannel.ouverts.add(this);
  }

  postMessage(data: unknown) {
    for (const c of FauxBroadcastChannel.ouverts) {
      if (c !== this && !c.ferme && c.nom === this.nom) {
        c.onmessage?.({ data } as MessageEvent);
      }
    }
  }

  close() {
    this.ferme = true;
    FauxBroadcastChannel.ouverts.delete(this);
  }
}

afterEach(() => {
  FauxBroadcastChannel.ouverts.clear();
  vi.unstubAllGlobals();
});

describe('canal de session entre onglets', () => {
  it('transmet fin et connexion entre onglets, ignore les messages malformés et se désabonne proprement', () => {
    vi.stubGlobal('BroadcastChannel', FauxBroadcastChannel);
    const recus: EvenementSession[] = [];
    const arreter = ecouterSession((ev) => recus.push(ev));

    diffuserSession({ type: 'connexion', compte: 'compte-1' });
    diffuserSession({ type: 'fin' });

    // Un message inconnu ou malformé sur le même canal est ignoré sans erreur.
    const intrus = new FauxBroadcastChannel(CANAL_SESSION);
    intrus.postMessage(null);
    intrus.postMessage({ type: 'connexion', compte: 42 });
    intrus.postMessage({ type: 'autre' });
    intrus.close();

    expect(recus).toEqual([{ type: 'connexion', compte: 'compte-1' }, { type: 'fin' }]);

    arreter();
    diffuserSession({ type: 'fin' });
    expect(recus).toHaveLength(2);
    expect(FauxBroadcastChannel.ouverts.size).toBe(0);
  });

  it('reste silencieux si BroadcastChannel est absent ou refuse de s’ouvrir', () => {
    vi.stubGlobal('BroadcastChannel', undefined);
    const arreter = ecouterSession(() => {});
    expect(() => diffuserSession({ type: 'fin' })).not.toThrow();
    expect(() => arreter()).not.toThrow();

    vi.stubGlobal(
      'BroadcastChannel',
      class {
        constructor() {
          throw new Error('interdit');
        }
      },
    );
    const arreter2 = ecouterSession(() => {});
    expect(() => diffuserSession({ type: 'connexion', compte: 'c-1' })).not.toThrow();
    expect(() => arreter2()).not.toThrow();
  });
});
