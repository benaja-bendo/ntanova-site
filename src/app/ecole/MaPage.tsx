/**
 * Lot 2 SaaS (ticket 258) : « Ma page · Horaires » dans `/mon-ecole/`. La personne mandatée lit ce que voient les familles,
 * propose une correction et la suit (planches « Ma page » et « Suivi », 29/11). Rien ne s'écrit sur la fiche : la
 * proposition part chez NTanova, qui relit avant de publier. Deuxième PR du lot : la question de NTanova se lit et se
 * répond ici ; la réponse s'ajoute au dialogue sans changer la proposition ; « Sur votre page » attend le constat de la
 * révision exacte à l'URL publique.
 *
 * - La base relit le mandat à chaque appel ; l'écran relit aussi les accès après un refus.
 * - L'envoi porte un identifiant tiré ici, gardé tant que le contenu ne change pas : un double appui ou une réponse perdue
 *   rejoue la même proposition, jamais une deuxième.
 * - Une réponse arrivée après une déconnexion ou un changement de compte est jetée.
 * - Rien n'est gardé hors de la mémoire de l'onglet (règle du téléphone partagé).
 */
import { useCallback, useEffect, useRef, useState } from 'react';
import type { PortEspaceEcole } from '../../modele/espace-ecole';
import { ErreurReseau } from '../../modele/ports';
import { libelleHoraire } from '../../modele/libelles';
import { listes } from '../../modele/listes';
import { dateLongue } from '../../modele/pointe-noire';
import { libellesDesHoraires } from '../../modele/presentation-fiche';
import {
  ErreurProposition,
  basculerHoraire,
  choixApresRelecture,
  erreurHoraires,
  erreurReponse,
  etapesDuSuivi,
  libelleStatutProposition,
  lienFichePublique,
  lienPagePublique,
  memeEnvoi,
  peutRepondre,
  peutRetirer,
  phraseDuRefus,
  phraseRefusProposition,
  correctionOuverte,
  propositionSuivie,
  publicationDesHoraires,
  suiviDeLaCorrection,
  type EnvoiHoraires,
  type ReponseEcole,
  type Horaire,
  type PageHoraires,
  type PropositionHoraires,
} from '../../modele/vitrine-ecole';
import { Bandeau } from '@/ui/v2/formulaire';
import { v2 } from '@/ui/v2/classes';
import { cn } from '@/lib/utils';

// Les mots de la fiche publique (« Le matin seulement », « Le matin · L’après-midi ») : ce que lisent les familles.
const liste = (h: readonly Horaire[]) =>
  h.length ? libellesDesHoraires(h).join(' · ') : 'aucun horaire';

export type Lecture =
  | { etat: 'lecture' }
  | { etat: 'pret'; page: PageHoraires; propositions: PropositionHoraires[] }
  | { etat: 'refus'; phrase: string }
  | { etat: 'erreur'; reseau: boolean };

type Envoi =
  | { etat: 'repos' }
  | { etat: 'en_cours' }
  /** `id` : la proposition partie ; le bandeau la suit tant qu'elle attend la relecture. */
  | { etat: 'parti'; id: string; rejouee: boolean }
  | { etat: 'erreur'; phrase: string; reessayer: boolean };

/** Les saisies non envoyées, par site, dans la mémoire de l'onglet : changer de site puis revenir retrouve le bon formulaire. */
export type Brouillons = Map<string, { choix: Horaire[]; poseesSur: Horaire[] }>;

export interface EtatPageDuSite {
  lecture: Lecture;
  lire: (garderChoix?: boolean) => Promise<void>;
  choix: Horaire[];
  basculer: (h: Horaire) => void;
  ficheChangee: boolean;
  /** Des cases cochées qui ne sont pas la fiche : une correction commencée, pas encore envoyée. */
  saisieEnCours: boolean;
}

/**
 * La page d'un site (lot E) : lue une fois pour l'Accueil, Ma page et Suivi ; relue au retour sur l'écran et quand le
 * réseau revient. Le composant qui l'appelle porte `key={siteId}` : un autre site repart de zéro, sauf sa saisie gardée.
 */
