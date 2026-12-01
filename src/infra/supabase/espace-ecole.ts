/**
 * L'espace école sur Supabase (lot 1 SaaS, ticket 254) : un client À PART, dont la session ne vit qu'en mémoire.
 *
 * - Pas d'IndexedDB ni de `localStorage` : fermer l'onglet, recharger ou partir de la page perd la session ; la personne
 *   suivante sur un téléphone partagé se reconnecte. La session et les fiches de l'espace relais (`ntanova-session`,
 *   `ntanova-relais`) ne sont jamais lues ni touchées ici.
 * - Un nom de stockage distinct (`ntanova-ecole`) : ni verrou ni canal partagé avec le client du relais et de
 *   l'administration.
 * - Se déconnecter oublie la session même sans réseau : `signOut` garde la session quand le serveur ne répond pas.
 * - Le jeton d'invitation part dans le CORPS d'un POST (`rpc`), jamais dans une adresse ; il n'est ni écrit dans une
 *   erreur, ni journalisé.
 */
import { createClient, isAuthRetryableFetchError, type SupabaseClient } from '@supabase/supabase-js';
import { PUBLIC_SUPABASE_PUBLISHABLE_KEY, PUBLIC_SUPABASE_URL } from 'astro:env/client';
import {
  ErreurInvitation,
  GESTES_ECOLE,
  refusSelonCode,
  type MandatAccepte,
  type MandatEcole,
  type Permissions,
  type PortEspaceEcole,
  type RoleEcole,
} from '../../modele/espace-ecole';
import { ErreurSession, type EtatSession, type PortSession, type Utilisateur } from '../../modele/ports';
import { avecDelai, lireListe, traduire, type ErreurApi } from './erreurs';

const CLE = 'ntanova-ecole';
const DELAI = 15_000;

/** Le stockage interne du client est propre à son instance. Supabase n'ouvre alors aucun canal partagé. */
function clientEnMemoire(): SupabaseClient {
  if (!PUBLIC_SUPABASE_URL || !PUBLIC_SUPABASE_PUBLISHABLE_KEY) {
    throw new Error('PUBLIC_SUPABASE_URL et PUBLIC_SUPABASE_PUBLISHABLE_KEY manquent (voir .env.example).');
  }
  return createClient(PUBLIC_SUPABASE_URL, PUBLIC_SUPABASE_PUBLISHABLE_KEY, {
    auth: {
      storageKey: CLE,
      persistSession: false,
      autoRefreshToken: true,
      detectSessionInUrl: false,
    },
  });
}

/** `fabrique` : le client à créer (les tests unitaires en passent un faux). */
export function creerEspaceEcole(fabrique: () => SupabaseClient = clientEnMemoire): PortEspaceEcole {
  let client: SupabaseClient | null = null;
  let compte: Utilisateur | null = null;
  const rappels = new Set<() => void>();

  const detacher = () => {
    const ancien = client;
    client = null;
    compte = null;
    return ancien;
  };
  const oublier = () => {
    void detacher()?.auth.dispose();
  };
  const signalerLaFin = () => {
    oublier();
    for (const rappel of rappels) rappel();
  };

  const nouveauClient = (): SupabaseClient => {
    const c = fabrique();
    client = c;
    c.auth.onAuthStateChange((evenement) => {
      if (evenement === 'SIGNED_OUT' && client === c && compte) signalerLaFin();
    });
    return c;
  };
  const sb = () => {
    if (!client || !compte) throw new ErreurSession('Session école absente');
    return client;
  };

  /** Une réponse de la base : une session perdue prévient l'écran, comme une fin de session. */
  const verifier = (erreur: ErreurApi | null, auteur: SupabaseClient): void => {
    if (!erreur) return;
    try {
      traduire(erreur);
    } catch (e) {
      if (e instanceof ErreurSession && client === auteur) signalerLaFin();
      throw e;
    }
  };

  const session: PortSession = {
    async utilisateur() {
      return compte;
    },
    async connecterAvecGoogle(jetonGoogle, nonce) {
      // Un autre compte connecté dans cet onglet ? Il part d'abord : jamais deux personnes dans la même mémoire.
      oublier();
      const c = nouveauClient();
      const { data, error } = await c.auth.signInWithIdToken({
        provider: 'google',
        token: jetonGoogle,
        nonce,
      });
      if (c !== client) throw new ErreurSession('Connexion école remplacée');
      if (error) {
        oublier();
        throw error;
      }
      compte = { id: data.user.id, email: data.user.email ?? null };
      return compte;
    },
    async deconnecter() {
      const c = detacher();
      try {
        // Ferme la session chez Supabase Auth quand le réseau le permet ; sans réponse, on oublie quand même.
        if (c && navigator.onLine) await avecDelai(c.auth.signOut({ scope: 'local' }), 5_000);
      } catch {
        // Rien : la session est oubliée ci-dessous.
      } finally {
        await c?.auth.dispose();
      }
    },
    async etat(): Promise<EtatSession> {
      if (!compte) return 'reconnecter';
      if (!navigator.onLine) return 'hors_ligne';
      const c = sb();
      const { data, error } = await c.auth.getSession();
      if (c !== client) return 'reconnecter';
      if (data.session) return 'pret';
      if (error && isAuthRetryableFetchError(error)) return 'hors_ligne';
      return 'reconnecter';
    },
  };

  return {
    session,
    compte: () => compte,
    surFinDeSession(rappel) {
      rappels.add(rappel);
      return () => void rappels.delete(rappel);
    },
    oublier,

    async accepterInvitation(jeton): Promise<MandatAccepte> {
      const c = sb();
      const { data, error } = await avecDelai(
        c.rpc('accept_school_invitation', { p_token: jeton }),
        DELAI,
      );
      if (error) {
        const refus = refusSelonCode(error.code);
        // Ni le jeton ni le message de la base dans l'erreur levée : le code suffit à l'écran.
        if (refus) throw new ErreurInvitation(refus);
        verifier(error, c);
      }
      const ligne = (Array.isArray(data) ? data[0] : data) as {
        membership_id: string;
        institution_id: string;
        campus_id: string | null;
        role: RoleEcole;
      } | null;
      if (!ligne) throw new Error('Réponse vide');
      return {
        mandatId: ligne.membership_id,
        etablissementId: ligne.institution_id,
        siteId: ligne.campus_id,
        role: ligne.role,
      };
    },

    async mesMandats(): Promise<MandatEcole[]> {
      const c = sb();
      const reponse = await avecDelai(c.rpc('my_school_memberships'), DELAI);
      verifier(reponse.error, c);
      return lireListe<{
        membership_id: string;
        institution_id: string;
        institution_name: string;
        campus_id: string | null;
        campus_name: string | null;
        role: RoleEcole;
        status: 'actif' | 'suspendu';
        granted_at: string;
      }>(reponse).map((l) => ({
        id: l.membership_id,
        etablissementId: l.institution_id,
        etablissement: l.institution_name,
        siteId: l.campus_id,
        site: l.campus_name,
        role: l.role,
        statut: l.status,
        accordeLe: l.granted_at,
      }));
    },

    async permissions(siteId): Promise<Permissions> {
      const c = sb();
      const reponses = await avecDelai(
        Promise.all(
          GESTES_ECOLE.map((geste) =>
            c.rpc('school_membership_allows', { p_campus: siteId, p_action: geste }),
          ),
        ),
        DELAI,
      );
      const permis = {} as Permissions;
      reponses.forEach((r, i) => {
        verifier(r.error, c);
        permis[GESTES_ECOLE[i]!] = r.data === true;
      });
      return permis;
    },
  };
}
