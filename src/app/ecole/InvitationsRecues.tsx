/**
 * « Invitations reçues » (retours d'essai du 02/12, session 3) : les invitations en attente à l'adresse confirmée du compte
 * connecté, lues par la base (`my_school_invitations`). Avant « Accepter », la personne voit l'établissement, le site et le
 * rôle ; accepter ouvre le mandat une seule fois (la base rejoue un double appui). Partagé par « Mon compte » et « Mon école ».
 *
 * Lot B (03/12) : la même invitation propose « Accepter » et « Refuser ». Refuser se confirme, sans justification ; la base
 * clôt l'invitation (rejouable : un double appui ou une réponse perdue ne refuse qu'une fois). Sans réponse, la personne
 * reste libre d'y revenir jusqu'à la date limite.
 *
 * Une tierce personne n'en voit aucune : la liste ne dépend que de l'adresse que Google a confirmée.
 */
import { useId, useState } from 'react';
import {
  ErreurInvitation,
  libelleRoleEcole,
  siteEnMots,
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
    'Cette invitation n’est plus valable : elle a expiré, été annulée ou refusée. Demandez-en une nouvelle à NTanova.',
  autre_compte:
    'Cette invitation ne correspond pas à ce compte : elle a déjà servi, ou elle a été envoyée à une autre adresse. Connectez-vous avec l’adresse qui l’a reçue, ou demandez une nouvelle invitation à NTanova.',
  suspendu: 'Cet accès existe déjà et NTanova l’a suspendu. Écrivez à NTanova pour en savoir plus.',
  acceptee:
    'Vous avez déjà accepté cette invitation : votre accès est ouvert. Pour le rendre, choisissez « Quitter cette école ».',
};

/**
 * « Refuser » et sa confirmation, sous « Accepter » : la liste reçue et l'aperçu d'un lien de secours. `refuser` appelle la
 * base ; une erreur reste affichée ici, avec « Réessayer » (le refus est rejouable).
 */
export function RefuserInvitation({
  etablissement,
  bloque,
  refuser,
  surRefusee,
}: {
  etablissement: string;
  bloque: boolean;
  refuser: () => Promise<void>;
  surRefusee: () => void;
}) {
  const [etat, setEtat] = useState<'repos' | 'confirmer' | 'en_cours'>('repos');
  const [erreur, setErreur] = useState<string | null>(null);
  const titre = useId();
  if (etat === 'repos')
    return (
      <>
        {erreur && (
          <p className={v2.erreur} role="alert">
            {erreur}
          </p>
        )}
        <button
          type="button"
          className={cn(v2.boutonSecondaire, 'w-full bg-card sm:w-auto')}
          disabled={bloque}
          onClick={() => {
            setErreur(null);
            setEtat('confirmer');
          }}
        >
          Refuser
        </button>
      </>
    );
  return (
    <div
      role="group"
      aria-labelledby={titre}
      className="flex w-full flex-col gap-2 rounded-lg border border-border bg-card p-3 sm:max-w-sm"
    >
      <p id={titre} className="m-0 font-bold [overflow-wrap:anywhere]">
        Refuser l’invitation de {etablissement} ?
      </p>
      <p className="m-0 text-sm">
        NTanova sera informée de votre refus. Aucune explication n’est demandée. Pour changer
        d’avis, il faudra demander une nouvelle invitation à NTanova.
      </p>
      {erreur && (
        <p className={v2.erreur} role="alert">
          {erreur}
        </p>
      )}
      <div className="flex flex-wrap gap-2">
        <button
          type="button"
          className={v2.boutonRefusPetit}
          aria-busy={etat === 'en_cours' || undefined}
          disabled={bloque || etat === 'en_cours'}
          onClick={async () => {
            setEtat('en_cours');
            setErreur(null);
            try {
              await refuser();
              surRefusee();
            } catch (e) {
              setErreur(
                e instanceof ErreurInvitation
                  ? phraseRefus[e.refus]
                  : e instanceof ErreurReseau || !navigator.onLine
                    ? 'Pas de réseau : la réponse n’est pas arrivée. Réessayez : un refus déjà reçu ne compte qu’une fois.'
                    : 'Le serveur n’a pas répondu : réessayez. Un refus déjà reçu ne compte qu’une fois.',
              );
              setEtat(e instanceof ErreurInvitation ? 'repos' : 'confirmer');
            }
          }}
        >
          {etat === 'en_cours' ? 'Refus…' : erreur ? 'Réessayer le refus' : 'Oui, refuser'}
        </button>
        <button
          type="button"
          className={v2.boutonSecondairePetit}
          disabled={etat === 'en_cours'}
          onClick={() => {
            setErreur(null);
            setEtat('repos');
          }}
        >
          Garder l’invitation
        </button>
      </div>
    </div>
  );
}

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
      <dd className="[overflow-wrap:anywhere]">
        {site === null ? 'Tout l’établissement' : siteEnMots(site)}
      </dd>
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
  surRefusee,
}: {
  port: PortEspaceEcole;
  invitations: readonly InvitationRecue[];
  bloque: boolean;
  surAcceptee: (mandat: MandatAccepte, invitation: InvitationRecue) => void;
  surRefusee: (invitation: InvitationRecue) => void;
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
        puis acceptez ou refusez. Vous pouvez aussi y revenir plus tard, avant la date limite.
      </p>
      <ul className="m-0 flex list-none flex-col gap-3 p-0">
        {invitations.map((i) => (
          <li key={i.id}>
            <UneInvitation
              port={port}
              invitation={i}
              bloque={bloque}
              surAcceptee={(m) => surAcceptee(m, i)}
              surRefusee={() => surRefusee(i)}
            />
          </li>
        ))}
      </ul>
    </section>
  );
}

