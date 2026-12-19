import type { Api } from '@/api';
import type { BilanEnvoi } from '@/domain/envoi';
import { useSession } from '@/stores/session';
import { useSynchro, type EtatEnvoi } from '@/stores/synchro';

export interface Relais {
  api: Api;
  envoi: EtatEnvoi;
  bilan: BilanEnvoi | null;
  synchroniser: () => void;
  surConnexion: () => void;
  surDeconnexion: () => void;
}

/** Ce dont un écran du relais a besoin : l'API, l'état de l'envoi et les gestes qui le font avancer. */
export function useRelais(): Relais {
  const api = useSession((s) => s.api);
  const surConnexion = useSession((s) => s.surConnexion);
  const surDeconnexion = useSession((s) => s.surDeconnexion);
  const envoi = useSynchro((s) => s.envoi);
  const bilan = useSynchro((s) => s.bilan);
  const synchroniser = useSynchro((s) => s.synchroniser);
  if (!api) throw new Error('API non chargée : useRelais ne s’utilise que sous <Garde>.');
  return { api, envoi, bilan, synchroniser, surConnexion, surDeconnexion };
}