export function usePageDuSite({
  port,
  siteId,
  relireAcces,
  brouillons,
}: {
  port: PortEspaceEcole;
  siteId: string;
  relireAcces: () => Promise<void>;
  brouillons: Brouillons;
}): EtatPageDuSite {
  const brouillon = brouillons.get(siteId);
  const [lecture, setLecture] = useState<Lecture>({ etat: 'lecture' });
  const [choix, setChoix] = useState<Horaire[]>(brouillon?.choix ?? []);
  // Les horaires de la fiche sur lesquels les cases ont été posées : des cases différentes sont une saisie en cours.
  const poseesSur = useRef<Horaire[]>(brouillon?.poseesSur ?? []);
  const choixCourant = useRef<Horaire[]>(choix);
  const [ficheChangee, setFicheChangee] = useState(false);
  const lectureEnCours = useRef(0);
  const premiereLecture = useRef(!brouillon);

  const memes = (a: readonly Horaire[], b: readonly Horaire[]) =>
    a.length === b.length && a.every((h) => b.includes(h));
  const garder = (c: Horaire[]) => {
    choixCourant.current = c;
    if (memes(c, poseesSur.current)) brouillons.delete(siteId);
    else brouillons.set(siteId, { choix: c, poseesSur: poseesSur.current });
  };

  // La lecture rend son résultat (ou rien, si le compte a changé entre-temps) ; l'appliquer est un autre geste.
  const charger = useCallback(async (): Promise<Lecture | null> => {
    const moi = port.compte();
    if (!moi) return null;
    const n = ++lectureEnCours.current;
    const encoreCourante = () => n === lectureEnCours.current && port.compte() === moi;
    try {
      const [page, propositions] = await Promise.all([
        port.pageHoraires(siteId),
        port.propositions(siteId),
      ]);
      return encoreCourante() ? { etat: 'pret', page, propositions } : null;
    } catch (e) {
      if (!encoreCourante()) return null;
      if (e instanceof ErreurProposition) {
        if (e.refus === 'sans_mandat') void relireAcces();
        return { etat: 'refus', phrase: phraseRefusProposition[e.refus] };
      }
      return { etat: 'erreur', reseau: e instanceof ErreurReseau || !navigator.onLine };
    }
  }, [port, siteId, relireAcces]);

  /**
   * `garderChoix` : relecture pendant que la personne est sur l'écran (retour, réseau, refus « a_relire »). Une saisie en
   * cours reste, pour comparer avec la fiche relue ; sinon les cases reprennent la fiche (après une acceptation : les
   * horaires acceptés). Une saisie gardée pour ce site se reprend de même à sa première lecture.
   */
  const appliquer = useCallback(
    (l: Lecture | null, garderChoix = false) => {
      if (!l) return;
      setLecture(l);
      if (l.etat !== 'pret') return;
      if (premiereLecture.current || !garderChoix) {
        poseesSur.current = l.page.horaires;
        setChoix(l.page.horaires);
        garder(l.page.horaires);
        setFicheChangee(false);
      } else {
        const r = choixApresRelecture(choixCourant.current, poseesSur.current, l.page.horaires);
        if (!r.ficheChangee) poseesSur.current = l.page.horaires;
        setChoix(r.choix);
        garder(r.choix);
        setFicheChangee(r.ficheChangee);
      }
      premiereLecture.current = false;
    },
    // eslint-disable-next-line react-hooks/exhaustive-deps
    [siteId],
  );
  const lire = useCallback(
    async (garderChoix = false) => appliquer(await charger(), garderChoix),
    [appliquer, charger],
  );

  useEffect(() => {
    let actif = true;
    // Une saisie gardée pour ce site : la première lecture la compare à la fiche, sans l'effacer.
    const reprise = !premiereLecture.current;
    void charger().then((l) => {
      if (actif) appliquer(l, reprise);
    });
    // Au retour sur l'écran, la décision de NTanova se relit ; une saisie en cours reste.
    const auRetour = () => {
      if (document.visibilityState !== 'visible') return;
      void charger().then((l) => {
        if (actif) appliquer(l, true);
      });
    };
    document.addEventListener('visibilitychange', auRetour);
    addEventListener('online', auRetour);
    return () => {
      actif = false;
      document.removeEventListener('visibilitychange', auRetour);
      removeEventListener('online', auRetour);
    };
  }, [charger, appliquer]);

  return {
    lecture,
    lire,
    choix,
    basculer: (h) => {
      const c = basculerHoraire(choixCourant.current, h);
      setChoix(c);
      garder(c);
    },
    ficheChangee,
    saisieEnCours: lecture.etat === 'pret' && !memes(choix, lecture.page.horaires),
  };
}

