/**
 * Lot 2 SaaS, deuxième PR (ticket 258) : « Corrections », la relecture par NTanova des corrections de page proposées par
 * les écoles (planche « Relecture »). Quatre files : à relire, chez l'école, à mettre en ligne, traitées.
 *
 * - Préciser et refuser disent une phrase que l'école lira ; accepter n'écrit que la rubrique proposée (horaires, les
 *   équipements nommés au lot 3, ou le mot de la direction de l'établissement au lot C2-a) ; la base relit la fiche.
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
import {
  actionsContactFamille,
  contactApres,
  detailInscriptionsConstat,
  memeBaseContact,
  resumeInscriptionsPourFamille,
} from '../../modele/contact-propose';
import { afficherTelephone } from '../../modele/telephone';
import {
  libelleRubrique,
  libelleStatutProposition,
  type Horaire,
} from '../../modele/vitrine-ecole';
import {
  identite,
  libelleEtatEcole,
  ligneDe,
  memesLignes,
  nomDeLEquipement,
  quiLeDit,
  type ChangementEquipement,
  type LigneEquipement,
} from '../../modele/equipements-proposes';
import {
  FILES_RELECTURE,
  adressePublique,
  delaiDeMiseEnLigne,
  erreurDecision,
  ficheChangee,
  jourDeBrazzaville,
  mesuresDeMiseEnLigne,
  type DecisionRelecture,
  type FileRelecture,
  type PageDuMotARelire,
  type PropositionARelire,
} from '../../modele/relecture-vitrine';
import { Bandeau } from '@/ui/v2/formulaire';
import { Bouton } from '@/ui/v2/admin';
import { v2 } from '@/ui/v2/classes';
import { cn } from '@/lib/utils';
import { TitreEcran } from './Cadre';
import { ChangementEditeur } from './ChangementEditeur';
import { estRubriqueCommune } from '../../modele/vitrine-ecole';

const liste = (h: readonly Horaire[]) =>
  h.length ? libellesDesHoraires(h).join(' · ') : 'aucun horaire';

// Lot 3 : un équipement tel que la fiche le dit, puis tel que l'école le propose.
const etatDit = (l: Pick<LigneEquipement, 'etat' | 'precision'> | undefined) =>
  l
    ? `${libelleEtatEcole[l.etat].toLocaleLowerCase('fr')}${l.precision ? ` (« ${l.precision} »)` : ''}`
    : 'rien n’est dit';
const etatPropose = (c: ChangementEquipement) =>
  c.etat === 'non_precise'
    ? 'retiré de la fiche (non précisé)'
    : `${libelleEtatEcole[c.etat].toLocaleLowerCase('fr')}${c.precision ? ` (« ${c.precision} »)` : ''}`;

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
              Accepter n’écrit que la rubrique proposée : les horaires (les langues et leur
              provenance restent), les seuls équipements nommés, le mot de la direction, ou le
              contact et les inscriptions du site, au nom de l’école.
            </li>
            <li>
              Après la mise en ligne, « Constater » lit la fiche à son adresse publique : « En ligne
              » seulement si la version acceptée y est servie. Cible : la fin du prochain jour ouvré
              après l’acceptation.
            </li>
            <li>
              Les familles voient la correction dès que la nouvelle fiche est servie ; le constat ne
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
  // Le mot se constate sur une page de l'établissement qui le montre (publiée et confirmée), pas forcément le site d'envoi.
  const pageDuConstat: Pick<PageDuMotARelire, 'siteId' | 'cheminPublic'> | null =
    p.rubrique === 'mot'
      ? (p.mot?.pages.find((x) => x.montreLeMot && x.cheminPublic) ?? null)
      : estRubriqueCommune(p.rubrique) && p.sitesAffectes?.length
        ? (() => {
            const s = p.sitesAffectes.find((x) => x.publie && x.cheminPublic);
            return s && s.cheminPublic ? { siteId: s.siteId, cheminPublic: s.cheminPublic } : null;
          })()
        : p.cheminPublic && p.sitePublie
          ? { siteId: p.siteId, cheminPublic: p.cheminPublic }
          : null;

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
      if (d === 'accepter' && (p.rubrique === 'logo' || p.rubrique === 'medias_site')) {
        await admin.nettoyerMediasRetires?.().catch(() => {});
      }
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
    if (!pageDuConstat?.cheminPublic) return;
    setEnCours(true);
    try {
      const r = await admin.constaterMiseEnLigne(
        pageDuConstat.siteId,
        adressePublique(location.origin, pageDuConstat.cheminPublic),
        p.rubrique,
      );
      const mienne = r.resultats.find((x) => x.propositionId === p.id)?.statut ?? p.statut;
      const construite = r.construiteLe
        ? ` Page servie construite le ${heure(r.construiteLe)}.`
        : '';
      const detailInscriptions =
        p.rubrique === 'contact'
          ? (() => {
              const txt = detailInscriptionsConstat(
                r.contactServi,
                p.contact?.catalogue.inscriptions ?? [],
              );
              return txt ? ` ${txt}` : '';
            })()
          : '';
      setRetour(null);
      annoncer(
        mienne === 'en_ligne'
          ? {
              ton: 'envoye',
              texte: `La version acceptée est servie : en ligne.${construite}${detailInscriptions}`,
            }
          : mienne === 'remplacee'
            ? {
                ton: 'attente',
                texte: `Une version plus récente est servie à sa place : remplacée.${construite}${detailInscriptions}`,
              }
            : {
                ton: 'attente',
                texte: r.revisionVue
                  ? `La page servie porte une autre version : pas encore en ligne (construction à relancer ?).${construite}${detailInscriptions}`
                  : `La page servie ne porte aucune version : pas encore en ligne.${detailInscriptions}`,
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
      aria-label={`${p.etablissement} · ${p.site} · ${libelleRubrique[p.rubrique]}`}
      data-rubrique={p.rubrique}
    >
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div className="flex flex-wrap items-center gap-2">
          <h3 className="m-0 font-serif text-lg font-bold">
            {p.etablissement}
            <span className="font-sans text-sm font-normal text-muted-foreground"> · {p.site}</span>
          </h3>
          {p.urgent && (
            <span className={v2.pastilleAttention} data-badge-urgent>
              Retrait urgent · Prioritaire
            </span>
          )}
          {p.batchId && (
            <span className={v2.pastilleNeutre} data-badge-lot>
              Envoi groupé · {libelleRubrique[p.rubrique]}
            </span>
          )}
        </div>
        <span
          className={
            p.statut === 'a_reverifier' || changee ? v2.pastilleAttention : v2.pastilleNeutre
          }
        >
          {libelleStatutProposition[p.statut]}
        </span>
      </div>
      {p.urgent && p.motifUrgent && (
        <Bandeau ton="erreur" icone="alerte">
          Motif du retrait urgent : « {p.motifUrgent} »
        </Bandeau>
      )}
      {p.rubrique === 'horaires' ? (
        <>
          <p className="m-0">
            Horaires : {liste(p.depart)} → <b>{liste(p.propose)}</b>
          </p>
          <p className={v2.mention}>
            Envoyée le {dateLongue(p.envoyeeLe)}
            {p.auteur ? ` par ${p.auteur}` : ''}. Dans le catalogue aujourd’hui :{' '}
            {liste(p.catalogue)}.
          </p>
        </>
      ) : p.rubrique === 'mot' ? (
        <ChangementMot p={p} />
      ) : p.rubrique === 'contact' ? (
        <ChangementContact p={p} />
      ) : p.rubrique === 'equipements' ? (
        <ChangementsEquipements p={p} />
      ) : (
        <ChangementEditeur p={p} admin={admin} />
      )}
      {p.siteParti && (
        <Bandeau ton="attente" icone="alerte">
          {estRubriqueCommune(p.rubrique)
            ? 'L’établissement n’a plus de site actif : cette proposition ne peut plus être acceptée.'
            : 'Le site a changé d’établissement, a été fusionné ou retiré depuis l’envoi : cette correction ne peut plus être acceptée.'}
        </Bandeau>
      )}
      {aDecider && changee && !p.siteParti && (
        <Bandeau ton="attente" icone="alerte">
          {p.rubrique === 'horaires'
            ? 'Les horaires de la fiche ont changé'
            : p.rubrique === 'mot'
              ? 'Le mot de l’établissement a changé au catalogue'
              : p.rubrique === 'contact'
                ? 'Le contact ou les inscriptions de la fiche ont changé'
                : p.rubrique === 'equipements'
                  ? 'Les équipements de la fiche ont changé'
                  : `La rubrique « ${libelleRubrique[p.rubrique]} » a changé au catalogue`}{' '}
          depuis l’envoi : demande une précision ou refuse.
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
          {pageDuConstat?.cheminPublic ? (
            <div className={v2.rang}>
              <Bouton
                variante="secondaire"
                enCours={enCours}
                texteEnCours="Lecture de la fiche…"
                onClick={() => void constater()}
              >
                Constater la mise en ligne
              </Bouton>
              <a
                className={v2.lien}
                href={pageDuConstat.cheminPublic}
                target="_blank"
                rel="noreferrer"
              >
                Ouvrir la fiche
              </a>
            </div>
          ) : (
            <p className={v2.mention}>
              {p.rubrique === 'mot'
                ? 'Aucune page de l’établissement n’est publiée et confirmée : le mot n’y paraît pas, rien à constater pour l’instant.'
                : 'La fiche n’est pas publiée : rien à constater pour l’instant.'}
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

/**
 * Lot 3 : les équipements que l'école change, chacun tel que la fiche le disait à l'envoi puis tel qu'elle le propose ;
 * ce que dit le catalogue aujourd'hui quand il a bougé. Accepter n'écrit que ces lignes, comme déclarations de l'école
 * datées du jour de l'envoi (la base relit la rubrique : si elle a changé, elle refuse).
 */
