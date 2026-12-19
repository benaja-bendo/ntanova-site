import type { PortSession } from '@/api/contrats';
import { ErreurRejet, ErreurReseau, ErreurSession } from '@/domain/erreurs';
import { diffuserSession } from '@/domain/session-canal';
import type { Profil, Utilisateur } from '@/domain/types';
import { appeler, autoriser, type Preuve } from './client';
import { lireLiaison, ouvrirLiaison, verrouiller } from './liaison';

type Etat = Profil & Preuve & { compte: string; site: string };
// L’onglet reste lié à la connexion avec laquelle sa page a été ouverte.
let onglet: string | null = null;
let actif: Etat | null = null;
let erreur: string | null = null;
export const motifDeFermeture = () => erreur;
export const adresses = () => ({
  compte: actif?.compte ?? '/compte-personnel',
  site: actif?.site ?? '/annuaire',
});
const utilisateur = (id: string): Utilisateur => ({ id, email: null });

async function profil(): Promise<Etat> {
  const { donnees } = await appeler<Etat>('moi', { delaiMs: 12000 });
  if (!donnees?.id || !donnees.csrf || !donnees.reference || donnees.statut !== 'actif') {
    throw new Error('Le service de collecte Laravel est indisponible.');
  }
  return donnees;
}
function utiliser(etat: Etat | null) {
  onglet = etat?.reference ?? null;
  actif = etat;
  autoriser(etat);
}
export function profilCourant(): Profil {
  if (!actif) throw new ErreurSession('Reconnectez-vous.');
  const { id, prenom, statut, lotId } = actif;
  return { id, prenom, statut, lotId };
}
async function terminerFermeture(reference: string) {
  let verification = true;
  try {
    const { donnees } = await appeler<Preuve>('auth/etat', { delaiMs: 5000 });
    if (!donnees?.reference || !donnees.csrf) return false;
    if (donnees.reference === reference) {
      verification = false;
      await appeler('auth/deconnexion', { json: { reference }, fermeture: donnees, delaiMs: 5000 });
    }
  } catch (e) {
    if (!verification || !(e instanceof ErreurSession)) return false;
  }
  await verrouiller(reference, false);
  return true;
}
async function confirmerFermeture() {
  const liaison = await lireLiaison();
  if (liaison?.etat !== 'fermeture') return true;
  const fait = navigator.onLine && (await terminerFermeture(liaison.reference));
  erreur = fait
    ? 'La session précédente est fermée dans ce navigateur.'
    : 'Rouvrez la collecte en ligne pour confirmer la déconnexion des autres espaces.';
  return fait;
}
let fermeture: Promise<boolean> | undefined;
export function resoudreFermeture() {
  fermeture ??= confirmerFermeture().finally(() => {
    fermeture = undefined;
  });
  return fermeture;
}

async function ouvrir() {
  erreur = null;
  if (!(await resoudreFermeture())) {
    erreur = 'Rouvrez la collecte en ligne pour confirmer la déconnexion des autres espaces.';
    return null;
  }
  const ancien = await lireLiaison();
  try {
    if (!navigator.onLine) throw new ErreurReseau();
    const courant = await profil();
    if (!(await ouvrirLiaison(courant.id, courant.reference, ancien))) {
      utiliser(null);
      erreur = 'La session a changé dans un autre onglet. Rouvrez la collecte.';
      return null;
    }
    if (ancien?.etat === 'ouverte' && ancien.reference !== courant.reference) {
      diffuserSession({ type: 'connexion', compte: courant.id });
    }
    utiliser(courant);
    return utilisateur(courant.id);
  } catch (e) {
    if (e instanceof ErreurReseau && ancien?.etat === 'ouverte') {
      const encore = await lireLiaison();
      if (
        encore?.etat === 'ouverte' &&
        encore.reference === ancien.reference &&
        (!navigator.onLine ||
          (typeof document !== 'undefined' && document.querySelector('meta[name=hors-ligne]')))
      ) {
        utiliser(null);
        onglet = ancien.reference;
        return utilisateur(ancien.id);
      }
    }
    utiliser(null);
    if (e instanceof ErreurSession) {
      if (ancien) await verrouiller(ancien.reference, false);
      erreur = e.message;
    } else
      erreur = 'Le service de collecte Laravel est indisponible. Vérifiez le réseau et réessayez.';
    return null;
  }
}
let ouverture: Promise<Utilisateur | null> | undefined;
export const sessionLaravel: PortSession = {
  adresses,
  resoudreFermeture,
  motifDeFermeture,
  async ouvrir() {
    ouverture ??= ouvrir().finally(() => {
      ouverture = undefined;
    });
    return ouverture;
  },
  async utilisateur() {
    const liaison = await lireLiaison();
    return liaison?.etat === 'ouverte' && liaison.reference === onglet
      ? utilisateur(liaison.id)
      : null;
  },
  async connecterAvecGoogle() {
    throw new ErreurSession('Utilisez la connexion de votre compte personnel.');
  },
  async deconnecter() {
    const liaison = await lireLiaison();
    const reference = onglet;
    utiliser(null);
    if (!reference || liaison?.etat !== 'ouverte' || liaison.reference !== reference) return;
    if (!(await verrouiller(reference, true))) return;
    erreur = 'Rouvrez la collecte en ligne pour confirmer la déconnexion des autres espaces.';
    diffuserSession({ type: 'fin' });
  },
  async etat() {
    const liaison = await lireLiaison();
    if (!liaison || liaison.etat !== 'ouverte' || liaison.reference !== onglet) {
      utiliser(null);
      return 'reconnecter';
    }
    if (!navigator.onLine) return 'hors_ligne';
    try {
      const courant = await profil();
      const garde = await lireLiaison();
      if (
        garde?.etat !== 'ouverte' ||
        garde.reference !== liaison.reference ||
        courant.reference !== liaison.reference ||
        courant.id !== liaison.id ||
        onglet !== courant.reference
      ) {
        utiliser(null);
        return 'reconnecter';
      }
      utiliser(courant);
      return 'pret';
    } catch (e) {
      if (e instanceof ErreurSession) {
        utiliser(null);
        erreur = e.message;
        if (await verrouiller(liaison.reference, false)) diffuserSession({ type: 'fin' });
        return 'reconnecter';
      }
      if (e instanceof ErreurRejet) throw e;
      // Une panne ou un portail du réseau ne retire aucun droit : la saisie reste ouverte, rien ne part.
      return 'hors_ligne';
    }
  },
};
