/**
 * Lot 2 SaaS, deuxième PR (ticket 258) : « Corrections », la relecture par NTanova des corrections de page proposées par
 * les écoles (planche « Relecture »). Quatre files : à relire, chez l'école, à mettre en ligne, traitées.
 *
 * - Préciser et refuser disent une phrase que l'école lira ; accepter n'écrit que les horaires (la base relit la fiche).
 * - « Constater la mise en ligne » lit la fiche servie à son URL publique : « en ligne » seulement si la révision exacte
 *   acceptée y est servie. Une construction échouée laisse la correction « à mettre en ligne ».
 * - Chaque geste porte la version lue : une réponse de l'école ou un rattachement arrivés entre-temps demandent de relire.
 * - Lot D des retours du 03/12 : trois temps relevés à part (relecture, attente de la construction, construction →
 *   constat), pour mesurer ; rien n'en est promis à l'école. Seule l'adresse de production fait foi : un constat sur essai
 *   est refusé par la base et la correction reste à mettre en ligne.
 */
import { useCallback, useEffect, useRef, useState } from 'react';
import type { PortAdministration } from '../../modele/ports';
import { ErreurDecision, ErreurIntrouvable, ErreurReseau } from '../../modele/ports';
import { dateLongue } from '../../modele/pointe-noire';
import { libellesDesHoraires } from '../../modele/presentation-fiche';
import { libelleStatutProposition, type Horaire } from '../../modele/vitrine-ecole';
import {
  FILES_RELECTURE,
  adressePublique,
  delaiDeMiseEnLigne,
  erreurDecision,
  ficheChangee,
  mesuresDeMiseEnLigne,
  type DecisionRelecture,
  type FileRelecture,
  type PropositionARelire,
} from '../../modele/relecture-vitrine';
import { Bandeau } from '@/ui/v2/formulaire';
import { Bouton } from '@/ui/v2/admin';
import { v2 } from '@/ui/v2/classes';
import { cn } from '@/lib/utils';
import { TitreEcran } from './Cadre';

const liste = (h: readonly Horaire[]) =>
  h.length ? libellesDesHoraires(h).join(' · ') : 'aucun horaire';

const heure = (iso: string) =>
  new Date(iso).toLocaleString('fr-FR', {
    timeZone: 'Africa/Brazzaville',
    weekday: 'short',
    day: 'numeric',
    month: 'short',
    hour: '2-digit',
    minute: '2-digit',
  });

function phraseErreur(e: unknown): string {
  if (e instanceof ErreurDecision || e instanceof ErreurIntrouvable) return e.message;
  if (e instanceof ErreurReseau) return 'Pas de réponse : vérifie le réseau, puis réessaie.';
  return 'Le geste a échoué. Recharge la page.';
}

interface Annonce {
  ton: 'erreur' | 'envoye' | 'attente';
  texte: string;
}

