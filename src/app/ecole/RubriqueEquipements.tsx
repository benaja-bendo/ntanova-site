/**
 * Lot 3 SaaS : « Ma page · Équipements et services » dans `/mon-ecole/`. La personne mandatée lit ce que la fiche dit de
 * chaque équipement (et qui l'a dit, quand), prépare ses changements, voit la rubrique telle qu'elle sera après relecture,
 * puis l'envoie à NTanova. Rien ne s'écrit sur la fiche : NTanova relit, accepte, puis constate la mise en ligne.
 *
 * - « Il y en a » et « Il n'y en a pas » deviennent une déclaration de l'école ; « Non précisé » retire ce que la fiche dit.
 *   Une absence ne se déduit jamais d'un silence.
 * - Les changements restent dans la mémoire de l'onglet (`brouillons`), par site ; l'envoi porte un identifiant gardé tant
 *   que le contenu ne change pas (double appui, réponse perdue : une seule proposition).
 * - Une fiche relue qui a changé sous les changements le dit, ligne par ligne ; rien ne part avant que la personne l'ait
 *   relu et confirmé. L'envoi porte le départ du brouillon : la base refuse un départ dépassé.
 */
import { useId, useRef, useState } from 'react';
import type { PortEspaceEcole } from '../../modele/espace-ecole';
import { jourDuCongo } from '../../modele/date-declaration';
import {
  EQUIPEMENTS_DE_LA_LISTE,
  NOM_MAX,
  PRECISION_MAX,
  apercuApres,
  changementsNormalises,
  ecartsDeLaPage,
  erreurEquipements,
  identite,
  libelleEtatEcole,
  ligneDe,
  lignesDeLaBase,
  memeEnvoiEquipements,
  memesLignes,
  nomDeLEquipement,
  phraseDeLEcart,
  phraseDeLaCorrection,
  phraseDuChangement,
  provenance,
  quiLeDit,
  type ChangementEquipement,
  type EnvoiEquipements,
  type EtatEquipement,
  type LigneEquipement,
  type PageEquipements,
  type PropositionEquipements,
} from '../../modele/equipements-proposes';
import { jourDeBrazzaville } from '../../modele/relecture-vitrine';
import {
  ErreurProposition,
  correctionOuverte,
  phraseRefusProposition,
  propositionSuivie,
} from '../../modele/vitrine-ecole';
import { Bandeau } from '@/ui/v2/formulaire';
import { v2 } from '@/ui/v2/classes';
import { cn } from '@/lib/utils';

const ETATS: readonly EtatEquipement[] = ['present', 'absent', 'non_precise'];

/**
 * La liste « Sur place », telle que les familles la lisent sur la fiche : le nom, la précision, puis qui le dit et quand
 * (« absent, d'après l'école » porte l'absence, comme sur la fiche).
 */
export function ListeEquipements({
  lignes,
  vide,
  etiquette,
}: {
  lignes: readonly LigneEquipement[];
  vide: string;
  etiquette: string;
}) {
  if (lignes.length === 0) return <p className="m-0 text-muted-foreground">{vide}</p>;
  return (
    <ul aria-label={etiquette} className="m-0 flex list-none flex-col p-0">
      {lignes.map((l) => (
        <li
          key={identite(l)}
          className="flex flex-col border-t border-border py-2 first:border-t-0"
        >
          <span className={l.etat === 'present' ? 'font-bold' : undefined}>
            {nomDeLEquipement(l)}
          </span>
          {l.precision && <span className="text-sm text-muted-foreground">{l.precision}</span>}
          <span className="text-sm text-muted-foreground">{provenance(l)}</span>
        </li>
      ))}
    </ul>
  );
}

/** Les changements d'une proposition, un par ligne. */
export function ResumeEquipements({ p }: { p: Pick<PropositionEquipements, 'changements'> }) {
  return (
    <ul aria-label="Changements proposés" className="m-0 flex list-none flex-col gap-1 p-0">
      {p.changements.map((c) => (
        <li key={identite(c)}>{phraseDuChangement(c)}</li>
      ))}
    </ul>
  );
}

