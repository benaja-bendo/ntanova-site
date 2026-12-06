/**
 * Le compte et l'espace école sur Supabase : un client À PART, dont la session vit dans le seul onglet (`sessionStorage`).
 *
 * - Pas d'IndexedDB ni de stockage persistant du navigateur : actualiser (F5) ou passer de « Mon compte » à « Mon école » garde la session
 *   dans cet onglet, mais un autre onglet part déconnecté et fermer l'onglet ou le navigateur efface la session. La
 *   session et les fiches de l'espace relais (`ntanova-session`, `ntanova-relais`) ne sont jamais lues ni touchées ici.
 * - Un nom de stockage distinct (`ntanova-ecole`) : ni verrou ni canal partagé avec le client du relais et de
 *   l'administration.
 * - Se déconnecter oublie immédiatement la session (mémoire et `sessionStorage`) même sans réseau : `signOut` garde la
 *   session quand le serveur ne répond pas.
 * - Le jeton d'invitation part dans le CORPS d'un POST (`rpc`), jamais dans une adresse ; il n'est ni écrit dans une
 *   erreur, ni journalisé.
 */
import {
  createClient,
  isAuthRetryableFetchError,
  type SupabaseClient,
  type SupportedStorage,
} from '@supabase/supabase-js';
import { PUBLIC_SUPABASE_PUBLISHABLE_KEY, PUBLIC_SUPABASE_URL } from 'astro:env/client';
import {
  ErreurDepart,
  ErreurInvitation,
  GESTES_ECOLE,
  refusSelonCode,
  type ApercuInvitation,
  type DepartEcole,
  type InvitationRecue,
  type MandatAccepte,
  type MandatEcole,
  type Permissions,
  type PortEspaceEcole,
  type ResumeCompte,
  type RoleEcole,
  type StatutRelaisCompte,
} from '../../modele/espace-ecole';
import {
  changementsDeLaProposition,
  changementsNormalises,
  lignesDeLaBase,
  type PageEquipements,
  type PropositionEquipements,
} from '../../modele/equipements-proposes';
import {
  changementsContactDeLaProposition,
  contactDeLaBase,
  normaliserProposeContact,
  type PageContact,
  type PropositionContact,
} from '../../modele/contact-propose';
import {
  depuisSqlAdmission,
  depuisSqlAgrement,
  depuisSqlEnseignement,
  depuisSqlFormationsSuperieur,
  depuisSqlFrais,
  depuisSqlIdentiteEtablissement,
  depuisSqlIdentiteSite,
  depuisSqlLocalisation,
  depuisSqlLogo,
  depuisSqlMediasSite,
  depuisSqlNouvelles,
  depuisSqlPlacesEffectifs,
  type DivisionOption,
  type DomaineOption,
  type EtatEditeurSite,
  type PropositionGenerique,
} from '../../modele/editeur-page';
import {
  motDeLaBase,
  texteDeLaProposition,
  texteDuMot,
  type PageMot,
  type PropositionMot,
} from '../../modele/mot-propose';
import {
  ErreurReseau,
  ErreurSession,
  type EtatSession,
  type PortSession,
  type Utilisateur,
} from '../../modele/ports';
import {
  ErreurProposition,
  horairesDansLOrdre,
  refusPropositionSelonCode,
  type PageHoraires,
  type PropositionHoraires,
  type RubriqueVitrine,
  type SiteProposable,
  type StatutProposition,
} from '../../modele/vitrine-ecole';
import { cheminDuRenvoi, lireValeursServies } from '../../modele/page-servie';
import { avecDelai, lireListe, traduire, type ErreurApi } from './erreurs';
import { lireDialogue } from './relecture-vitrine';


/**
 * Ticket 291 : le nom d'un site tel qu'il s'affiche. La base rend `campus_name` (le libellé, sinon l'identifiant technique)
 * et, depuis `20261208100000_libelle_du_site.sql`, `campus_label` (le libellé seul, nul quand il manque) : un site sans
 * libellé arrive vide, et l'écran écrit « Site sans nom ». Sans la colonne (base pas encore migrée), le nom d'avant.
 */
export function nomDuSiteLu(l: { campus_name: string | null; campus_label?: string | null }): string {
  return 'campus_label' in l ? (l.campus_label ?? '') : (l.campus_name ?? '');
}

const CLE = 'ntanova-ecole';
const DELAI = 15_000;

