/**
 * La vue d'ensemble de l'administration (ticket #76) : où en est le relevé, en nombres.
 *
 * La base rend du JSON (`admin_overview`) ; ici on le lit sans jamais casser : un champ absent vaut zéro, un nombre venu
 * en texte (le `numeric` de PostgreSQL) se lit. **Aucun seuil ni objectif** : les hypothèses de mesure ne vivent ni dans
 * le code ni dans la base, le fondateur compare les nombres à ce qu'il sait.
 */
import type { VueEnsemble } from './ports';

type Objet = Record<string, unknown>;

const objet = (v: unknown): Objet =>
  typeof v === 'object' && v !== null && !Array.isArray(v) ? (v as Objet) : {};

const nombre = (v: unknown): number => {
  const n = typeof v === 'string' ? Number(v) : v;
  return typeof n === 'number' && Number.isFinite(n) ? n : 0;
};

const nombreOuNul = (v: unknown): number | null =>
  v === null || v === undefined || (typeof v === 'string' && v.trim() === '') ? null : nombre(v);

const texteOuNul = (v: unknown): string | null => (typeof v === 'string' && v !== '' ? v : null);

export function lireVueEnsemble(brut: unknown): VueEnsemble {
  const r = objet(brut);
  const file = objet(r['to_review']);
  const decisions = objet(r['decisions']);
  const enseigne = objet(r['signboard']);
  const contacts = objet(r['contacts']);
  const relais = objet(r['relays']);
  const jours = Array.isArray(r['received_per_day']) ? (r['received_per_day'] as unknown[]) : [];
  return {
    generee: texteOuNul(r['generated_at']) ?? '',
    aValider: {
      nombre: nombre(file['count']),
      plusAncienneLe: texteOuNul(file['oldest_received_at']),
      depuisPlusDe24h: nombre(file['over_24h']),
    },
    recusParJour: jours.map((j) => {
      const o = objet(j);
      return {
        jour: texteOuNul(o['day']) ?? '',
        total: nombre(o['total']),
        essai: nombre(o['trial']),
      };
    }),
    decisions: {
      nombre: nombre(decisions['count']),
      delaiMoyenHeures: nombreOuNul(decisions['average_hours']),
    },
    enseigne: { avecPhoto: nombre(enseigne['with_photo']), total: nombre(enseigne['total']) },
    contacts: {
      confirmesTotal: nombre(contacts['confirmed_total']),
      confirmes7j: nombre(contacts['confirmed_7d']),
    },
    relais: {
      actifs: nombre(relais['active']),
      enAttente: nombre(relais['pending']),
      suspendus: nombre(relais['suspended']),
      ontEnvoye7j: nombre(relais['sent_this_week']),
    },
  };
}

/**
 * Les zones ouvertes aux relais, sans compter deux fois ce qu'une zone ouverte contient : une zone ouverte sous une autre
 * zone ouverte (Bacongo sous Brazzaville) est déjà dans les cumuls de sa parente.
 */
export function zonesOuvertesRacines<T extends { chemin: string; ouverte: boolean }>(
  zones: readonly T[],
): T[] {
  const ouvertes = zones.filter((z) => z.ouverte);
  return ouvertes.filter(
    (z) => !ouvertes.some((autre) => autre !== z && z.chemin.startsWith(`${autre.chemin}.`)),
  );
}

/**
 * Une file de « Ce qui t'attend » : combien attendent (nul tant que ça ne se lit pas), si la lecture a échoué, si l'une
 * attend depuis trop longtemps.
 */
export interface FileDAttente {
  nombre: number | null;
  panne?: boolean;
  attention?: boolean;
  /** Une file sans repère (écoles à reprendre, signaux) : cachée tant qu'elle n'attend rien, mais comptée pour « à jour ». */
  sansRepere?: boolean;
}

/**
 * Ranger « Ce qui t'attend » (ticket 292) : les exceptions d'abord. Une file où un geste attend (ou qui ne se lit pas)
 * monte, celles qui ont dépassé un délai en tête, puis dans l'ordre reçu ; les files vides deviennent des repères, dans
 * l'ordre reçu, sauf celles « sans repère », cachées quand rien n'attend. « À jour » seulement quand chaque file s'est
 * lue, les cachées comprises, et qu'aucune n'attend : jamais un zéro inventé ni une lecture en cours.
 */
export function rangerLesFiles<T extends FileDAttente>(
  files: readonly T[],
): { actives: T[]; reperes: T[]; aJour: boolean } {
  const active = (f: T) => f.panne === true || (f.nombre !== null && f.nombre > 0);
  const actives = files
    .filter(active)
    .map((f, i) => ({ f, i }))
    .sort((a, b) => Number(b.f.attention === true) - Number(a.f.attention === true) || a.i - b.i)
    .map(({ f }) => f);
  const reperes = files.filter((f) => !active(f) && f.sansRepere !== true);
  return {
    actives,
    reperes,
    aJour: actives.length === 0 && files.every((f) => f.nombre !== null),
  };
}
