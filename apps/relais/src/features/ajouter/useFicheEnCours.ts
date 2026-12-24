/** La fiche en cours de saisie : créée au besoin, puis gardée dans le téléphone à chaque changement. */
import { useEffect, useRef, useState } from 'react';
import { nouvelleFiche, type FicheLocale } from '@/domain/fiche';
import { brouillonDuCompte } from '@/services/actions-fiches';
import { appartientAuCompte } from '@/domain/compte';
import { compteConnecte, lireMemoire } from '@/db/base-locale';
import { type Modifier } from '@/features/ajouter/fiche-en-cours';
import { ecrire, useEcriture } from '@/stores/ecriture';

/** Crée la fiche en cours si besoin, puis la garde dans le téléphone à chaque changement. */
export function useFicheEnCours(): [FicheLocale | null, Modifier] {
  const [fiche, setFiche] = useState<FicheLocale | null>(null);
  // La fiche à jour, même entre deux affichages : un changement s'écrit tout de suite, avant de quitter l'étape.
  const courante = useRef<FicheLocale | null>(null);
  useEffect(() => {
    let actif = true;
    void (async () => {
      // Le brouillon de ce compte : jamais celui d'un autre relais qui s'est servi du téléphone.
      // Une fiche que le téléphone a refusé de garder ne vit que dans la page : c'est elle, la plus à jour.
      const refusee = useEcriture.getState().refusee?.fiche;
      let enCours =
        refusee && appartientAuCompte(refusee, await compteConnecte())
          ? refusee
          : await brouillonDuCompte();
      if (!enCours) {
        const profil = await lireMemoire('profil');
        if (!profil?.id || profil.statut !== 'actif') return;
        enCours = {
          ...nouvelleFiche(crypto.randomUUID(), new Date().toISOString(), profil?.lotId ?? null),
          compteId: profil.id,
        };
        await ecrire(enCours);
      }
      if (!actif) return;
      courante.current = enCours;
      setFiche(enCours);
    })();
    return () => {
      actif = false;
    };
  }, []);

  const modifier: Modifier = (champs) => {
    const avant = courante.current;
    if (!avant) return;
    const apres = { ...avant, ...(typeof champs === 'function' ? champs(avant) : champs) };
    courante.current = apres;
    setFiche(apres);
    void ecrire(apres);
  };
  return [fiche, modifier];
}