/** Stockage propre à l'onglet (`sessionStorage`), avec repli mémoire si le navigateur le bloque. */
export function creerStockageOnglet(): SupportedStorage {
  const memoire = new Map<string, string>();
  const natif = (): Storage | null => {
    try {
      return typeof sessionStorage !== 'undefined' ? sessionStorage : null;
    } catch {
      return null;
    }
  };
  return {
    getItem(cle) {
      try {
        const s = natif();
        if (s) return s.getItem(cle);
      } catch {
        // Repli mémoire ci-dessous.
      }
      return memoire.get(cle) ?? null;
    },
    setItem(cle, valeur) {
      try {
        const s = natif();
        if (s) {
          s.setItem(cle, valeur);
          return;
        }
      } catch {
        // Repli mémoire ci-dessous.
      }
      memoire.set(cle, valeur);
    },
    removeItem(cle) {
      memoire.delete(cle);
      try {
        natif()?.removeItem(cle);
      } catch {
        // Rien.
      }
    },
  };
}

function lireUtilisateurStocke(brut: string | null): Utilisateur | null {
  if (!brut) return null;
  try {
    const d = JSON.parse(brut) as { user?: { id?: unknown; email?: unknown } } | null;
    return typeof d?.user?.id === 'string' && d.user.id
      ? { id: d.user.id, email: typeof d.user.email === 'string' ? d.user.email : null }
      : null;
  } catch {
    return null;
  }
}

/** Client isolé de l'onglet : `sessionStorage` seul, jamais de stockage persistant ni IndexedDB. */
function clientDOnglet(stockage: SupportedStorage): SupabaseClient {
  if (!PUBLIC_SUPABASE_URL || !PUBLIC_SUPABASE_PUBLISHABLE_KEY) {
    throw new Error('PUBLIC_SUPABASE_URL et PUBLIC_SUPABASE_PUBLISHABLE_KEY manquent (voir .env.example).');
  }
  return createClient(PUBLIC_SUPABASE_URL, PUBLIC_SUPABASE_PUBLISHABLE_KEY, {
    auth: {
      storageKey: CLE,
      storage: stockage,
      persistSession: true,
      autoRefreshToken: true,
      detectSessionInUrl: false,
    },
  });
}

function lireMandatAccepte(data: unknown): MandatAccepte {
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
}