export function Corrections({
  admin,
  surCompte,
}: {
  admin: PortAdministration;
  surCompte?: (n: number) => void;
}) {
  const [file, setFile] = useState<FileRelecture>('a_traiter');
  const [lignes, setLignes] = useState<PropositionARelire[] | null>(null);
  const [erreur, setErreur] = useState<string | null>(null);
  // Le retour d'un geste réussi survit à la relecture de la file (la carte a pu changer de file).
  const [annonce, setAnnonce] = useState<Annonce | null>(null);

  const fileDemandee = useRef<FileRelecture>('a_traiter');
  const derniereLecture = useRef(0);
  const invaliderLecture = useCallback(() => {
    derniereLecture.current++;
  }, []);

  const charger = useCallback(async () => {
    if (fileDemandee.current !== file) return;
    const lecture = ++derniereLecture.current;
    try {
      const l = await admin.propositionsARelire(file);
      if (derniereLecture.current !== lecture) return;
      setLignes(l);
      if (file === 'a_traiter') surCompte?.(l.length);
      setErreur(null);
    } catch (e) {
      if (derniereLecture.current === lecture) setErreur(phraseErreur(e));
    }
  }, [admin, file, surCompte]);

  useEffect(() => {
    let actif = true;
    queueMicrotask(() => {
      if (actif) void charger();
    });
    return () => {
      actif = false;
      invaliderLecture();
    };
  }, [charger, invaliderLecture]);

  return (
    <div className={v2.pile}>
      <TitreEcran
        titre="Corrections des écoles"
        regles={
          <ul>
            <li>Une précision ou un refus se lit par l’école : écris pour elle.</li>
            <li>
              Accepter n’écrit que les horaires du site ; les langues et leur provenance restent.
            </li>
            <li>
              Après la mise en ligne, « Constater » lit la fiche à son adresse publique : « En ligne
              » seulement si la version acceptée y est servie. Cible : la fin du prochain jour ouvré
              après l’acceptation.
            </li>
            <li>
              Les familles voient les horaires dès que la nouvelle fiche est servie ; le constat ne
              publie rien, il le confirme à l’école. Il se fait depuis l’administration de
              production : l’essai ne compte pas.
            </li>
          </ul>
        }
      />
      <div role="tablist" aria-label="Files de relecture" className={v2.ligneChoix}>
        {FILES_RELECTURE.map((f) => (
          <button
            key={f.file}
            type="button"
            role="tab"
            aria-selected={file === f.file}
            aria-pressed={file === f.file}
            className={v2.puce}
            onClick={() => {
              setAnnonce(null);
              // La file ouverte se relit ; une autre se charge.
              if (f.file === file) return void charger();
              invaliderLecture();
              fileDemandee.current = f.file;
              setLignes(null);
              setErreur(null);
              setFile(f.file);
            }}
          >
            {f.libelle}
          </button>
        ))}
      </div>
      {erreur && (
        <Bandeau ton="erreur" icone="alerte">
          {erreur}
        </Bandeau>
      )}
      {annonce && (
        <Bandeau ton={annonce.ton} icone={annonce.ton === 'erreur' ? 'alerte' : 'coche'}>
          {annonce.texte}
        </Bandeau>
      )}
      {!lignes && !erreur && <p aria-busy="true">Lecture…</p>}
      {lignes?.length === 0 && <p className={v2.doux}>Rien dans cette file.</p>}
      <ul className="m-0 flex list-none flex-col gap-3 p-0">
        {lignes?.map((p) => (
          <li key={`${p.id}-${p.version}`}>
            <Carte admin={admin} p={p} relire={charger} annoncer={setAnnonce} />
          </li>
        ))}
      </ul>
    </div>
  );
}

