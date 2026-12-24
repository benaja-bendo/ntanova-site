/** Les pièces communes aux étapes d'une fiche : le pied fixe, « Suivant » et « Abandonner ». */
import { type FicheLocale } from '@/domain/fiche';
import { appartientAuCompte } from '@/domain/compte';
import { base, compteConnecte } from '@/db/base-locale';
import { aller } from '@/lib/navigation';
import { useEcriture } from '@/stores/ecriture';
import { Button } from '@/components/ui/button';
import { PiedFixe } from '@/components/relais/cadre';
import { Confirmer } from '@/components/relais/etats';

export function PiedEtape({ children }: { children: React.ReactNode }) {
  return <PiedFixe>{children}</PiedFixe>;
}

/**
 * Abandonner la fiche en cours, à chaque étape : elle est effacée du téléphone. Une fiche rouverte pour être
 * modifiée l'est aussi (elle n'a pas encore été reçue par NTanova) ; l'école confiée au relais, elle, revient
 * dans les missions.
 */
export function BoutonAbandonner({ fiche }: { fiche: FicheLocale }) {
  const abandonner = async () => {
    await base.transaction('rw', base.fiches, base.memoire, async () => {
      const actuelle = await base.fiches.get(fiche.id);
      if (actuelle?.etat === 'brouillon' && appartientAuCompte(actuelle, await compteConnecte()))
        await base.fiches.delete(fiche.id);
    });
    useEcriture.setState({ refusee: null });
    aller('missions', true);
  };
  return (
    <Confirmer
      libelle="Abandonner cette fiche"
      titre="Abandonner cette fiche ?"
      description="Ce qui a été saisi sera effacé du téléphone. Cette action est définitive."
      confirmer="Oui, abandonner la fiche"
      enCours="Suppression…"
      surConfirmer={abandonner}
    />
  );
}

export function BoutonSuivant({
  surClic,
  occupe = false,
}: {
  surClic: () => void;
  occupe?: boolean;
}) {
  return (
    <Button
      size="xl"
      className="w-full"
      onClick={surClic}
      disabled={occupe}
      aria-busy={occupe || undefined}
    >
      Suivant
    </Button>
  );
}

// 1/3 : photo et position ------------------------------------------------------