/** `fabrique` et `stockage` : injectables par les tests unitaires. */
export function creerEspaceEcole(
  fabrique?: (stockage: SupportedStorage) => SupabaseClient,
  stockage: SupportedStorage = creerStockageOnglet(),
): PortEspaceEcole {
  const creerClient = fabrique ?? clientDOnglet;
  let client: SupabaseClient | null = null;
  let compte: Utilisateur | null = null;
  let enDeconnexion = false;
  const rappels = new Set<() => void>();

  const effacerStockage = () => {
    stockage.removeItem(CLE);
  };
  const detacher = (garderStockage = false) => {
    const ancien = client;
    client = null;
    compte = null;
    if (!garderStockage && !enDeconnexion) effacerStockage();
    return ancien;
  };
  const oublier = () => {
    void detacher(false)?.auth.dispose();
  };
  const signalerLaFin = () => {
    oublier();
    for (const rappel of rappels) rappel();
  };

  const nouveauClient = (): SupabaseClient => {
    const c = creerClient(stockage);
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
      const enLigne = navigator.onLine;
      // En ligne, on laisse `signOut` lire le jeton pour révoquer la session chez Auth ; hors ligne, le stockage est vidé tout de suite.
      const c = detacher(enLigne);
      if (c && enLigne) enDeconnexion = true;
      try {
        if (c && enLigne) await avecDelai(c.auth.signOut({ scope: 'local' }), 5_000);
      } catch {
        // Rien : la session est oubliée ci-dessous.
      } finally {
        enDeconnexion = false;
        effacerStockage();
        await c?.auth.dispose();
        effacerStockage();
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
    async restaurer(): Promise<Utilisateur | null> {
      if (compte && client) return compte;
      const brut = await stockage.getItem(CLE);
      const stocke = lireUtilisateurStocke(brut);
      if (!stocke) {
        if (brut) effacerStockage();
        return null;
      }
      const c = nouveauClient();
      if (!navigator.onLine) {
        compte = stocke;
        return compte;
      }
      try {
        const { data, error } = await avecDelai(c.auth.getSession(), DELAI);
        if (c !== client) return compte;
        if (data.session?.user) {
          compte = { id: data.session.user.id, email: data.session.user.email ?? null };
          return compte;
        }
        if (error && isAuthRetryableFetchError(error)) {
          compte = stocke;
          return compte;
        }
      } catch {
        if (c !== client) return compte;
        if (!navigator.onLine) {
          compte = stocke;
          return compte;
        }
      }
      oublier();
      return null;
    },
    surFinDeSession(rappel) {
      rappels.add(rappel);
      return () => void rappels.delete(rappel);
    },
    oublier,

    async monCompte(): Promise<ResumeCompte> {
      const c = sb();
      const moi = compte!;
      const [profil, relais, admin] = await avecDelai(
        Promise.all([
          c.from('profiles').select('display_name, created_at').eq('id', moi.id).maybeSingle(),
          c.from('relais').select('statut').eq('id', moi.id).maybeSingle(),
          c.rpc('mon_acces_admin'),
        ]),
        DELAI,
      );
      verifier(profil.error, c);
      verifier(relais.error, c);
      verifier(admin.error, c);
      const statut = (relais.data as { statut?: string } | null)?.statut;
      const relaisValide: StatutRelaisCompte | null =
        statut === 'actif' || statut === 'en_attente' || statut === 'suspendu' ? statut : null;
      const a = admin.data as { administrateur?: boolean } | null;
      return {
        nom: typeof profil.data?.display_name === 'string' ? profil.data.display_name : '',
        relais: relaisValide,
        admin: a?.administrateur === true,
        creeLe: typeof profil.data?.created_at === 'string' ? profil.data.created_at : null,
      };
    },

    async changerNom(nom: string): Promise<string> {
      const c = sb();
      const moi = compte;
      if (!moi) throw new ErreurSession('session');
      // Le seul profil du compte (politique « Chacun change son nom d'affichage ») ; la base nettoie les espaces.
      const { data, error } = await avecDelai(
        c
          .from('profiles')
          .update({ display_name: nom })
          .eq('id', moi.id)
          .select('display_name')
          .single(),
        DELAI,
      );
      verifier(error, c);
      const ecrit = (data as { display_name?: unknown } | null)?.display_name;
      if (typeof ecrit !== 'string') throw new Error('Réponse inattendue au changement de nom');
      return ecrit;
    },

    async devenirRelais(): Promise<StatutRelaisCompte> {
      const c = sb();
      const { data, error } = await avecDelai(c.rpc('apply_as_relay'), DELAI);
      verifier(error, c);
      if (data !== 'en_attente' && data !== 'actif' && data !== 'suspendu') {
        throw new Error('Réponse inattendue à la candidature');
      }
      return data;
    },

    async accepterInvitation(jeton): Promise<MandatAccepte> {
      const c = sb();
      const { data, error } = await avecDelai(
        c.rpc('accept_school_invitation', { p_token: jeton }),
        DELAI,
      );
      invitationRefusee(error, c);
      return lireMandatAccepte(data);
    },

    async mesInvitations(): Promise<InvitationRecue[]> {
      const c = sb();
      const reponse = await avecDelai(c.rpc('my_school_invitations'), DELAI);
      verifier(reponse.error, c);
      return lireListe<{
        invitation_id: string;
        institution_id: string;
        institution_name: string;
        campus_id: string | null;
        campus_name: string | null;
        campus_label?: string | null;
        role: RoleEcole;
        created_at: string;
        expires_at: string;
      }>(reponse).map((l) => ({
        id: l.invitation_id,
        etablissementId: l.institution_id,
        etablissement: l.institution_name,
        siteId: l.campus_id,
        site: l.campus_id ? nomDuSiteLu(l) : null,
        role: l.role,
        creeeLe: l.created_at,
        expireLe: l.expires_at,
      }));
    },

    async apercuInvitation(jeton): Promise<ApercuInvitation> {
      const c = sb();
      const { data, error } = await avecDelai(
        c.rpc('preview_school_invitation', { p_token: jeton }),
        DELAI,
      );
      invitationRefusee(error, c);
      const l = (Array.isArray(data) ? data[0] : data) as {
        invitation_id: string;
        institution_name: string;
        campus_name: string | null;
        campus_label?: string | null;
        role: RoleEcole;
        expires_at: string;
        accepted: boolean;
      } | null;
      if (!l) throw new Error('Réponse vide');
      return {
        id: l.invitation_id,
        etablissement: l.institution_name,
        site: l.campus_name === null ? null : nomDuSiteLu(l),
        role: l.role,
        expireLe: l.expires_at,
        dejaAcceptee: l.accepted === true,
      };
    },

    async accepterMonInvitation(invitationId): Promise<MandatAccepte> {
      const c = sb();
      const { data, error } = await avecDelai(
        c.rpc('accept_my_school_invitation', { p_invitation: invitationId }),
        DELAI,
      );
      invitationRefusee(error, c);
      return lireMandatAccepte(data);
    },

    async refuserMonInvitation(invitationId): Promise<void> {
      const c = sb();
      const { error } = await avecDelai(
        c.rpc('decline_my_school_invitation', { p_invitation: invitationId }),
        DELAI,
      );
      invitationRefusee(error, c, 'refuser');
    },

    async refuserInvitation(jeton): Promise<void> {
      const c = sb();
      const { error } = await avecDelai(
        c.rpc('decline_school_invitation', { p_token: jeton }),
        DELAI,
      );
      invitationRefusee(error, c, 'refuser');
    },

    async quitterEcole(etablissementId): Promise<DepartEcole> {
      const c = sb();
      const { data, error } = await avecDelai(
        c.rpc('leave_school', { p_institution: etablissementId }),
        DELAI,
      );
      if (error?.code === 'PT404') throw new ErreurDepart('aucun accès');
      verifier(error, c);
      const l = (Array.isArray(data) ? data[0] : data) as {
        institution_name: string;
        memberships_closed: number;
        already_left: boolean;
      } | null;
      if (!l) throw new Error('Réponse vide');
      return {
        etablissement: l.institution_name,
        accesFermes: l.memberships_closed,
        dejaParti: l.already_left === true,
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
        campus_label?: string | null;
        role: RoleEcole;
        status: 'actif' | 'suspendu';
        granted_at: string;
        can_authorize_public_phone?: boolean | null;
      }>(reponse).map((l) => ({
        id: l.membership_id,
        etablissementId: l.institution_id,
        etablissement: l.institution_name,
        siteId: l.campus_id,
        site: l.campus_id ? nomDuSiteLu(l) : null,
        role: l.role,
        statut: l.status,
        accordeLe: l.granted_at,
        delegationContact: l.can_authorize_public_phone === true,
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
        campus_label?: string | null;
        public_number: string | null;
        published: boolean;
      }>(reponse)
        .map((l) => ({
          siteId: l.campus_id,
          etablissementId: l.institution_id,
          etablissement: l.institution_name,
          site: nomDuSiteLu(l),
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
        campus_label?: string | null;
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
        site: nomDuSiteLu(l),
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

    // Lot 3 SaaS : les équipements et services, même circuit que les horaires (rubrique `equipements`).

    async pageEquipements(siteId): Promise<PageEquipements> {
      const c = sb();
      const { data, error } = await avecDelai(
        c.rpc('my_campus_page', { p_campus: siteId, p_rubric: 'equipements' }),
        DELAI,
      );
      refuser(error, c);
      const l = (Array.isArray(data) ? data[0] : data) as {
        campus_id: string;
        institution_name: string;
        campus_name: string;
        campus_label?: string | null;
        public_number: string | null;
        published: boolean;
        base: unknown;
        entries_open: boolean;
      } | null;
      if (!l) throw new ErreurProposition('sans_mandat');
      return {
        siteId: l.campus_id,
        etablissement: l.institution_name,
        site: nomDuSiteLu(l),
        numeroPublic: l.public_number,
        publie: l.published,
        lignes: lignesDeLaBase(l.base),
        base: l.base,
        entreesOuvertes: l.entries_open,
      };
    },

    async propositionsEquipements(siteId): Promise<PropositionEquipements[]> {
      const c = sb();
      const reponse = await avecDelai(c.rpc('my_page_proposals', { p_campus: siteId }), DELAI);
      refuser(reponse.error, c);
      return lireListe<{
        proposal_id: string;
        rubric: string;
        status: StatutProposition;
        base: unknown;
        proposed: unknown;
        submitted_at: string;
        status_changed_at: string;
        status_reason: string | null;
        mine: boolean;
        row_version: number;
        accepted_at?: string | null;
        online_at?: string | null;
        messages?: unknown;
      }>(reponse)
        .filter((l) => l.rubric === 'equipements')
        .map((l) => ({
          id: l.proposal_id,
          statut: l.status,
          depart: lignesDeLaBase(l.base),
          changements: changementsDeLaProposition(l.proposed),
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

    async proposerEquipements(envoi) {
      const c = sb();
      const { data, error } = await avecDelai(
        c.rpc('submit_page_proposal', {
          p_id: envoi.id,
          p_campus: envoi.siteId,
          p_rubric: 'equipements',
          p_base: envoi.base,
          p_proposed: {
            changes: changementsNormalises(envoi.changements).map((ch) => ({
              key: ch.cle,
              label: ch.nom,
              value: ch.etat,
              note: ch.precision,
            })),
          },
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

    // Lot C2-a (ticket 288) : le mot de la direction, commun à l'établissement (rubrique `mot`). La base relit le mandat :
    // tout mandat du site le lit, seul un mandat de portée établissement le propose (`proposer_commun`).

    async pageMot(siteId): Promise<PageMot> {
      const c = sb();
      const { data, error } = await avecDelai(
        c.rpc('my_institution_statement', { p_campus: siteId }),
        DELAI,
      );
      refuser(error, c);
      const l = (Array.isArray(data) ? data[0] : data) as {
        campus_id: string;
        institution_id: string;
        institution_name: string;
        campus_name: string;
        campus_label?: string | null;
        public_number: string | null;
        published: boolean;
        body: string | null;
        stated_on: string | null;
        source: 'ecole' | 'administration' | null;
        base: unknown;
        entries_open: boolean;
        can_propose: boolean;
        sites: unknown;
      } | null;
      if (!l) throw new ErreurProposition('sans_mandat');
      const sites = Array.isArray(l.sites)
        ? (l.sites as {
            campus_id: string;
            campus_name: string;
        campus_label?: string | null;
            public_number: string | null;
            published: boolean;
            confirmed: boolean;
            shows_statement: boolean;
          }[])
        : [];
      return {
        siteId: l.campus_id,
        etablissementId: l.institution_id,
        etablissement: l.institution_name,
        site: nomDuSiteLu(l),
        numeroPublic: l.public_number,
        publie: l.published,
        texte: l.body,
        ditLe: l.stated_on,
        source: l.source,
        base: l.base,
        entreesOuvertes: l.entries_open,
        peutProposer: l.can_propose,
        sites: sites.map((x) => ({
          siteId: x.campus_id,
          site: nomDuSiteLu(x),
          numeroPublic: x.public_number,
          publie: x.published,
          confirme: x.confirmed,
          montreLeMot: x.shows_statement,
        })),
      };
    },

    async propositionsMot(siteId): Promise<PropositionMot[]> {
      const c = sb();
      const reponse = await avecDelai(c.rpc('my_page_proposals', { p_campus: siteId }), DELAI);
      refuser(reponse.error, c);
      return lireListe<{
        proposal_id: string;
        rubric: string;
        status: StatutProposition;
        base: unknown;
        proposed: unknown;
        submitted_at: string;
        status_changed_at: string;
        status_reason: string | null;
        mine: boolean;
        row_version: number;
        accepted_at?: string | null;
        online_at?: string | null;
        messages?: unknown;
      }>(reponse)
        .filter((l) => l.rubric === 'mot')
        .map((l) => ({
          id: l.proposal_id,
          statut: l.status,
          depart: motDeLaBase(l.base),
          propose: texteDeLaProposition(l.proposed),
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

    async proposerMot(envoi) {
      const c = sb();
      const { data, error } = await avecDelai(
        c.rpc('submit_page_proposal', {
          p_id: envoi.id,
          p_campus: envoi.siteId,
          p_rubric: 'mot',
          p_base: envoi.base,
          p_proposed: { body: envoi.texte === null ? null : texteDuMot(envoi.texte) },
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

    // Lot C2-b : contact public et dates limites d'inscription (portée site, `proposer_site`).

    async pageContact(siteId): Promise<PageContact> {
      const c = sb();
      const { data, error } = await avecDelai(
        c.rpc('my_campus_contact', { p_campus: siteId }),
        DELAI,
      );
      refuser(error, c);
      const l = (Array.isArray(data) ? data[0] : data) as {
        campus_id: string;
        institution_id: string;
        institution_name: string;
        campus_name: string;
        campus_label?: string | null;
        public_number: string | null;
        published: boolean;
        confirmed: boolean;
        public_phone: string | null;
        public_phone_agreed_on: string | null;
        public_phone_source: 'ecole' | 'administration' | null;
        signboard_phone: string | null;
        deadlines: unknown;
        base: unknown;
        entries_open: boolean;
        can_authorize_public_phone?: boolean | null;
      } | null;
      if (!l) throw new ErreurProposition('sans_mandat');
      const base = contactDeLaBase(l.base);
      return {
        siteId: l.campus_id,
        etablissementId: l.institution_id,
        etablissement: l.institution_name,
        site: nomDuSiteLu(l),
        numeroPublic: l.public_number,
        publie: l.published,
        confirme: l.confirmed,
        telephonePublic: l.public_phone,
        accordLe: l.public_phone_agreed_on,
        sourceTelephone: l.public_phone_source,
        numeroEnseigne: l.signboard_phone,
        inscriptions: base.inscriptions,
        base: l.base,
        entreesOuvertes: l.entries_open,
        peutAutoriserTelephone: l.can_authorize_public_phone === true,
      };
    },

    async propositionsContact(siteId): Promise<PropositionContact[]> {
      const c = sb();
      const reponse = await avecDelai(c.rpc('my_page_proposals', { p_campus: siteId }), DELAI);
      refuser(reponse.error, c);
      return lireListe<{
        proposal_id: string;
        rubric: string;
        status: StatutProposition;
        base: unknown;
        proposed: unknown;
        submitted_at: string;
        status_changed_at: string;
        status_reason: string | null;
        mine: boolean;
        row_version: number;
        accepted_at?: string | null;
        online_at?: string | null;
        messages?: unknown;
      }>(reponse)
        .filter((l) => l.rubric === 'contact')
        .map((l) => ({
          id: l.proposal_id,
          statut: l.status,
          depart: contactDeLaBase(l.base),
          propose: changementsContactDeLaProposition(l.proposed),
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

    async proposerContact(envoi) {
      const c = sb();
      const norm = normaliserProposeContact(envoi.propose);
      const { data, error } = await avecDelai(
        c.rpc('submit_page_proposal', {
          p_id: envoi.id,
          p_campus: envoi.siteId,
          p_rubric: 'contact',
          p_base: envoi.base,
          p_proposed: {
            phone_change: norm.telephone
              ? { phone: norm.telephone.telephone, consent: norm.telephone.accord }
              : null,
            deadline_changes: norm.inscriptions.map((d) => ({
              school_year: d.anneeScolaire,
              deadline: d.limite,
            })),
          },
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

    async pagePubliee(siteId) {
      // Lot C1 : la même lecture que la construction (`catalogue.ts`), avec la clé publique et les droits d'un visiteur :
      // aucune session, aucun droit nouveau. Chargée au premier aperçu seulement.
      const { creerCatalogue } = await import('./catalogue');
      if (!PUBLIC_SUPABASE_URL || !PUBLIC_SUPABASE_PUBLISHABLE_KEY)
        throw new Error('PUBLIC_SUPABASE_URL et PUBLIC_SUPABASE_PUBLISHABLE_KEY manquent.');
      const catalogue = creerCatalogue(PUBLIC_SUPABASE_URL, PUBLIC_SUPABASE_PUBLISHABLE_KEY);
      try {
        return await avecDelai(catalogue.ecoleDuSite(siteId), DELAI);
      } catch (e) {
        if (e instanceof TypeError) throw new ErreurReseau(e.message);
        throw e;
      }
    },

    async pageServie(numeroPublic) {
      // Lot C1, reprise du 05/12 : la fiche que lisent les familles, sur ce site web, sans cache ni identifiant. La page
      // courte `/ecoles/<numéro>/` renvoie vers la fiche (son `meta refresh`), qu'on suit une fois.
      if (!/^[0-9]+$/.test(numeroPublic)) throw new ErreurReseau('Numéro public douteux.');
      const lire = async (chemin: string) => {
        try {
          const r = await avecDelai(
            fetch(`${location.origin}${chemin}?lecture=${Date.now()}`, {
              cache: 'no-store',
              credentials: 'omit',
            }),
            DELAI,
          );
          return { statut: r.status, html: r.ok ? await r.text() : '' };
        } catch {
          throw new ErreurReseau('La page en ligne ne se lit pas.');
        }
      };
      let r = await lire(`/ecoles/${numeroPublic}/`);
      const renvoi = r.statut === 200 ? cheminDuRenvoi(r.html) : null;
      if (renvoi) r = await lire(renvoi);
      if (r.statut === 404) return { etat: 'absente' };
      if (r.statut !== 200) throw new ErreurReseau(`La page en ligne répond ${r.statut}.`);
      const valeurs = lireValeursServies(r.html);
      if (!valeurs) throw new ErreurReseau('La page en ligne ne dit pas ses valeurs.');
      return { etat: 'lue', ...valeurs };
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

    // Lot 1 éditeur complet : état consolidé, envoi simple/groupé/urgent, téléversement privé et divisions géographiques.

    async etatEditeur(siteId): Promise<EtatEditeurSite> {
      const c = sb();
      const { data, error } = await avecDelai(
        c.rpc('my_campus_editor_state', { p_campus: siteId }),
        DELAI,
      );
      refuser(error, c);
      const d = (data ?? null) as Record<string, unknown> | null;
      if (!d) throw new ErreurProposition('sans_mandat');
      const sites = Array.isArray(d.sites)
        ? (d.sites as Record<string, unknown>[]).map((s) => ({
            siteId: String(s.campus_id ?? ''),
            site: nomDuSiteLu({
              campus_name: typeof s.campus_name === 'string' ? s.campus_name : null,
              campus_label: typeof s.campus_label === 'string' ? s.campus_label : null,
            }),
            etiquette: typeof s.campus_label === 'string' ? s.campus_label : null,
            numeroPublic: typeof s.public_number === 'string' ? s.public_number : null,
            publie: s.published === true,
            confirme: s.confirmed === true,
            cheminPublic: typeof s.public_path === 'string' ? s.public_path : null,
          }))
        : [];
      return {
        siteId: String(d.campus_id ?? siteId),
        etablissementId: String(d.institution_id ?? ''),
        numeroPublic: typeof d.public_number === 'string' ? d.public_number : null,
        cheminPublic: typeof d.public_path === 'string' ? d.public_path : null,
        publie: d.published === true,
        confirme: d.confirmed === true,
        entreesOuvertes: d.entries_open === true,
        peutProposerCommun: d.can_propose_common === true,
        peutAutoriserTelephone: d.can_authorize_public_phone === true,
        peutAutoriserFrais: d.can_authorize_fees === true,
        sites,
        identiteEtablissement: depuisSqlIdentiteEtablissement(d.identite_etablissement),
        identiteSite: depuisSqlIdentiteSite(d.identite_site),
        logo: depuisSqlLogo(d.logo),
        mediasSite: depuisSqlMediasSite(d.medias_site),
        localisation: depuisSqlLocalisation(d.localisation),
        ...(d.enseignement ? { enseignement: depuisSqlEnseignement(d.enseignement) } : {}),
        ...(d.places_effectifs
          ? { placesEffectifs: depuisSqlPlacesEffectifs(d.places_effectifs) }
          : {}),
        ...(d.formations_superieur
          ? { formationsSuperieur: depuisSqlFormationsSuperieur(d.formations_superieur) }
          : {}),
        ...(d.admission ? { admission: depuisSqlAdmission(d.admission) } : {}),
        ...(d.agrement ? { agrement: depuisSqlAgrement(d.agrement) } : {}),
        ...(d.frais ? { frais: depuisSqlFrais(d.frais) } : {}),
        ...(d.nouvelles ? { nouvelles: depuisSqlNouvelles(d.nouvelles) } : {}),
        ...(Array.isArray(d.domaines)
          ? {
              domaines: (d.domaines as Record<string, unknown>[]).map(
                (x): DomaineOption => ({ slug: String(x.slug ?? ''), nom: String(x.nom ?? '') }),
              ),
            }
          : {}),
        numeroEnseigne: typeof d.signboard_phone === 'string' ? d.signboard_phone : null,
        bases: {
          identite_etablissement: d.identite_etablissement,
          identite_site: d.identite_site,
          logo: d.logo,
          medias_site: d.medias_site,
          localisation: d.localisation,
          ...(d.enseignement ? { enseignement: d.enseignement } : {}),
          ...(d.places_effectifs ? { places_effectifs: d.places_effectifs } : {}),
          ...(d.formations_superieur ? { formations_superieur: d.formations_superieur } : {}),
          ...(d.admission ? { admission: d.admission } : {}),
          ...(d.agrement ? { agrement: d.agrement } : {}),
          ...(d.frais ? { frais: d.frais } : {}),
          ...(d.nouvelles ? { nouvelles: d.nouvelles } : {}),
        },
      };
    },

    async propositionsSite(siteId): Promise<PropositionGenerique[]> {
      const c = sb();
      const reponse = await avecDelai(c.rpc('my_page_proposals', { p_campus: siteId }), DELAI);
      refuser(reponse.error, c);
      return lireListe<{
        proposal_id: string;
        rubric: RubriqueVitrine;
        status: StatutProposition;
        base: unknown;
        proposed: unknown;
        submitted_at: string;
        status_changed_at: string;
        status_reason: string | null;
        mine: boolean;
        row_version: number;
        accepted_at?: string | null;
        online_at?: string | null;
        messages?: unknown;
        batch_id?: string | null;
        is_urgent?: boolean;
        urgent_reason?: string | null;
      }>(reponse).map((l) => ({
        id: l.proposal_id,
        rubrique: l.rubric,
        statut: l.status,
        base: l.base,
        propose: l.proposed,
        envoyeeLe: l.submitted_at,
        changeeLe: l.status_changed_at,
        message: l.status_reason,
        mienne: l.mine,
        version: l.row_version,
        accepteeLe: l.accepted_at ?? null,
        enLigneLe: l.online_at ?? null,
        dialogue: lireDialogue(l.messages),
        batchId: l.batch_id ?? null,
        urgent: l.is_urgent === true,
        motifUrgent: l.urgent_reason ?? null,
      }));
    },

    async proposerRubrique(envoi) {
      const c = sb();
      const { data, error } = await avecDelai(
        c.rpc('submit_page_proposal', {
          p_id: envoi.id,
          p_campus: envoi.siteId,
          p_rubric: envoi.rubrique,
          p_base: envoi.base,
          p_proposed: envoi.propose,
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

    async proposerLot(envoi) {
      const c = sb();
      const { data, error } = await avecDelai(
        c.rpc('submit_page_proposal_batch', {
          p_batch_id: envoi.batchId,
          p_campus: envoi.siteId,
          p_items: envoi.items.map((it) => ({
            id: it.id,
            rubric: it.rubrique,
            base: it.base,
            proposed: it.propose,
          })),
        }),
        DELAI,
      );
      refuser(error, c);
      const lignes = (Array.isArray(data) ? data : []) as {
        proposal_id: string;
        rubric: RubriqueVitrine;
        status: StatutProposition;
        replayed: boolean;
      }[];
      return lignes.map((l) => ({
        id: l.proposal_id,
        rubrique: l.rubric,
        statut: l.status,
        rejouee: l.replayed,
      }));
    },

    async proposerRetraitUrgent(envoi) {
      const c = sb();
      const { data, error } = await avecDelai(
        c.rpc('submit_page_proposal_urgent', {
          p_id: envoi.id,
          p_campus: envoi.siteId,
          p_rubric: envoi.rubrique,
          p_base: envoi.base,
          p_proposed: envoi.propose,
          p_reason: envoi.motif,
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

    async televerserImageEcole(siteId, image) {
      const c = sb();
      const ext = image.mime === 'image/jpeg' ? 'jpg' : 'webp';
      const id = crypto.randomUUID();
      const storagePath = `propositions/${siteId}/${id}.${ext}`;
      const thumbPath = `propositions/${siteId}/${id}-mini.${ext}`;
      const up1 = await avecDelai(
        c.storage.from('releves').upload(storagePath, image.plein, {
          contentType: image.mime,
          upsert: false,
        }),
        DELAI,
      );
      if (up1.error) {
        if (up1.error.message?.includes('row-level security') || (up1.error as { statusCode?: string }).statusCode === '403')
          throw new ErreurProposition('sans_mandat');
        throw new ErreurReseau('Le téléversement de l’image a échoué. Réessayez.');
      }
      const up2 = await avecDelai(
        c.storage.from('releves').upload(thumbPath, image.miniature, {
          contentType: image.mime,
          upsert: false,
        }),
        DELAI,
      );
      if (up2.error) {
        await c.storage.from('releves').remove([storagePath]).catch(() => {});
        throw new ErreurReseau('Le téléversement de la miniature a échoué. Réessayez.');
      }
      const signe = await c.storage.from('releves').createSignedUrl(thumbPath, 3600);
      return {
        storagePath,
        thumbPath,
        apercuUrl: signe.data?.signedUrl ?? URL.createObjectURL(image.miniature),
      };
    },

    async supprimerBrouillonsImages(chemins) {
      if (!chemins.length) return;
      const c = sb();
      await c.storage.from('releves').remove(chemins).catch(() => {});
    },

    async urlImagePrivee(storagePath) {
      const c = sb();
      const r = await c.storage.from('releves').createSignedUrl(storagePath, 3600);
      return r.data?.signedUrl ?? null;
    },

    async divisionsGeographiques(): Promise<DivisionOption[]> {
      const c = sb();
      const r = await avecDelai(
        c
          .from('geo_divisions')
          .select('id, name, path, level')
          .gte('level', 2)
          .order('name'),
        DELAI,
      );
      verifier(r.error, c);
      return lireListe<{ id: string; name: string; path: string }>(r).map((d) => ({
        id: d.id,
        nom: d.name,
        chemin: d.path,
      }));
    },
  };

  /** Un refus d'invitation dans les termes de l'écran : ni le jeton ni le message de la base, le code suffit. */
  function invitationRefusee(
    erreur: ErreurApi | null,
    auteur: SupabaseClient,
    geste: 'accepter' | 'refuser' = 'accepter',
  ): void {
    if (!erreur) return;
    const refus = refusSelonCode(erreur.code, geste);
    if (refus) throw new ErreurInvitation(refus);
    verifier(erreur, auteur);
  }

  /** Un refus de la base sur la page de l'école, dans les termes de l'écran ; le reste comme `verifier`. */
  function refuser(erreur: ErreurApi | null, auteur: SupabaseClient): void {
    if (!erreur) return;
    const refus = refusPropositionSelonCode(erreur.code);
    if (refus) throw new ErreurProposition(refus);
    verifier(erreur, auteur);
  }
}
