/**
 * Ce que le téléphone a refusé d'écrire. Une fiche se garde à chaque changement : quand la place manque, l'écriture échoue
 * et la saisie ne vit plus que dans la page. Elle reste ici, d'une étape à l'autre, et l'écran le dit (`FicheNonGardee`).
 */
import { create } from 'zustand';
import { base } from '@/db/base-locale';
import { journaliser } from '@/db/journal';
import type { FicheLocale } from '@/domain/fiche';

interface EtatEcriture {
  /** La fiche telle que la page la montre, et le geste à refaire ; `null` quand tout est gardé. */
  refusee: { fiche: FicheLocale; reessayer: () => Promise<void> } | null;
}

export const useEcriture = create<EtatEcriture>()(() => ({ refusee: null }));

/** Garde la fiche dans le téléphone, ou fait le geste donné. Refusé : rien n'est perdu, « Réessayer » le refait. */
export async function ecrire(
  fiche: FicheLocale,
  geste: () => Promise<unknown> = () => base.fiches.put(fiche),
): Promise<void> {
  try {
    await geste();
    useEcriture.setState({ refusee: null });
  } catch (e) {
    if (!useEcriture.getState().refusee) void journaliser('ajouter', 'ecriture_refusee', e);
    useEcriture.setState({ refusee: { fiche, reessayer: () => ecrire(fiche, geste) } });
  }
}
