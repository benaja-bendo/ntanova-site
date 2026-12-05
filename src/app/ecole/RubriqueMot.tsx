/**
 * Lot C2-a (ticket 288) : « Ma page · Mot de la direction » dans `/mon-ecole/` (planches `Cn-p2-modifier-tel` et
 * `Cn-p2-editeur-*`, adaptées). Le mot est COMMUN à l'établissement : il paraît sur chaque page publiée et confirmée par la
 * direction de ses sites. La personne lit le mot du catalogue, écrit le sien (ou propose le retrait), voit avant l'envoi
 * sur quelles pages il paraîtra et sur lesquelles non, puis l'envoie à NTanova. Rien ne s'écrit sur la fiche : NTanova
 * relit, accepte, puis constate la mise en ligne.
 *
 * - Seul un accès à tout l'établissement propose le mot (`proposer_commun`) ; un accès limité à un site le lit, sans
 *   bouton d'envoi, et l'écran dit pourquoi.
 * - Le texte reste dans la mémoire de l'onglet (`brouillons`), jamais dans un stockage ; l'envoi porte un identifiant gardé
 *   tant que le contenu ne change pas (double appui, réponse perdue : une seule proposition).
 * - Un mot changé au catalogue sous le texte en cours se dit ; rien ne part avant que la personne l'ait relu. L'envoi porte
 *   la version de départ du texte : la base refuse un départ dépassé.
 */
import { useId, useRef, useState } from 'react';
import { nomCourtDuSite, nomHumainDuSite, type PortEspaceEcole } from '../../modele/espace-ecole';
import {
  LONGUEUR_MAX_MOT,
  erreurMot,
  memeEnvoiMot,
  motAttendUneConfirmation,
  motDeLaBase,
  ouLeMotParait,
  signes,
  texteDuMot,
  type EnvoiMot,
  type PageMot,
  type PropositionMot,
  type SiteDuMot,
} from '../../modele/mot-propose';
import { dateLongue } from '../../modele/pointe-noire';
import {
  ErreurProposition,
  correctionOuverte,
  phraseRefusProposition,
  propositionSuivie,
} from '../../modele/vitrine-ecole';
import { Bandeau } from '@/ui/v2/formulaire';
import { v2 } from '@/ui/v2/classes';
import { cn } from '@/lib/utils';
import { DemanderLAccesEtablissement } from './DemanderAcces';

export interface SaisieMot {
  /** Le texte en cours ; `null` : le retrait proposé ; `undefined` : rien de commencé. */
  texte: string | null | undefined;
  poser: (t: string | null) => void;
  vider: () => void;
  /** Le mot du catalogue a changé sous le texte en cours. */
  ficheChangee: boolean;
  /** La version de départ du texte en cours, telle que la base l'a rendue ; `null` : rien n'a encore été lu. */
  depart: unknown;
  /** La personne a relu le nouveau mot du catalogue : son texte se pose dessus. */
  confirmer: () => void;
}

type Envoi =
  | { etat: 'repos' }
  | { etat: 'en_cours' }
  | { etat: 'parti'; id: string; rejouee: boolean }
  | { etat: 'erreur'; phrase: string; reessayer: boolean };

const PHRASE_RELIRE = 'Relisez le mot du catalogue, qui a changé, puis confirmez votre texte.';

const pourquoiPas = (s: SiteDuMot) =>
  `${nomCourtDuSite(s.site)} (${s.publie ? 'page non confirmée' : 'page pas encore publiée'})`;

/** « Commun à tout l'établissement (N sites) » ; sur quelles pages il paraîtra, et sur lesquelles non. */
export function OuParaitLeMot({
  sites,
  listeComplete = true,
}: {
  sites: readonly SiteDuMot[];
  listeComplete?: boolean;
}) {
  const { parait, neParaitPas } = ouLeMotParait(sites);
  return (
    <div className="flex flex-col gap-1 text-sm" data-ou-parait-le-mot>
      <p className="m-0 font-bold">
        Commun à tout l’établissement
        {listeComplete && ` (${sites.length} site${sites.length > 1 ? 's' : ''})`}
      </p>
      {parait.length > 0 ? (
        <p className="m-0" data-parait>
          Paraîtra sur : {parait.map((s) => nomCourtDuSite(s.site)).join(', ')}.
        </p>
      ) : listeComplete ? (
        <p className="m-0" data-parait-nulle-part>
          Accepté, il n’apparaîtra sur aucune page tant qu’aucune n’est confirmée par la direction.
        </p>
      ) : null}
      {neParaitPas.length > 0 && (
        <p className="m-0 text-muted-foreground" data-ne-parait-pas>
          Pas sur : {neParaitPas.map(pourquoiPas).join(', ')}.
        </p>
      )}
    </div>
  );
}

