/** Le téléphone a refusé d'écrire : la saisie n'est plus que dans la page. L'avis reste jusqu'à ce qu'elle soit gardée. */
import { useState } from 'react';
import { Bande } from '@/components/relais/etats';
import { Button } from '@/components/ui/button';
import { IconeAlerte } from '@/components/ui/icones';
import type { FicheLocale } from '@/domain/fiche';
import { useEcriture } from '@/stores/ecriture';

export function FicheNonGardee({ fiche }: { fiche: FicheLocale }) {
  const refusee = useEcriture((e) => e.refusee);
  const [encore, setEncore] = useState(false);
  if (refusee?.fiche.id !== fiche.id) return null;
  return (
    <div className="fixed inset-x-0 bottom-[76px] z-30 mx-auto max-w-[40rem] px-4">
      <Bande
        ton="danger"
        role="alert"
        icone={<IconeAlerte />}
        className="shadow-lg"
        action={
          <Button
            variant="outline"
            size="lg"
            onClick={() => void refusee.reessayer().finally(() => setEncore(true))}
          >
            Réessayer
          </Button>
        }
      >
        <p>
          <b>Cette fiche n’est pas gardée.</b>{' '}
          {encore ? 'Il manque encore de la place.' : 'Votre téléphone n’a plus de place.'} Ne
          fermez pas cette page, effacez des photos ou des vidéos, puis touchez
          «&nbsp;Réessayer&nbsp;».
        </p>
      </Bande>
    </div>
  );
}
