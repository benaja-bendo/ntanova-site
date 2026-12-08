/**
 * Lot C2-b : « Ma page · Contact et inscriptions » dans `/mon-ecole/` (planches `Tel-contact-1` à `Tel-contact-6`,
 * `Tel-contact-ajout` et `Ordi-contact`, adaptées avec les composants v2).
 *
 * - Portée site : affiche toujours le site concerné et ce que verront les familles avant l'envoi.
 * - Aperçu famille partagé avec `FicheEcole.astro` (`actionsContactFamille`, `sourceTelephoneFamille`, `prochaineInscription`) :
 *   « Appeler » utilise le contact public, puis le numéro lu sur l'enseigne en repli ; « WhatsApp » exige un contact public
 *   ET une page confirmée par la direction.
 * - Le numéro lu sur l'enseigne reste tenu par NTanova (repli en lecture seule, clairement montré en cas de retrait).
 * - Les dossiers individuels des élèves ne passent jamais par Ma page (dit explicitement dans la section Inscriptions).
 * - Décision ouverte isolée (« Accord daté du contact ») : case décochée par défaut (« Je peux publier ce numéro au nom de
 *   l’école ») requise pour tout ajout ou correction de numéro public.
 * - Envoi idempotent : identifiant tiré ici et conservé sur coupure réseau (réessayer ne crée jamais de doublon).
 */
import { useId, useRef, useState } from 'react';
import {
  ECHEANCE_SERVIE_NON_VERIFIEE,
  actionsContactFamille,
  anneesScolairesSuggerees,
  basculerAccordTelephone,
  contactApres,
  contactDeLaBase,
  erreurContact,
  erreurDateLimiteProposee,
  erreurFormatTelephone,
  lireTelephonePropose,
  memeEnvoiContact,
  modifierSaisieTelephone,
  normaliserProposeContact,
  repartirInscriptions,
  repartirInscriptionsServies,
  sourceTelephoneFamille,
  type ChangementInscription,
  type ChangementTelephone,
  type EnvoiContact,
  type EtatSaisieTelephone,
  type PageContact,
  type ProposeContact,
  type PropositionContact,
} from '../../modele/contact-propose';
import { jourDuCongo } from '../../modele/date-declaration';
import { nomCourtDuSite, type PortEspaceEcole } from '../../modele/espace-ecole';
import type { PageServie } from '../../modele/page-servie';
import { dateLongue } from '../../modele/pointe-noire';
import { afficherTelephone } from '../../modele/telephone';
import {
  ErreurProposition,
  correctionOuverte,
  phraseRefusProposition,
  propositionSuivie,
} from '../../modele/vitrine-ecole';
import { IconeMessage, IconeTelephone } from '@/ui/shadcn/icones';
import { Bandeau } from '@/ui/v2/formulaire';
import { v2 } from '@/ui/v2/classes';
import { cn } from '@/lib/utils';

export interface BrouillonContact {
  /** `undefined` : pas touché ; `{ mode: 'saisir', saisie, accord, numeroAccorde }` : ajout/correction ; `{ mode: 'retirer' }` : retrait. */
  telephone?: ({ mode: 'saisir' } & EtatSaisieTelephone) | { mode: 'retirer' };
  /** Changements de dates limites par année scolaire (`limite: null` = retrait proposé). */
  inscriptions: ChangementInscription[];
}

export interface SaisieContact {
  brouillon: BrouillonContact;
  poser: (b: BrouillonContact) => void;
  vider: () => void;
  ficheChangee: boolean;
  depart: unknown;
  confirmer: () => void;
}

type Envoi =
  | { etat: 'repos' }
  | { etat: 'en_cours' }
  | { etat: 'parti'; id: string; rejouee: boolean }
  | { etat: 'erreur'; phrase: string; reessayer: boolean };

const PHRASE_RELIRE =
  'Relisez le contact et les inscriptions du catalogue, qui ont changé, puis confirmez votre proposition.';

export const brouillonContactVide = (b: BrouillonContact): boolean =>
  b.telephone === undefined && b.inscriptions.length === 0;

/** Résumé concis d'une proposition de contact et inscriptions (Suivi et aperçu avant envoi). */
export function ResumeContact({
  p,
  numeroEnseigne = null,
}: {
  p: Pick<PropositionContact, 'depart' | 'propose'>;
  numeroEnseigne?: string | null;
}) {
  const { telephone, inscriptions } = p.propose;
  return (
    <dl className="m-0 flex flex-col gap-2 text-sm">
      {telephone && (
        <div>
          <dt className="text-muted-foreground">Téléphone public</dt>
          <dd className="m-0 break-words">
            {p.depart.telephonePublic
              ? afficherTelephone(p.depart.telephonePublic)
              : 'Aucun numéro public'}{' '}
            →{' '}
            <b>
              {telephone.telephone
                ? afficherTelephone(telephone.telephone)
                : 'Retirer le numéro public'}
            </b>
            {telephone.telephone === null && numeroEnseigne && (
              <span className="block text-muted-foreground">
                Repli conservé : numéro lu sur l’enseigne ({afficherTelephone(numeroEnseigne)}).
              </span>
            )}
          </dd>
        </div>
      )}
      {inscriptions.length > 0 && (
        <div>
          <dt className="text-muted-foreground">Dates limites d’inscription</dt>
          <dd className="m-0">
            <ul className="m-0 flex list-none flex-col gap-1 p-0">
              {inscriptions.map((ch) => {
                const avant = p.depart.inscriptions.find(
                  (d) => d.anneeScolaire === ch.anneeScolaire,
                );
                return (
                  <li key={ch.anneeScolaire} className="break-words">
                    Année {ch.anneeScolaire} :{' '}
                    {avant ? `jusqu’au ${dateLongue(avant.limite)}` : 'aucune date'} →{' '}
                    <b>{ch.limite ? `jusqu’au ${dateLongue(ch.limite)}` : 'retirer cette date'}</b>
                  </li>
                );
              })}
            </ul>
          </dd>
        </div>
      )}
    </dl>
  );
}

