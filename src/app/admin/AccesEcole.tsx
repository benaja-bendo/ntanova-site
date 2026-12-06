/**
 * « Accès de l'école » (lot 1 SaaS, ticket 254) : qui tient l'accès de l'établissement, les invitations en cours,
 * l'historique ; inviter une personne après avoir vérifié sa désignation auprès de l'établissement ; annuler une
 * invitation ; suspendre, rétablir ou retirer un accès. Les gestes passent par les fonctions de la base
 * (`invite_school_member`…), qui exigent l'administration en `aal2` quand le MFA est exigé : l'écran ne décide rien.
 *
 * Retours d'essai du 02/12, session 3 : créer l'invitation met un courrier en file, que le service d'alerte envoie dans les
 * cinq minutes. Le courrier ne porte aucun jeton : la personne se connecte sur « Mon compte » avec l'adresse invitée. L'écran
 * distingue invitation créée, envoi pris en charge, courrier parti, échec et invitation acceptée ; un envoi se relance sans
 * second mandat. Le lien à jeton reste un secours, montré UNE fois à la création (la base n'en garde que l'empreinte), à
 * copier sans passer par une adresse de partage (`wa.me`) qui l'écrirait dans une requête.
 *
 * Lot B (03/12) : une invitation refusée se lit « Refusée par le destinataire » ; un départ, « Accès quitté par la personne ».
 * Quand le dernier responsable est parti, un bandeau le dit en tête : NTanova vérifie le prochain contact avant d'inviter.
 * Le signalement se clôt de lui-même à l'arrivée d'un responsable, ou par « Noter la reprise » (avec une note).
 */
import { useCallback, useEffect, useState } from 'react';
import { cn } from '@/lib/utils';
import { v2 } from '@/ui/v2/classes';
import { Bouton } from '@/ui/v2/admin';
import { Bandeau, Champ, Choix } from '@/ui/v2/formulaire';
import {
  CANAUX_VERIFICATION,
  ROLES_ECOLE,
  erreursInvitation,
  etapeDeLInvitation,
  libelleCanal,
  libelleCodeCourrier,
  libelleEtape,
  peutRelancer,
  type EtapeInvitation,
  libelleEvenement,
  libelleRoleEcole,
  lienInvitation,
  saisieInvitationVide,
  type EcoleAReprendre,
  type EvenementMandat,
  type InvitationAdmin,
  type InvitationCreee,
  type MandatAdmin,
  type SaisieInvitation,
} from '../../modele/espace-ecole';
import { jourDuCongo } from '../../modele/date-declaration';
import { dateLongue } from '../../modele/pointe-noire';
import type { PortAdministration } from '../../modele/ports';
import { messageErreur } from './ChampPosition';

/** Un envoi « pris en charge » depuis plus longtemps que deux passages du service se signale. */
const ATTENTE_SUSPECTE_MS = 15 * 60_000;

const pastilleEtape: Record<EtapeInvitation, string> = {
  creee: v2.pastilleNeutre,
  pris_en_charge: v2.pastilleNeutre,
  parti: v2.pastilleSucces,
  echec: v2.pastilleDanger,
  acceptee: v2.pastilleSucces,
  annulee: v2.pastilleNeutre,
  expiree: v2.pastilleAttention,
  refusee: v2.pastilleAttention,
};

const heure = (iso: string) =>
  new Date(iso).toLocaleTimeString('fr-FR', {
    timeZone: 'Africa/Brazzaville',
    hour: '2-digit',
    minute: '2-digit',
  });

export type Geste =
  | { quoi: 'reprise' }
  | { quoi: 'annuler'; invitation: InvitationAdmin }
  | { quoi: 'suspendre' | 'retablir' | 'retirer'; mandat: MandatAdmin }
  | { quoi: 'deleguer_contact' | 'retirer_delegation_contact'; mandat: MandatAdmin }
  | { quoi: 'deleguer_frais' | 'retirer_delegation_frais'; mandat: MandatAdmin };

