/**
 * Les gestes de l'administration sur les mandats d'école (lot 1 SaaS, ticket 254), sur les fonctions de
 * `20261201230000_lot_1_mandats_et_invitations.sql`. Chacune passe par `exiger_admin_session` (donc `aal2` quand la base
 * l'exige) : l'écran ne décide rien.
 */
import type { SupabaseClient } from '@supabase/supabase-js';
import {
  momentDeVerification,
  type CanalVerification,
  type CodeCourrier,
  type EtatCourrier,
  type EvenementMandat,
  type InvitationAdmin,
  type MandatAdmin,
  type PortMandatsAdmin,
  type RoleEcole,
  type StatutInvitation,
  type StatutMandat,
} from '../../modele/espace-ecole';
import { ErreurDecision, ErreurIntrouvable } from '../../modele/ports';
import { decider, lireListe, type ErreurApi } from './erreurs';

/** Les refus lisibles de ces fonctions (`PT404`, `PT409`, `PT410`, `23505`) gardent le message de la base. */
function refus(erreur: ErreurApi | null): void {
  if (!erreur) return;
  if (erreur.code === 'PT404') throw new ErreurIntrouvable(erreur.message ?? 'Introuvable.');
  if (erreur.code === 'PT409' || erreur.code === 'PT410' || erreur.code === '23505')
    throw new ErreurDecision(erreur.message ?? 'Refusé.');
  decider(erreur);
}

interface LigneInvitation {
  invitation_id: string;
  email: string;
  campus_id: string | null;
  campus_name: string | null;
  role: RoleEcole;
  status: StatutInvitation;
  expired: boolean;
  created_at: string;
  expires_at: string;
  verified_channel: CanalVerification;
  verified_at: string;
  verified_function: string;
  accepted_at: string | null;
  membership_id: string | null;
  closed_at: string | null;
  close_reason: string | null;
  /** Absentes avant la migration du courrier : lues comme « aucun courrier ». */
  mail_state?: EtatCourrier | null;
  mail_requested_at?: string | null;
  mail_sent_at?: string | null;
  mail_error?: CodeCourrier | null;
  mail_attempts?: number | null;
  mail_origin?: string | null;
  can_authorize_public_phone?: boolean | null;
}

interface LigneHistorique {
  at: string;
  action: EvenementMandat['action'];
  account_id: string | null;
  account_name: string | null;
  membership_id: string | null;
  institution_name: string;
  campus_name: string | null;
  role: RoleEcole;
  reason: string | null;
}

const versInvitation = (l: LigneInvitation): InvitationAdmin => ({
  id: l.invitation_id,
  email: l.email,
  siteId: l.campus_id,
  site: l.campus_name,
  role: l.role,
  statut: l.status,
  echue: l.expired,
  creeeLe: l.created_at,
  expireLe: l.expires_at,
  canal: l.verified_channel,
  verifieeLe: l.verified_at,
  fonction: l.verified_function,
  accepteeLe: l.accepted_at,
  mandatId: l.membership_id,
  fermeeLe: l.closed_at,
  motifFermeture: l.close_reason,
  courrier: l.mail_state
    ? {
        etat: l.mail_state,
        demandeLe: l.mail_requested_at ?? l.created_at,
        partiLe: l.mail_sent_at ?? null,
        erreur: l.mail_error ?? null,
        essais: l.mail_attempts ?? 0,
        origine: l.mail_origin ?? '',
      }
    : null,
  delegationContact: l.can_authorize_public_phone === true,
});

