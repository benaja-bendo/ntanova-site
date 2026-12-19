import type { EtatSession, PortSession } from '@/api/contrats';
import { ErreurReseau, ErreurSession } from '@/domain/erreurs';
import { diffuserSession } from '@/domain/session-canal';
import type { Utilisateur } from '@/domain/types';
import {
  appeler,
  ecrireSessionLaravel,
  effacerSessionLaravel,
  lireSessionLaravel,
} from '@/api/laravel/client';

const DELAI_ETAT_MS = 15_000;
const DELAI_DECONNEXION_MS = 5_000;

interface ReponseConnexion {
  jeton: string;
  utilisateur: Utilisateur;
}

export const sessionLaravel: PortSession = {
  async utilisateur() {
    // Lu dans le téléphone : le relais reste connecté hors ligne.
    return (await lireSessionLaravel())?.utilisateur ?? null;
  },

  /** `POST /auth/google` : le jeton de Google et son nonce contre un jeton de l'API. */
  async connecterAvecGoogle(jetonGoogle, nonce) {
    const { donnees } = await appeler<ReponseConnexion>('auth/google', {
      json: { jeton: jetonGoogle, nonce },
      public: true,
    });
    await ecrireSessionLaravel({ jeton: donnees.jeton, utilisateur: donnees.utilisateur });
    diffuserSession({ type: 'connexion', compte: donnees.utilisateur.id });
    return donnees.utilisateur;
  },

  /** `POST /auth/deconnexion` : la session locale est effacée avant tout réseau. */
  async deconnecter() {
    const session = await lireSessionLaravel();
    await effacerSessionLaravel();
    diffuserSession({ type: 'fin' });
    if (!session || !navigator.onLine) return;
    try {
      // Le jeton est effacé : on le présente à la main pour que le serveur le révoque.
      await appeler('auth/deconnexion', {
        methode: 'POST',
        entetes: { Authorization: `Bearer ${session.jeton}` },
        public: true,
        delaiMs: DELAI_DECONNEXION_MS,
      });
    } catch {
      // Réseau coupé ou lent : la session locale est déjà effacée.
    }
  },

  /** `GET /moi` : le jeton est-il encore bon ? Pas de réseau ne veut pas dire « reconnecter ». */
  async etat(): Promise<EtatSession> {
    if (!navigator.onLine) return 'hors_ligne';
    if (!(await lireSessionLaravel())) return 'reconnecter';
    try {
      await appeler('moi', { delaiMs: DELAI_ETAT_MS });
      return 'pret';
    } catch (e) {
      if (e instanceof ErreurSession) {
        await effacerSessionLaravel();
        return 'reconnecter';
      }
      if (e instanceof ErreurReseau || !navigator.onLine) return 'hors_ligne';
      // Une panne du serveur ne coupe pas la session : les envois réessaieront.
      return 'hors_ligne';
    }
  },
};