const libelleGesteMandat = {
  suspendre: 'Suspendre',
  retablir: 'Rétablir',
  retirer: 'Retirer',
  deleguer_contact: 'Déléguer le numéro public',
  retirer_delegation_contact: 'Retirer la délégation numéro',
  deleguer_frais: 'Déléguer les frais (P10)',
  retirer_delegation_frais: 'Retirer la délégation frais',
} as const;

export function AccesEcole({
  admin,
  etablissementId,
  sites,
  siteCourant,
  surChangement,
  surOccupation,
}: {
  admin: PortAdministration;
  etablissementId: string;
  /** Les sites actifs de l'établissement, avec leur libellé. */
  sites: { id: string; nom: string }[];
  /** Le site dont la fiche est ouverte : proposé d'abord. */
  siteCourant: string;
  surChangement: (texte: string) => void;
  surOccupation: (occupe: boolean) => void;
}) {
  const [mandats, setMandats] = useState<MandatAdmin[] | null>(null);
  const [invitations, setInvitations] = useState<InvitationAdmin[] | null>(null);
  const [historique, setHistorique] = useState<EvenementMandat[]>([]);
  const [aReprendre, setAReprendre] = useState<EcoleAReprendre | null>(null);
  /** Le moment de la dernière lecture : l'âge d'un envoi se compte depuis lui, pas pendant le rendu. */
  const [luLe, setLuLe] = useState(0);
  const [erreur, setErreur] = useState<string | null>(null);
  const [saisie, setSaisie] = useState<SaisieInvitation | null>(null);
  const [creee, setCreee] = useState<{ lien: string; email: string; expireLe: string } | null>(
    null,
  );
  const [geste, setGeste] = useState<Geste | null>(null);

  const relire = useCallback(async () => {
    const [m, i, h, r] = await Promise.all([
      admin.mandatsDeLEtablissement(etablissementId),
      admin.invitationsDeLEtablissement(etablissementId),
      admin.historiqueDesMandats(etablissementId),
      admin.ecolesAReprendre(etablissementId),
    ]);
    setMandats(m);
    setInvitations(i);
    setHistorique(h);
    setAReprendre(r[0] ?? null);
    setLuLe(Date.now());
  }, [admin, etablissementId]);

  useEffect(() => {
    let vivant = true;
    Promise.all([
      admin.mandatsDeLEtablissement(etablissementId),
      admin.invitationsDeLEtablissement(etablissementId),
      admin.historiqueDesMandats(etablissementId),
      admin.ecolesAReprendre(etablissementId),
    ])
      .then(([m, i, h, r]) => {
        if (!vivant) return;
        setMandats(m);
        setInvitations(i);
        setHistorique(h);
        setAReprendre(r[0] ?? null);
        setLuLe(Date.now());
      })
      .catch((e: unknown) => vivant && setErreur(messageErreur(e)));
    return () => {
      vivant = false;
    };
  }, [admin, etablissementId]);

  const nomDuSite = (id: string | null, nom: string | null) =>
    id === null ? 'Tout l’établissement' : (sites.find((s) => s.id === id)?.nom ?? nom ?? 'Site');
  const ouverts = (mandats ?? []).filter((m) => m.statut !== 'retire');
  const enAttente = (invitations ?? []).filter((i) => i.statut === 'en_attente');
  const closes = (invitations ?? []).filter((i) => i.statut !== 'en_attente');
  const [relance, setRelance] = useState<string | null>(null);
  const relancer = async (i: InvitationAdmin) => {
    setErreur(null);
    setRelance(i.id);
    surOccupation(true);
    try {
      await admin.relancerCourrier(i.id, location.origin);
      surChangement(`Le courrier pour ${i.email} part dans les 5 minutes.`);
      await relire().catch(() => {});
    } catch (e) {
      setErreur(messageErreur(e));
    } finally {
      setRelance(null);
      surOccupation(false);
    }
  };

  return (
    <div className="flex flex-col gap-5">
      <p className={v2.mention}>
        Un accès s’ouvre par une invitation nominative, après avoir vérifié auprès de
        l’établissement qui la direction désigne, sur quel site et pour quoi. NTanova envoie un
        courrier à l’adresse invitée ; la personne l’accepte dans « Mon compte », connectée avec
        cette adresse. Un accès n’ouvre jamais les écritures de la fiche : l’école proposera,
        NTanova relira.
      </p>
      {erreur && <Bandeau ton="erreur">{erreur}</Bandeau>}

      {aReprendre && (
        <div className={cn(v2.bandeAttention, 'flex-col items-start gap-2')} role="status">
          <p className="m-0">
            <b>École à reprendre.</b> Le dernier responsable
            {aReprendre.partiPar ? ` (${aReprendre.partiPar})` : ''} a quitté l’école le{' '}
            {dateLongue(aReprendre.signaleeLe)}. Vérifie le prochain contact auprès de
            l’établissement avant d’inviter : le signalement se clôt quand un responsable accepte.
          </p>
          <button
            type="button"
            className={cn(v2.lien, 'min-h-0 text-sm')}
            onClick={() => setGeste({ quoi: 'reprise' })}
          >
            Noter la reprise sans inviter
          </button>
        </div>
      )}

      {creee && (
        <div className={cn(v2.motifBlanc, 'border-primary')} role="status">
          <p className="m-0 font-bold [overflow-wrap:anywhere]">
            Invitation créée pour {creee.email}.
          </p>
          <p className="m-0 text-sm">
            Le courrier part dans les 5 minutes : il dit l’établissement, le site, le rôle, la date
            limite ({dateLongue(creee.expireLe)}) et où se connecter, sans lien secret. Son état
            s’affiche ci-dessous.
          </p>
          <details className={v2.plie}>
            <summary>Lien de secours (si le courrier n’arrive pas)</summary>
            <p className="m-0 text-sm">
              Il ne s’affiche qu’une fois et ne vaut que pour cette adresse. À n’envoyer qu’à la
              personne.
            </p>
            <input
              className={cn(v2.champ, 'font-mono text-xs')}
              readOnly
              value={creee.lien}
              aria-label="Lien d’invitation"
              onFocus={(ev) => ev.currentTarget.select()}
            />
            <Bouton
              variante="secondaire"
              className={cn(v2.petit, 'w-fit')}
              onClick={() =>
                void navigator.clipboard
                  ?.writeText(creee.lien)
                  .then(() => surChangement('Le lien est copié.'))
                  .catch(() =>
                    setErreur('La copie a échoué : sélectionne le lien et copie-le à la main.'),
                  )
              }
            >
              Copier le lien
            </Bouton>
          </details>
          <Bouton
            variante="secondaire"
            className={cn(v2.petit, 'w-fit')}
            onClick={() => setCreee(null)}
          >
            Fermer
          </Bouton>
        </div>
      )}

      <section className="flex flex-col gap-2.5" aria-label="Accès ouverts">
        <div className="flex items-baseline justify-between gap-3">
          <h3 className="m-0 font-serif text-lg font-bold">Accès ouverts</h3>
          <button
            type="button"
            className={cn(v2.lien, 'min-h-0 text-sm')}
            onClick={() => {
              setErreur(null);
              relire().catch((e: unknown) => setErreur(messageErreur(e)));
            }}
          >
            Actualiser
          </button>
        </div>
        {mandats === null ? (
          <p className={v2.mention}>Lecture…</p>
        ) : ouverts.length === 0 ? (
          <p className={v2.mention}>Aucun accès ouvert pour cet établissement.</p>
        ) : (
          <ul className="m-0 flex list-none flex-col gap-2 p-0">
            {ouverts.map((m) => (
              <li key={m.id} className={v2.motifBlanc}>
                <p className="m-0 font-bold [overflow-wrap:anywhere]">
                  {m.email ?? m.nom ?? 'Compte rouvert après une restauration'}
                </p>
                <p className="m-0 text-sm">
                  {libelleRoleEcole[m.role]} · {nomDuSite(m.siteId, m.site)} · depuis le{' '}
                  {dateLongue(m.accordeLe)}
                </p>
                <div className="flex flex-wrap gap-1.5">
                  {m.statut === 'suspendu' && (
                    <span className={v2.pastilleAttention}>Suspendu</span>
                  )}
                  {m.role === 'tient_la_page' && m.delegationContact && (
                    <span className={v2.pastilleNeutre}>Délégation numéro public</span>
                  )}
                  {m.role === 'tient_la_page' && m.delegationFrais && (
                    <span className={v2.pastilleNeutre}>Délégation frais (P10)</span>
                  )}
                </div>
                <div className={v2.actions}>
                  {m.role === 'tient_la_page' && (
                    <Bouton
                      variante="secondaire"
                      className={v2.petit}
                      onClick={() =>
                        setGeste({
                          quoi: m.delegationContact
                            ? 'retirer_delegation_contact'
                            : 'deleguer_contact',
                          mandat: m,
                        })
                      }
                    >
                      {m.delegationContact
                        ? 'Retirer la délégation numéro'
                        : 'Déléguer le numéro public'}
                    </Bouton>
                  )}
                  {m.role === 'tient_la_page' && admin.changerDelegationFrais && (
                    <Bouton
                      variante="secondaire"
                      className={v2.petit}
                      onClick={() =>
                        setGeste({
                          quoi: m.delegationFrais ? 'retirer_delegation_frais' : 'deleguer_frais',
                          mandat: m,
                        })
                      }
                    >
                      {m.delegationFrais
                        ? 'Retirer la délégation frais'
                        : 'Déléguer les frais (P10)'}
                    </Bouton>
                  )}
                  {m.statut === 'actif' ? (
                    <Bouton
                      variante="secondaire"
                      className={v2.petit}
                      onClick={() => setGeste({ quoi: 'suspendre', mandat: m })}
                    >
                      Suspendre
                    </Bouton>
                  ) : (
                    <Bouton
                      variante="secondaire"
                      className={v2.petit}
                      onClick={() => setGeste({ quoi: 'retablir', mandat: m })}
                    >
                      Rétablir
                    </Bouton>
                  )}
                  <Bouton
                    variante="danger"
                    className={v2.petit}
                    onClick={() => setGeste({ quoi: 'retirer', mandat: m })}
                  >
                    Retirer
                  </Bouton>
                </div>
              </li>
            ))}
          </ul>
        )}
      </section>

      <section className="flex flex-col gap-2.5" aria-label="Invitations en attente">
        <h3 className="m-0 font-serif text-lg font-bold">Invitations en attente</h3>
        {invitations !== null && enAttente.length === 0 && (
          <p className={v2.mention}>Aucune invitation en attente.</p>
        )}
        <ul className="m-0 flex list-none flex-col gap-2 p-0">
          {enAttente.map((i) => (
            <li key={i.id} className={v2.motifBlanc}>
              <p className="m-0 font-bold [overflow-wrap:anywhere]">{i.email}</p>
              <p className="m-0 text-sm">
                {libelleRoleEcole[i.role]}
                {i.role === 'tient_la_page' && i.delegationContact
                  ? ' (délégation numéro public)'
                  : ''}{' '}
                · {nomDuSite(i.siteId, i.site)} · vérifiée ({libelleCanal[i.canal]}, {i.fonction})
                le {dateLongue(i.verifieeLe)}
              </p>
              {i.echue ? (
                <span className={v2.pastilleDanger}>Expirée le {dateLongue(i.expireLe)}</span>
              ) : (
                <p className="m-0 text-sm text-muted-foreground">
                  Vaut jusqu’au {dateLongue(i.expireLe)}
                </p>
              )}
              {!i.echue && <EtatCourrier invitation={i} luLe={luLe} />}
              <div className={v2.actions}>
                {peutRelancer(i) && (
                  <Bouton
                    className={v2.petit}
                    enCours={relance === i.id}
                    texteEnCours="Envoi…"
                    disabled={relance !== null}
                    onClick={() => void relancer(i)}
                  >
                    {etapeDeLInvitation(i) === 'creee'
                      ? 'Envoyer par courrier'
                      : 'Renvoyer le courrier'}
                  </Bouton>
                )}
                <Bouton
                  variante="secondaire"
                  className={v2.petit}
                  onClick={() => setGeste({ quoi: 'annuler', invitation: i })}
                >
                  Annuler l’invitation
                </Bouton>
              </div>
            </li>
          ))}
        </ul>
        {closes.length > 0 && (
          <details className={v2.plie}>
            <summary>Invitations closes ({closes.length})</summary>
            <ul className="m-0 flex list-none flex-col gap-1.5 p-0 text-sm">
              {closes.map((i) => (
                <li key={i.id} className="flex flex-wrap items-center gap-2">
                  <span className="[overflow-wrap:anywhere]">{i.email}</span>
                  <span className={pastilleEtape[etapeDeLInvitation(i)]}>
                    {libelleEtape[etapeDeLInvitation(i)]}
                  </span>
                  <span className="text-muted-foreground">
                    {dateLongue(i.accepteeLe ?? i.fermeeLe ?? i.creeeLe)}
                  </span>
                </li>
              ))}
            </ul>
          </details>
        )}
        {saisie ? (
          <FormulaireInvitation
            saisie={saisie}
            changer={setSaisie}
            sites={sites}
            annuler={() => setSaisie(null)}
            envoyer={async (s): Promise<InvitationCreee> => {
              surOccupation(true);
              try {
                const r = await admin.inviterUnePersonne(s, location.origin);
                setCreee({
                  lien: lienInvitation(location.origin, r.jeton),
                  email: s.email.trim().toLowerCase(),
                  expireLe: r.expireLe,
                });
                setSaisie(null);
                surChangement('L’invitation est créée ; le courrier part dans les 5 minutes.');
                await relire().catch(() => {});
                return r;
              } finally {
                surOccupation(false);
              }
            }}
          />
        ) : (
          <Bouton
            className={cn(v2.petit, 'w-fit')}
            onClick={() => {
              setCreee(null);
              setSaisie({
                ...saisieInvitationVide(etablissementId),
                siteId: sites.length === 1 ? siteCourant : '',
              });
            }}
          >
            Inviter une personne
          </Bouton>
        )}
      </section>

      {geste && (
        <GesteAvecMotif
          geste={geste}
          annuler={() => setGeste(null)}
          valider={async (motif) => {
            surOccupation(true);
            try {
              if (geste.quoi === 'reprise') {
                await admin.noterReprise(etablissementId, motif);
                surChangement('La reprise de l’école est notée.');
              } else if (geste.quoi === 'annuler') {
                await admin.annulerInvitation(geste.invitation.id, motif);
                surChangement('L’invitation est annulée.');
              } else if (
                geste.quoi === 'deleguer_contact' ||
                geste.quoi === 'retirer_delegation_contact'
              ) {
                const autorise = geste.quoi === 'deleguer_contact';
                await admin.changerDelegationContact(geste.mandat.id, autorise, motif);
                surChangement(
                  autorise
                    ? 'La délégation sur le numéro public est accordée.'
                    : 'La délégation sur le numéro public est retirée.',
                );
              } else if (
                geste.quoi === 'deleguer_frais' ||
                geste.quoi === 'retirer_delegation_frais'
              ) {
                const autorise = geste.quoi === 'deleguer_frais';
                await admin.changerDelegationFrais?.(geste.mandat.id, autorise, motif);
                surChangement(
                  autorise
                    ? 'La délégation P10 sur les frais est accordée.'
                    : 'La délégation P10 sur les frais est retirée.',
                );
              } else {
                await admin.changerMandat(geste.mandat.id, geste.quoi, motif);
                surChangement(
                  geste.quoi === 'suspendre'
                    ? 'L’accès est suspendu.'
                    : geste.quoi === 'retablir'
                      ? 'L’accès est rétabli.'
                      : 'L’accès est retiré.',
                );
              }
              setGeste(null);
              await relire().catch(() => {});
            } finally {
              surOccupation(false);
            }
          }}
        />
      )}

      {historique.length > 0 && (
        <details className={v2.plie}>
          <summary>Historique ({historique.length})</summary>
          <ol className="m-0 flex list-none flex-col gap-1.5 p-0 text-sm">
            {[...historique].reverse().map((h, n) => (
              <li key={n}>
                <b>{libelleEvenement[h.action]}</b> · {dateLongue(h.le)} ·{' '}
                {libelleRoleEcole[h.role]} · {h.site ?? 'tout l’établissement'}
                {h.compte ? ` · ${h.compte}` : ''}
                {h.motif ? ` · « ${h.motif} »` : ''}
              </li>
            ))}
          </ol>
        </details>
      )}
    </div>
  );
}