/** Où en sont les équipements du catalogue sur la fiche publique : la même prudence que pour les horaires. */
export function publicationDesEquipements(
  page: Pick<PageEquipements, 'publie' | 'lignes'>,
  suivie: PropositionEquipements | null,
): string {
  const acceptes =
    suivie !== null &&
    memesLignes(
      apercuApres(suivie.depart, suivie.changements, jourDeBrazzaville(suivie.envoyeeLe)),
      page.lignes,
    );
  if (!page.publie)
    return 'Aucune fiche n’est visible des familles : ces équipements restent dans le catalogue.';
  if (suivie?.statut === 'en_ligne' && acceptes)
    return 'Les familles voient ces équipements sur la fiche : NTanova a constaté leur mise en ligne.';
  if (suivie?.statut === 'acceptee')
    return 'Équipements acceptés. NTanova doit encore confirmer leur mise en ligne : la fiche peut montrer les anciens.';
  return 'Ouvrez la fiche publique pour vérifier les équipements affichés.';
}

const PHRASE_RELIRE = 'Relisez ce qui a changé sur la page, puis confirmez vos changements.';

type Envoi =
  | { etat: 'repos' }
  | { etat: 'en_cours' }
  | { etat: 'parti'; id: string; rejouee: boolean }
  | { etat: 'erreur'; phrase: string; reessayer: boolean };

export interface SaisieEquipements {
  changements: ChangementEquipement[];
  poser: (c: ChangementEquipement) => void;
  retirer: (c: Pick<ChangementEquipement, 'cle' | 'nom'>) => void;
  vider: () => void;
  /** La fiche relue a changé sous des changements commencés. */
  ficheChangee: boolean;
  /**
   * La version de départ du brouillon (la page sur laquelle ses changements ont été posés), telle que la base l'a rendue :
   * l'envoi la porte, et la base refuse un départ dépassé. `null` : rien n'a encore été lu.
   */
  depart: unknown;
  /** La personne a relu ce qui a changé : son brouillon se pose sur la page relue. */
  confirmer: () => void;
}

/**
 * La rubrique « Équipements et services » d'un site : ce que dit la fiche, l'éditeur, l'aperçu, l'envoi. Une correction
 * déjà chez NTanova se suit dans « Suivi » : une seule à la fois par rubrique.
 */
