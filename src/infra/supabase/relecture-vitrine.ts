/**
 * La relecture des corrections de page par l'administration (lot 2 SaaS, ticket 258), sur les fonctions de
 * `20261202200000_lot_2_relecture_publication.sql`. Chacune passe par `exiger_admin_session` : l'écran ne décide rien.
 * Le constat lit la fiche servie à l'URL publique, puis donne à la base la révision qu'elle porte : la base vérifie
 * l'adresse et décide ce que deviennent les propositions acceptées.
 */
import type { SupabaseClient } from '@supabase/supabase-js';
import {
  construiteLeServie,
  revisionServie,
  horairesDansLOrdre,
  type MessageProposition,
  type StatutProposition,
} from '../../modele/vitrine-ecole';
import type { FileRelecture, PortRelectureVitrine } from '../../modele/relecture-vitrine';
import { ErreurDecision, ErreurIntrouvable, ErreurReseau } from '../../modele/ports';
import { avecDelai, decider, lireListe, type ErreurApi } from './erreurs';

const DELAI = 15_000;

/** Les refus lisibles (`PT404`, `PT409`) gardent le message de la base. */
function refus(erreur: ErreurApi | null): void {
  if (!erreur) return;
  if (erreur.code === 'PT404') throw new ErreurIntrouvable(erreur.message ?? 'Introuvable.');
  if (erreur.code === 'PT409') throw new ErreurDecision(erreur.message ?? 'Relis la proposition.');
  decider(erreur);
}

interface LigneDialogue {
  id: string;
  at: string;
  auteur: 'ntanova' | 'ecole';
  genre: 'precision' | 'reponse' | 'refus';
  texte: string;
}

/** Le dialogue tel que la base le rend (`prive.dialogue_de`). */
export function lireDialogue(lignes: unknown): MessageProposition[] {
  return (Array.isArray(lignes) ? (lignes as LigneDialogue[]) : []).map((m) => ({
    id: m.id,
    le: m.at,
    auteur: m.auteur,
    genre: m.genre,
    texte: m.texte,
  }));
}

interface LigneARelire {
  proposal_id: string;
  status: StatutProposition;
  institution_id: string;
  institution_name: string;
  campus_id: string;
  campus_name: string;
  campus_moved: boolean;
  campus_published: boolean;
  public_path: string | null;
  author_name: string | null;
  base: { shifts?: string[] } | null;
  proposed: { shifts?: string[] } | null;
  current_shifts: string[] | null;
  current_revision: string | null;
  applied_revision: string | null;
  submitted_at: string;
  status_changed_at: string;
  status_reason: string | null;
  accepted_at: string | null;
  due_at: string | null;
  online_at: string | null;
  online_url: string | null;
  /** `20261204100000_suivi_mise_en_ligne.sql` ; absent avant cette migration. */
  online_built_at?: string | null;
  row_version: number;
  messages: unknown;
}

export function creerRelectureVitrine(supabase: () => SupabaseClient): PortRelectureVitrine {
  return {
    async propositionsARelire(file: FileRelecture) {
      const r = await avecDelai(supabase().rpc('admin_page_proposals', { p_view: file }), DELAI);
      refus(r.error);
      return lireListe<LigneARelire>(r).map((l) => ({
        id: l.proposal_id,
        statut: l.status,
        etablissementId: l.institution_id,
        etablissement: l.institution_name,
        siteId: l.campus_id,
        site: l.campus_name,
        siteParti: l.campus_moved,
        sitePublie: l.campus_published,
        cheminPublic: l.public_path,
        auteur: l.author_name,
        depart: horairesDansLOrdre(l.base?.shifts),
        propose: horairesDansLOrdre(l.proposed?.shifts),
        catalogue: horairesDansLOrdre(l.current_shifts),
        revisionCatalogue: l.current_revision,
        revisionAcceptee: l.applied_revision,
        envoyeeLe: l.submitted_at,
        changeeLe: l.status_changed_at,
        motif: l.status_reason,
        accepteeLe: l.accepted_at,
        echeance: l.due_at,
        enLigneLe: l.online_at,
        adresseEnLigne: l.online_url,
        construiteLe: l.online_built_at ?? null,
        version: l.row_version,
        dialogue: lireDialogue(l.messages),
      }));
    },

    async deciderProposition(id, version, decision, message) {
      const { data, error } = await avecDelai(
        supabase().rpc('decide_page_proposal', {
          p_id: id,
          p_row_version: version,
          p_decision: decision,
          p_message: message,
        }),
        DELAI,
      );
      refus(error);
      const l = (Array.isArray(data) ? data[0] : data) as {
        status: StatutProposition;
        row_version: number;
        replayed: boolean;
      } | null;
      if (!l) throw new Error('Réponse vide');
      return { statut: l.status, version: l.row_version, rejouee: l.replayed };
    },

    async constaterMiseEnLigne(siteId, adresse) {
      // La page servie, sans cache du navigateur ; le paramètre ne change rien au fichier servi.
      let html: string;
      try {
        const reponse = await avecDelai(
          fetch(`${adresse}?constat=${Date.now()}`, { cache: 'no-store', redirect: 'error' }),
          DELAI,
        );
        if (!reponse.ok) throw new ErreurReseau(`La fiche répond ${reponse.status}.`);
        html = await reponse.text();
      } catch (e) {
        throw e instanceof ErreurReseau ? e : new ErreurReseau('La fiche publique ne se lit pas.');
      }
      const revisionVue = revisionServie(html);
      const construiteLe = construiteLeServie(html);
      const { data, error } = await avecDelai(
        supabase().rpc('record_public_revision', {
          p_campus: siteId,
          p_rubric: 'horaires',
          p_url: adresse,
          p_revision_seen: revisionVue,
          p_built_at: construiteLe,
        }),
        DELAI,
      );
      refus(error);
      return {
        revisionVue,
        construiteLe,
        resultats: (Array.isArray(data) ? (data as { proposal_id: string; status: StatutProposition }[]) : []).map(
          (l) => ({ propositionId: l.proposal_id, statut: l.status }),
        ),
      };
    },
  };
}
