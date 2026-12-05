/**
 * « Quitter cette école » (lot B des retours du 03/12) : dans « Mon école → Mes accès » et dans « Mon compte ». La confirmation
 * nomme l'établissement et liste les accès qui partent ensemble (décision du fondateur : tous les accès de la personne pour
 * l'établissement, un accès suspendu compris). La base retire, journalise et rejoue sans doublon (`leave_school`) : un double
 * appui ou une réponse perdue ne quitte qu'une fois. Les corrections déjà envoyées restent relues par NTanova.
 */
import { useId, useState } from 'react';
import {
  ErreurDepart,
  libelleRoleEcole,
  siteEnMots,
  type DepartEcole,
  type EcoleDesMandats,
  type PortEspaceEcole,
} from '../../modele/espace-ecole';
import { ErreurReseau } from '../../modele/ports';
import { v2 } from '@/ui/v2/classes';
import { cn } from '@/lib/utils';

export function QuitterEcole({
  port,
  ecole,
  bloque,
  surParti,
  surPlusDAcces,
}: {
  port: PortEspaceEcole;
  ecole: EcoleDesMandats;
  bloque: boolean;
  surParti: (depart: DepartEcole) => void;
  /** Le compte n'avait déjà plus d'accès à cette école (retiré entre-temps) : l'écran relit. */
  surPlusDAcces: () => void;
}) {
  const [etat, setEtat] = useState<'repos' | 'confirmer' | 'en_cours'>('repos');
  const [erreur, setErreur] = useState<string | null>(null);
  const titre = useId();

  const quitter = async () => {
    const moi = port.compte();
    setEtat('en_cours');
    setErreur(null);
    try {
      const depart = await port.quitterEcole(ecole.etablissementId);
      if (port.compte() !== moi) return;
      setEtat('repos');
      surParti(depart);
    } catch (e) {
      if (port.compte() !== moi) return;
      if (e instanceof ErreurDepart) {
        setEtat('repos');
        setErreur('Vous n’avez déjà plus d’accès à cette école.');
        surPlusDAcces();
        return;
      }
      setEtat('confirmer');
      setErreur(
        e instanceof ErreurReseau || !navigator.onLine
          ? 'Pas de réseau : la réponse n’est pas arrivée. Réessayez : un départ déjà reçu ne compte qu’une fois.'
          : 'Le serveur n’a pas répondu : réessayez. Un départ déjà reçu ne compte qu’une fois.',
      );
    }
  };

  if (etat === 'repos')
    return (
      <div className="flex flex-col gap-2">
        {erreur && (
          <p className={v2.erreur} role="alert">
            {erreur}
          </p>
        )}
        <button
          type="button"
          className={cn(v2.lienDanger, 'w-fit')}
          disabled={bloque}
          aria-label={`Quitter cette école : ${ecole.etablissement}`}
          onClick={() => {
            setErreur(null);
            setEtat('confirmer');
          }}
        >
          Quitter cette école
        </button>
      </div>
    );

  return (
    <div
      role="group"
      aria-labelledby={titre}
      className="flex flex-col gap-3 rounded-xl border-2 border-destructive bg-card p-4"
    >
      <p id={titre} className="m-0 font-serif text-lg font-bold [overflow-wrap:anywhere]">
        Quitter {ecole.etablissement} ?
      </p>
      <p className="m-0">
        Vous perdrez vos accès à <b className="[overflow-wrap:anywhere]">{ecole.etablissement}</b>.
        Votre compte NTanova et vos autres écoles restent disponibles.
      </p>
      <ul
        className="m-0 flex list-disc flex-col gap-1 pl-5 text-sm"
        aria-label="Accès qui seront retirés"
      >
        {ecole.mandats.map((m) => (
          <li key={m.id} className="[overflow-wrap:anywhere]">
            {m.siteId ? siteEnMots(m.site) : 'Tout l’établissement'} · {libelleRoleEcole[m.role]}
            {m.statut === 'suspendu' && ' · suspendu par NTanova'}
          </li>
        ))}
      </ul>
      <p className="m-0 text-sm text-muted-foreground">
        Les corrections déjà envoyées restent relues par NTanova. Pour revenir, il faudra une
        nouvelle invitation.
      </p>
      {erreur && (
        <p className={v2.erreur} role="alert">
          {erreur}
        </p>
      )}
      <div className="flex flex-wrap gap-2">
        <button
          type="button"
          className={v2.boutonSecondaire}
          disabled={etat === 'en_cours'}
          onClick={() => {
            setErreur(null);
            setEtat('repos');
          }}
        >
          Garder mon accès
        </button>
        <button
          type="button"
          className={v2.boutonRefus}
          aria-busy={etat === 'en_cours' || undefined}
          disabled={bloque || etat === 'en_cours'}
          onClick={() => void quitter()}
        >
          {etat === 'en_cours' ? 'Départ…' : 'Quitter cette école'}
        </button>
      </div>
    </div>
  );
}