export function creerMandatsAdmin(supabase: () => SupabaseClient): PortMandatsAdmin {
  const invitations = async (etablissementId: string) => {
    const r = await supabase().rpc('school_invitations_of', { p_institution: etablissementId });
    refus(r.error);
    return lireListe<LigneInvitation>(r).map(versInvitation);
  };
  const historique = async (etablissementId: string) => {
    const r = await supabase().rpc('school_membership_history', {
      p_institution: etablissementId,
      p_campus: null,
    });
    refus(r.error);
    return lireListe<LigneHistorique>(r);
  };

  return {
    invitationsDeLEtablissement: invitations,

    async mandatsDeLEtablissement(etablissementId) {
      // La table elle-même (l'administration la lit par sa règle de ligne) ; l'adresse vient de l'invitation acceptée,
      // le nom du profil de l'historique (le profil d'un autre ne se lit pas par la table).
      const [r, invites, journal] = await Promise.all([
        supabase()
          .from('school_memberships')
          .select(
            'id, account_id, campus_id, campus_name, role, status, granted_at, can_authorize_public_phone, can_authorize_fees',
          )
          .eq('institution_id', etablissementId)
          .order('granted_at', { ascending: true })
          .order('id', { ascending: true }),
        invitations(etablissementId),
        historique(etablissementId),
      ]);
      refus(r.error);
      const adresses = new Map(invites.filter((i) => i.mandatId).map((i) => [i.mandatId, i.email]));
      const noms = new Map(journal.filter((j) => j.account_name).map((j) => [j.account_id, j.account_name]));
      return lireListe<{
        id: string;
        account_id: string;
        campus_id: string | null;
        campus_name: string | null;
        role: RoleEcole;
        status: StatutMandat;
        granted_at: string;
        can_authorize_public_phone?: boolean | null;
        can_authorize_fees?: boolean | null;
      }>(r).map(
        (m): MandatAdmin => ({
          id: m.id,
          compteId: m.account_id,
          nom: noms.get(m.account_id) ?? null,
          email: adresses.get(m.id) ?? null,
          siteId: m.campus_id,
          site: m.campus_name,
          role: m.role,
          statut: m.status,
          accordeLe: m.granted_at,
          delegationContact: m.can_authorize_public_phone === true,
          delegationFrais: m.can_authorize_fees === true,
        }),
      );
    },

    async historiqueDesMandats(etablissementId) {
      return (await historique(etablissementId)).map((j) => ({
        le: j.at,
        action: j.action,
        compte: j.account_name,
        etablissement: j.institution_name,
        site: j.campus_name,
        role: j.role,
        motif: j.reason,
      }));
    },

    async inviterUnePersonne(s, origine) {
      const { data, error } = await supabase().rpc('invite_school_member', {
        p_institution: s.etablissementId,
        p_campus: s.portee === 'site' ? s.siteId : null,
        p_scope: s.portee,
        p_role: s.role,
        p_email: s.email.trim().toLowerCase(),
        p_channel: s.canal,
        p_verified_at: momentDeVerification(s.verifieeLe),
        p_function: s.fonction.trim(),
        p_note: s.note.trim() || null,
        p_valid_days: Number(s.jours),
        ...(origine ? { p_origin: origine } : {}),
        ...(s.role === 'tient_la_page' && s.delegationContact
          ? { p_can_authorize_public_phone: true }
          : {}),
      });
      refus(error);
      const ligne = (Array.isArray(data) ? data[0] : data) as {
        invitation_id: string;
        token: string;
        expires_at: string;
      } | null;
      if (!ligne) throw new Error('Réponse vide');
      return { invitationId: ligne.invitation_id, jeton: ligne.token, expireLe: ligne.expires_at };
    },

    async relancerCourrier(invitationId, origine) {
      const { error } = await supabase().rpc('resend_school_invitation', {
        p_invitation: invitationId,
        ...(origine ? { p_origin: origine } : {}),
      });
      refus(error);
    },

    async annulerInvitation(invitationId, motif) {
      const { error } = await supabase().rpc('cancel_school_invitation', {
        p_invitation: invitationId,
        p_reason: motif,
      });
      refus(error);
    },

    async ecolesAReprendre(etablissementId) {
      const r = await supabase().rpc(
        'school_takeovers',
        etablissementId ? { p_institution: etablissementId } : {},
      );
      decider(r.error);
      return lireListe<{
        institution_id: string;
        institution_name: string;
        campus_id: string | null;
        signaled_at: string;
        left_by_name: string | null;
      }>(r).map((l) => ({
        etablissementId: l.institution_id,
        etablissement: l.institution_name,
        siteId: l.campus_id,
        signaleeLe: l.signaled_at,
        partiPar: l.left_by_name || null,
      }));
    },

    async noterReprise(etablissementId, note) {
      const { error } = await supabase().rpc('close_school_takeover', {
        p_institution: etablissementId,
        p_note: note,
      });
      refus(error);
    },

    async changerMandat(mandatId, geste, motif) {
      const fonction = {
        suspendre: 'suspend_school_membership',
        retablir: 'reinstate_school_membership',
        retirer: 'revoke_school_membership',
      }[geste];
      const { error } = await supabase().rpc(fonction, { p_membership: mandatId, p_reason: motif });
      refus(error);
    },

    async changerDelegationContact(mandatId, autorise, motif) {
      const { error } = await supabase().rpc('set_school_membership_phone_delegation', {
        p_membership: mandatId,
        p_allowed: autorise,
        p_reason: motif,
      });
      refus(error);
    },

    async changerDelegationFrais(mandatId, autorise, motif) {
      const { error } = await supabase().rpc('set_school_membership_fee_delegation', {
        p_membership: mandatId,
        p_allowed: autorise,
        p_reason: motif,
      });
      refus(error);
    },
  };
}
