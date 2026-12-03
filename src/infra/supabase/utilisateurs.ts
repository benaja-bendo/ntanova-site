/**
 * « Utilisateurs » (lot C des retours du 03/12/2026), sur `admin_accounts` et `admin_account`
 * (`20261205100000_utilisateurs_admin.sql`). La base exige l'administration ET une session en `aal2` (`PT403` sinon) ;
 * l'écran ne décide rien. La recherche part dans le corps d'un POST (`rpc`), jamais dans une adresse ; l'API d'énumération
 * de Supabase Auth n'est jamais appelée d'ici.
 */
import type { SupabaseClient } from '@supabase/supabase-js';
import type { RoleEcole, StatutMandat } from '../../modele/espace-ecole';
import type { Valeur } from '../../modele/listes';
import {
  ErreurAcces,
  ErreurIntrouvable,
  ErreurSecondFacteur,
} from '../../modele/ports';
import {
  FILTRES_UTILISATEURS,
  TAILLE_PAGE_UTILISATEURS,
  texteCherche,
  type FicheUtilisateur,
  type FiltreUtilisateurs,
  type LigneUtilisateur,
  type PageUtilisateurs,
  type PortUtilisateursAdmin,
} from '../../modele/utilisateurs';
import { avecDelai, decider, type ErreurApi } from './erreurs';

const DELAI = 15_000;
// Un identifiant de compte : la base refuserait autre chose en `22P02`, qui remonterait comme une panne.
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

function refus(erreur: ErreurApi | null): void {
  if (!erreur) return;
  if (erreur.code === 'PT403')
    throw new ErreurSecondFacteur(erreur.message ?? 'Double vérification exigée.');
  if (erreur.code === '42501') throw new ErreurAcces(erreur.message ?? 'Réservé à l’administration.');
  if (erreur.code === 'PT404') throw new ErreurIntrouvable(erreur.message ?? 'Introuvable.');
  decider(erreur);
}

interface LigneBase {
  account_id: string;
  display_name: string;
  email: string | null;
  is_admin: boolean;
  relay_status: Valeur<'statut_relais'> | null;
  relay_first_name: string | null;
  relay_applied: boolean | null;
  schools: number;
  suspended_schools?: number;
}

interface PageBase {
  total: number;
  counts: Partial<Record<FiltreUtilisateurs | 'tous', number>>;
  rows: LigneBase[];
}

interface MandatBase {
  membership_id: string;
  institution_id: string;
  institution_name: string;
  campus_id: string | null;
  campus_name: string | null;
  role: RoleEcole;
  status: StatutMandat;
  granted_at: string;
  status_changed_at: string;
  revoked_at: string | null;
  open_campus_id: string | null;
}

interface InvitationBase {
  invitation_id: string;
  institution_id: string;
  institution_name: string;
  campus_id: string | null;
  campus_name: string | null;
  role: RoleEcole;
  created_at: string;
  expires_at: string;
  expired: boolean;
  open_campus_id: string | null;
}

interface FicheBase {
  account_id: string;
  display_name: string;
  email: string | null;
  account_created_at: string | null;
  last_sign_in_at: string | null;
  is_admin: boolean;
  relay: {
    status: Valeur<'statut_relais'>;
    first_name: string;
    lot_id: string | null;
    lot_name: string | null;
    created_at: string;
    applied_at: string | null;
    activated_at: string | null;
    submissions: number;
  } | null;
  memberships: MandatBase[];
  invitations: InvitationBase[];
}

export const versLigne = (l: LigneBase): LigneUtilisateur => ({
  id: l.account_id,
  nom: l.display_name ?? '',
  email: l.email,
  admin: l.is_admin,
  relais: l.relay_status,
  origine: l.relay_status ? (l.relay_applied ? 'candidature' : 'a_verifier') : null,
  prenomRelais: l.relay_first_name,
  ecoles: l.schools ?? 0,
  ecolesSuspendues: l.suspended_schools ?? 0,
});

export const versFiche = (f: FicheBase): FicheUtilisateur => ({
  id: f.account_id,
  nom: f.display_name ?? '',
  email: f.email,
  compteCreeLe: f.account_created_at,
  derniereConnexion: f.last_sign_in_at,
  admin: f.is_admin,
  relais: f.relay
    ? {
        statut: f.relay.status,
        prenom: f.relay.first_name,
        lotId: f.relay.lot_id,
        lot: f.relay.lot_name,
        inscritLe: f.relay.created_at,
        candidatureLe: f.relay.applied_at,
        activeLe: f.relay.activated_at,
        fiches: f.relay.submissions,
      }
    : null,
  mandats: (f.memberships ?? []).map((m) => ({
    id: m.membership_id,
    etablissementId: m.institution_id,
    etablissement: m.institution_name,
    siteId: m.campus_id,
    site: m.campus_name,
    role: m.role,
    statut: m.status,
    accordeLe: m.granted_at,
    changeLe: m.status_changed_at,
    retireLe: m.revoked_at,
    siteAOuvrir: m.open_campus_id,
  })),
  invitations: (f.invitations ?? []).map((i) => ({
    id: i.invitation_id,
    etablissementId: i.institution_id,
    etablissement: i.institution_name,
    siteId: i.campus_id,
    site: i.campus_name,
    role: i.role,
    creeeLe: i.created_at,
    expireLe: i.expires_at,
    echue: i.expired,
    siteAOuvrir: i.open_campus_id,
  })),
});

export function creerUtilisateursAdmin(supabase: () => SupabaseClient): PortUtilisateursAdmin {
  return {
    async utilisateurs({ texte, filtre, page }) {
      const r = await avecDelai(
        supabase().rpc('admin_accounts', {
          p_query: texteCherche(texte) || null,
          p_filter: filtre,
          p_limit: TAILLE_PAGE_UTILISATEURS,
          p_offset: Math.max(0, page) * TAILLE_PAGE_UTILISATEURS,
        }),
        DELAI,
      );
      refus(r.error);
      const p = r.data as PageBase;
      const compteurs = Object.fromEntries(
        (['tous', ...FILTRES_UTILISATEURS] as const).map((f) => [f, p.counts?.[f] ?? 0]),
      ) as PageUtilisateurs['compteurs'];
      return { total: p.total ?? 0, compteurs, lignes: (p.rows ?? []).map(versLigne) };
    },

    async utilisateur(id) {
      if (!UUID.test(id)) throw new ErreurIntrouvable('Ce compte est introuvable.');
      const r = await avecDelai(supabase().rpc('admin_account', { p_account: id }), DELAI);
      refus(r.error);
      return versFiche(r.data as FicheBase);
    },
  };
}
