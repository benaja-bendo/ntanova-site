/**
 * Demander l'accès à tout l'établissement (ticket 291, planche `Cn-compte-demander-tel`). Seule l'administration ouvre un
 * accès, sur invitation nominative (`invite_school_member`) : la demande passe par Contact, sujet « école » (décision du
 * 02/12), sans formulaire ni motif nouveau. Le lien s'ouvre dans un nouvel onglet : la session de Mon école ne vit que
 * dans celui-ci.
 */
import { v2 } from '@/ui/v2/classes';
import { cn } from '@/lib/utils';

export function DemanderLAccesEtablissement({
  aide,
  etablissement,
}: {
  /** Contact (`AIDE_ESPACE_ECOLE`). */
  aide: string;
  /** Le nom de l'école, pour le lecteur d'écran quand plusieurs écoles portent ce lien. */
  etablissement?: string;
}) {
  return (
    <div className="flex flex-col gap-1" data-demander-acces-etablissement>
      <a className={cn(v2.lien, 'min-h-11 w-fit py-2')} href={aide} target="_blank" rel="noopener">
        Demander l’accès à tout l’établissement
        <span className="sr-only">
          {etablissement ? ` : ${etablissement}` : ''} (nouvel onglet)
        </span>
      </a>
      <p className="m-0 text-sm text-muted-foreground">
        Écrivez à NTanova par Contact. Avant d’ouvrir cet accès, NTanova vérifie votre demande
        auprès du responsable de l’établissement.
      </p>
    </div>
  );
}