/** Où en est le courrier d'une invitation en attente : une pastille, et une phrase quand il faut agir. */
function EtatCourrier({ invitation: i, luLe }: { invitation: InvitationAdmin; luLe: number }) {
  const etape = etapeDeLInvitation(i);
  const c = i.courrier;
  let detail: string | null = null;
  if (etape === 'creee') detail = 'Créée avant l’envoi par courrier : aucun courrier n’est parti.';
  else if (etape === 'pris_en_charge' && c) {
    const depuis = luLe - new Date(c.demandeLe).getTime();
    detail =
      depuis > ATTENTE_SUSPECTE_MS
        ? `En attente depuis ${heure(c.demandeLe)} : le service de courrier ne passe peut-être pas.`
        : `Demandé à ${heure(c.demandeLe)}, part dans les 5 minutes${c.essais > 0 ? ` (essai ${c.essais + 1})` : ''}.`;
  } else if (etape === 'parti' && c?.partiLe)
    detail = `Accepté par le serveur de courrier le ${dateLongue(c.partiLe)} à ${heure(c.partiLe)}.`;
  else if (etape === 'echec' && c)
    detail = `Échec${c.erreur ? ` : ${libelleCodeCourrier[c.erreur]}` : ''}.`;
  return (
    <p className="m-0 flex flex-wrap items-center gap-2 text-sm" data-etape={etape}>
      <span className={pastilleEtape[etape]}>{libelleEtape[etape]}</span>
      {detail && <span>{detail}</span>}
    </p>
  );
}