function ChangementsEquipements({ p }: { p: PropositionARelire }) {
  const jour = jourDeBrazzaville(p.envoyeeLe);
  return (
    <div className={v2.pileSerree}>
      <p className="m-0">
        Équipements et services · {p.changements.length} changement
        {p.changements.length > 1 ? 's' : ''} :
      </p>
      <ul aria-label="Équipements proposés" className="m-0 flex list-none flex-col gap-1 p-0">
        {p.changements.map((c) => {
          const avant = ligneDe(p.departEquipements, c);
          const maintenant = ligneDe(p.catalogueEquipements, c);
          const bouge = !memesLignes([avant], [maintenant]);
          return (
            <li key={identite(c)} className="border-l-4 border-border pl-3">
              {nomDeLEquipement(c)} : {etatDit(avant)} → <b>{etatPropose(c)}</b>
              {avant && <span className={v2.mentionBloc}>À l’envoi : {quiLeDit(avant)}.</span>}
              {bouge && (
                <span className={cn(v2.mentionBloc, 'font-bold')}>
                  Au catalogue aujourd’hui : {etatDit(maintenant)}
                  {maintenant ? `, ${quiLeDit(maintenant)}` : ''}.
                </span>
              )}
            </li>
          );
        })}
      </ul>
      <p className={v2.mention}>
        Envoyée le {dateLongue(p.envoyeeLe)}
        {p.auteur ? ` par ${p.auteur}` : ''}. Si tu acceptes, ces lignes deviennent des déclarations
        de l’école datées du {dateLongue(jour)} ; le reste de la rubrique ne bouge pas.
      </p>
    </div>
  );
}

