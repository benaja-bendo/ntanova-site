/**
 * Ce que le Worker de la publication ciblée (ticket 311, essai) reçoit de Cloudflare : le strict nécessaire, sans ajouter
 * les types d'un fournisseur au dépôt.
 */
export interface Liaison {
  fetch(entree: string | Request, init?: RequestInit): Promise<Response>;
}

export interface EspaceDuRegistre {
  idFromName(nom: string): unknown;
  get(id: unknown): Liaison;
}

export interface EnvPublication {
  ASSETS: Liaison;
  REGISTRE: EspaceDuRegistre;
  /** Sans secret, les adresses d'administration n'existent pas. */
  PUBLICATION_SECRET?: string;
  /** `base` (défaut) : la base confirme le droit de servir à chaque visite. `registre` : le registre seul. */
  PUBLICATION_DROITS?: string;
  /**
   * Ce que le Worker calcule à la visite (ticket 316) : `aucun` (tous les fichiers construits, le retour arrière), `fiches`
   * (défaut, aussi pour une valeur absente ou inconnue : les pages d'école, leurs ressources, leurs images et leurs anciennes
   * adresses ; le reste reste construit) ou `tout` (en plus, l'accueil, les villes, la liste, les lieux, la recherche, la carte, le
   * plan du site et `llms.txt`).
   */
  PUBLICATION_PERIMETRE?: string;
  /** Les délais de reprise en secondes, séparés par des virgules. */
  PUBLICATION_DELAIS?: string;
  /** Le jeton du relevé des intentions (celui réglé dans la base). Sans lui, rien n'est relevé : publication fermée. */
  PUBLICATION_RELEVE_JETON?: string;
  /** L'intervalle du relevé en secondes (15 par défaut). */
  PUBLICATION_RELEVE_S?: string;
  /** Les appels sortants qu'une alarme du registre peut faire (45 par défaut, sous les 50 du forfait gratuit ; `budget.ts`). */
  PUBLICATION_APPELS_ALARME?: string;
  /** `oui` : toute réponse porte `X-Robots-Tag: noindex` et `/robots.txt` interdit tout (le Worker d'essai, hors moteurs de recherche). */
  PUBLICATION_SANS_MOTEURS?: string;
  /** `oui` seulement pour l'exercice local : ouvre la panne d'écriture simulée. */
  PUBLICATION_ESSAI?: string;
}

interface Curseur {
  toArray(): unknown[];
  readonly rowsRead: number;
  readonly rowsWritten: number;
}

/** L'état d'un objet durable à stockage SQLite. */
export interface EtatObjet {
  storage: {
    sql: { exec(requete: string, ...valeurs: unknown[]): Curseur };
    transactionSync<T>(travail: () => T): T;
    setAlarm(quand: number): Promise<void>;
    getAlarm(): Promise<number | null>;
    deleteAlarm(): Promise<void>;
  };
  blockConcurrencyWhile<T>(travail: () => Promise<T>): Promise<T>;
  waitUntil(promesse: Promise<unknown>): void;
}

export type Perimetre = 'aucun' | 'fiches' | 'tout';

/** Le périmètre réglé ; toute valeur absente ou inconnue vaut le plus étroit qui publie : `fiches`. */
export function perimetreDe(env: Pick<EnvPublication, 'PUBLICATION_PERIMETRE'>): Perimetre {
  const v = env.PUBLICATION_PERIMETRE;
  return v === 'aucun' || v === 'tout' ? v : 'fiches';
}

/** Les lectures de la base faites pendant une visite. */
export const DELAI_DE_LA_VISITE_MS = 3000;

/** L'adresse publique servie : celle des requêtes que le Worker se fait à lui-même (rendu, fichiers construits). */
export const ORIGINE_INTERNE = 'https://ntanova.com';