function FormulaireInvitation({
  saisie,
  changer,
  sites,
  annuler,
  envoyer,
}: {
  saisie: SaisieInvitation;
  changer: (s: SaisieInvitation) => void;
  sites: { id: string; nom: string }[];
  annuler: () => void;
  envoyer: (s: SaisieInvitation) => Promise<InvitationCreee>;
}) {
  const [erreurs, setErreurs] = useState<Record<string, string>>({});
  const [refus, setRefus] = useState<string | null>(null);
  const [enCours, setEnCours] = useState(false);
  const maj = (x: Partial<SaisieInvitation>) => changer({ ...saisie, ...x });
  const portees =
    saisie.role === 'tient_la_page'
      ? ([{ valeur: 'site', libelle: 'Un site' }] as const)
      : ([
          { valeur: 'site', libelle: 'Un site' },
          { valeur: 'etablissement', libelle: 'Tout l’établissement' },
        ] as const);
  return (
    <form
      className={v2.motif}
      aria-label="Inviter une personne"
      noValidate
      onSubmit={(ev) => {
        ev.preventDefault();
        const e = erreursInvitation(saisie, jourDuCongo());
        setErreurs(e);
        setRefus(null);
        if (Object.keys(e).length) return;
        setEnCours(true);
        envoyer(saisie)
          .catch((x: unknown) => setRefus(messageErreur(x)))
          .finally(() => setEnCours(false));
      }}
    >
      <fieldset className={v2.occupe} disabled={enCours}>
        <Champ
          libelle="Adresse de connexion de la personne"
          aide="Celle de son compte Google : l’invitation ne s’accepte qu’avec elle."
          erreur={erreurs['email']}
        >
          {(a) => (
            <input
              {...a}
              className={v2.champ}
              type="email"
              autoComplete="off"
              value={saisie.email}
              onChange={(ev) => maj({ email: ev.target.value })}
            />
          )}
        </Champ>
        <Choix
          legende="Rôle"
          options={ROLES_ECOLE.map((r) => ({ valeur: r, libelle: libelleRoleEcole[r] }))}
          valeurs={saisie.role ? [saisie.role] : []}
          surChoix={(r) =>
            maj({
              role: r,
              portee:
                r === 'tient_la_page' && saisie.portee === 'etablissement' ? '' : saisie.portee,
              delegationContact: r === 'tient_la_page' ? Boolean(saisie.delegationContact) : false,
            })
          }
          erreur={erreurs['role']}
        />
        {saisie.role === 'tient_la_page' && (
          <label className={v2.case}>
            <input
              type="checkbox"
              checked={Boolean(saisie.delegationContact)}
              onChange={(ev) => maj({ delegationContact: ev.target.checked })}
            />
            <span>
              Délégation explicite : autoriser aussi à proposer ou retirer le numéro public de ce
              site
              <span className="block text-xs text-muted-foreground">
                À cocher uniquement si la direction l’a expressément validé. Sans cette case, la
                personne peut toujours proposer les dates limites d’inscription.
              </span>
            </span>
          </label>
        )}
        <Choix
          legende="Portée"
          options={portees}
          valeurs={saisie.portee ? [saisie.portee] : []}
          surChoix={(p) => maj({ portee: p, siteId: p === 'etablissement' ? '' : saisie.siteId })}
          erreur={erreurs['portee']}
        />
        {saisie.portee === 'site' && sites.length > 1 && (
          <Choix
            legende="Site"
            options={sites.map((s) => ({ valeur: s.id, libelle: s.nom }))}
            valeurs={saisie.siteId ? [saisie.siteId] : []}
            surChoix={(id) => maj({ siteId: id })}
          />
        )}
        <Choix
          legende="Vérifiée auprès de l’établissement par"
          options={CANAUX_VERIFICATION.map((c) => ({ valeur: c, libelle: libelleCanal[c] }))}
          valeurs={saisie.canal ? [saisie.canal] : []}
          surChoix={(c) => maj({ canal: c })}
          erreur={erreurs['canal']}
        />
        <div className={v2.deuxColonnes}>
          <Champ libelle="Le" erreur={erreurs['verifieeLe']}>
            {(a) => (
              <input
                {...a}
                className={v2.champ}
                type="date"
                max={jourDuCongo()}
                value={saisie.verifieeLe}
                onChange={(ev) => maj({ verifieeLe: ev.target.value })}
              />
            )}
          </Champ>
          <Champ libelle="Valable (jours)" erreur={erreurs['jours']}>
            {(a) => (
              <input
                {...a}
                className={v2.champ}
                type="number"
                min={1}
                max={30}
                inputMode="numeric"
                value={saisie.jours}
                onChange={(ev) => maj({ jours: ev.target.value })}
              />
            )}
          </Champ>
        </div>
        <Champ
          libelle="Fonction de la personne"
          aide="Comme la direction l’a dite (secrétaire, directrice…). Aucune pièce d’identité."
          erreur={erreurs['fonction']}
        >
          {(a) => (
            <input
              {...a}
              className={v2.champ}
              value={saisie.fonction}
              maxLength={80}
              onChange={(ev) => maj({ fonction: ev.target.value })}
            />
          )}
        </Champ>
        <Champ
          libelle="Note"
          facultatif={saisie.canal !== 'autre'}
          aide={
            saisie.canal === 'autre'
              ? 'Décrire le canal.'
              : 'Qui a confirmé, par quel numéro de l’établissement.'
          }
          erreur={erreurs['note']}
        >
          {(a) => (
            <textarea
              {...a}
              className={v2.zone}
              value={saisie.note}
              maxLength={500}
              onChange={(ev) => maj({ note: ev.target.value })}
            />
          )}
        </Champ>
        {refus && (
          <p className={v2.erreur} role="alert">
            {refus}
          </p>
        )}
        <div className={v2.actions}>
          <Bouton type="submit" className={v2.petit} enCours={enCours} texteEnCours="Création…">
            Créer l’invitation
          </Bouton>
          <Bouton variante="secondaire" className={v2.petit} onClick={annuler}>
            Annuler
          </Bouton>
        </div>
      </fieldset>
    </form>
  );
}

