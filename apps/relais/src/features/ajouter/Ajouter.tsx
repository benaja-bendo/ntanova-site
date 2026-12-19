/** « Ajouter une école » : trois étapes (photo et lieu, l'établissement, la rencontre) puis le bonus. */
import { Bonus } from '@/features/ajouter/Bonus';
import { Etape1 } from '@/features/ajouter/Etape1';
import { Etape2 } from '@/features/ajouter/Etape2';
import { Etape3 } from '@/features/ajouter/Etape3';
import { useFicheEnCours } from '@/features/ajouter/useFicheEnCours';

export function Ajouter({ etape }: { etape: 1 | 2 | 3 | 4 }) {
  const [fiche, modifier] = useFicheEnCours();
  if (!fiche) return <div className="ecran" aria-busy="true" />;
  if (etape === 1) return <Etape1 fiche={fiche} modifier={modifier} />;
  if (etape === 2) return <Etape2 fiche={fiche} modifier={modifier} />;
  if (etape === 3) return <Etape3 fiche={fiche} modifier={modifier} />;
  return <Bonus fiche={fiche} modifier={modifier} />;
}
