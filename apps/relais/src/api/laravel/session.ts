import type { PortSession } from '@/api/contrats';
import { ErreurReseau, ErreurSession } from '@/domain/erreurs';
import { diffuserSession } from '@/domain/session-canal';
import type { Profil, Utilisateur } from '@/domain/types';
import { appeler, autoriser, type Preuve } from './client';
import { lireLiaison, ouvrirLiaison, verrouiller } from './liaison';

type Etat = Profil & Preuve & { compte: string; site: string };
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
  actif = etat;
  autoriser(etat);
}
export function profilCourant(): Profil {
  if (!actif) throw new ErreurSession('Reconnectez-vous.');
  const { id, prenom, statut, lotId } = actif;
  return { id, prenom, statut, lotId };
}
async function terminerFermeture(reference: string) {
  try {
    const { donnees } = await appeler<Preuve>('auth/etat', { delaiMs: 5000 });
    if (!donnees?.reference || !donnees.csrf) return false;
    if (donnees.reference === reference) {
      await appeler('auth/deconnexion', { json: { reference }, fermeture: donnees, delaiMs: 5000 });
    }
  } catch (e) {
    if (!(e instanceof ErreurSession)) return false;
  }
  await verrouiller(reference, false);
  return true;
}
export async function resoudreFermeture() {
  const liaison = await lireLiaison();
  if (liaison?.etat !== 'fermeture') return true;
  const fait = navigator.onLine && (await terminerFermeture(liaison.reference));
  erreur = fait
    ? 'La session précédente est fermée dans ce navigateur.'
    : 'La déconnexion des espaces sera confirmée au retour du réseau.';
  return fait;
}
async function ouvrir() {
  erreur = null;
  if (!(await resoudreFermeture())) {
    erreur =
      'La collecte est verrouillée. La déconnexion des espaces sera confirmée au retour du réseau.';
    return null;
  }
  const ancien = await lireLiaison();
  try {
    if (!navigator.onLine) throw new ErreurReseau();
    const courant = await profil();
    await ouvrirLiaison(courant.id, courant.reference);
    utiliser(courant);
    return utilisateur(courant.id);
  } catch (e) {
    if (e instanceof ErreurReseau && ancien?.etat === 'ouverte') return utilisateur(ancien.id);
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
    return liaison?.etat === 'ouverte' ? utilisateur(liaison.id) : null;
  },
  async connecterAvecGoogle() {
    throw new ErreurSession('Utilisez la connexion de votre compte personnel.');
  },
  async deconnecter() {
    const liaison = await lireLiaison();
    if (!liaison || liaison.etat !== 'ouverte') return;
    await verrouiller(liaison.reference, true);
    utiliser(null);
    erreur =
      'La collecte est verrouillée. La déconnexion des espaces sera confirmée au retour du réseau.';
    diffuserSession({ type: 'fin' });
  },
  async etat() {
    const liaison = await lireLiaison();
    if (!liaison || liaison.etat !== 'ouverte') return 'reconnecter';
    if (!navigator.onLine) return 'hors_ligne';
    try {
      const courant = await profil();
      const garde = await lireLiaison();
      if (
        garde?.etat !== 'ouverte' ||
        garde.reference !== liaison.reference ||
        courant.reference !== liaison.reference ||
        courant.id !== liaison.id ||
        (actif && actif.reference !== courant.reference)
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
        await verrouiller(liaison.reference, false);
        return 'reconnecter';
      }
      if (e instanceof ErreurReseau) return 'hors_ligne';
      throw e;
    }
  },
};