function Carte({
  admin,
  p,
  relire,
  annoncer,
}: {
  admin: PortAdministration;
  p: PropositionARelire;
  relire: () => Promise<void>;
  annoncer: (a: Annonce) => void;
}) {
  const [geste, setGeste] = useState<DecisionRelecture | null>(null);
  const [phrase, setPhrase] = useState('');
  const [enCours, setEnCours] = useState(false);
  const [retour, setRetour] = useState<Annonce | null>(null);
  const aDecider = ['envoyee', 'precision_demandee', 'a_reverifier'].includes(p.statut);
  const changee = ficheChangee(p);
  const delai = delaiDeMiseEnLigne(p, new Date());

  const decider = async (d: DecisionRelecture) => {
    const manque = erreurDecision(d, phrase);
    if (manque) return setRetour({ ton: 'erreur', texte: manque });
    setEnCours(true);
    try {
      const r = await admin.deciderProposition(
        p.id,
        p.version,
        d,
        d === 'accepter' ? null : phrase.trim(),
      );
      setRetour(null);
      annoncer({
        ton: 'envoye',
        texte: `${p.etablissement} · ${p.site} : ${
          r.rejouee ? 'déjà fait, rien n’a été réécrit' : libelleStatutProposition[r.statut]
        }.`,
      });
      await relire();
    } catch (e) {
      setRetour({ ton: 'erreur', texte: phraseErreur(e) });
    } finally {
      setEnCours(false);
    }
  };

  const constater = async () => {
    if (!p.cheminPublic) return;
    setEnCours(true);
    try {
      const r = await admin.constaterMiseEnLigne(
        p.siteId,
        adressePublique(location.origin, p.cheminPublic),
      );
      const mienne = r.resultats.find((x) => x.propositionId === p.id)?.statut ?? p.statut;
      const construite = r.construiteLe
        ? ` Page servie construite le ${heure(r.construiteLe)}.`
        : '';
      setRetour(null);
      annoncer(
        mienne === 'en_ligne'
          ? { ton: 'envoye', texte: `La version acceptée est servie : en ligne.${construite}` }
          : mienne === 'remplacee'
            ? {
                ton: 'attente',
                texte: `Une version plus récente est servie à sa place : remplacée.${construite}`,
              }
            : {
                ton: 'attente',
                texte: r.revisionVue
                  ? `La page servie porte une autre version : pas encore en ligne (construction à relancer ?).${construite}`
                  : 'La page servie ne porte aucune version : pas encore en ligne.',
              },
      );
      await relire();
    } catch (e) {
      setRetour({ ton: 'erreur', texte: phraseErreur(e) });
    } finally {
      setEnCours(false);
    }
  };

  return (
    <article
      className={v2.carte}
      data-proposition={p.statut}
      aria-label={`${p.etablissement} · ${p.site}`}
    >
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h3 className="m-0 font-serif text-lg font-bold">
          {p.etablissement}
          <span className="font-sans text-sm font-normal text-muted-foreground"> · {p.site}</span>
        </h3>
        <span
          className={
            p.statut === 'a_reverifier' || changee ? v2.pastilleAttention : v2.pastilleNeutre
          }
        >
          {libelleStatutProposition[p.statut]}
        </span>
      </div>
      <p className="m-0">
        Horaires : {liste(p.depart)} → <b>{liste(p.propose)}</b>
      </p>
      <p className={v2.mention}>
        Envoyée le {dateLongue(p.envoyeeLe)}
        {p.auteur ? ` par ${p.auteur}` : ''}. Dans le catalogue aujourd’hui : {liste(p.catalogue)}.
      </p>
      {p.siteParti && (
        <Bandeau ton="attente" icone="alerte">
          Le site a changé d’établissement, a été fusionné ou retiré depuis l’envoi : cette
          correction ne peut plus être acceptée.
        </Bandeau>
      )}
      {aDecider && changee && !p.siteParti && (
        <Bandeau ton="attente" icone="alerte">
          Les horaires de la fiche ont changé depuis l’envoi : demande une précision ou refuse.
        </Bandeau>
      )}
      {p.statut === 'a_reverifier' && p.motif && (
        <p className={v2.attention}>À revérifier : {p.motif}</p>
      )}
      {p.dialogue.length > 0 && (
        <ol aria-label="Échanges avec l’école" className="m-0 flex list-none flex-col gap-2 p-0">
          {p.dialogue.map((m) => (
            <li
              key={m.id}
              className={m.auteur === 'ntanova' ? v2.motifPile : 'border-l-4 border-border pl-3'}
            >
              <span className={v2.mentionBloc}>
                {m.auteur === 'ntanova' ? 'NTanova' : 'L’école'} · {heure(m.le)}
              </span>
              « {m.texte} »
            </li>
          ))}
        </ol>
      )}

      {aDecider && (
        <div className={v2.pileSerree}>
          {geste && geste !== 'accepter' ? (
            <>
              <label className="flex flex-col gap-1 text-sm font-bold">
                {geste === 'preciser' ? 'La question pour l’école' : 'Pourquoi, pour l’école'}
                <textarea
                  className={v2.champ}
                  rows={2}
                  maxLength={500}
                  value={phrase}
                  onChange={(ev) => setPhrase(ev.target.value)}
                />
              </label>
              <div className={v2.rang}>
                <Bouton
                  variante={geste === 'refuser' ? 'danger' : 'principal'}
                  enCours={enCours}
                  texteEnCours="Envoi…"
                  onClick={() => void decider(geste)}
                >
                  {geste === 'preciser' ? 'Envoyer la question' : 'Refuser'}
                </Bouton>
                <Bouton variante="discret" onClick={() => setGeste(null)}>
                  Annuler
                </Bouton>
              </div>
            </>
          ) : (
            <div className={v2.rang}>
              <Bouton
                enCours={enCours}
                texteEnCours="Acceptation…"
                disabled={p.siteParti || changee}
                onClick={() => void decider('accepter')}
              >
                Accepter
              </Bouton>
              {p.statut !== 'precision_demandee' && !p.siteParti && (
                <Bouton variante="secondaire" onClick={() => setGeste('preciser')}>
                  Demander une précision
                </Bouton>
              )}
              <Bouton variante="danger" onClick={() => setGeste('refuser')}>
                Refuser
              </Bouton>
            </div>
          )}
        </div>
      )}

      {p.statut === 'acceptee' && (
        <div className={v2.pileSerree}>
          <p className={cn(v2.mention, delai?.enRetard && 'font-bold text-destructive')}>
            Acceptée le {p.accepteeLe ? heure(p.accepteeLe) : '?'} · à mettre en ligne avant{' '}
            {p.echeance ? heure(p.echeance) : '?'}
            {delai ? ` · ${delai.duree} écoulées${delai.enRetard ? ', en retard' : ''}` : ''}.
          </p>
          {p.cheminPublic && p.sitePublie ? (
            <div className={v2.rang}>
              <Bouton
                variante="secondaire"
                enCours={enCours}
                texteEnCours="Lecture de la fiche…"
                onClick={() => void constater()}
              >
                Constater la mise en ligne
              </Bouton>
              <a className={v2.lien} href={p.cheminPublic} target="_blank" rel="noreferrer">
                Ouvrir la fiche
              </a>
            </div>
          ) : (
            <p className={v2.mention}>
              La fiche n’est pas publiée : rien à constater pour l’instant.
            </p>
          )}
        </div>
      )}

      {p.statut === 'en_ligne' && p.enLigneLe && (
        <p className={v2.mention}>
          Constatée en ligne le {heure(p.enLigneLe)}
          {delai
            ? `, ${delai.duree} après l’acceptation${delai.enRetard ? ' (au-delà de la cible)' : ''}`
            : ''}
          .
        </p>
      )}
      {(p.statut === 'acceptee' || p.statut === 'en_ligne') && <Mesures p={p} />}
      {(p.statut === 'refusee' || p.statut === 'remplacee') && p.motif && (
        <p className={v2.mention}>{p.motif}</p>
      )}

      {retour && (
        <Bandeau ton={retour.ton} icone={retour.ton === 'erreur' ? 'alerte' : 'coche'}>
          {retour.texte}
        </Bandeau>
      )}
    </article>
  );
}

/** Les trois temps d'une correction, relevés pour mesurer (lot D des retours du 03/12) ; « non relevé » tant qu'il manque. */
function Mesures({ p }: { p: PropositionARelire }) {
  return (
    <dl
      aria-label="Mesures de cette correction"
      className="m-0 grid grid-cols-[auto_1fr] gap-x-3 text-sm"
    >
      {mesuresDeMiseEnLigne(p).map((m) => (
        <div key={m.libelle} className="contents">
          <dt className="text-muted-foreground">{m.libelle}</dt>
          <dd className="m-0">{m.duree ?? 'non relevé'}</dd>
        </div>
      ))}
    </dl>
  );
}
