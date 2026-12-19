import { isAuthRetryableFetchError } from '@supabase/supabase-js';
import type { Utilisateur } from '@/domain/types';
import type { EtatSession, PortSession } from '@/api/contrats';
import { diffuserSession } from '@/domain/session-canal';
import { CLE_SESSION, lireJetonAcces, revoquerSessionAuth, supabase } from '@/api/supabase/client';
import { avecDelai, estErreurReseau } from '@/api/supabase/erreurs';
import { stockageSession } from '@/api/commun/stockage-session';

const DELAI_ETAT = 15_000;
const DELAI_DECONNEXION = 5_000;

export const session: PortSession = {
  async utilisateur(): Promise<Utilisateur | null> {
    // Lu directement dans le téléphone (IndexedDB) : `getSession()` tenterait de renouveler le
    // jeton, et hors ligne il répondrait « personne ».
    try {
      const garde = JSON.parse((await stockageSession.getItem(CLE_SESSION)) ?? 'null') as {
        user?: { id?: string; email?: string };
      } | null;
      const id = garde?.user?.id;
      return id ? { id, email: garde?.user?.email ?? null } : null;
    } catch {
      return null;
    }
  },

  async connecterAvecGoogle(jetonGoogle, nonce) {
    const { data, error } = await supabase().auth.signInWithIdToken({
      provider: 'google',
      token: jetonGoogle,
      nonce,
    });
    if (error) throw error;
    const compte = { id: data.user.id, email: data.user.email ?? null };
    diffuserSession({ type: 'connexion', compte: compte.id });
    return compte;
  },

  async deconnecter() {
    const jeton = lireJetonAcces(await stockageSession.getItem(CLE_SESSION));
    // Le stockage local est vidé avant tout réseau : fermer l'onglet ou changer de page aussitôt reste déconnecté.
    await stockageSession.removeItem(CLE_SESSION);
    diffuserSession({ type: 'fin' });
    if (!navigator.onLine) return;
    try {
      await avecDelai(revoquerSessionAuth(jeton), DELAI_DECONNEXION);
    } catch {
      // Réseau coupé ou lent : la session locale est déjà effacée ci-dessus.
    }
    await supabase()
      .auth.signOut({ scope: 'local' })
      .catch(() => {});
  },

  async etat(): Promise<EtatSession> {
    if (!navigator.onLine) return 'hors_ligne';
    try {
      const { data, error } = await avecDelai(supabase().auth.getSession(), DELAI_ETAT);
      if (data.session) return 'pret';
      if (error && (isAuthRetryableFetchError(error) || estErreurReseau(error)))
        return 'hors_ligne';
      return 'reconnecter';
    } catch (e) {
      if (!navigator.onLine || estErreurReseau(e)) return 'hors_ligne';
      return 'reconnecter';
    }
  },
};
