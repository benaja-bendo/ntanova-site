import { useParams } from 'react-router';
import { Aide } from '@/features/aide/Aide';

/** L'aide s'ouvre sur un sujet : `#/aide/regles`, `#/aide/paie`, sinon « Comment entrer ». */
export function AideRoute() {
  const { sujet } = useParams();
  return <Aide sujet={sujet === 'regles' || sujet === 'paie' ? sujet : 'entrer'} />;
}
