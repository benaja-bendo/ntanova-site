/**
 * La relecture des corrections de page par l'administration (lot 2 SaaS, ticket 258), sur les fonctions de
 * `20261202200000_lot_2_relecture_publication.sql`. Chacune passe par `exiger_admin_session` : l'écran ne décide rien.
 * Le constat lit la fiche servie à l'URL publique, puis donne à la base la révision qu'elle porte : la base vérifie
 * l'adresse et décide ce que deviennent les propositions acceptées. Lot 3 : la rubrique des équipements, même circuit
 * (`20261206100000`), avec sa propre révision (`data-revision-equipements`).
 */
import type { SupabaseClient } from '@supabase/supabase-js';
import { lireValeursServies } from '../../modele/page-servie';
import {
  construiteLeServie,
  revisionServie,
  horairesDansLOrdre,
  type MessageProposition,
  type RubriqueVitrine,
  type StatutProposition,
} from '../../modele/vitrine-ecole';
import type { FileRelecture, PortRelectureVitrine } from '../../modele/relecture-vitrine';
import {
  changementsContactDeLaProposition,
  contactDeLaBase,
} from '../../modele/contact-propose';
import { changementsDeLaProposition, lignesDeLaBase } from '../../modele/equipements-proposes';
import { motDeLaBase, texteDeLaProposition } from '../../modele/mot-propose';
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
  rubric: RubriqueVitrine;
  institution_id: string;
  institution_name: string;
  campus_id: string;
  campus_name: string;
  campus_moved: boolean;
  campus_published: boolean;
  public_path: string | null;
  author_name: string | null;
  base: { shifts?: string[]; facts?: unknown } | null;
  proposed: { shifts?: string[]; changes?: unknown } | null;
  current_shifts: string[] | null;
  /** `20261206100000` (lot 3) : les équipements du catalogue à cet instant, pour une proposition d'équipements. */
  current_facts?: unknown;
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
  /** `20261207100000` (lot C2-a) : pour le mot, le mot du catalogue et les pages de l'établissement. */
  current_statement?: unknown;
  statement_pages?: unknown;
  /** `20261209100000` (lot C2-b) : pour contact et inscriptions, le contact du catalogue, la confirmation et l'enseigne. */
  current_contact?: unknown;
  campus_confirmed?: boolean;
  signboard_phone?: string | null;
  /** `20261210100000` (lot 1 éditeur complet) : lot groupé, retrait urgent et instantanés génériques. */
  batch_id?: string | null;
  is_urgent?: boolean;
  urgent_reason?: string | null;
  current_snapshot?: unknown;
  affected_sites?: unknown;
}

/** Les pages de l'établissement telles que la base les rend (`prive.pages_du_mot`). */
function pagesDuMot(lignes: unknown) {
  return (Array.isArray(lignes) ? lignes : []).map(
    (k: {
      campus_id: string;
      campus_name: string;
      public_path: string | null;
      published: boolean;
      confirmed: boolean;
      shows_statement: boolean;
    }) => ({
      siteId: k.campus_id,
      site: k.campus_name,
      cheminPublic: k.public_path,
      publie: k.published,
      confirme: k.confirmed,
      montreLeMot: k.shows_statement,
    }),
  );
}

export function creerRelectureVitrine(supabase: () => SupabaseClient): PortRelectureVitrine {
  return {
    async propositionsARelire(file: FileRelecture) {
      const r = await avecDelai(supabase().rpc('admin_page_proposals', { p_view: file }), DELAI);
      refus(r.error);
      return lireListe<LigneARelire>(r).map((l) => ({
        id: l.proposal_id,
        statut: l.status,
        rubrique: l.rubric,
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
        catalogue: l.rubric === 'horaires' ? horairesDansLOrdre(l.current_shifts) : [],
        departEquipements: l.rubric === 'equipements' ? lignesDeLaBase(l.base) : [],
        changements: l.rubric === 'equipements' ? changementsDeLaProposition(l.proposed) : [],
        catalogueEquipements:
          l.rubric === 'equipements' ? lignesDeLaBase({ facts: l.current_facts }) : [],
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
        mot:
          l.rubric === 'mot'
            ? {
                depart: motDeLaBase(l.base),
                propose: texteDeLaProposition(l.proposed),
                catalogue: motDeLaBase(l.current_statement),
                pages: pagesDuMot(l.statement_pages),
              }
            : null,
        contact:
          l.rubric === 'contact'
            ? {
                depart: contactDeLaBase(l.base),
                propose: changementsContactDeLaProposition(l.proposed),
                catalogue: contactDeLaBase(l.current_contact),
                confirme: l.campus_confirmed === true,
                numeroEnseigne: l.signboard_phone ?? null,
              }
            : null,
        batchId: l.batch_id ?? null,
        urgent: l.is_urgent === true,
        motifUrgent: l.urgent_reason ?? null,
        departGenerique: l.base,
        proposeGenerique: l.proposed,
        catalogueGenerique: l.current_snapshot,
        sitesAffectes: pagesDuMot(l.affected_sites ?? l.statement_pages),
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

    async constaterMiseEnLigne(siteId, adresse, rubrique = 'horaires') {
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
      const revisionVue = revisionServie(html, rubrique);
      const construiteLe = construiteLeServie(html);
      const contactServi =
        rubrique === 'contact' ? (lireValeursServies(html)?.contact ?? null) : undefined;
      const { data, error } = await avecDelai(
        supabase().rpc('record_public_revision', {
          p_campus: siteId,
          p_rubric: rubrique,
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
        resultats: (
          Array.isArray(data) ? (data as { proposal_id: string; status: StatutProposition }[]) : []
        ).map((l) => ({ propositionId: l.proposal_id, statut: l.status })),
        ...(contactServi !== undefined ? { contactServi } : {}),
      };
    },

    async urlMediaProposition(storagePath) {
      const r = await supabase().storage.from('releves').createSignedUrl(storagePath, 3600);
      return r.data?.signedUrl ?? null;
    },

    async nettoyerMediasRetires() {
      const { data, error } = await avecDelai(
        supabase().rpc('pop_media_cleanup_paths', { p_limit: 50 }),
        DELAI,
      );
      if (error || !Array.isArray(data) || data.length === 0) return 0;
      const lignes = data as { id: number; storage_path: string }[];
      const chemins = lignes.map((x) => x.storage_path);
      const rm = await supabase().storage.from('releves').remove(chemins);
      if (rm.error) return 0;
      await supabase().rpc('mark_media_cleanup_done', { p_ids: lignes.map((x) => x.id) });
      return lignes.length;
    },
  };
}
