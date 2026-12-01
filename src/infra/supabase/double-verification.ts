/**
 * La double vérification de l'administration (lot 0, volet 3, ticket 248), branchée sur Supabase Auth (facteurs TOTP) et
 * sur la base (`mon_acces_admin`). C'est la base qui ouvre ou ferme l'administration : cet adaptateur ne fait que mener
 * un compte jusqu'au niveau `aal2`.
 */
import type { SupabaseClient } from '@supabase/supabase-js';
import type { AccesAdmin, FacteurTotp, PortDoubleVerification } from '../../modele/ports';

interface LigneAcces {
  administrateur?: boolean;
  niveau?: string;
  aal2_exige?: boolean;
  acces?: boolean;
}

export function creerPortDoubleVerification(supabase: () => SupabaseClient): PortDoubleVerification {
  return {
    async acces(): Promise<AccesAdmin> {
      const { data, error } = await supabase().rpc('mon_acces_admin');
      // Une base sans la migration du volet 3 (avant sa livraison, ou après son retour arrière) : la règle d'avant, qui
      // n'exige rien. La base ne sait pas dire le niveau : il se lit dans le jeton de la session, sinon un administrateur
      // déjà enrôlé resterait en `aal1` après un code juste et tournerait sur l'écran de vérification.
      if (error?.code === 'PGRST202') {
        const [r, n] = await Promise.all([
          supabase().rpc('est_admin'),
          supabase().auth.mfa.getAuthenticatorAssuranceLevel(),
        ]);
        if (r.error) throw r.error;
        if (n.error) throw n.error;
        const oui = r.data === true;
        const niveau = n.data.currentLevel === 'aal2' ? 'aal2' : 'aal1';
        return { administrateur: oui, niveau, aal2Exige: false, acces: oui };
      }
      if (error) throw error;
      const l = (data ?? {}) as LigneAcces;
      return {
        administrateur: l.administrateur === true,
        niveau: l.niveau === 'aal2' ? 'aal2' : 'aal1',
        // Une réponse illisible ne doit jamais faire croire que rien n'est exigé.
        aal2Exige: l.aal2_exige !== false,
        acces: l.acces === true,
      };
    },

    async facteurs(): Promise<FacteurTotp[]> {
      const { data, error } = await supabase().auth.mfa.listFactors();
      if (error) throw error;
      return data.all
        .filter((f) => f.factor_type === 'totp')
        .map((f) => ({ id: f.id, nom: f.friendly_name ?? null, verifie: f.status === 'verified' }));
    },

    async enroler(nom) {
      const { data, error } = await supabase().auth.mfa.enroll({ factorType: 'totp', friendlyName: nom });
      if (error) throw error;
      return { facteurId: data.id, qr: data.totp.qr_code, secret: data.totp.secret };
    },

    async verifier(facteurId, code) {
      const { error } = await supabase().auth.mfa.challengeAndVerify({ factorId: facteurId, code });
      if (!error) return 'verifie';
      if (error.code === 'mfa_verification_failed' || error.code === 'mfa_challenge_expired') return 'code_faux';
      throw error;
    },

    async abandonner(facteurId) {
      const { error } = await supabase().auth.mfa.unenroll({ factorId: facteurId });
      if (error) throw error;
    },
  };
}