/** Lecture en cours, refus ou panne : la phrase, et « Réessayer » quand elle a un sens. */
export function EtatDeLecture({ etat }: { etat: EtatPageDuSite }) {
  const { lecture } = etat;
  if (lecture.etat === 'lecture')
    return (
      <p className="text-muted-foreground" role="status">
        Lecture de votre page…
      </p>
    );
  if (lecture.etat === 'refus')
    return (
      <Bandeau ton="erreur" icone="alerte">
        {lecture.phrase}
      </Bandeau>
    );
  if (lecture.etat === 'erreur')
    return (
      <div className={cn(v2.bandeAttention, 'flex-col')} role="status">
        <p>
          {lecture.reseau
            ? 'Pas de réseau : votre page n’a pas pu être lue.'
            : 'La lecture de votre page a échoué.'}
        </p>
        <button type="button" className={v2.lien} onClick={() => void etat.lire(true)}>
          Réessayer
        </button>
      </div>
    );
  return null;
}

/**
 * « Ma page » (lot E) : les horaires du site choisi tels que les familles les lisent, la fiche publique si elle existe, et
 * la correction à proposer. Une correction déjà chez NTanova se suit dans « Suivi ».
 */
export function MaPage({
  port,
  siteId,
  etat,
  bloque,
  relireAcces,
  originePublique,
  allerSuivi,
}: {
  port: PortEspaceEcole;
  siteId: string;
  etat: EtatPageDuSite;
  /** Pas de réseau ou accès non vérifiés : rien n'est possible. */
  bloque: boolean;
  relireAcces: () => Promise<void>;
  /** L'origine de production (`site` dans `astro.config.mjs`) : « Voir la fiche publique » y mène, même depuis l'essai. */
  originePublique: string;
  allerSuivi: () => void;
}) {
  const [envoi, setEnvoi] = useState<Envoi>({ etat: 'repos' });
  const [essaye, setEssaye] = useState(false);
  const enCours = useRef<EnvoiHoraires | null>(null);
  const { lecture, choix } = etat;

  // NTanova a avancé (question, décision) ou la proposition est retirée : « partie chez NTanova » n'est plus vrai.
  const partie =
    envoi.etat === 'parti' &&
    lecture.etat === 'pret' &&
    lecture.propositions.some((p) => p.id === envoi.id && p.statut === 'envoyee');

  if (lecture.etat !== 'pret') return <EtatDeLecture etat={etat} />;

  const { page, propositions } = lecture;
  const suivie = propositionSuivie(propositions);
  // Revue du fondateur : une correction « à revérifier » est ouverte aussi ; la base refuserait un second envoi.
  const ouverte = correctionOuverte(suivie);
  const erreur = erreurHoraires(page, choix);
  const fiche = lienFichePublique(page, originePublique);
  const publication = publicationDesHoraires(page, suivie);

  const envoyer = async () => {
    setEssaye(true);
    if (erreur || bloque) return;
    const moi = port.compte();
    if (!moi) return;
    const voulu = { siteId, horaires: choix };
    const e: EnvoiHoraires =
      enCours.current && memeEnvoi(enCours.current, voulu)
        ? enCours.current
        : { id: crypto.randomUUID(), siteId, base: page.base, horaires: [...choix] };
    enCours.current = e;
    setEnvoi({ etat: 'en_cours' });
    try {
      const r = await port.proposerHoraires(e);
      if (port.compte() !== moi) return;
      enCours.current = null;
      setEnvoi({ etat: 'parti', id: e.id, rejouee: r.rejouee });
      setEssaye(false);
      await etat.lire();
    } catch (x) {
      if (port.compte() !== moi) return;
      if (x instanceof ErreurProposition) {
        enCours.current = null;
        setEnvoi({ etat: 'erreur', phrase: phraseRefusProposition[x.refus], reessayer: false });
        if (x.refus === 'sans_mandat') void relireAcces();
        if (x.refus === 'a_relire') await etat.lire(true);
        if (x.refus === 'deja_en_attente' || x.refus === 'suspendu') await etat.lire();
      } else {
        // La réponse n'est pas arrivée : la proposition est peut-être partie. Le même identifiant la rejouera.
        setEnvoi({
          etat: 'erreur',
          phrase:
            'La réponse n’est pas arrivée : votre correction est peut-être déjà partie. Réessayez, elle ne partira qu’une fois.',
          reessayer: true,
        });
      }
    }
  };

  return (
    <div className="flex flex-col gap-4">
      <section className={v2.carte} aria-labelledby="rubrique-horaires">
        <h2 id="rubrique-horaires" className={v2.titreSection}>
          Horaires
        </h2>
        <p>
          Enregistrés au catalogue : <b>{liste(page.horaires)}</b>.
        </p>
        {page.source && page.ditLe && (
          <p className="text-sm text-muted-foreground">
            {page.source === 'ecole' ? 'Dits par l’école' : 'Notés par NTanova'} le{' '}
            {dateLongue(page.ditLe)}.
          </p>
        )}
        <p>{publication.phrase}</p>
        {fiche ? (
          <a className={cn(v2.lien, 'w-fit')} href={fiche} target="_blank" rel="noopener">
            Voir la fiche publique<span className="sr-only"> (nouvel onglet)</span>
          </a>
        ) : (
          page.publie && (
            <p className="text-sm text-muted-foreground">
              La fiche publique de ce site n’a pas encore d’adresse.
            </p>
          )
        )}
      </section>

      {partie && (
        <div className={cn(v2.bandeSucces, 'flex-col items-start gap-2')} role="status">
          <p>
            {envoi.etat === 'parti' && envoi.rejouee
              ? 'NTanova avait déjà reçu cette correction : elle n’est partie qu’une fois.'
              : 'Envoyée à NTanova pour relecture. La fiche publique ne change pas avant.'}
          </p>
          <button type="button" className={cn(v2.boutonSecondairePetit)} onClick={allerSuivi}>
            Suivre ma correction
          </button>
        </div>
      )}

      {ouverte && !partie && (
        <section className={v2.carte} aria-label="Correction en cours">
          <p className="m-0 font-bold">
            {suivie?.statut === 'precision_demandee'
              ? 'NTanova vous pose une question sur votre correction.'
              : suivie?.statut === 'acceptee'
                ? 'Votre correction est acceptée. NTanova doit encore confirmer sa mise en ligne.'
                : 'Votre correction est chez NTanova pour relecture.'}
          </p>
          <p className="text-sm text-muted-foreground">
            Une seule correction des horaires à la fois : la suivante pourra partir ensuite.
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
          className={v2.carte}
          onSubmit={(ev) => {
            ev.preventDefault();
            void envoyer();
          }}
        >
          <fieldset className="m-0 flex flex-col gap-1 border-0 p-0">
            <legend className="mb-2 font-serif text-xl font-bold">
              Corriger les horaires de ce site
            </legend>
            {listes.study_shift.map((h) => (
              <label key={h} className={v2.case}>
                <input
                  type="checkbox"
                  checked={choix.includes(h)}
                  onChange={() => {
                    etat.basculer(h);
                    if (envoi.etat !== 'en_cours') setEnvoi({ etat: 'repos' });
                  }}
                />
                {libelleHoraire[h]}
              </label>
            ))}
          </fieldset>
          {etat.ficheChangee && envoi.etat !== 'erreur' && (
            <p className={v2.bandeAttention} role="status">
              La fiche a changé pendant votre saisie : dans le catalogue, {liste(page.horaires)}.
              Vos cases sont gardées ; vérifiez-les avant d’envoyer.
            </p>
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
          <p className="text-sm text-muted-foreground">
            NTanova relit avant de publier. Vous suivrez la relecture dans « Suivi ».
          </p>
          <button
            type="submit"
            className={cn(v2.bouton, 'w-full lg:w-fit')}
            disabled={bloque || envoi.etat === 'en_cours'}
            aria-busy={envoi.etat === 'en_cours' || undefined}
          >
            {envoi.etat === 'en_cours'
              ? 'Envoi…'
              : envoi.etat === 'erreur' && envoi.reessayer
                ? 'Réessayer l’envoi'
                : 'Envoyer à NTanova'}
          </button>
        </form>
      )}
    </div>
  );
}

/**
 * « Suivi » (lot E) : la dernière correction, ses échanges avec NTanova et l'historique. Au premier passage, une phrase
 * suffit.
 */
export function SuiviDuSite({
  port,
  etat,
  bloque,
  originePublique,
  allerPage,
}: {
  port: PortEspaceEcole;
  etat: EtatPageDuSite;
  bloque: boolean;
  originePublique: string;
  allerPage: () => void;
}) {
  const { lecture } = etat;
  if (lecture.etat !== 'pret') return <EtatDeLecture etat={etat} />;
  const { page, propositions } = lecture;
  const suivie = propositionSuivie(propositions);
  const autres = propositions.filter((p) => p !== suivie).slice(0, 5);
  return (
    <div className="flex flex-col gap-4">
      {suivie ? (
        <Suivi
          port={port}
          p={suivie}
          page={page}
          originePublique={originePublique}
          bloque={bloque}
          relire={() => etat.lire()}
        />
      ) : (
        <section className={v2.carte} aria-label="Vos corrections">
          <p className="m-0">Vous retrouverez ici vos corrections.</p>
          <button
            type="button"
            className={cn(v2.boutonSecondaire, 'w-full lg:w-fit')}
            onClick={allerPage}
          >
            Gérer ma page
          </button>
        </section>
      )}
      {autres.length > 0 && (
        <section aria-labelledby="mes-corrections" className={v2.carte}>
          <h2 id="mes-corrections" className={v2.titreSection}>
            Corrections précédentes
          </h2>
          <ul className="m-0 flex list-none flex-col p-0">
            {autres.map((p) => {
              const refus = phraseDuRefus(p);
              return (
                <li key={p.id} className="flex flex-col border-t border-border py-2 text-sm">
                  <span>
                    {liste(p.depart)} → <b>{liste(p.propose)}</b>
                  </span>
                  <span className="text-muted-foreground">
                    {libelleStatutProposition[p.statut]} · envoyée le {dateLongue(p.envoyeeLe)}
                    {p.mienne ? ' par vous' : ''}
                  </span>
                  {refus && <span>NTanova : « {refus} »</span>}
                </li>
              );
            })}
          </ul>
        </section>
      )}
    </div>
  );
}

function Suivi({
  port,
  p,
  page,
  originePublique,
  bloque,
  relire,
}: {
  port: PortEspaceEcole;
  p: PropositionHoraires;
  page: PageHoraires;
  originePublique: string;
  bloque: boolean;
  relire: () => Promise<void>;
}) {
  const [retrait, setRetrait] = useState<'repos' | 'confirmer' | 'en_cours' | string>('repos');
  const etat = suiviDeLaCorrection(p, page);
  const lien = lienPagePublique(p, page, originePublique);
  const retirer = async () => {
    const moi = port.compte();
    setRetrait('en_cours');
    try {
      await port.retirerProposition(p.id, p.version);
      if (port.compte() !== moi) return;
      setRetrait('repos');
      await relire();
    } catch (x) {
      if (port.compte() !== moi) return;
      setRetrait(
        x instanceof ErreurProposition
          ? phraseRefusProposition[x.refus]
          : 'Le retrait n’a pas abouti : vérifiez le réseau, puis réessayez.',
      );
      if (x instanceof ErreurProposition) await relire();
    }
  };
  return (
    <section
      className={cn(v2.carte, 'border-2')}
      aria-label="Votre dernière correction"
      data-suivi={p.statut}
      data-qui-agit={etat.qui}
    >
      <p className="m-0">
        <span
          className={
            etat.qui === 'ecole'
              ? v2.pastilleAttention
              : p.statut === 'en_ligne'
                ? v2.pastilleSucces
                : v2.pastilleNeutre
          }
        >
          {etat.titre}
        </span>
      </p>
      <p className="m-0 font-bold" aria-live="polite">
        {etat.phrase}
      </p>
      <p>
        {liste(p.depart)} → <b>{liste(p.propose)}</b>
      </p>
      {p.dialogue.length > 0 ? (
        <ol aria-label="Échanges avec NTanova" className="m-0 flex list-none flex-col gap-2 p-0">
          {p.dialogue.map((m) => (
            <li
              key={m.id}
              className={
                m.auteur === 'ntanova' ? v2.bandeAttention : 'border-l-4 border-border pl-3'
              }
            >
              <span className="block text-xs text-muted-foreground">
                {m.auteur === 'ntanova' ? 'NTanova' : 'Votre école'} · {dateLongue(m.le)}
              </span>
              « {m.texte} »
            </li>
          ))}
        </ol>
      ) : (
        p.message && <p className={v2.bandeAttention}>NTanova : « {p.message} »</p>
      )}
      {peutRepondre(p) && <Repondre port={port} p={p} bloque={bloque} relire={relire} />}
      <ol aria-label="Où en est votre correction" className="m-0 flex list-none flex-col gap-2 p-0">
        {etapesDuSuivi(p).map((e) => (
          <li key={e.titre} className="flex items-center gap-2 text-sm" data-etape={e.etat}>
            <span aria-hidden="true">
              {e.etat === 'fait' ? '✓' : e.etat === 'encours' ? '…' : '○'}
            </span>
            <span className={e.etat === 'avenir' ? 'text-muted-foreground' : 'font-bold'}>
              {e.titre}
            </span>
            <span className="sr-only">
              {e.etat === 'fait' ? ' : fait' : e.etat === 'encours' ? ' : en cours' : ' : à venir'}
            </span>
          </li>
        ))}
      </ol>
      <p className="text-sm text-muted-foreground">
        Envoyée le {dateLongue(p.envoyeeLe)}
        {p.mienne ? ' par vous' : ' par une autre personne de l’école'}.
        {p.enLigneLe && <> Constatée sur votre page le {dateLongue(p.enLigneLe)}.</>}
      </p>
      {lien && (
        <a className={cn(v2.boutonSecondaire, 'w-fit')} href={lien} target="_blank" rel="noopener">
          Voir la page publique
        </a>
      )}
      {peutRetirer(p) &&
        (retrait === 'confirmer' ? (
          <div className="flex flex-wrap gap-2">
            <button
              type="button"
              className={v2.boutonRefusPetit}
              disabled={bloque}
              onClick={() => void retirer()}
            >
              Oui, retirer
            </button>
            <button
              type="button"
              className={v2.boutonSecondairePetit}
              onClick={() => setRetrait('repos')}
            >
              Garder
            </button>
          </div>
        ) : (
          <button
            type="button"
            className={cn(v2.lienDanger, 'w-fit')}
            disabled={bloque || retrait === 'en_cours'}
            onClick={() => setRetrait('confirmer')}
          >
            {retrait === 'en_cours' ? 'Retrait…' : 'Retirer ma proposition'}
          </button>
        ))}
      {retrait !== 'repos' && retrait !== 'confirmer' && retrait !== 'en_cours' && (
        <p className={v2.erreur} role="alert">
          {retrait}
        </p>
      )}
    </section>
  );
}

/**
 * Répondre à la question de NTanova. L'identifiant de la réponse est tiré ici et gardé tant que le texte ne change pas :
 * un double appui ou une réponse perdue ne l'écrit qu'une fois. Le texte reste dans l'onglet seulement.
 */
function Repondre({
  port,
  p,
  bloque,
  relire,
}: {
  port: PortEspaceEcole;
  p: PropositionHoraires;
  bloque: boolean;
  relire: () => Promise<void>;
}) {
  const [texte, setTexte] = useState('');
  const [essaye, setEssaye] = useState(false);
  const [etat, setEtat] = useState<
    | { etat: 'repos' }
    | { etat: 'en_cours' }
    | { etat: 'erreur'; phrase: string; reessayer: boolean }
  >({ etat: 'repos' });
  const enCours = useRef<ReponseEcole | null>(null);
  const erreur = erreurReponse(texte);

  const envoyer = async () => {
    setEssaye(true);
    if (erreur || bloque) return;
    const moi = port.compte();
    if (!moi) return;
    const voulu = texte.trim();
    const r: ReponseEcole =
      enCours.current && enCours.current.texte === voulu && enCours.current.propositionId === p.id
        ? enCours.current
        : { id: crypto.randomUUID(), propositionId: p.id, version: p.version, texte: voulu };
    enCours.current = r;
    setEtat({ etat: 'en_cours' });
    try {
      await port.repondreProposition(r);
      if (port.compte() !== moi) return;
      enCours.current = null;
      setEtat({ etat: 'repos' });
      await relire();
    } catch (x) {
      if (port.compte() !== moi) return;
      if (x instanceof ErreurProposition) {
        enCours.current = null;
        setEtat({
          etat: 'erreur',
          phrase:
            x.refus === 'saisie'
              ? 'Votre réponse doit compter de 3 à 1 000 caractères.'
              : x.refus === 'a_relire'
                ? 'NTanova a changé cette proposition depuis votre lecture. Relisez-la.'
                : phraseRefusProposition[x.refus],
          reessayer: false,
        });
        if (x.refus !== 'saisie') await relire();
      } else {
        setEtat({
          etat: 'erreur',
          phrase:
            'La réponse n’est pas arrivée : votre message est peut-être déjà parti. Réessayez, il ne partira qu’une fois.',
          reessayer: true,
        });
      }
    }
  };

  return (
    <form
      className="flex flex-col gap-2"
      onSubmit={(ev) => {
        ev.preventDefault();
        void envoyer();
      }}
    >
      <label className="flex flex-col gap-1 text-sm font-bold">
        Votre réponse à NTanova
        <textarea
          className={v2.champ}
          rows={3}
          maxLength={1000}
          value={texte}
          onChange={(ev) => {
            setTexte(ev.target.value);
            if (etat.etat !== 'en_cours') setEtat({ etat: 'repos' });
          }}
        />
      </label>
      {essaye && erreur && (
        <p className={v2.erreur} role="alert">
          {erreur}
        </p>
      )}
      {etat.etat === 'erreur' && (
        <p className={v2.erreur} role="alert">
          {etat.phrase}
        </p>
      )}
      <p className="text-sm text-muted-foreground">
        Votre correction reste la même. Pour changer les horaires proposés, retirez-la puis
        envoyez-en une nouvelle.
      </p>
      <button
        type="submit"
        className={cn(v2.bouton, 'w-full')}
        disabled={bloque || etat.etat === 'en_cours'}
        aria-busy={etat.etat === 'en_cours' || undefined}
      >
        {etat.etat === 'en_cours'
          ? 'Envoi…'
          : etat.etat === 'erreur' && etat.reessayer
            ? 'Réessayer l’envoi'
            : 'Répondre à NTanova'}
      </button>
    </form>
  );
}
