/**
 * La base du téléphone (IndexedDB, par Dexie). Chaque étape d'une fiche y est
 * écrite aussitôt : si Chrome ferme l'onglet pendant la photo, la fiche est là au retour.
 */
import type { EcoleAVoir } from '@/domain/pres-de-vous';
import Dexie, { liveQuery, type EntityTable } from 'dexie';
import { useEffect, useState } from 'react';
import { limiterLeTemps } from '@/domain/delai';
import { lireLesOctets } from '@/domain/octets-photo';
import type { FicheLocale, PhotoLocale } from '@/domain/fiche';
import type { ResultatsTests } from '@/domain/premiers-pas';
import type { Valeur } from '@/domain/listes';
import type {
  EcoleACompleter,
  EcoleDuPays,
  EcoleProche,
  ErreurAEnvoyer,
  Lot,
  MaPaie,
  Profil,
  ReleveRecu,
} from '@/domain/types';

/** Un « Je n'ai pas pu » à envoyer : la mission, le motif, la précision, et quand le relais l'a dit. */
export interface MissionPasPu {
  missionId: string;
  motif: Valeur<'mission_blocker'>;
  note: string | null;
  le: string;
}

/** Ce que le téléphone garde du serveur, pour marcher hors ligne. */
export interface Memoire {
  profil: Profil;
  lot: Lot | null;
  /** Les zones ouvertes aux relais : ce que l'écran dit à un relais qui n'a pas de secteur. */
  zones: string[];
  ecoles: EcoleProche[];
  /** v2 (13/11) : toutes les écoles du pays, en léger, pour « Même nom, ailleurs » et « Un autre site de… ». */
  ecolesDuPays: EcoleDuPays[];
  /**
   * v2 (13/11) : les « Je n'ai pas pu » dits sur le téléphone, qui attendent le réseau. Une clé de la mémoire, pas une
   * table : la base du téléphone ne change pas de version.
   */
  missionsPasPu: MissionPasPu[];
  releves: ReleveRecu[];
  /** Les écoles confiées au relais, à situer et compléter sur place. */
  aCompleter: EcoleACompleter[];
  /** Des pages en ligne à compléter depuis la rue, si le relais passe devant. Rien ne lui est confié. */
  ecolesAVoir: EcoleAVoir[];
  /** La ville choisie pour cette liste, quand le relais ne donne pas sa position. */
  villeAVoir: string;
  /** Sa paie, telle que NTanova l'a lue la dernière fois : elle se lit aussi sans réseau. */
  paie: MaPaie;
  dernierEnvoi: string;
  /** Le jour où le relais a fini (ou passé) ses premiers pas (ticket #79) : la carte « Premiers pas » ne revient plus. */
  premiersPas: string;
  /** Lot H : les derniers résultats de « Tester mon téléphone », lus dans « Compte ». */
  testsDuTelephone: ResultatsTests;
  /** Une photo de test, le temps de vérifier qu'elle se relit : effacée aussitôt, jamais envoyée. */
  testPhoto: ArrayBuffer;
}

interface LigneMemoire {
  cle: string;
  valeur: unknown;
}

export const base = new Dexie('ntanova-relais') as Dexie & {
  fiches: EntityTable<FicheLocale, 'id'>;
  memoire: EntityTable<LigneMemoire, 'cle'>;
  erreurs: EntityTable<ErreurAEnvoyer, 'id'>;
};

base.version(1).stores({
  fiches: 'id, etat, creeeLe',
  memoire: 'cle',
  erreurs: 'id',
});
// Version 2 : les fiches se cherchent aussi par type (les contre-visites en cours).
base.version(2).stores({
  fiches: 'id, etat, creeeLe, type',
});
// Version 3 : jusqu'à quatre photos par fiche (l'enseigne et trois autres) et les formations lues sur l'enseigne.
// Une fiche d'avant, encore en attente, garde sa photo : elle devient la photo d'enseigne.
base
  .version(3)
  .stores({ fiches: 'id, etat, creeeLe, type' })
  .upgrade((tx) =>
    tx
      .table('fiches')
      .toCollection()
      .modify((fiche: Record<string, unknown>) => {
        if (!Array.isArray(fiche.photos)) {
          const ancienne = fiche.photo as Blob | null | undefined;
          fiche.photos = ancienne
            ? [
                {
                  id: crypto.randomUUID(),
                  role: 'signboard',
                  blob: ancienne,
                  mime: ancienne.type === 'image/webp' ? 'image/webp' : 'image/jpeg',
                  octets: ancienne.size,
                  largeur: 0,
                  hauteur: 0,
                  prisLe: (fiche.prisLe as string | null) ?? (fiche.creeeLe as string),
                  envoyee: false,
                },
              ]
            : [];
        }
        delete fiche.photo;
        fiche.programmesVus ??= '';
        fiche.programmesEnPhoto ??= false;
      }),
  );

