/** « Ajouter une école » : trois étapes (photo et lieu, l'établissement, la rencontre) puis le bonus. */
import { Bonus } from '@/features/ajouter/Bonus';
import { Etape1 } from '@/features/ajouter/Etape1';
import { Etape2 } from '@/features/ajouter/Etape2';
import { Etape3 } from '@/features/ajouter/Etape3';
import { FicheNonGardee } from '@/features/ajouter/FicheNonGardee';
import { useFicheEnCours } from '@/features/ajouter/useFicheEnCours';

const ECRANS = { 1: Etape1, 2: Etape2, 3: Etape3, 4: Bonus } as const;

export function Ajouter({ etape }: { etape: 1 | 2 | 3 | 4 }) {
  const [fiche, modifier] = useFicheEnCours();
  if (!fiche) return <div className="ecran" aria-busy="true" />;
  const Ecran = ECRANS[etape];
  return (
    <>
      <Ecran fiche={fiche} modifier={modifier} />
      <FicheNonGardee fiche={fiche} />
    </>
  );
}
