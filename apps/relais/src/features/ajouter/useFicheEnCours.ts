/** La fiche en cours de saisie : créée au besoin, puis gardée dans le téléphone à chaque changement. */
import { useEffect, useState } from 'react';
import { nouvelleFiche, type FicheLocale } from '@/domain/fiche';
import { brouillonDuCompte } from '@/services/actions-fiches';
import { base, lireMemoire } from '@/db/base-locale';
import { type Modifier } from '@/features/ajouter/fiche-en-cours';

/** Crée la fiche en cours si besoin, puis la garde dans le téléphone à chaque changement. */
export function useFicheEnCours(): [FicheLocale | null, Modifier] {
  const [fiche, setFiche] = useState<FicheLocale | null>(null);
  useEffect(() => {
    let actif = true;
    void (async () => {
      // Le brouillon de ce compte : jamais celui d'un autre relais qui s'est servi du téléphone.
      let enCours = await brouillonDuCompte();
      if (!enCours) {
        const profil = await lireMemoire('profil');
        if (!profil?.id || profil.statut !== 'actif') return;
        enCours = {
          ...nouvelleFiche(crypto.randomUUID(), new Date().toISOString(), profil?.lotId ?? null),
          compteId: profil.id,
        };
        await base.fiches.put(enCours);
      }
      if (actif) setFiche(enCours);
    })();
    return () => {
      actif = false;
    };
  }, []);

  const modifier: Modifier = (champs) => {
    setFiche((avant) => {
      if (!avant) return avant;
      const apres = { ...avant, ...(typeof champs === 'function' ? champs(avant) : champs) };
      void base.fiches.put(apres);
      return apres;
    });
  };
  return [fiche, modifier];
}
