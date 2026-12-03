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
  lienPagePublique,
  memeEnvoi,
  peutRepondre,
  peutRetirer,
  phraseDuRefus,
  phraseRefusProposition,
  propositionSuivie,
  suiviDeLaCorrection,
  type EnvoiHoraires,
  type ReponseEcole,
  type Horaire,
  type PageHoraires,
  type PropositionHoraires,
  type SiteProposable,
} from '../../modele/vitrine-ecole';
import { Bandeau } from '@/ui/v2/formulaire';
import { v2 } from '@/ui/v2/classes';
import { cn } from '@/lib/utils';

// Les mots de la fiche publique (« Le matin seulement », « Le matin · L’après-midi ») : ce que lisent les familles.
const liste = (h: readonly Horaire[]) =>
  h.length ? libellesDesHoraires(h).join(' · ') : 'aucun horaire';

type Lecture =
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

export function MaPage({
  port,
  cle,
  bloque,
  relireAcces,
  siteInitial = null,
  surChoixSite,
  originePublique,
}: {
  port: PortEspaceEcole;
  /** Change quand les accès relus changent : les sites se relisent. */
  cle: string;
  /** Pas de réseau ou accès non vérifiés : rien n'est possible. */
  bloque: boolean;
  relireAcces: () => Promise<void>;
  /** Site déjà choisi dans cet onglet (conservé à l'actualisation ou transmis depuis « Mon compte »). */
  siteInitial?: string | null;
  /** Appelé quand le site affiché change (choix manuel ou repli sur le premier site). */
  surChoixSite?: (siteId: string | null) => void;
  /** L'origine de production (`site` dans `astro.config.mjs`) : « Voir la page publique » y mène, même depuis l'essai. */
  originePublique: string;
}) {
  const [sites, setSites] = useState<SiteProposable[] | null>(null);
  const [siteId, setSiteId] = useState<string | null>(siteInitial);
  const surChoixRef = useRef(surChoixSite);
  useEffect(() => {
    surChoixRef.current = surChoixSite;
  }, [surChoixSite]);

  useEffect(() => {
    const moi = port.compte();
    if (!moi) return;
    let actif = true;
    port
      .sitesProposables()
      .then((s) => {
        if (!actif || port.compte() !== moi) return;
        setSites(s);
        setSiteId((avant) => {
          const choisi =
            avant && s.some((x) => x.siteId === avant)
              ? avant
              : siteInitial && s.some((x) => x.siteId === siteInitial)
                ? siteInitial
                : (s[0]?.siteId ?? null);
          surChoixRef.current?.(choisi);
          return choisi;
        });
      })
      .catch(() => actif && setSites((s) => s ?? []));
    return () => {
      actif = false;
    };
  }, [port, cle, siteInitial]);

  if (!sites || sites.length === 0) return null;
  return (
    <section aria-labelledby="ma-page" className="flex flex-col gap-3">
      <h2 id="ma-page" className="m-0 font-serif text-2xl font-bold">
        Ma page
      </h2>
      <p className="text-sm text-muted-foreground">
        Ce que vous changez part à NTanova pour relecture. Une correction acceptée paraît sur la
        fiche publique à la prochaine mise à jour du site ; NTanova vous confirme ici qu’elle y est.
      </p>
      {sites.length > 1 && (
        <label className="flex flex-col gap-1 text-sm font-bold">
          Le site
          <select
            className={v2.champ}
            value={siteId ?? ''}
            onChange={(ev) => {
              const id = ev.target.value || null;
              setSiteId(id);
              surChoixRef.current?.(id);
            }}
          >
            {sites.map((s) => (
              <option key={s.siteId} value={s.siteId}>
                {s.etablissement} · {s.site}
              </option>
            ))}
          </select>
        </label>
      )}
      {siteId && (
        <Horaires
          key={siteId}
          port={port}
          siteId={siteId}
          bloque={bloque}
          relireAcces={relireAcces}
          originePublique={originePublique}
        />
      )}
    </section>
  );
}