export function GesteAvecMotif({
  geste,
  annuler,
  valider,
}: {
  geste: Geste;
  annuler: () => void;
  valider: (motif: string) => Promise<void>;
}) {
  const [motif, setMotif] = useState('');
  const [refus, setRefus] = useState<string | null>(null);
  const [enCours, setEnCours] = useState(false);
  const titre =
    geste.quoi === 'reprise'
      ? 'Noter la reprise de l’école'
      : geste.quoi === 'annuler'
        ? `Annuler l’invitation de ${geste.invitation.email}`
        : geste.quoi === 'deleguer_contact'
          ? `Déléguer le numéro public à ${geste.mandat.email ?? geste.mandat.nom ?? 'ce compte'}`
          : geste.quoi === 'retirer_delegation_contact'
            ? `Retirer la délégation numéro public de ${geste.mandat.email ?? geste.mandat.nom ?? 'ce compte'}`
            : geste.quoi === 'deleguer_frais'
              ? `Déléguer les frais (P10) à ${geste.mandat.email ?? geste.mandat.nom ?? 'ce compte'}`
              : geste.quoi === 'retirer_delegation_frais'
                ? `Retirer la délégation frais de ${geste.mandat.email ?? geste.mandat.nom ?? 'ce compte'}`
                : `${libelleGesteMandat[geste.quoi]} l’accès de ${geste.mandat.email ?? geste.mandat.nom ?? 'ce compte'}`;
  return (
    <form
      className={v2.motif}
      aria-label={titre}
      onSubmit={(ev) => {
        ev.preventDefault();
        if (motif.trim().length < 3) return setRefus('Dire pourquoi (3 caractères au moins).');
        setEnCours(true);
        setRefus(null);
        valider(motif.trim())
          .catch((x: unknown) => setRefus(messageErreur(x)))
          .finally(() => setEnCours(false));
      }}
    >
      <p className="m-0 font-bold [overflow-wrap:anywhere]">{titre}</p>
      {geste.quoi !== 'annuler' &&
        geste.quoi !== 'retablir' &&
        geste.quoi !== 'reprise' &&
        geste.quoi !== 'deleguer_contact' && (
          <p className="m-0 text-sm">
            Vaut dès le prochain geste de la personne, même si son écran est ouvert.
            {geste.quoi === 'retirer' &&
              ' Un accès retiré ne se rétablit pas : il faudra une nouvelle invitation.'}
          </p>
        )}
      <Champ
        libelle={geste.quoi === 'reprise' ? 'Comment l’école a été reprise' : 'Pourquoi'}
        erreur={refus ?? undefined}
      >
        {(a) => (
          <input
            {...a}
            className={v2.champ}
            value={motif}
            maxLength={500}
            onChange={(ev) => setMotif(ev.target.value)}
          />
        )}
      </Champ>
      <div className={v2.actions}>
        <Bouton
          type="submit"
          variante={geste.quoi === 'retirer' ? 'danger' : 'principal'}
          className={v2.petit}
          enCours={enCours}
        >
          {geste.quoi === 'reprise'
            ? 'Noter la reprise'
            : geste.quoi === 'annuler'
              ? 'Annuler l’invitation'
              : libelleGesteMandat[geste.quoi]}
        </Bouton>
        <Bouton variante="secondaire" className={v2.petit} onClick={annuler} disabled={enCours}>
          Ne rien faire
        </Bouton>
      </div>
    </form>
  );
}