export function RubriqueEquipements({
  port,
  siteId,
  page,
  propositions,
  saisie,
  bloque,
  relireAcces,
  relire,
  allerSuivi,
  lienFiche,
}: {
  port: PortEspaceEcole;
  siteId: string;
  page: PageEquipements;
  propositions: PropositionEquipements[];
  saisie: SaisieEquipements;
  bloque: boolean;
  relireAcces: (avis?: string) => Promise<void>;
  /** Relit la page (`garderChoix` : une saisie en cours reste). */
  relire: (garderChoix?: boolean) => Promise<void>;
  allerSuivi: () => void;
  /** La fiche publique du site, si elle existe (`lienFichePublique`). */
  lienFiche: string | null;
}) {
  const [envoi, setEnvoi] = useState<Envoi>({ etat: 'repos' });
  const [essaye, setEssaye] = useState(false);
  const [autre, setAutre] = useState('');
  const [erreurAutre, setErreurAutre] = useState<string | null>(null);
  const enCours = useRef<EnvoiEquipements | null>(null);
  const idAutre = useId();
  const idEcarts = useId();

  const suivie = propositionSuivie(propositions);
  const ouverte = correctionOuverte(suivie);
  const { changements } = saisie;
  const erreur = erreurEquipements(page.lignes, changements);
  // Ce qui a changé sur la page depuis le début du brouillon, ligne par ligne (revue de la PR 274).
  const ecarts = saisie.ficheChangee
    ? ecartsDeLaPage(lignesDeLaBase(saisie.depart), page.lignes, changements)
    : [];
  const apercu = apercuApres(page.lignes, changements, jourDuCongo());
  const partie =
    envoi.etat === 'parti' && propositions.some((p) => p.id === envoi.id && p.statut === 'envoyee');

  // Les lignes de l'éditeur : chaque équipement de la liste, puis les « autres » de la fiche et ceux ajoutés ici.
  const autres = [
    ...page.lignes.filter((l) => l.cle === 'autre').map((l) => l.nom ?? ''),
    ...changements
      .filter((c) => c.cle === 'autre' && !ligneDe(page.lignes, c))
      .map((c) => c.nom ?? ''),
  ];
  const lignesEditeur: { cle: ChangementEquipement['cle']; nom: string | null }[] = [
    ...EQUIPEMENTS_DE_LA_LISTE.map((cle) => ({ cle, nom: null })),
    ...autres.map((nom) => ({ cle: 'autre' as const, nom })),
  ];

  const changer = (c: ChangementEquipement) => {
    const ligne = ligneDe(page.lignes, c);
    // Revenir exactement à ce que dit déjà la fiche n'est pas un changement (une ligne vue sur place reste à NTanova).
    const ajoute = ligne === undefined && c.cle === 'autre';
    const memeEtat = c.etat === (ligne?.etat ?? 'non_precise');
    const memePrecision =
      (c.etat === 'non_precise' ? '' : (c.precision ?? '')) === (ligne?.precision ?? '');
    if (!ajoute && memeEtat && memePrecision) saisie.retirer(c);
    else saisie.poser(c);
    if (envoi.etat !== 'en_cours') setEnvoi({ etat: 'repos' });
  };

  const ajouterAutre = () => {
    const nom = autre.trim();
    if (!nom) return setErreurAutre('Écrivez le nom de l’équipement.');
    if (nom.length > NOM_MAX) return setErreurAutre(`Le nom tient en ${NOM_MAX} caractères.`);
    if (
      lignesEditeur.some(
        (l) => l.cle === 'autre' && l.nom?.toLocaleLowerCase('fr') === nom.toLocaleLowerCase('fr'),
      )
    )
      return setErreurAutre('Cet équipement est déjà dans la liste.');
    saisie.poser({ cle: 'autre', nom, etat: 'present', precision: null });
    setAutre('');
    setErreurAutre(null);
  };

  const envoyer = async () => {
    setEssaye(true);
    if (erreur || bloque) return;
    // Une page qui a changé sous le brouillon : rien ne part avant que la personne ait relu les écarts et confirmé.
    if (saisie.ficheChangee)
      return setEnvoi({ etat: 'erreur', phrase: PHRASE_RELIRE, reessayer: false });
    const moi = port.compte();
    if (!moi) return;
    // Le départ est celui du brouillon, pas la page relue : la base refuse un départ dépassé (rien ne s'écrit en silence).
    const base = saisie.depart ?? page.base;
    const voulu = { siteId, base, changements };
    const e: EnvoiEquipements =
      enCours.current && memeEnvoiEquipements(enCours.current, voulu)
        ? enCours.current
        : { id: crypto.randomUUID(), siteId, base, changements: [...changements] };
    enCours.current = e;
    setEnvoi({ etat: 'en_cours' });
    try {
      const r = await port.proposerEquipements(e);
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
        if (x.refus === 'a_relire') await relire(true);
        if (x.refus === 'deja_en_attente' || x.refus === 'suspendu') await relire(true);
      } else {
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
      <section className={v2.carte} aria-labelledby="equipements-fiche">
        <h2 id="equipements-fiche" tabIndex={-1} className={cn(v2.titreSection, 'outline-none')}>
          Équipements et services
        </h2>
        <p className="m-0 text-sm text-muted-foreground">
          Enregistrés au catalogue, avec qui le dit et depuis quand :
        </p>
        <ListeEquipements
          lignes={page.lignes}
          etiquette="Équipements enregistrés au catalogue"
          vide="Aucun équipement n’est encore renseigné pour ce site."
        />
        <p className="m-0 text-sm">{publicationDesEquipements(page, suivie)}</p>
        {lienFiche && (
          <a className={cn(v2.lien, 'w-fit')} href={lienFiche} target="_blank" rel="noopener">
            Voir la fiche publique<span className="sr-only"> (nouvel onglet)</span>
          </a>
        )}
      </section>

      {partie && (
        <div className={cn(v2.bandeSucces, 'flex-col items-start gap-2')} role="status">
          <p>
            {envoi.etat === 'parti' && envoi.rejouee
              ? 'NTanova avait déjà reçu cette correction : elle n’est partie qu’une fois.'
              : 'Envoyée à NTanova pour relecture. La fiche publique ne change pas avant.'}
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
              ? 'NTanova vous pose une question sur votre correction.'
              : suivie?.statut === 'acceptee'
                ? 'Votre correction est acceptée. NTanova doit encore confirmer sa mise en ligne.'
                : 'Votre correction est chez NTanova pour relecture.'}
          </p>
          <p className="text-sm text-muted-foreground">
            Une seule correction des équipements à la fois : la suivante pourra partir ensuite.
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
          className="flex flex-col gap-4"
          aria-labelledby="equipements-corriger"
          onSubmit={(ev) => {
            ev.preventDefault();
            void envoyer();
          }}
        >
          <section className={v2.carte}>
            <h2 id="equipements-corriger" className={v2.titreSection}>
              Corriger les équipements de ce site
            </h2>
            <p className="m-0 text-sm text-muted-foreground">
              Dites ce qu’il y a, ou ce qu’il n’y a pas. « Non précisé » retire l’équipement de la
              page : rien ne s’affiche alors.
            </p>
            <ul className="m-0 flex list-none flex-col p-0">
              {lignesEditeur.map((l) => (
                <LigneEditeur
                  key={identite(l)}
                  cle={l.cle}
                  nom={l.nom}
                  ligne={ligneDe(page.lignes, l)}
                  change={changements.find((c) => identite(c) === identite(l))}
                  changer={changer}
                  retirer={() => saisie.retirer(l)}
                />
              ))}
            </ul>
            <div className="flex flex-col gap-1 border-t border-border pt-3">
              <label htmlFor={idAutre} className="text-sm font-bold">
                Un autre équipement ou service
              </label>
              <div className="flex flex-wrap gap-2">
                <input
                  id={idAutre}
                  className={cn(v2.champ, 'min-w-0 flex-1')}
                  maxLength={NOM_MAX}
                  value={autre}
                  placeholder="Par exemple : infirmerie"
                  onChange={(ev) => {
                    setAutre(ev.target.value);
                    setErreurAutre(null);
                  }}
                  onKeyDown={(ev) => {
                    if (ev.key === 'Enter') {
                      ev.preventDefault();
                      ajouterAutre();
                    }
                  }}
                />
                <button type="button" className={v2.boutonSecondaire} onClick={ajouterAutre}>
                  Ajouter
                </button>
              </div>
              {erreurAutre && (
                <p className={v2.erreur} role="alert">
                  {erreurAutre}
                </p>
              )}
            </div>
          </section>

          {changements.length > 0 && (
            <section className={cn(v2.carte, 'border-2')} aria-labelledby="equipements-apercu">
              <h2 id="equipements-apercu" className={v2.titreSection}>
                Aperçu avant envoi
              </h2>
              <p className="m-0 text-sm text-muted-foreground">
                Vos changements ({changements.length}) :
              </p>
              <ResumeEquipements p={{ changements: changementsNormalises(changements) }} />
              <p className="m-0 text-sm text-muted-foreground">
                Si NTanova les accepte, la rubrique « Sur place » de votre page dira :
              </p>
              <ListeEquipements
                lignes={apercu}
                etiquette="Aperçu de la rubrique après relecture"
                vide="Rien : aucun équipement ne s’affichera."
              />
            </section>
          )}

          {saisie.ficheChangee && (
            <section
              className={cn(v2.bandeAttention, 'flex-col items-start gap-2')}
              aria-labelledby={idEcarts}
            >
              <h3 id={idEcarts} className="m-0 text-base font-bold">
                Ce qui a changé sur la page
              </h3>
              <p className="m-0">
                La page a changé pendant votre saisie. Vos changements sont gardés : relisez ces
                lignes avant d’envoyer.
              </p>
              {ecarts.length > 0 && (
                <ul className="m-0 flex list-disc flex-col gap-2 pl-5">
                  {ecarts.map((x) => (
                    <li key={identite(x)}>
                      {phraseDeLEcart(x)}
                      {x.corrigee && (
                        <strong className="block">
                          Vous la corrigez aussi : {phraseDeLaCorrection(x.corrigee)}.
                        </strong>
                      )}
                    </li>
                  ))}
                </ul>
              )}
              <button
                type="button"
                className={cn(v2.boutonSecondaire, 'w-full sm:w-fit')}
                onClick={() => {
                  saisie.confirmer();
                  setEnvoi({ etat: 'repos' });
                }}
              >
                J’ai relu : garder mes changements
              </button>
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
          <p className="m-0 text-sm text-muted-foreground">
            NTanova relit avant de publier. Vous suivrez la relecture dans « Suivi ».
          </p>
          <div className="flex flex-wrap items-center gap-3">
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
            {changements.length > 0 && envoi.etat !== 'en_cours' && (
              <button
                type="button"
                className={v2.lien}
                onClick={() => {
                  saisie.vider();
                  setEssaye(false);
                  setEnvoi({ etat: 'repos' });
                }}
              >
                Annuler mes changements
              </button>
            )}
          </div>
        </form>
      )}
    </div>
  );
}

/** Un équipement dans l'éditeur : ce que dit la fiche, le choix de l'école, la précision. */
function LigneEditeur({
  cle,
  nom,
  ligne,
  change,
  changer,
  retirer,
}: {
  cle: ChangementEquipement['cle'];
  nom: string | null;
  ligne: LigneEquipement | undefined;
  change: ChangementEquipement | undefined;
  changer: (c: ChangementEquipement) => void;
  retirer: () => void;
}) {
  const id = useId();
  const etat: EtatEquipement = change?.etat ?? ligne?.etat ?? 'non_precise';
  const precision = change ? (change.precision ?? '') : (ligne?.precision ?? '');
  const libelle = nomDeLEquipement({ cle, nom });
  const ajoute = cle === 'autre' && !ligne;
  return (
    <li
      className={cn(
        'flex flex-col gap-2 border-t border-border py-3 first:border-t-0',
        change && 'border-l-4 border-l-primary pl-3',
      )}
      data-equipement={cle === 'autre' ? `autre:${nom}` : cle}
      data-change={change ? 'oui' : undefined}
    >
      <fieldset className="m-0 flex min-w-0 flex-col gap-2 border-0 p-0">
        <legend className="mb-1 font-bold">{libelle}</legend>
        <p className="m-0 text-sm text-muted-foreground">
          {ligne
            ? `Aujourd’hui : ${libelleEtatEcole[ligne.etat].toLocaleLowerCase('fr')}${ligne.precision ? ` (${ligne.precision})` : ''}, ${quiLeDit(ligne)}.`
            : ajoute
              ? 'Nouveau : il n’est pas encore sur votre page.'
              : 'Aujourd’hui : rien n’est dit.'}
        </p>
        <div className="flex flex-wrap gap-2">
          {ETATS.filter((e) => !ajoute || e !== 'non_precise').map((e) => (
            <label
              key={e}
              className={cn(
                v2.puce,
                'has-[:checked]:border-primary has-[:checked]:bg-succes has-[:checked]:text-primary-strong has-[:focus-visible]:ring-[3px] has-[:focus-visible]:ring-ring',
              )}
            >
              <input
                type="radio"
                className="sr-only"
                name={id}
                value={e}
                checked={etat === e}
                onChange={() =>
                  changer({
                    cle,
                    nom,
                    etat: e,
                    precision: e === 'non_precise' ? null : precision || null,
                  })
                }
              />
              {libelleEtatEcole[e]}
            </label>
          ))}
        </div>
        {etat !== 'non_precise' && (
          <label className="flex flex-col gap-1 text-sm">
            <span>
              Précision <span className="text-muted-foreground">(facultative)</span>
            </span>
            <input
              className={v2.champ}
              maxLength={PRECISION_MAX}
              value={precision}
              onChange={(ev) => changer({ cle, nom, etat, precision: ev.target.value })}
            />
          </label>
        )}
        {change && !ajoute && (
          <button type="button" className={cn(v2.lien, 'text-sm')} onClick={retirer}>
            Garder ce que dit la page<span className="sr-only"> pour {libelle}</span>
          </button>
        )}
        {ajoute && (
          <button type="button" className={cn(v2.lienDanger, 'w-fit text-sm')} onClick={retirer}>
            Ne pas l’ajouter<span className="sr-only"> : {libelle}</span>
          </button>
        )}
      </fieldset>
    </li>
  );
}