/**
 * Une invitation, ses deux gestes. Lot E : « Mon compte » la pose telle quelle dans « Mes espaces » (`entete`), avec son
 * titre et sa phrase, pour qu'elle se traite sur place, sans détour.
 */
export function UneInvitation({
  port,
  invitation,
  bloque,
  surAcceptee,
  surRefusee,
  entete = false,
}: {
  port: PortEspaceEcole;
  invitation: InvitationRecue;
  bloque: boolean;
  surAcceptee: (mandat: MandatAccepte) => void;
  surRefusee: () => void;
  entete?: boolean;
}) {
  const [enCours, setEnCours] = useState(false);
  const [refus, setRefus] = useState<string | null>(null);
  return (
    <div
      role="group"
      className={cn(
        'flex flex-col gap-3 rounded-xl p-4 sm:p-5',
        entete
          ? 'border border-jaune/70 border-l-4 border-l-jaune bg-attention text-attention-foreground shadow-xs'
          : 'border border-border bg-card',
      )}
      aria-label={`Invitation : ${invitation.etablissement}`}
      data-invitation={invitation.id}
    >
      <div
        className={cn(
          'flex flex-col gap-3',
          entete && 'sm:flex-row sm:items-center sm:justify-between sm:gap-5',
        )}
      >
        <div className="flex min-w-0 flex-1 flex-col gap-2">
          {entete && (
            <div className="flex flex-col gap-1">
              <p className="m-0 inline-flex items-center gap-1.5 text-xs font-bold tracking-[0.06em] text-bonus uppercase">
                <span className="size-2 shrink-0 rounded-full bg-jaune" aria-hidden="true" />
                <span>Invitation reçue</span>
              </p>
              <p className="m-0 font-serif text-xl leading-snug font-bold text-foreground [overflow-wrap:anywhere]">
                {invitation.etablissement}
              </p>
              <p className="m-0 text-sm text-muted-foreground">
                Désignation vérifiée par NTanova. Rien ne s’ouvre sans votre réponse.
              </p>
            </div>
          )}
          <PerimetreInvitation {...invitation} />
          {refus && (
            <p className={v2.erreur} role="alert">
              {refus}
            </p>
          )}
        </div>

        <div
          className={cn(
            'flex flex-col gap-2 sm:shrink-0',
            entete ? 'sm:flex-row sm:flex-wrap sm:items-center' : 'sm:flex-row sm:flex-wrap',
          )}
        >
          <button
            type="button"
            className={cn(v2.bouton, 'w-full sm:w-auto')}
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
          {!enCours && (
            <RefuserInvitation
              etablissement={invitation.etablissement}
              bloque={bloque}
              refuser={() => port.refuserMonInvitation(invitation.id)}
              surRefusee={surRefusee}
            />
          )}
        </div>
      </div>
    </div>
  );
}
