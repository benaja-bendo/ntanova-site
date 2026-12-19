import type { PortSession } from '@/api/contrats';
import { stockageSession } from '@/api/commun/stockage-session';
import { CLE_SESSION } from '@/api/supabase/client';
import { diffuserSession } from '@/domain/session-canal';
import type { Utilisateur } from '@/domain/types';
import { ID_RELAIS, reseau } from './etat';

const EMAIL = 'relais@exemple.test';

/**
 * La session du faux serveur est gardée comme celle de Supabase (même clé, même stockage) : « Mon compte » ou l'administration
 * la reconnaissent, et `utilisateur()` la relit sans réseau.
 */
export const sessionFausse: PortSession = {
  async utilisateur() {
    try {
      const garde = JSON.parse((await stockageSession.getItem(CLE_SESSION)) ?? 'null') as {
        user?: { id?: string; email?: string };
      } | null;
      return garde?.user?.id ? { id: garde.user.id, email: garde.user.email ?? null } : null;
    } catch {
      return null;
    }
  },

  async connecterAvecGoogle() {
    await reseau();
    const utilisateur: Utilisateur = { id: ID_RELAIS, email: EMAIL };
    await stockageSession.setItem(CLE_SESSION, JSON.stringify({ user: utilisateur }));
    diffuserSession({ type: 'connexion', compte: utilisateur.id });
    return utilisateur;
  },

  async deconnecter() {
    await stockageSession.removeItem(CLE_SESSION);
    diffuserSession({ type: 'fin' });
  },

  async etat() {
    if (!navigator.onLine) return 'hors_ligne';
    return (await sessionFausse.utilisateur()) ? 'pret' : 'reconnecter';
  },
};
