/**
 * « Invitations reçues » (retours d'essai du 02/12, session 3) : les invitations en attente à l'adresse confirmée du compte
 * connecté, lues par la base (`my_school_invitations`). Avant « Accepter », la personne voit l'établissement, le site et le
 * rôle ; accepter ouvre le mandat une seule fois (la base rejoue un double appui). Partagé par « Mon compte » et « Mon école ».
 *
 * Une tierce personne n'en voit aucune : la liste ne dépend que de l'adresse que Google a confirmée.
 */
import { useState } from 'react';
import {
  ErreurInvitation,
  libelleRoleEcole,
  type InvitationRecue,
  type MandatAccepte,
  type PortEspaceEcole,
  type RefusInvitation,
} from '../../modele/espace-ecole';
import { ErreurReseau } from '../../modele/ports';
import { dateLongue } from '../../modele/pointe-noire';
import { v2 } from '@/ui/v2/classes';
import { cn } from '@/lib/utils';

/** Pourquoi une invitation n'ouvre rien, en mots ; la base n'en dit pas plus, pour ne rien apprendre à un lien transféré. */
export const phraseRefus: Record<RefusInvitation, string> = {
  inconnue:
    'Cette invitation n’existe pas pour ce compte. Vérifiez que le lien a été ouvert en entier, ou demandez une nouvelle invitation à NTanova.',
  close:
    'Cette invitation n’est plus valable : elle a expiré ou elle a été annulée. Demandez-en une nouvelle à NTanova.',
  autre_compte:
    'Cette invitation ne correspond pas à ce compte : elle a déjà servi, ou elle a été envoyée à une autre adresse. Connectez-vous avec l’adresse qui l’a reçue, ou demandez une nouvelle invitation à NTanova.',
  suspendu: 'Cet accès existe déjà et NTanova l’a suspendu. Écrivez à NTanova pour en savoir plus.',
};

/** Ce qui sera ouvert : l'établissement, le site, le rôle. Le même bloc pour la liste et pour un lien à jeton. */
export function PerimetreInvitation({
  etablissement,
  site,
  role,
  expireLe,
}: Pick<InvitationRecue, 'etablissement' | 'site' | 'role' | 'expireLe'>) {
  return (
    <dl className="m-0 grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-sm [&_dd]:m-0 [&_dt]:text-muted-foreground">
      <dt>Établissement</dt>
      <dd className="font-bold [overflow-wrap:anywhere]">{etablissement}</dd>
      <dt>Site</dt>
      <dd className="[overflow-wrap:anywhere]">{site ?? 'Tout l’établissement'}</dd>
      <dt>Rôle</dt>
      <dd>{libelleRoleEcole[role]}</dd>
      <dt>À accepter avant le</dt>
      <dd>{dateLongue(expireLe)}</dd>
    </dl>
  );
}

export function InvitationsRecues({
  port,
  invitations,
  bloque,
  surAcceptee,
}: {
  port: PortEspaceEcole;
  invitations: readonly InvitationRecue[];
  bloque: boolean;
  surAcceptee: (mandat: MandatAccepte, invitation: InvitationRecue) => void;
}) {
  if (invitations.length === 0) return null;
  return (
    <section
      className="flex flex-col gap-3 rounded-xl border-2 border-primary bg-card p-4"
      aria-labelledby="invitations-recues"
    >
      <h2 id="invitations-recues" className="m-0 font-serif text-xl font-bold">
        Invitations reçues
      </h2>
      <p className="text-sm">
        NTanova a vérifié votre désignation auprès de l’établissement. Vérifiez ce qui sera ouvert,
        puis acceptez.
      </p>
      <ul className="m-0 flex list-none flex-col gap-3 p-0">
        {invitations.map((i) => (
          <li key={i.id}>
            <UneInvitation
              port={port}
              invitation={i}
              bloque={bloque}
              surAcceptee={(m) => surAcceptee(m, i)}
            />
          </li>
        ))}
      </ul>
    </section>
  );
}

function UneInvitation({
  port,
  invitation,
  bloque,
  surAcceptee,
}: {
  port: PortEspaceEcole;
  invitation: InvitationRecue;
  bloque: boolean;
  surAcceptee: (mandat: MandatAccepte) => void;
}) {
  const [enCours, setEnCours] = useState(false);
  const [refus, setRefus] = useState<string | null>(null);
  return (
    <div
      role="group"
      className="flex flex-col gap-3 rounded-lg border border-border p-3"
      aria-label={`Invitation : ${invitation.etablissement}`}
    >
      <PerimetreInvitation {...invitation} />
      {refus && (
        <p className={v2.erreur} role="alert">
          {refus}
        </p>
      )}
      <button
        type="button"
        className={cn(v2.bouton, 'w-full')}
        aria-busy={enCours || undefined}
        disabled={bloque || enCours}
        onClick={async () => {
          setEnCours(true);
          setRefus(null);
          try {
            surAcceptee(await port.accepterMonInvitation(invitation.id));
          } catch (e) {
            setRefus(
              e instanceof ErreurInvitation
                ? phraseRefus[e.refus]
                : e instanceof ErreurReseau || !navigator.onLine
                  ? 'Pas de réseau : l’invitation n’est pas encore acceptée. Réessayez.'
                  : 'Le serveur n’a pas répondu : l’invitation n’est pas encore acceptée. Réessayez.',
            );
          } finally {
            setEnCours(false);
          }
        }}
      >
        {enCours ? 'Acceptation…' : 'Accepter'}
      </button>
    </div>
  );
}