/**
 * Lot C2-a : le mot de la direction, commun à l'établissement. Le texte vu à l'envoi et le texte proposé côte à côte, le
 * mot du catalogue aujourd'hui quand il a bougé, et les pages où il paraîtra (publiées et confirmées). Accepter l'écrit
 * comme parole de l'école datée du jour de l'envoi, avec un accord gardé en privé.
 */
function ChangementMot({ p }: { p: PropositionARelire }) {
  const m = p.mot;
  if (!m) return <p className="m-0">Mot de la direction : proposition illisible, relis la file.</p>;
  const bouge = m.catalogue.texte !== m.depart.texte;
  const parait = m.pages.filter((x) => x.montreLeMot);
  const pas = m.pages.filter((x) => !x.montreLeMot);
  const texte = (t: string | null, vide: string) => (t ? `« ${t} »` : vide);
  return (
    <div className={v2.pileSerree} data-mot-relu>
      <p className="m-0">
        Mot de la direction · commun à tout l’établissement ({m.pages.length} site
        {m.pages.length > 1 ? 's' : ''}) :
      </p>
      <div className="grid gap-2 lg:grid-cols-2">
        <section className="rounded-lg border border-border p-3" aria-label="Texte actuel">
          <p className={v2.mentionBloc}>
            Texte actuel{m.depart.ditLe ? `, remis le ${dateLongue(m.depart.ditLe)}` : ''}
          </p>
          <p className="m-0 break-words" data-mot-ancien>
            {texte(m.depart.texte, 'Aucun mot.')}
          </p>
        </section>
        <section className="rounded-lg border-2 border-primary p-3" aria-label="Texte proposé">
          <p className={v2.mentionBloc}>Texte proposé</p>
          <p className="m-0 font-bold break-words" data-mot-nouveau>
            {texte(m.propose, 'Retirer le mot de la direction.')}
          </p>
        </section>
      </div>
      {bouge && (
        <p className={cn(v2.mention, 'font-bold')}>
          Au catalogue aujourd’hui : {texte(m.catalogue.texte, 'aucun mot')}.
        </p>
      )}
      <p className={v2.mention}>
        {parait.length
          ? `Paraîtra sur : ${parait.map((x) => x.site).join(', ')}.`
          : 'Aucune page publiée et confirmée : accepté, il ne paraîtra nulle part tant qu’aucune ne l’est.'}
        {pas.length
          ? ` Pas sur : ${pas.map((x) => `${x.site} (${x.publie ? 'non confirmée' : 'non publiée'})`).join(', ')}.`
          : ''}
      </p>
      <p className={v2.mention}>
        Envoyé le {dateLongue(p.envoyeeLe)} depuis le site {p.site}
        {p.auteur ? ` par ${p.auteur}` : ''}. Si tu acceptes, ce mot devient une parole de l’école
        datée du {dateLongue(jourDeBrazzaville(p.envoyeeLe))}, avec un accord gardé en privé.
      </p>
    </div>
  );
}