function Horaires({
  port,
  siteId,
  bloque,
  relireAcces,
  originePublique,
}: {
  port: PortEspaceEcole;
  siteId: string;
  bloque: boolean;
  relireAcces: () => Promise<void>;
  originePublique: string;
}) {
  const [lecture, setLecture] = useState<Lecture>({ etat: 'lecture' });
  const [choix, setChoix] = useState<Horaire[]>([]);
  // Les horaires de la fiche sur lesquels les cases ont été posées : des cases différentes sont une saisie en cours.
  const poseesSur = useRef<Horaire[]>([]);
  const choixCourant = useRef<Horaire[]>([]);
  useEffect(() => {
    choixCourant.current = choix;
  }, [choix]);
  /** La fiche a changé pendant une saisie gardée : l'écran le dit. */
  const [ficheChangee, setFicheChangee] = useState(false);
  const [envoi, setEnvoi] = useState<Envoi>({ etat: 'repos' });
  const [essaye, setEssaye] = useState(false);
  const enCours = useRef<EnvoiHoraires | null>(null);
  const lectureEnCours = useRef(0);
  const premiereLecture = useRef(true);

  // La lecture rend son résultat (ou rien, si le compte a changé entre-temps) ; l'appliquer est un autre geste.
  const charger = useCallback(async (): Promise<Lecture | null> => {
    const moi = port.compte();
    if (!moi) return null;
    const lecture = ++lectureEnCours.current;
    const encoreCourante = () => lecture === lectureEnCours.current && port.compte() === moi;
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
   * horaires acceptés).
   */
  const appliquer = (l: Lecture | null, garderChoix = false) => {
    if (!l) return;
    setLecture(l);
    if (l.etat === 'pret') {
      // NTanova a avancé (question, décision) ou la proposition est retirée : « partie chez NTanova » n'est plus vrai.
      setEnvoi((e) =>
        e.etat === 'parti' && l.propositions.some((p) => p.id === e.id && p.statut !== 'envoyee')
          ? { etat: 'repos' }
          : e,
      );
      if (premiereLecture.current || !garderChoix) {
        setChoix(l.page.horaires);
        poseesSur.current = l.page.horaires;
        setFicheChangee(false);
      } else {
        const r = choixApresRelecture(choixCourant.current, poseesSur.current, l.page.horaires);
        if (!r.ficheChangee) poseesSur.current = l.page.horaires;
        setChoix(r.choix);
        setFicheChangee(r.ficheChangee);
      }
      premiereLecture.current = false;
    }
  };
  const lire = async (garderChoix = false) => appliquer(await charger(), garderChoix);

  useEffect(() => {
    let actif = true;
    void charger().then((l) => {
      if (actif) appliquer(l);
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
  }, [charger]);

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
        <button type="button" className={v2.lien} onClick={() => void lire()}>
          Réessayer
        </button>
      </div>
    );

  const { page, propositions } = lecture;
  const suivie = propositionSuivie(propositions);
  const autres = propositions.filter((p) => p !== suivie).slice(0, 5);
  const ouverte = suivie?.statut === 'envoyee' || suivie?.statut === 'precision_demandee';
  const erreur = erreurHoraires(page, choix);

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
      await lire();
    } catch (x) {
      if (port.compte() !== moi) return;
      if (x instanceof ErreurProposition) {
        enCours.current = null;
        setEnvoi({ etat: 'erreur', phrase: phraseRefusProposition[x.refus], reessayer: false });
        if (x.refus === 'sans_mandat') void relireAcces();
        if (x.refus === 'a_relire') await lire(true);
        if (x.refus === 'deja_en_attente' || x.refus === 'suspendu') await lire();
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
    <div className="flex flex-col gap-3">
      <section className={v2.carte} aria-labelledby="rubrique-horaires">
        <h3 id="rubrique-horaires" className="m-0 font-serif text-xl font-bold">
          Horaires
        </h3>
        <p>
          Dans le catalogue : <b>{liste(page.horaires)}</b>.
        </p>
        <p className="text-sm text-muted-foreground">
          {page.publie
            ? 'La page publique affiche la version de la dernière mise en ligne.'
            : 'La publication de cette fiche n’est pas validée dans le catalogue.'}
        </p>
        {page.source && page.ditLe && (
          <p className="text-sm text-muted-foreground">
            {page.source === 'ecole' ? 'Dits par l’école' : 'Notés par NTanova'} le{' '}
            {dateLongue(page.ditLe)}.
          </p>
        )}
      </section>

      {/* Un envoi neuf se lit dans le suivi (« Envoyée à NTanova pour relecture ») ; un envoi rejoué le dit ici. */}
      {envoi.etat === 'parti' && envoi.rejouee && (
        <Bandeau ton="envoye" icone="coche">
          NTanova avait déjà reçu cette correction : elle n’est partie qu’une fois.
        </Bandeau>
      )}

      {suivie && (
        <Suivi
          port={port}
          p={suivie}
          page={page}
          originePublique={originePublique}
          bloque={bloque}
          relire={lire}
        />
      )}

      {!ouverte && !page.entreesOuvertes && (
        <Bandeau ton="attente" icone="alerte">
          NTanova a suspendu les nouvelles corrections pour le moment. Vos propositions déjà
          envoyées restent suivies ici.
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
            <legend className="mb-2 font-bold">Corriger les horaires de ce site</legend>
            {listes.study_shift.map((h) => (
              <label key={h} className={v2.case}>
                <input
                  type="checkbox"
                  checked={choix.includes(h)}
                  onChange={() => {
                    setChoix((c) => basculerHoraire(c, h));
                    if (envoi.etat !== 'en_cours') setEnvoi({ etat: 'repos' });
                  }}
                />
                {libelleHoraire[h]}
              </label>
            ))}
          </fieldset>
          {ficheChangee && envoi.etat !== 'erreur' && (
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
            Votre correction part à NTanova pour relecture. Acceptée, elle paraît sur la fiche
            publique à la prochaine mise à jour du site.
          </p>
          <button
            type="submit"
            className={cn(v2.bouton, 'w-full')}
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

      {autres.length > 0 && (
        <section aria-labelledby="mes-corrections" className="flex flex-col gap-1">
          <h3 id="mes-corrections" className="m-0 text-base font-bold">
            Corrections précédentes
          </h3>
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
