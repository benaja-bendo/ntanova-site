/**
 * Les photos de la fiche en cours : un aperçu par photo (les fichiers sont dans le téléphone, jamais envoyés pour s'afficher),
 * et la prise d'une photo (allégée à moins de 200 Ko, puis gardée dans le téléphone avec son rôle).
 */
import { useEffect, useMemo, useState } from 'react';
import {
  avecPhoto,
  fichierDeLaPhoto,
  photoEnseigne,
  type FicheLocale,
  type PhotoLocale,
} from '@/domain/fiche';
import { journaliser } from '@/db/journal';
import type { Modifier } from '@/features/ajouter/fiche-en-cours';
import { alleger, PhotoTropLourde } from '@/services/photo';

export function usePhotosDeLaFiche(fiche: FicheLocale, modifier: Modifier) {
  const [erreurPhoto, setErreurPhoto] = useState<string | null>(null);
  // Des photos en cours d'allègement : « Suivant » attend qu'elles soient gardées, sinon la fiche partirait sans elles.
  const [allegement, setAllegement] = useState(0);

  // Un aperçu par photo : les fichiers sont dans le téléphone (IndexedDB), jamais envoyés pour s'afficher.
  const apercus = useMemo(
    () =>
      Object.fromEntries(
        fiche.photos.flatMap((p) => {
          const fichier = fichierDeLaPhoto(p);
          return fichier ? [[p.id, URL.createObjectURL(fichier)] as const] : [];
        }),
      ),
    [fiche.photos],
  );
  useEffect(
    () => () => Object.values(apercus).forEach((url) => URL.revokeObjectURL(url)),
    [apercus],
  );
  /** Allège la photo (moins de 200 Ko), puis la garde dans le téléphone avec son rôle. */
  const prendrePhoto = async (fichier: File | undefined, role: PhotoLocale['role']) => {
    if (!fichier) return;
    setErreurPhoto(null);
    setAllegement((n) => n + 1);
    try {
      const a = await alleger(fichier);
      const photo: PhotoLocale = {
        id: crypto.randomUUID(),
        role,
        contenu: a.contenu,
        mime: a.mime,
        octets: a.octets,
        largeur: a.largeur,
        hauteur: a.hauteur,
        prisLe: new Date().toISOString(),
        envoyee: false,
        // Lot I : « On y voit » commence sur l'enseigne ; une photo reprise garde ce que le relais avait coché.
        ...(role === 'signboard' ? { onYVoit: ['signboard' as const] } : {}),
      };
      modifier((f) => {
        const avant = role === 'signboard' ? photoEnseigne(f)?.onYVoit : undefined;
        return { photos: avecPhoto(f, avant ? { ...photo, onYVoit: avant } : photo).photos };
      });
    } catch (e) {
      await journaliser(
        'ajouter-1',
        e instanceof PhotoTropLourde ? 'photo_trop_lourde' : 'photo_illisible',
        e,
      );
      setErreurPhoto('Cette photo ne peut pas être lue. Reprenez-la, ou choisissez-en une autre.');
    } finally {
      setAllegement((n) => n - 1);
    }
  };

  return { apercus, allegement, erreurPhoto, prendrePhoto };
}
