/**
 * Le travail d'une alarme du registre (ticket 316, lot 3c) : le forfait gratuit de Cloudflare compte 50 sous-requêtes par invocation
 * (Workers, limites lues le 16/12/2026), et une alarme qui calcule plusieurs pages, relève la file et clôt ses accusés en faisait
 * plus de 80. Une alarme compte donc ses appels sortants (base, stockage) et n'entreprend rien qui dépasserait son budget ; ce qui
 * reste attend l'alarme suivante, qui part aussitôt. Ne compte pas la liaison des fichiers construits (autre limite, 1 000).
 */
import type { EnvPublication } from './environnement';

/** Sous les 50 du forfait gratuit, avec la marge d'un appel que le décompte ne voit pas (redirection, nouvel essai du client). */
export const APPELS_PAR_ALARME = 45;
/** Ce qu'une page recalculée coûte au plus, d'après les mesures de la clôture 3b (20 à 28 appels) : une tâche ne démarre que s'il reste ce budget. */
export const COUT_D_UNE_TACHE = 30;
/** Ce qu'un rétablissement coûte avant ses tâches : la recherche des écoles proches (3 à 6 appels). */
export const COUT_D_UN_RETABLISSEMENT = 8;

export class BudgetDAppels {
  appels = 0;
  taches = 0;
  intentions = 0;
  accuses = 0;
  constructor(readonly limite: number) {}
  get restant(): number {
    return Math.max(0, this.limite - this.appels);
  }
  /** Rien n'a encore été entrepris : la première tâche part toujours, quel que soit son coût estimé. */
  get neuf(): boolean {
    return this.appels === 0 && this.taches === 0;
  }
}

/** Le budget réglé (`PUBLICATION_APPELS_ALARME`) ; une valeur absente, non entière ou sous 10 vaut celui du forfait gratuit. */
export function limiteDAppels(env: Pick<EnvPublication, 'PUBLICATION_APPELS_ALARME'>): number {
  const v = Number(env.PUBLICATION_APPELS_ALARME);
  return Number.isInteger(v) && v >= 10 ? v : APPELS_PAR_ALARME;
}

/**
 * Compte chaque `fetch` sortant pendant `travail`. Le registre n'a qu'une alarme à la fois ; une visite qui arrive entre deux
 * attentes peut compter aussi : l'erreur ne va que dans le sens prudent (l'alarme fait moins, jamais plus).
 */
export async function compterLesAppels<T>(
  budget: BudgetDAppels,
  travail: () => Promise<T>,
): Promise<T> {
  const g = globalThis as { fetch: typeof fetch };
  const brut = g.fetch;
  g.fetch = ((...a: Parameters<typeof fetch>) => {
    budget.appels += 1;
    return brut(...a);
  }) as typeof fetch;
  try {
    return await travail();
  } finally {
    g.fetch = brut;
  }
}