// Lors du passage à la version 4, le dernier profil en mémoire ne prouve pas l'auteur d'une ancienne fiche.
// Conserver les lignes sans auteur et supprimer seulement le repère remplacé par la recherche par compte.
base
  .version(4)
  .stores({ fiches: 'id, etat, creeeLe, type' })
  .upgrade(async (tx) => {
    await tx.table('memoire').delete('brouillon');
  });

// Version 5 : une photo se garde en octets, jamais en `Blob` (voir `fichierDeLaPhoto`). Le nouveau numéro ferme les
// onglets restés sur l'ancienne application, qui ne sauraient pas lire ces fiches. La conversion se fait à chaque
// ouverture, avant toute autre lecture : une photo que Safari refuse aujourd'hui se relit souvent à la suivante.
base.version(5).stores({ fiches: 'id, etat, creeeLe, type' });
base.on('ready', (ouverte) => convertirLesPhotos(ouverte as typeof base), true);

/** Remplace les anciens `Blob` par leurs octets. Ce qui ne se lit pas reste tel quel ; ne lève jamais. */
async function convertirLesPhotos(ouverte: typeof base): Promise<void> {
  try {
    const anciennes = await ouverte.fiches
      .filter((f) => (f.photos ?? []).some((p) => p.blob))
      .toArray();
    for (const fiche of anciennes) {
      const lues = new Map<string, ArrayBuffer>();
      for (const p of fiche.photos) {
        const octets = p.blob && (await limiterLeTemps(lireLesOctets(p.blob), 3000, null));
        if (octets) lues.set(p.id, octets);
      }
      if (lues.size === 0) continue;
      const photos: PhotoLocale[] = fiche.photos.map(({ blob, ...p }) => ({
        ...p,
        contenu: lues.get(p.id) ?? p.contenu ?? null,
        ...(blob && !lues.has(p.id) ? { blob } : {}),
      }));
      // Refusée par le téléphone lui-même, faute de savoir la relire : elle se relit, elle repart.
      const repart = fiche.rejet?.code === 'photo_illisible' && photos.every((p) => !p.blob);
      await ouverte.fiches
        .update(fiche.id, { photos, ...(repart ? { etat: 'a_envoyer', rejet: null } : {}) })
        .catch(() => undefined);
    }
  } catch {
    // La base s'ouvre quand même : les fiches restent comme elles étaient.
  }
}

// Le préfixe reste propre à cet onglet. Une réponse arrivée tard ne peut donc pas
// remplacer la lecture faite par un collègue dans un autre onglet.
let titulaire: string | null | undefined;
export function isolerMemoire(id: string | null) {
  titulaire = id;
}
function adresse(cle: keyof Memoire) {
  return titulaire === undefined ? cle : String(titulaire) + ':' + cle;
}
export async function lireMemoire<K extends keyof Memoire>(
  cle: K,
): Promise<Memoire[K] | undefined> {
  if (titulaire === null) return undefined;
  const ligne = await base.memoire.get(adresse(cle));
  return ligne?.valeur as Memoire[K] | undefined;
}

export async function garder<K extends keyof Memoire>(cle: K, valeur: Memoire[K]): Promise<void> {
  if (titulaire === null) return;
  await base.memoire.put({ cle: adresse(cle), valeur });
}

export async function oublier(cle: keyof Memoire): Promise<void> {
  if (titulaire !== null) await base.memoire.delete(adresse(cle));
}

/**
 * Le compte connecté, tel que le téléphone l'a gardé (il sert aussi hors ligne), ou null avant la première lecture.
 */
export async function compteConnecte(): Promise<string | null> {
  return (await lireMemoire('profil'))?.id ?? null;
}

/**
 * Au changement de compte : ce que le téléphone gardait du serveur pour l'ancien (son lot, ses fiches reçues, sa paie)
 * ne sert pas au nouveau. Les fiches NON envoyées de l'ancien restent : elles sont à lui, et ne partent jamais sous le
 * nom du nouveau (voir `appartientAuCompte`).
 */
export async function oublierLeCompteDAvant(): Promise<void> {
  if (titulaire === undefined) await base.memoire.clear();
}

/** Une requête sur la base du téléphone, relancée à chaque changement. */
export function useRequete<T>(
  requete: () => Promise<T>,
  dependances: unknown[] = [],
): T | undefined {
  const [valeur, setValeur] = useState<T>();
  useEffect(() => {
    const abonnement = liveQuery(requete).subscribe({ next: setValeur });
    return () => abonnement.unsubscribe();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, dependances);
  return valeur;
}
