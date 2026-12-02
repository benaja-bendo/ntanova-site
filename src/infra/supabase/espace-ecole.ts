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
import {
  ErreurProposition,
  horairesDansLOrdre,
  refusPropositionSelonCode,
  type PageHoraires,
  type PropositionHoraires,
  type SiteProposable,
  type StatutProposition,
} from '../../modele/vitrine-ecole';
import { avecDelai, lireListe, traduire, type ErreurApi } from './erreurs';
import { lireDialogue } from './relecture-vitrine';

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

    // Lot 2 SaaS (ticket 258) : la page de l'école. La base relit le mandat à chaque appel.

    async sitesProposables(): Promise<SiteProposable[]> {
      const c = sb();
      const reponse = await avecDelai(c.rpc('my_proposable_sites'), DELAI);
      verifier(reponse.error, c);
      return lireListe<{
        campus_id: string;
        institution_id: string;
        institution_name: string;
        campus_name: string;
        public_number: string | null;
        published: boolean;
      }>(reponse)
        .map((l) => ({
          siteId: l.campus_id,
          etablissementId: l.institution_id,
          etablissement: l.institution_name,
          site: l.campus_name,
          numeroPublic: l.public_number,
          publie: l.published,
        }))
        .sort((a, b) => `${a.etablissement} ${a.site}`.localeCompare(`${b.etablissement} ${b.site}`, 'fr'));
    },

    async pageHoraires(siteId): Promise<PageHoraires> {
      const c = sb();
      const { data, error } = await avecDelai(
        c.rpc('my_campus_page', { p_campus: siteId, p_rubric: 'horaires' }),
        DELAI,
      );
      refuser(error, c);
      const l = (Array.isArray(data) ? data[0] : data) as {
        campus_id: string;
        institution_name: string;
        campus_name: string;
        public_number: string | null;
        published: boolean;
        shifts: string[] | null;
        shifts_source: 'ecole' | 'administration' | null;
        shifts_declared_on: string | null;
        base: unknown;
        entries_open: boolean;
      } | null;
      if (!l) throw new ErreurProposition('sans_mandat');
      return {
        siteId: l.campus_id,
        etablissement: l.institution_name,
        site: l.campus_name,
        numeroPublic: l.public_number,
        publie: l.published,
        horaires: horairesDansLOrdre(l.shifts),
        source: l.shifts_source,
        ditLe: l.shifts_declared_on,
        base: l.base,
        entreesOuvertes: l.entries_open,
      };
    },

    async propositions(siteId): Promise<PropositionHoraires[]> {
      const c = sb();
      const reponse = await avecDelai(c.rpc('my_page_proposals', { p_campus: siteId }), DELAI);
      refuser(reponse.error, c);
      return lireListe<{
        proposal_id: string;
        rubric: string;
        status: StatutProposition;
        base: { shifts?: string[] } | null;
        proposed: { shifts?: string[] } | null;
        submitted_at: string;
        status_changed_at: string;
        status_reason: string | null;
        mine: boolean;
        row_version: number;
        accepted_at?: string | null;
        online_at?: string | null;
        messages?: unknown;
      }>(reponse)
        .filter((l) => l.rubric === 'horaires')
        .map((l) => ({
          id: l.proposal_id,
          statut: l.status,
          depart: horairesDansLOrdre(l.base?.shifts),
          propose: horairesDansLOrdre(l.proposed?.shifts),
          envoyeeLe: l.submitted_at,
          changeeLe: l.status_changed_at,
          message: l.status_reason,
          mienne: l.mine,
          version: l.row_version,
          accepteeLe: l.accepted_at ?? null,
          enLigneLe: l.online_at ?? null,
          dialogue: lireDialogue(l.messages),
        }));
    },

    async proposerHoraires(envoi) {
      const c = sb();
      const { data, error } = await avecDelai(
        c.rpc('submit_page_proposal', {
          p_id: envoi.id,
          p_campus: envoi.siteId,
          p_rubric: 'horaires',
          p_base: envoi.base,
          p_proposed: { shifts: envoi.horaires },
        }),
        DELAI,
      );
      refuser(error, c);
      const l = (Array.isArray(data) ? data[0] : data) as {
        proposal_id: string;
        status: StatutProposition;
        replayed: boolean;
      } | null;
      if (!l) throw new Error('Réponse vide');
      return { id: l.proposal_id, statut: l.status, rejouee: l.replayed };
    },

    async retirerProposition(id, version) {
      const c = sb();
      const { data, error } = await avecDelai(
        c.rpc('withdraw_page_proposal', { p_id: id, p_row_version: version }),
        DELAI,
      );
      refuser(error, c);
      return data as StatutProposition;
    },

    async repondreProposition(reponse) {
      const c = sb();
      const { data, error } = await avecDelai(
        c.rpc('answer_page_proposal', {
          p_id: reponse.propositionId,
          p_row_version: reponse.version,
          p_reply_id: reponse.id,
          p_message: reponse.texte,
        }),
        DELAI,
      );
      refuser(error, c);
      const l = (Array.isArray(data) ? data[0] : data) as {
        status: StatutProposition;
        row_version: number;
        replayed: boolean;
      } | null;
      if (!l) throw new Error('Réponse vide');
      return { statut: l.status, version: l.row_version, rejouee: l.replayed };
    },
  };

  /** Un refus de la base sur la page de l'école, dans les termes de l'écran ; le reste comme `verifier`. */
  function refuser(erreur: ErreurApi | null, auteur: SupabaseClient): void {
    if (!erreur) return;
    const refus = refusPropositionSelonCode(erreur.code);
    if (refus) throw new ErreurProposition(refus);
    verifier(erreur, auteur);
  }
}