/** Le mot d'une proposition : avant, puis ce qui est proposé (ou le retrait). */
export function ResumeMot({ p }: { p: Pick<PropositionMot, 'depart' | 'propose'> }) {
  return (
    <dl className="m-0 flex flex-col gap-2 text-sm">
      <div>
        <dt className="text-muted-foreground">Avant</dt>
        <dd className="m-0 break-words">
          {p.depart.texte ? `« ${p.depart.texte} »` : 'Aucun mot de la direction.'}
        </dd>
      </div>
      <div>
        <dt className="text-muted-foreground">Proposé</dt>
        <dd className="m-0 font-bold break-words">
          {p.propose ? `« ${p.propose} »` : 'Retirer le mot de la direction.'}
        </dd>
      </div>
    </dl>
  );
}

/**
 * La rubrique « Mot de la direction » : le mot du catalogue, l'éditeur (ou la raison de son absence), l'aperçu, l'envoi.
 * Une correction déjà chez NTanova se suit dans « Suivi » : une seule à la fois pour tout l'établissement.
 */
export function RubriqueMot({
  port,
  siteId,
  page,
  propositions,
  saisie,
  bloque,
  relireAcces,
  relire,
  allerSuivi,
  aide,
}: {
  port: PortEspaceEcole;
  siteId: string;
  page: PageMot;
  /** Contact : le chemin pour demander l'accès à tout l'établissement (lecture seule). */
  aide: string;
  propositions: PropositionMot[];
  saisie: SaisieMot;
  bloque: boolean;
  relireAcces: (avis?: string) => Promise<void>;
  relire: (garderChoix?: boolean) => Promise<void>;
  allerSuivi: () => void;
}) {
  const [envoi, setEnvoi] = useState<Envoi>({ etat: 'repos' });
  const [essaye, setEssaye] = useState(false);
  const enCours = useRef<EnvoiMot | null>(null);
  const idChamp = useId();
  const idCompteur = useId();

  const suivie = propositionSuivie(propositions);
  const attendConfirmation = motAttendUneConfirmation(suivie?.statut, page.sites);
  const ouverte = correctionOuverte(suivie) && !attendConfirmation;
  const retrait = saisie.texte === null;
  const valeur = saisie.texte ?? (retrait ? '' : (page.texte ?? ''));
  const commence = saisie.texte !== undefined;
  const voulu = retrait ? null : valeur;
  const erreur = commence ? erreurMot(page, voulu) : null;
  const nombre = signes(texteDuMot(valeur));
  const ancien = saisie.ficheChangee ? motDeLaBase(saisie.depart).texte : null;
  const partie =
    envoi.etat === 'parti' && propositions.some((p) => p.id === envoi.id && p.statut === 'envoyee');

  const ecrire = (t: string | null) => {
    // L’espace qui termine une saisie peut précéder un nouveau mot. La validation normalise le texte à l’envoi.
    if (t === (page.texte ?? '')) saisie.vider();
    else saisie.poser(t);
    if (envoi.etat !== 'en_cours') setEnvoi({ etat: 'repos' });
  };

  const envoyer = async () => {
    setEssaye(true);
    if (!commence || erreur || bloque) return;
    if (saisie.ficheChangee)
      return setEnvoi({ etat: 'erreur', phrase: PHRASE_RELIRE, reessayer: false });
    const moi = port.compte();
    if (!moi) return;
    const base = saisie.depart ?? page.base;
    const texte = voulu === null ? null : texteDuMot(voulu);
    const e: EnvoiMot =
      enCours.current && memeEnvoiMot(enCours.current, { siteId, texte })
        ? enCours.current
        : { id: crypto.randomUUID(), siteId, base, texte };
    enCours.current = e;
    setEnvoi({ etat: 'en_cours' });
    try {
      const r = await port.proposerMot(e);
      if (port.compte() !== moi) return;
      enCours.current = null;
      saisie.vider();
      setEnvoi({ etat: 'parti', id: e.id, rejouee: r.rejouee });
      setEssaye(false);
      await relire();
    } catch (x) {
      if (port.compte() !== moi) return;
      if (x instanceof ErreurProposition) {
        enCours.current = null;
        if (x.refus === 'sans_mandat') {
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
            'La réponse n’est pas arrivée : votre mot est peut-être déjà parti. Réessayez, il ne partira qu’une fois.',
          reessayer: true,
        });
      }
    }
  };

  return (
    <div className="flex flex-col gap-4">
      <section className={v2.carte} aria-labelledby="rubrique-mot">
        <h2 id="rubrique-mot" tabIndex={-1} className={cn(v2.titreSection, 'outline-none')}>
          Mot de la direction
        </h2>
        <p className="m-0 text-sm text-muted-foreground">Enregistré au catalogue :</p>
        {page.texte ? (
          <figure className="m-0 flex flex-col gap-1" data-mot-catalogue>
            <blockquote className="m-0 border-l-4 border-border pl-3 break-words">
              « {page.texte} »
            </blockquote>
            <figcaption className="text-sm text-muted-foreground">
              {page.ditLe ? `Remis le ${dateLongue(page.ditLe)}` : 'Remis'}
              {page.source === 'ecole'
                ? ', proposé par l’école depuis cet espace.'
                : page.source === 'administration'
                  ? ', recueilli par NTanova.'
                  : '.'}
            </figcaption>
          </figure>
        ) : (
          <p className="m-0">Aucun mot de la direction n’est enregistré.</p>
        )}
        <OuParaitLeMot sites={page.sites} listeComplete={page.peutProposer} />
      </section>

      {!page.peutProposer && (
        <section
          className={v2.carte}
          aria-label="Pourquoi vous ne pouvez pas le proposer"
          data-mot-lecture-seule
        >
          <p className="m-0 font-bold">Vous pouvez lire ce mot, pas le proposer.</p>
          <p className="m-0">
            Le mot de la direction vaut pour tout l’établissement. Votre accès est limité{' '}
            {nomHumainDuSite(page.site) ? `au site ${nomHumainDuSite(page.site)}` : 'à ce site'} :
            seule une personne qui a l’accès à tout l’établissement peut proposer un nouveau mot à
            NTanova.
          </p>
          <DemanderLAccesEtablissement aide={aide} />
        </section>
      )}

      {partie && (
        <div className={cn(v2.bandeSucces, 'flex-col items-start gap-2')} role="status">
          <p>
            {envoi.etat === 'parti' && envoi.rejouee
              ? 'NTanova avait déjà reçu ce mot : il n’est parti qu’une fois.'
              : 'Envoyé à NTanova pour relecture. Votre page ne change pas avant.'}
          </p>
          <button type="button" className={v2.boutonSecondairePetit} onClick={allerSuivi}>
            Suivre ma correction
          </button>
        </div>
      )}

      {page.peutProposer && (ouverte || attendConfirmation) && !partie && (
        <section className={v2.carte} aria-label="Correction en cours">
          <p className="m-0 font-bold">
            {suivie?.statut === 'precision_demandee'
              ? 'NTanova vous pose une question sur votre mot.'
              : attendConfirmation
                ? 'Votre mot est accepté. Il pourra paraître après la confirmation d’une page.'
                : suivie?.statut === 'acceptee'
                  ? 'Votre mot est accepté. NTanova doit encore confirmer sa mise en ligne.'
                  : 'Votre mot est chez NTanova pour relecture.'}
          </p>
          {suivie && <ResumeMot p={suivie} />}
          <p className="text-sm text-muted-foreground">
            {attendConfirmation
              ? 'Vous pouvez proposer un autre mot avant cette confirmation.'
              : 'Un seul mot à la fois pour tout l’établissement : le suivant pourra partir ensuite.'}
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

      {page.peutProposer && !ouverte && !page.entreesOuvertes && (
        <Bandeau ton="attente" icone="alerte">
          NTanova a suspendu les nouvelles corrections pour le moment. Vos propositions déjà
          envoyées restent suivies dans « Suivi ».
        </Bandeau>
      )}

      {page.peutProposer && !ouverte && page.entreesOuvertes && (
        <form
          className="flex flex-col gap-4"
          aria-labelledby="mot-corriger"
          onSubmit={(ev) => {
            ev.preventDefault();
            void envoyer();
          }}
        >
          <section className={v2.carte}>
            <h2 id="mot-corriger" className={v2.titreSection}>
              {page.texte ? 'Modifier le mot' : 'Ajouter un mot de la direction'}
            </h2>
            {saisie.ficheChangee && (
              <div className={cn(v2.bandeAttention, 'flex-col items-start gap-2')} role="alert">
                <p className="m-0">
                  Le mot du catalogue a changé depuis le début de votre saisie.
                  {ancien !== null && <> Avant : « {ancien} ».</>} Aujourd’hui :{' '}
                  {page.texte ? `« ${page.texte} »` : 'aucun mot'}.
                </p>
                <button
                  type="button"
                  className={v2.boutonSecondairePetit}
                  onClick={() => {
                    saisie.confirmer();
                    setEnvoi({ etat: 'repos' });
                  }}
                >
                  J’ai relu, garder mon texte
                </button>
              </div>
            )}
            {retrait ? (
              <div className="flex flex-col gap-2" data-mot-retrait>
                <p className="m-0 font-bold">
                  Vous proposez de retirer le mot de la direction de vos pages.
                </p>
                <button
                  type="button"
                  className={cn(v2.lien, 'w-fit')}
                  onClick={() => saisie.vider()}
                >
                  Garder le mot, ou en écrire un autre
                </button>
              </div>
            ) : (
              <>
                <label htmlFor={idChamp} className="text-sm font-bold">
                  Votre mot
                </label>
                <textarea
                  id={idChamp}
                  className={v2.champ}
                  rows={6}
                  value={valeur}
                  aria-describedby={idCompteur}
                  aria-invalid={(essaye && !!erreur) || undefined}
                  onChange={(ev) => ecrire(ev.target.value)}
                />
                <p
                  id={idCompteur}
                  className={cn(
                    'm-0 text-sm',
                    nombre > LONGUEUR_MAX_MOT
                      ? 'font-bold text-destructive'
                      : 'text-muted-foreground',
                  )}
                >
                  {nombre} / {LONGUEUR_MAX_MOT} signes
                </p>
                {page.texte && (
                  <button
                    type="button"
                    className={cn(v2.lienDanger, 'w-fit text-sm')}
                    onClick={() => ecrire(null)}
                  >
                    Proposer de retirer le mot
                  </button>
                )}
              </>
            )}
            <p className="m-0 text-sm text-muted-foreground">
              Votre texte reste dans cet onglet si le réseau coupe, nulle part ailleurs. NTanova
              relit avant que les familles le voient.
            </p>
          </section>

          {commence && (
            <section className={cn(v2.carte, 'border-2')} aria-labelledby="mot-apercu">
              <h2 id="mot-apercu" className={v2.titreSection}>
                Aperçu avant envoi
              </h2>
              <ResumeMot
                p={{
                  depart: { texte: page.texte, ditLe: page.ditLe },
                  propose: voulu && texteDuMot(voulu),
                }}
              />
              <OuParaitLeMot sites={page.sites} />
            </section>
          )}

          {essaye && erreur && (
            <p className={v2.erreur} role="alert">
              {erreur}
            </p>
          )}
          {envoi.etat === 'erreur' && (
            <p className={v2.erreur} role="alert">
              {envoi.phrase}
            </p>
          )}
          <button
            type="submit"
            className={cn(v2.bouton, 'w-full lg:w-fit')}
            disabled={bloque || envoi.etat === 'en_cours' || !commence}
            aria-busy={envoi.etat === 'en_cours' || undefined}
          >
            {envoi.etat === 'en_cours'
              ? 'Envoi…'
              : envoi.etat === 'erreur' && envoi.reessayer
                ? 'Réessayer l’envoi'
                : retrait
                  ? 'Proposer le retrait à NTanova'
                  : 'Envoyer à NTanova'}
          </button>
        </form>
      )}
    </div>
  );
}