/**
 * La rubrique « Contact et inscriptions » : état du catalogue, éditeur du téléphone public et des dates limites
 * d'inscription, prévisualisation famille en direct et envoi à NTanova.
 */
export function RubriqueContact({
  port,
  siteId,
  page,
  propositions,
  saisie,
  servie = 'lecture',
  bloque,
  relireAcces,
  relire,
  allerSuivi,
}: {
  port: PortEspaceEcole;
  siteId: string;
  page: PageContact;
  propositions: PropositionContact[];
  saisie: SaisieContact;
  /** La page statique servie aux familles (lue à son URL publique), pour distinguer ce qui est en ligne du catalogue. */
  servie?: PageServie | 'indisponible' | 'lecture';
  bloque: boolean;
  relireAcces: (avis?: string) => Promise<void>;
  relire: (garderChoix?: boolean) => Promise<void>;
  allerSuivi: () => void;
}) {
  const [envoi, setEnvoi] = useState<Envoi>({ etat: 'repos' });
  const [essaye, setEssaye] = useState(false);
  const [telTouche, setTelTouche] = useState(false);
  const [formulaireDateOuvert, setFormulaireDateOuvert] = useState(false);
  const [anneeSaisie, setAnneeSaisie] = useState(
    () => anneesScolairesSuggerees()[0] ?? '2026-2027',
  );
  const [limiteSaisie, setLimiteSaisie] = useState('');
  const [erreurDate, setErreurDate] = useState<string | null>(null);
  const enCours = useRef<EnvoiContact | null>(null);

  const idTel = useId();
  const idTelAide = useId();
  const idTelErreur = useId();
  const idAccord = useId();
  const idAnnee = useId();
  const idDate = useId();
  const idDateErreur = useId();

  const aujourdhui = jourDuCongo();
  const anneesSuggerees = anneesScolairesSuggerees(aujourdhui);
  const nomSite = nomCourtDuSite(page.site);
  const suivie = propositionSuivie(propositions);
  const ouverte = correctionOuverte(suivie);
  const partie =
    envoi.etat === 'parti' && propositions.some((p) => p.id === envoi.id && p.statut === 'envoyee');

  const { brouillon } = saisie;
  const commence = !brouillonContactVide(brouillon);

  // Calcule l'état proposé pour la validation et l'aperçu famille en direct.
  const lectureTel =
    brouillon.telephone?.mode === 'saisir'
      ? lireTelephonePropose(brouillon.telephone.saisie, brouillon.telephone.accord)
      : null;

  const telephoneProposePourEnvoi: ChangementTelephone | null =
    brouillon.telephone?.mode === 'retirer'
      ? { telephone: null, accord: false }
      : brouillon.telephone?.mode === 'saisir'
        ? {
            telephone: lectureTel?.numero ?? brouillon.telephone.saisie.trim(),
            accord: brouillon.telephone.accord,
          }
        : null;

  const proposeCourant: ProposeContact = normaliserProposeContact({
    telephone: telephoneProposePourEnvoi,
    inscriptions: brouillon.inscriptions,
  });

  // Contrôle du format au sortir du champ (jamais d'alerte « accord manquant » avant l'essai d'envoi : évite un décalage
  // soudain du formulaire quand la personne passe du champ numéro à la case d'accord ou au bouton d'envoi).
  const formatTel =
    brouillon.telephone?.mode === 'saisir'
      ? erreurFormatTelephone(brouillon.telephone.saisie)
      : null;
  const erreurTelChamp =
    brouillon.telephone?.mode === 'saisir'
      ? essaye
        ? (lectureTel?.erreur ??
          (lectureTel?.numero === page.telephonePublic
            ? 'Rien ne change : ce numéro est déjà le numéro public du site.'
            : null))
        : telTouche
          ? (formatTel?.erreur ??
            (formatTel?.numero === page.telephonePublic
              ? 'Rien ne change : ce numéro est déjà le numéro public du site.'
              : null))
          : null
      : null;

  const erreurGlobale = commence
    ? !page.peutAutoriserTelephone && proposeCourant.telephone !== null
      ? 'Seul un responsable de l’école, ou une personne munie d’une délégation explicite, peut proposer ou retirer le numéro public.'
      : erreurContact(page, proposeCourant, aujourdhui)
    : null;

  // Ce que verront les familles après acceptation et reconstruction (exactes règles de `FicheEcole.astro`).
  const departBase = {
    telephonePublic: page.telephonePublic,
    accordLe: page.accordLe,
    inscriptions: page.inscriptions,
  };
  const telephoneApercu: ChangementTelephone | null =
    brouillon.telephone?.mode === 'retirer'
      ? { telephone: null, accord: false }
      : brouillon.telephone?.mode === 'saisir' && formatTel?.numero
        ? { telephone: formatTel.numero, accord: brouillon.telephone.accord }
        : null;
  const etatApres = contactApres(
    departBase,
    { telephone: telephoneApercu, inscriptions: brouillon.inscriptions },
    aujourdhui,
  );
  const contactPublicApercu = etatApres.telephonePublic
    ? {
        numero: etatApres.telephonePublic,
        accordLe: telephoneApercu ? null : etatApres.accordLe,
      }
    : null;
  const actionsFamille = actionsContactFamille({
    nomEcole: page.etablissement,
    contactPublic: contactPublicApercu,
    numeroEnseigne: page.numeroEnseigne,
    confirmee: page.confirme,
  });
  const sourceApercu = sourceTelephoneFamille({
    contactPublic: contactPublicApercu,
    numeroEnseigne: page.numeroEnseigne,
  });
  const repartitionCatalogue = repartirInscriptions(page.inscriptions, aujourdhui);
  const repartitionApercu = repartirInscriptions(etatApres.inscriptions, aujourdhui);
  const prochaineApercu = repartitionApercu.visible;
  const servieContact =
    typeof servie === 'object' && servie.etat === 'lue' ? (servie.contact ?? null) : null;
  const repartitionServie = servieContact ? repartirInscriptionsServies(servieContact) : null;

  // Liste fusionnée des années scolaires (catalogue + brouillon) pour l'affichage dans la carte Inscriptions.
  const anneesVisibles = [
    ...new Set([
      ...page.inscriptions.map((d) => d.anneeScolaire),
      ...brouillon.inscriptions.map((d) => d.anneeScolaire),
    ]),
  ].sort((a, b) => a.localeCompare(b));

  const ancienCatalogue = saisie.ficheChangee ? contactDeLaBase(saisie.depart) : null;

  const majBrouillon = (suivant: BrouillonContact) => {
    if (brouillonContactVide(suivant)) saisie.vider();
    else saisie.poser(suivant);
    if (envoi.etat !== 'en_cours') setEnvoi({ etat: 'repos' });
  };

  const ouvrirAjoutOuModifTel = () => {
    setTelTouche(false);
    setEssaye(false);
    majBrouillon({
      ...brouillon,
      telephone: {
        mode: 'saisir',
        saisie: page.telephonePublic ? afficherTelephone(page.telephonePublic) : '',
        accord: false,
        numeroAccorde: null,
      },
    });
  };

  const ouvrirRetraitTel = () => {
    setTelTouche(false);
    majBrouillon({ ...brouillon, telephone: { mode: 'retirer' } });
  };

  const annulerChangementTel = () => {
    setTelTouche(false);
    majBrouillon({ inscriptions: brouillon.inscriptions });
  };

  const ouvrirFormulaireDate = (annee?: string, limite?: string) => {
    setAnneeSaisie(annee ?? anneesSuggerees[0] ?? '2026-2027');
    setLimiteSaisie(limite ?? '');
    setErreurDate(null);
    setFormulaireDateOuvert(true);
  };

  const appliquerDate = () => {
    const annee = anneeSaisie.trim();
    const err = erreurDateLimiteProposee(annee, limiteSaisie, aujourdhui);
    if (err) {
      setErreurDate(err);
      return;
    }
    const existante = page.inscriptions.find((d) => d.anneeScolaire === annee);
    const autres = brouillon.inscriptions.filter((d) => d.anneeScolaire !== annee);
    if (existante && existante.limite === limiteSaisie) {
      // Revient à la valeur du catalogue : aucun changement pour cette année.
      majBrouillon({ ...brouillon, inscriptions: autres });
    } else {
      majBrouillon({
        ...brouillon,
        inscriptions: [...autres, { anneeScolaire: annee, limite: limiteSaisie }].sort((a, b) =>
          a.anneeScolaire.localeCompare(b.anneeScolaire),
        ),
      });
    }
    setErreurDate(null);
    setFormulaireDateOuvert(false);
  };

  const retirerDate = (annee: string) => {
    const existante = page.inscriptions.find((d) => d.anneeScolaire === annee);
    const autres = brouillon.inscriptions.filter((d) => d.anneeScolaire !== annee);
    if (!existante) {
      // Année ajoutée seulement dans le brouillon : on l'annule.
      majBrouillon({ ...brouillon, inscriptions: autres });
    } else {
      majBrouillon({
        ...brouillon,
        inscriptions: [...autres, { anneeScolaire: annee, limite: null }].sort((a, b) =>
          a.anneeScolaire.localeCompare(b.anneeScolaire),
        ),
      });
    }
  };

  const annulerChangementDate = (annee: string) => {
    majBrouillon({
      ...brouillon,
      inscriptions: brouillon.inscriptions.filter((d) => d.anneeScolaire !== annee),
    });
  };

  const envoyer = async () => {
    setEssaye(true);
    setTelTouche(true);
    if (!commence || erreurGlobale || bloque) return;
    if (saisie.ficheChangee)
      return setEnvoi({ etat: 'erreur', phrase: PHRASE_RELIRE, reessayer: false });
    const moi = port.compte();
    if (!moi) return;
    const base = saisie.depart ?? page.base;
    const e: EnvoiContact =
      enCours.current && memeEnvoiContact(enCours.current, { siteId, propose: proposeCourant })
        ? enCours.current
        : { id: crypto.randomUUID(), siteId, base, propose: proposeCourant };
    enCours.current = e;
    setEnvoi({ etat: 'en_cours' });
    try {
      const r = await port.proposerContact(e);
      if (port.compte() !== moi) return;
      enCours.current = null;
      saisie.vider();
      setFormulaireDateOuvert(false);
      setEnvoi({ etat: 'parti', id: e.id, rejouee: r.rejouee });
      setEssaye(false);
      setTelTouche(false);
      await relire();
    } catch (x) {
      if (port.compte() !== moi) return;
      if (x instanceof ErreurProposition) {
        enCours.current = null;
        if (x.refus === 'sans_mandat') {
          if (proposeCourant.telephone !== null) {
            setEnvoi({
              etat: 'erreur',
              phrase:
                'Seul un responsable de l’école, ou une personne munie d’une délégation explicite, peut proposer ou retirer le numéro public.',
              reessayer: false,
            });
            await relire(true);
            return;
          }
          setEnvoi({ etat: 'repos' });
          await relireAcces(phraseRefusProposition.sans_mandat);
          return;
        }
        setEnvoi({ etat: 'erreur', phrase: phraseRefusProposition[x.refus], reessayer: false });
        if (x.refus === 'a_relire' || x.refus === 'deja_en_attente' || x.refus === 'suspendu')
          await relire(true);
      } else {
        setEnvoi({
          etat: 'erreur',
          phrase:
            'La réponse n’est pas arrivée : votre proposition est peut-être déjà partie. Réessayez, elle ne partira qu’une fois.',
          reessayer: true,
        });
      }
    }
  };

  return (
    <div className="flex flex-col gap-4">
      <section className={v2.carte} aria-labelledby="rubrique-contact">
        <div className="flex flex-wrap items-center justify-between gap-2">
          <h2 id="rubrique-contact" tabIndex={-1} className={cn(v2.titreSection, 'outline-none')}>
            Contact et inscriptions
          </h2>
          <span className={v2.pastilleNeutre} data-site-concerne>
            {page.etablissement} · {nomSite}
          </span>
        </div>
        <dl className="m-0 flex flex-col gap-2 text-sm">
          <div>
            <dt className="text-muted-foreground">Numéro public au catalogue</dt>
            <dd className="m-0 font-bold" data-contact-catalogue>
              {page.telephonePublic ? (
                <>
                  {afficherTelephone(page.telephonePublic)}
                  {page.accordLe && (
                    <span className="block font-normal text-muted-foreground">
                      Publication autorisée le {dateLongue(page.accordLe)}
                      {page.sourceTelephone === 'ecole'
                        ? ', proposé depuis cet espace.'
                        : ', enregistré par NTanova.'}
                    </span>
                  )}
                </>
              ) : (
                <span className="font-normal">Aucun numéro public enregistré.</span>
              )}
            </dd>
          </div>
          {page.numeroEnseigne && (
            <div data-numero-enseigne>
              <dt className="text-muted-foreground">Numéro lu sur l’enseigne (tenu par NTanova)</dt>
              <dd className="m-0">
                <b>{afficherTelephone(page.numeroEnseigne)}</b>
                <span className="block text-muted-foreground">
                  Utilisé en repli pour « Appeler » s’il n’y a pas de numéro public. Ne se modifie
                  pas ici.
                </span>
              </dd>
            </div>
          )}
          <div>
            <dt className="text-muted-foreground">Sur votre page en ligne (échéance affichée)</dt>
            <dd className="m-0" data-inscription-servie>
              {!page.publie || (typeof servie === 'object' && servie.etat === 'absente') ? (
                'Aucune page en ligne pour le moment.'
              ) : servie === 'lecture' ? (
                <span className="text-muted-foreground">Lecture de votre page en ligne…</span>
              ) : servie === 'indisponible' || !repartitionServie ? (
                <span className="text-muted-foreground">
                  Votre page en ligne ne se lit pas : l’échéance affichée n’a pas pu être vérifiée.
                </span>
              ) : !repartitionServie.verifiee ? (
                <span className="text-muted-foreground">{ECHEANCE_SERVIE_NON_VERIFIEE}</span>
              ) : repartitionServie.affichee ? (
                <>
                  <b>
                    {repartitionServie.affichee.anneeScolaire} : jusqu’au{' '}
                    {dateLongue(repartitionServie.affichee.limite)}
                  </b>
                  {(repartitionCatalogue.visible?.anneeScolaire !==
                    repartitionServie.affichee.anneeScolaire ||
                    repartitionCatalogue.visible?.limite !== repartitionServie.affichee.limite) && (
                    <span className="block text-xs text-muted-foreground">
                      Prochaine construction :{' '}
                      {repartitionCatalogue.visible
                        ? `${repartitionCatalogue.visible.anneeScolaire} jusqu’au ${dateLongue(repartitionCatalogue.visible.limite)}`
                        : 'aucune échéance affichée'}
                      .
                    </span>
                  )}
                </>
              ) : (
                <>
                  Aucune date limite affichée sur la page en ligne.
                  {repartitionCatalogue.visible && (
                    <span className="block text-xs text-muted-foreground">
                      Prochaine construction : {repartitionCatalogue.visible.anneeScolaire} jusqu’au{' '}
                      {dateLongue(repartitionCatalogue.visible.limite)}.
                    </span>
                  )}
                </>
              )}
            </dd>
          </div>
          <div>
            <dt className="text-muted-foreground">Dates limites d’inscription au catalogue</dt>
            <dd className="m-0">
              {page.inscriptions.length > 0 ? (
                <ul className="m-0 flex list-none flex-col gap-1 p-0" data-inscriptions-catalogue>
                  {page.inscriptions.map((d) => {
                    const estVisibleProchaine =
                      repartitionCatalogue.visible?.anneeScolaire === d.anneeScolaire;
                    const estPassee = d.limite < aujourdhui;
                    return (
                      <li key={d.anneeScolaire}>
                        <b>{d.anneeScolaire}</b> : jusqu’au {dateLongue(d.limite)}{' '}
                        <span className="text-xs text-muted-foreground">
                          {estVisibleProchaine
                            ? '· retenue à la prochaine construction'
                            : estPassee
                              ? '· passée (retirée à la prochaine construction)'
                              : '· enregistrée (paraîtra après la précédente)'}
                        </span>
                      </li>
                    );
                  })}
                </ul>
              ) : (
                'Aucune date limite enregistrée.'
              )}
            </dd>
          </div>
        </dl>
        {!page.confirme && (
          <p className="m-0 text-sm text-muted-foreground" data-page-non-confirmee>
            Cette page n’est pas encore confirmée par la direction : le numéro public permet
            d’appeler, et le bouton WhatsApp n’apparaîtra qu’une fois la page confirmée.
          </p>
        )}
      </section>

      {partie && (
        <div className={cn(v2.bandeSucces, 'flex-col items-start gap-2')} role="status">
          <p className="m-0">
            {envoi.etat === 'parti' && envoi.rejouee
              ? 'NTanova avait déjà reçu cette proposition : elle n’est partie qu’une fois.'
              : 'Envoyée à NTanova pour relecture. Votre page ne change pas avant.'}
          </p>
          <button type="button" className={v2.boutonSecondairePetit} onClick={allerSuivi}>
            Suivre ma correction
          </button>
        </div>
      )}

      {ouverte && !partie && (
        <section className={v2.carte} aria-label="Correction en cours">
          <p className="m-0 font-bold">
            {suivie?.statut === 'precision_demandee'
              ? 'NTanova vous pose une question sur votre proposition.'
              : suivie?.statut === 'acceptee'
                ? 'Contact et inscriptions acceptés. NTanova doit encore confirmer leur mise en ligne.'
                : 'Votre proposition de contact et inscriptions est chez NTanova pour relecture.'}
          </p>
          {suivie && <ResumeContact p={suivie} numeroEnseigne={page.numeroEnseigne} />}
          <p className="m-0 text-sm text-muted-foreground">
            Une seule proposition Contact et inscriptions à la fois pour ce site : la suivante
            pourra partir ensuite.
          </p>
          <button
            type="button"
            className={cn(
              suivie?.statut === 'precision_demandee' ? v2.bouton : v2.boutonSecondaire,
              'w-full lg:w-fit',
            )}
            onClick={allerSuivi}
          >
            {suivie?.statut === 'precision_demandee'
              ? 'Répondre à NTanova'
              : 'Suivre ma correction'}
          </button>
        </section>
      )}

      {!ouverte && !page.entreesOuvertes && (
        <Bandeau ton="attente" icone="alerte">
          NTanova a suspendu les nouvelles corrections pour le moment. Vos propositions déjà
          envoyées restent suivies dans « Suivi ».
        </Bandeau>
      )}

      {!ouverte && page.entreesOuvertes && (
        <form
          className="grid gap-4 lg:grid-cols-[minmax(0,1fr)_minmax(0,21rem)] lg:items-start"
          aria-labelledby="contact-formulaire-titre"
          noValidate
          onSubmit={(ev) => {
            ev.preventDefault();
            void envoyer();
          }}
        >
          <div className="flex min-w-0 flex-col gap-4">
            <h3 id="contact-formulaire-titre" className="sr-only">
              Proposer un changement de contact ou d’inscription
            </h3>

            {saisie.ficheChangee && (
              <div className={cn(v2.bandeAttention, 'flex-col items-start gap-2')} role="alert">
                <p className="m-0">
                  Le contact ou les inscriptions du catalogue ont changé depuis le début de votre
                  saisie.
                  {ancienCatalogue && (
                    <>
                      {' '}
                      Avant :{' '}
                      {ancienCatalogue.telephonePublic
                        ? afficherTelephone(ancienCatalogue.telephonePublic)
                        : 'aucun numéro public'}
                      .
                    </>
                  )}{' '}
                  Aujourd’hui :{' '}
                  {page.telephonePublic
                    ? afficherTelephone(page.telephonePublic)
                    : 'aucun numéro public'}
                  .
                </p>
                <button
                  type="button"
                  className={v2.boutonSecondairePetit}
                  onClick={() => {
                    saisie.confirmer();
                    setEnvoi({ etat: 'repos' });
                  }}
                >
                  J’ai relu, garder ma proposition
                </button>
              </div>
            )}

            {/* Bloc 1 : Téléphone public du site */}
            <fieldset className={cn(v2.carte, 'm-0')}>
              <legend className="sr-only">Numéro public du site</legend>
              <div className="flex flex-wrap items-center justify-between gap-2">
                <h3 className="m-0 font-serif text-lg font-bold">Numéro public du site</h3>
                {brouillon.telephone && (
                  <span className={v2.pastilleAttention}>
                    {brouillon.telephone.mode === 'retirer'
                      ? 'Retrait proposé'
                      : page.telephonePublic
                        ? 'Correction en cours'
                        : 'Ajout en cours'}
                  </span>
                )}
              </div>

              {!page.peutAutoriserTelephone ? (
                <div className="flex flex-col gap-2" data-telephone-delegation-requise>
                  <p className="m-0 text-sm text-muted-foreground">
                    Votre accès permet de proposer ou retirer les dates limites d’inscription de ce
                    site. Pour ajouter, corriger ou retirer le numéro public, il faut un accès{' '}
                    <b>Responsable</b> ou une délégation explicite notée par NTanova auprès de la
                    direction.
                  </p>
                  {brouillon.telephone !== undefined && (
                    <button
                      type="button"
                      className={cn(v2.lien, 'w-fit')}
                      onClick={annulerChangementTel}
                    >
                      Retirer le changement de numéro du brouillon
                    </button>
                  )}
                </div>
              ) : (
                <>
                  {brouillon.telephone === undefined && (
                    <div className="flex flex-wrap gap-2">
                      <button
                        type="button"
                        className={v2.boutonSecondaire}
                        onClick={ouvrirAjoutOuModifTel}
                      >
                        {page.telephonePublic ? 'Corriger le numéro' : 'Ajouter un numéro public'}
                      </button>
                      {page.telephonePublic && (
                        <button
                          type="button"
                          className={cn(v2.lienDanger, 'min-h-12 px-2')}
                          onClick={ouvrirRetraitTel}
                        >
                          Retirer le numéro public
                        </button>
                      )}
                    </div>
                  )}

                  {brouillon.telephone?.mode === 'saisir' && (
                    <div className="flex flex-col gap-3">
                      <div className="flex flex-col gap-1">
                        <label htmlFor={idTel} className="text-sm font-bold">
                          {page.telephonePublic
                            ? 'Nouveau numéro public de ce site'
                            : 'Numéro public de ce site'}
                        </label>
                        <input
                          id={idTel}
                          type="tel"
                          inputMode="tel"
                          autoComplete="tel"
                          placeholder="+242 06 123 45 67"
                          className={v2.champ}
                          value={brouillon.telephone.saisie}
                          aria-describedby={
                            erreurTelChamp ? `${idTelAide} ${idTelErreur}` : idTelAide
                          }
                          aria-invalid={!!erreurTelChamp || undefined}
                          onBlur={() => setTelTouche(true)}
                          onChange={(ev) => {
                            if (brouillon.telephone?.mode !== 'saisir') return;
                            majBrouillon({
                              ...brouillon,
                              telephone: {
                                mode: 'saisir',
                                ...modifierSaisieTelephone(brouillon.telephone, ev.target.value),
                              },
                            });
                          }}
                        />
                        <p id={idTelAide} className="m-0 text-sm text-muted-foreground">
                          Numéro congolais à 9 chiffres (ex. 06 123 45 67) ou format international
                          (+242…).
                        </p>
                      </div>

                      <label htmlFor={idAccord} className={v2.case}>
                        <input
                          id={idAccord}
                          type="checkbox"
                          checked={brouillon.telephone.accord}
                          onChange={(ev) => {
                            if (brouillon.telephone?.mode !== 'saisir') return;
                            majBrouillon({
                              ...brouillon,
                              telephone: {
                                mode: 'saisir',
                                ...basculerAccordTelephone(brouillon.telephone, ev.target.checked),
                              },
                            });
                          }}
                        />
                        <span>
                          Je peux publier ce numéro au nom de l’école.
                          <span className="block text-xs text-muted-foreground">
                            Votre accord est daté du jour de l’envoi ; changer le numéro demande une
                            nouvelle confirmation.
                          </span>
                        </span>
                      </label>

                      {erreurTelChamp && (
                        <p id={idTelErreur} className={v2.erreur} role="alert">
                          {erreurTelChamp}
                        </p>
                      )}

                      <div className="flex flex-wrap gap-3">
                        <button
                          type="button"
                          className={cn(v2.lien, 'w-fit')}
                          onClick={annulerChangementTel}
                        >
                          Annuler le changement de numéro
                        </button>
                        {page.telephonePublic && (
                          <button
                            type="button"
                            className={cn(v2.lienDanger, 'w-fit')}
                            onClick={ouvrirRetraitTel}
                          >
                            Retirer le numéro public à la place
                          </button>
                        )}
                      </div>
                    </div>
                  )}

                  {brouillon.telephone?.mode === 'retirer' && (
                    <div className="flex flex-col gap-2" data-contact-retrait>
                      <div className={v2.bandeAttention} role="status">
                        {page.numeroEnseigne ? (
                          <p className="m-0">
                            Vous proposez de retirer le numéro public. Sur la page famille,{' '}
                            <b>« Appeler » utilisera en repli le numéro lu sur l’enseigne</b> (
                            {afficherTelephone(page.numeroEnseigne)}, tenu par NTanova). Le bouton
                            WhatsApp ne paraîtra plus.
                          </p>
                        ) : (
                          <p className="m-0">
                            Vous proposez de retirer le numéro public. Sans numéro d’enseigne en
                            repli, <b>aucun bouton Appeler ni WhatsApp ne paraîtra</b> sur la page
                            de ce site.
                          </p>
                        )}
                      </div>
                      <div className="flex flex-wrap gap-3">
                        <button
                          type="button"
                          className={cn(v2.lien, 'w-fit')}
                          onClick={annulerChangementTel}
                        >
                          Garder le numéro public
                        </button>
                        <button
                          type="button"
                          className={cn(v2.lien, 'w-fit')}
                          onClick={ouvrirAjoutOuModifTel}
                        >
                          Proposer un autre numéro
                        </button>
                      </div>
                    </div>
                  )}
                </>
              )}
            </fieldset>

            {/* Bloc 2 : Date limite d'inscription par année scolaire */}
            <fieldset className={cn(v2.carte, 'm-0')}>
              <legend className="sr-only">Dates limites d’inscription</legend>
              <div className="flex flex-wrap items-center justify-between gap-2">
                <h3 className="m-0 font-serif text-lg font-bold">Date limite d’inscription</h3>
                {!formulaireDateOuvert && (
                  <button
                    type="button"
                    className={v2.boutonSecondairePetit}
                    onClick={() => ouvrirFormulaireDate()}
                  >
                    Ajouter une date limite
                  </button>
                )}
              </div>

              <p className="m-0 text-sm text-muted-foreground" data-hors-dossiers>
                Ici, uniquement les renseignements publics d’inscription pour ce site. Les dossiers
                individuels des enfants ne passent jamais par Ma page.
              </p>

              {anneesVisibles.length > 0 && (
                <ul
                  className="m-0 flex list-none flex-col divide-y divide-border p-0"
                  aria-label="Dates limites d’inscription du site"
                >
                  {anneesVisibles.map((annee) => {
                    const existante = page.inscriptions.find((d) => d.anneeScolaire === annee);
                    const ch = brouillon.inscriptions.find((d) => d.anneeScolaire === annee);
                    const retraitPropose = ch?.limite === null;
                    const limiteAffichee = ch ? ch.limite : (existante?.limite ?? null);
                    return (
                      <li
                        key={annee}
                        className="flex flex-col gap-2 py-2.5 sm:flex-row sm:items-center sm:justify-between"
                      >
                        <div className="flex flex-col gap-0.5 text-sm">
                          <span className="font-bold">Année {annee}</span>
                          {retraitPropose ? (
                            <span className="text-destructive">
                              Retrait proposé (était jusqu’au{' '}
                              {existante ? dateLongue(existante.limite) : ''})
                            </span>
                          ) : limiteAffichee ? (
                            <span>
                              Jusqu’au <b>{dateLongue(limiteAffichee)}</b>
                              {ch && (
                                <span className="ml-1.5 text-muted-foreground">
                                  ({existante ? 'modifiée' : 'ajoutée'})
                                </span>
                              )}
                            </span>
                          ) : null}
                        </div>
                        <div className="flex flex-wrap gap-2">
                          {!retraitPropose && limiteAffichee && (
                            <button
                              type="button"
                              className={cn(v2.lien, 'min-h-12 text-sm')}
                              onClick={() => ouvrirFormulaireDate(annee, limiteAffichee)}
                            >
                              Modifier
                              <span className="sr-only"> la date limite {annee}</span>
                            </button>
                          )}
                          {ch ? (
                            <button
                              type="button"
                              className={cn(v2.lien, 'min-h-12 text-sm')}
                              onClick={() => annulerChangementDate(annee)}
                            >
                              Annuler
                              <span className="sr-only"> le changement pour {annee}</span>
                            </button>
                          ) : (
                            <button
                              type="button"
                              className={cn(v2.lienDanger, 'min-h-12 text-sm')}
                              onClick={() => retirerDate(annee)}
                            >
                              Retirer
                              <span className="sr-only"> la date limite {annee}</span>
                            </button>
                          )}
                        </div>
                      </li>
                    );
                  })}
                </ul>
              )}

              {formulaireDateOuvert && (
                <div
                  className="flex flex-col gap-3 rounded-lg border border-border bg-muted/40 p-3"
                  data-formulaire-date
                >
                  <div className="flex flex-col gap-1.5">
                    <label htmlFor={idAnnee} className="text-sm font-bold">
                      Année scolaire concernée
                    </label>
                    <div className="flex flex-wrap gap-1.5">
                      {anneesSuggerees.map((a) => (
                        <button
                          key={a}
                          type="button"
                          className={anneeSaisie.trim() === a ? v2.boutonSecondairePetit : v2.puce}
                          aria-pressed={anneeSaisie.trim() === a}
                          onClick={() => {
                            setAnneeSaisie(a);
                            setErreurDate(null);
                          }}
                        >
                          {a}
                        </button>
                      ))}
                    </div>
                    <input
                      id={idAnnee}
                      type="text"
                      maxLength={30}
                      className={v2.champ}
                      value={anneeSaisie}
                      placeholder="Ex. 2026-2027"
                      onChange={(ev) => {
                        setAnneeSaisie(ev.target.value);
                        setErreurDate(null);
                      }}
                    />
                  </div>
                  <div className="flex flex-col gap-1">
                    <label htmlFor={idDate} className="text-sm font-bold">
                      Date limite annoncée
                    </label>
                    <input
                      id={idDate}
                      type="date"
                      min={aujourdhui}
                      className={v2.champ}
                      value={limiteSaisie}
                      aria-invalid={!!erreurDate || undefined}
                      aria-describedby={erreurDate ? idDateErreur : undefined}
                      onChange={(ev) => {
                        setLimiteSaisie(ev.target.value);
                        setErreurDate(null);
                      }}
                    />
                  </div>
                  {erreurDate && (
                    <p id={idDateErreur} className={v2.erreur} role="alert">
                      {erreurDate}
                    </p>
                  )}
                  <div className="flex flex-wrap gap-2">
                    <button type="button" className={v2.boutonSecondaire} onClick={appliquerDate}>
                      Appliquer cette date
                    </button>
                    <button
                      type="button"
                      className={cn(v2.lien, 'min-h-12')}
                      onClick={() => {
                        setFormulaireDateOuvert(false);
                        setErreurDate(null);
                      }}
                    >
                      Fermer
                    </button>
                  </div>
                </div>
              )}
            </fieldset>
          </div>

          {/* Colonne Aperçu famille (à droite sur ordinateur, avant l'envoi sur téléphone) */}
          <div className="flex min-w-0 flex-col gap-4">
            <section
              className={cn(v2.carte, 'border-2')}
              aria-labelledby="contact-apercu-famille"
              data-apercu-famille
            >
              <h3 id="contact-apercu-famille" className="m-0 font-serif text-lg font-bold">
                Ce que verront les familles
              </h3>
              <p className="m-0 text-sm text-muted-foreground">
                Site : <b>{page.etablissement}</b> · {nomSite}
              </p>

              {/* Boutons famille simulés selon les mêmes règles que `FicheEcole.astro` */}
              <div className="flex flex-wrap gap-2" data-boutons-famille>
                {actionsFamille.whatsapp && (
                  <span
                    className="inline-flex min-h-11 items-center gap-1.5 rounded-lg border border-border bg-card px-3 py-2 text-sm font-bold"
                    data-apercu-whatsapp
                  >
                    <IconeMessage className="size-4" aria-hidden />
                    WhatsApp
                  </span>
                )}
                {actionsFamille.numeroAppel && (
                  <span
                    className="inline-flex min-h-11 items-center gap-1.5 rounded-lg border border-border bg-card px-3 py-2 text-sm font-bold"
                    data-apercu-appeler
                  >
                    <IconeTelephone className="size-4" aria-hidden />
                    Appeler · {afficherTelephone(actionsFamille.numeroAppel)}
                  </span>
                )}
                {!actionsFamille.numeroAppel && !actionsFamille.whatsapp && (
                  <p className="m-0 text-sm text-muted-foreground" data-apercu-sans-telephone>
                    Aucun bouton Appeler ni WhatsApp.
                  </p>
                )}
              </div>

              {sourceApercu && (
                <p className="m-0 text-xs text-muted-foreground" data-apercu-source>
                  {sourceApercu}
                </p>
              )}
              {actionsFamille.noteWhatsapp && (
                <p className="m-0 text-xs text-muted-foreground" data-apercu-note-whatsapp>
                  {actionsFamille.noteWhatsapp}
                </p>
              )}

              <div className="border-t border-border pt-2" data-apercu-inscriptions>
                {prochaineApercu ? (
                  <div className="flex flex-col gap-2">
                    <div
                      className={cn(v2.bandeAttention, 'flex-col items-start gap-0.5')}
                      data-apercu-date-visible
                    >
                      <b className="text-sm">
                        Inscriptions jusqu’au {dateLongue(prochaineApercu.limite)}
                      </b>
                      <span className="text-xs">
                        Année {prochaineApercu.anneeScolaire} · seule échéance affichée à la
                        prochaine construction.
                      </span>
                    </div>
                    {repartitionApercu.autresAVenir.length > 0 && (
                      <div
                        className="rounded-lg border border-border bg-muted/40 px-3 py-2 text-xs text-muted-foreground"
                        data-apercu-autres-dates
                      >
                        <p className="m-0 font-bold text-foreground">
                          {repartitionApercu.autresAVenir.length > 1
                            ? 'Autres dates enregistrées (non affichées tant que la précédente n’est pas passée)'
                            : 'Autre date enregistrée (non affichée tant que la précédente n’est pas passée)'}
                        </p>
                        <ul className="m-0 mt-1 flex list-none flex-col gap-0.5 p-0">
                          {repartitionApercu.autresAVenir.map((d) => (
                            <li key={d.anneeScolaire}>
                              <b>{d.anneeScolaire}</b> : jusqu’au {dateLongue(d.limite)}
                            </li>
                          ))}
                        </ul>
                      </div>
                    )}
                  </div>
                ) : (
                  <p className="m-0 text-sm text-muted-foreground">
                    Aucune date limite d’inscription affichée sur la page.
                  </p>
                )}
              </div>

              {commence && (
                <div className="border-t border-border pt-2">
                  <p className="m-0 mb-1 text-xs font-bold tracking-[0.06em] text-muted-foreground uppercase">
                    Changements proposés
                  </p>
                  <ResumeContact
                    p={{ depart: departBase, propose: proposeCourant }}
                    numeroEnseigne={page.numeroEnseigne}
                  />
                </div>
              )}
            </section>

            {essaye &&
              erreurGlobale &&
              erreurGlobale !== erreurTelChamp &&
              !(envoi.etat === 'erreur' && envoi.phrase === erreurGlobale) && (
                <p className={v2.erreur} role="alert">
                  {erreurGlobale}
                </p>
              )}
            {envoi.etat === 'erreur' && (
              <p className={v2.erreur} role="alert">
                {envoi.phrase}
              </p>
            )}

            <p className="m-0 text-sm text-muted-foreground">
              NTanova relit avant que les familles le voient. Votre saisie reste dans cet onglet si
              le réseau coupe.
            </p>

            <button
              type="submit"
              className={cn(v2.bouton, 'w-full')}
              disabled={bloque || envoi.etat === 'en_cours' || !commence}
              aria-busy={envoi.etat === 'en_cours' || undefined}
            >
              {envoi.etat === 'en_cours'
                ? 'Envoi…'
                : envoi.etat === 'erreur' && envoi.reessayer
                  ? 'Réessayer l’envoi'
                  : 'Envoyer à NTanova'}
            </button>
          </div>
        </form>
      )}
    </div>
  );
}
