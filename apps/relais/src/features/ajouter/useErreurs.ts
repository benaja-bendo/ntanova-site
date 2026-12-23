/** Les messages d'une étape : montrés quand « Suivant » est refusé, relus à chaque changement. */
import { useEffect, useState } from 'react';
import { erreursRestantes, type Erreurs } from '@/domain/fiche';

export function useErreurs(actuelles: Erreurs) {
  const [montrees, setMontrees] = useState<Erreurs>({});
  const [refus, setRefus] = useState(0);

  // Après un refus, l'écran va au premier champ à corriger, dans l'ordre où le relais les voit.
  useEffect(() => {
    if (refus === 0) return;
    const premier = document.querySelector<HTMLElement>(
      'main [aria-invalid="true"], main [data-erreur]',
    );
    premier?.scrollIntoView({ block: 'center' });
    if (premier?.matches('input, textarea, select')) premier.focus({ preventScroll: true });
  }, [refus]);

  const valider = (): boolean => {
    setMontrees(actuelles);
    if (Object.keys(actuelles).length === 0) return true;
    setRefus((n) => n + 1);
    return false;
  };
  const oublier = (champ: string) => setMontrees((avant) => ({ ...avant, [champ]: undefined }));

  return { erreurs: erreursRestantes(montrees, actuelles), valider, oublier };
}