/**
 * Lot C2-b : le contact public et les dates limites d'inscription du site. Affiche avant/proposé, le repli enseigne,
 * l'effet sur « Appeler » et « WhatsApp » selon la confirmation de la page, et un éventuel écart au catalogue.
 */
function ChangementContact({ p }: { p: PropositionARelire }) {
  const c = p.contact;
  if (!c)
    return <p className="m-0">Contact et inscriptions : proposition illisible, relis la file.</p>;
  const jour = jourDeBrazzaville(p.envoyeeLe);
  const apres = contactApres(c.depart, c.propose, jour);
  const bouge = !memeBaseContact(c.catalogue, c.depart) && !memeBaseContact(c.catalogue, apres);
  const actionsApres = actionsContactFamille({
    nomEcole: p.etablissement,
    contactPublic: apres.telephonePublic ? { numero: apres.telephonePublic } : null,
    numeroEnseigne: c.numeroEnseigne,
    confirmee: c.confirme,
  });
  return (
    <div className={v2.pileSerree} data-contact-relu>
      <p className="m-0">
        Contact et inscriptions · site {p.site} (
        {c.confirme ? 'page confirmée' : 'page non confirmée'}) :
      </p>
      {c.propose.telephone && (
        <div className="grid gap-2 lg:grid-cols-2">
          <section className="rounded-lg border border-border p-3" aria-label="Téléphone actuel">
            <p className={v2.mentionBloc}>Téléphone public actuel</p>
            <p className="m-0 font-bold" data-contact-tel-ancien>
              {c.depart.telephonePublic
                ? afficherTelephone(c.depart.telephonePublic)
                : 'Aucun numéro public'}
            </p>
            {c.numeroEnseigne && (
              <p className={v2.mentionBloc}>
                Enseigne (repli NTanova) : {afficherTelephone(c.numeroEnseigne)}
              </p>
            )}
          </section>
          <section
            className="rounded-lg border-2 border-primary p-3"
            aria-label="Téléphone proposé"
          >
            <p className={v2.mentionBloc}>Téléphone public proposé</p>
            <p className="m-0 font-bold" data-contact-tel-nouveau>
              {c.propose.telephone.telephone
                ? afficherTelephone(c.propose.telephone.telephone)
                : 'Retirer le numéro public'}
            </p>
            <p className={v2.mentionBloc}>
              {c.propose.telephone.telephone
                ? `Accord déclaré à l’envoi (${dateLongue(jour)}).`
                : c.numeroEnseigne
                  ? `Repli conservé sur l’enseigne : ${afficherTelephone(c.numeroEnseigne)}.`
                  : 'Aucun numéro d’enseigne en repli.'}
            </p>
          </section>
        </div>
      )}
      {c.propose.inscriptions.length > 0 && (
        <ul
          aria-label="Dates limites d’inscription proposées"
          className="m-0 flex list-none flex-col gap-1 p-0"
        >
          {c.propose.inscriptions.map((ch) => {
            const avant = c.depart.inscriptions.find((d) => d.anneeScolaire === ch.anneeScolaire);
            return (
              <li key={ch.anneeScolaire} className="border-l-4 border-border pl-3">
                Inscriptions {ch.anneeScolaire} :{' '}
                {avant ? `jusqu’au ${dateLongue(avant.limite)}` : 'aucune date'} →{' '}
                <b>{ch.limite ? `jusqu’au ${dateLongue(ch.limite)}` : 'retirer cette date'}</b>
              </li>
            );
          })}
        </ul>
      )}
      <p className={v2.mention}>
        Après acceptation sur la page famille :{' '}
        {actionsApres.numeroAppel
          ? `Appeler (${afficherTelephone(actionsApres.numeroAppel)}${actionsApres.sourceAppel === 'enseigne' ? ', repli enseigne' : ''})`
          : 'pas de bouton Appeler'}
        {' · '}
        {actionsApres.whatsapp
          ? 'WhatsApp actif'
          : c.confirme
            ? 'pas de bouton WhatsApp'
            : 'pas de WhatsApp (page non confirmée)'}
        .
      </p>
      {(() => {
        const ins = resumeInscriptionsPourFamille(apres.inscriptions);
        if (!ins.visible && !ins.autres) return null;
        return (
          <p className={v2.mention} data-contact-inscriptions-apres>
            Prochaine construction —{' '}
            {ins.visible
              ? `Échéance affichée sur la fiche famille : ${ins.visible}.`
              : 'Aucune échéance affichée sur la fiche famille.'}
            {ins.autres
              ? ` Autres dates enregistrées (non affichées tant que la précédente n’est pas passée) : ${ins.autres}.`
              : ''}
          </p>
        );
      })()}
      {bouge && (
        <p className={cn(v2.mention, 'font-bold')}>
          Au catalogue aujourd’hui :{' '}
          {c.catalogue.telephonePublic
            ? afficherTelephone(c.catalogue.telephonePublic)
            : 'aucun numéro public'}
          {c.catalogue.inscriptions.length
            ? ` · ${c.catalogue.inscriptions.map((d) => `${d.anneeScolaire} (${dateLongue(d.limite)})`).join(', ')}`
            : ''}
          .
        </p>
      )}
      <p className={v2.mention}>
        Envoyée le {dateLongue(p.envoyeeLe)}
        {p.auteur ? ` par ${p.auteur}` : ''}. Si tu acceptes, les changements sont datés du{' '}
        {dateLongue(jour)} avec leur trace en privé.
      </p>
    </div>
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
