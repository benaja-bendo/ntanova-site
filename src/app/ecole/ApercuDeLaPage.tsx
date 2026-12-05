/**
 * Lot C1 de « Mon école » (planches `Cn-p2-editeur-tel` et `-ordi`) : la page du site, comme un parent la voit, d'après
 * la version PUBLIÉE (`PortVitrineEcole.pagePubliee`). Un bloc par rubrique, son état, et l'action qui existe vraiment à
 * cet endroit : « Voir et corriger » pour les horaires et les équipements (leurs parcours), « Demander un changement à
 * NTanova » (Contact, nouvel onglet) pour les autres. Aucun « Modifier » sans circuit.
 *
 * La lecture publique est à part de celle des rubriques corrigeables : une panne de l'aperçu ne bloque ni une correction
 * ni son suivi.
 */
import { useCallback, useEffect, useRef, useState, type ReactNode } from 'react';
import {
  blocsDeLApercu,
  lienDemandeDeChangement,
  libelleEtatBloc,
  type BlocApercu,
  type EtatBloc,
} from '../../modele/apercu-page';
import { jourDuCongo } from '../../modele/date-declaration';
import type { PortEspaceEcole } from '../../modele/espace-ecole';
import { ErreurReseau, type EcolePubliee } from '../../modele/ports';
import { v2 } from '@/ui/v2/classes';
import { cn } from '@/lib/utils';

export type LecturePubliee =
  | { etat: 'lecture' }
  | { etat: 'pret'; ecole: EcolePubliee | null }
  | { etat: 'erreur'; reseau: boolean };

/** La page publiée du site, lue à l'ouverture de « Ma page » et au retour sur l'écran ; une réponse d'un autre compte est jetée. */
export function usePagePubliee(port: PortEspaceEcole, siteId: string) {
  const [lecture, setLecture] = useState<LecturePubliee>({ etat: 'lecture' });
  const enCours = useRef(0);
  // La lecture rend son résultat (ou rien, si une autre l'a remplacée ou si le compte a changé) ; l'appliquer est un autre geste.
  const charger = useCallback(async (): Promise<LecturePubliee | null> => {
    const moi = port.compte();
    const n = ++enCours.current;
    const courante = () => n === enCours.current && port.compte() === moi;
    try {
      const ecole = await port.pagePubliee(siteId);
      return courante() ? { etat: 'pret', ecole } : null;
    } catch (e) {
      return courante()
        ? { etat: 'erreur', reseau: e instanceof ErreurReseau || !navigator.onLine }
        : null;
    }
  }, [port, siteId]);
  useEffect(() => {
    let actif = true;
    const lireEtPoser = () =>
      void charger().then((l) => {
        if (actif && l) setLecture(l);
      });
    lireEtPoser();
    const auRetour = () => {
      if (document.visibilityState === 'visible') lireEtPoser();
    };
    document.addEventListener('visibilitychange', auRetour);
    addEventListener('online', auRetour);
    return () => {
      actif = false;
      document.removeEventListener('visibilitychange', auRetour);
      removeEventListener('online', auRetour);
    };
  }, [charger]);
  const lire = async () => {
    setLecture({ etat: 'lecture' });
    const l = await charger();
    if (l) setLecture(l);
  };
  return { lecture, lire };
}

const tonDeLEtat: Record<EtatBloc, string> = {
  publie: v2.pastilleSucces,
  absent: v2.pastilleNeutre,
  masque: v2.pastilleAttention,
  sans_page: v2.pastilleNeutre,
};

/** Un bloc de la page : son titre, son état, ce qu'il montre, puis l'action à cet endroit. */
export function Bloc({
  id,
  titre,
  pastille,
  commun,
  children,
  action,
}: {
  id: string;
  titre: string;
  pastille: { texte: string; classe: string };
  commun?: string | null;
  children: ReactNode;
  action: ReactNode;
}) {
  return (
    <section
      className={cn(v2.carte, 'h-full')}
      aria-labelledby={`ma-page-${id}`}
      data-rubrique={id}
    >
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h3 id={`ma-page-${id}`} className="m-0 font-serif text-lg font-bold">
          {titre}
        </h3>
        <span className={pastille.classe}>{pastille.texte}</span>
      </div>
      {commun && <p className="m-0 text-sm text-muted-foreground">{commun}</p>}
      {children}
      <div className="mt-auto">{action}</div>
    </section>
  );
}

/** Ce que lit un parent, ligne à ligne : le libellé à gauche, la valeur à droite (empilés si la place manque). */
function Lignes({ bloc }: { bloc: BlocApercu }) {
  if (!bloc.lignes.length) return null;
  return (
    <dl className="m-0 flex flex-col divide-y divide-border">
      {bloc.lignes.map((l, i) => (
        <div key={i} className="flex flex-wrap justify-between gap-x-4 gap-y-0.5 py-2">
          <dt className="text-muted-foreground">{l.libelle}</dt>
          <dd className="m-0 font-bold break-words">{l.valeur}</dd>
        </div>
      ))}
    </dl>
  );
}

/** Un bloc sans circuit : la version publiée et la seule porte honnête, Contact. */
export function BlocPublie({
  bloc,
  numeroPublic,
}: {
  bloc: BlocApercu;
  numeroPublic: string | null;
}) {
  return (
    <Bloc
      id={bloc.rubrique}
      titre={bloc.titre}
      pastille={{ texte: libelleEtatBloc[bloc.etat], classe: tonDeLEtat[bloc.etat] }}
      commun={bloc.commun}
      action={
        <a
          className={cn(v2.lien, 'min-h-12')}
          href={lienDemandeDeChangement(bloc.motif, numeroPublic)}
          target="_blank"
          rel="noopener"
        >
          Demander un changement à NTanova
          <span className="sr-only"> : {bloc.titre.toLowerCase()} (Contact, nouvel onglet)</span>
        </a>
      }
    >
      <Lignes bloc={bloc} />
      {bloc.phrase && <p className="m-0 text-sm">{bloc.phrase}</p>}
      {bloc.etat === 'sans_page' && (
        <p className="m-0 text-sm">Rien n’est encore publié pour ce site.</p>
      )}
    </Bloc>
  );
}

/**
 * Les blocs de la page, dans l'ordre des planches : `branches` place les rubriques à circuit (horaires, équipements) à leur
 * rang ; les autres viennent de la version publiée. Lecture en cours ou en panne : les blocs à circuit restent.
 */
export function BlocsDeLaPage({
  lecture,
  relire,
  numeroPublic,
  plusieursSites,
  branches,
}: {
  lecture: LecturePubliee;
  relire: () => void;
  numeroPublic: string | null;
  /** L'école a plusieurs sites (ceux de vos accès ; une fiche qui porte un nom de site le dit aussi). */
  plusieursSites: boolean;
  branches: { horaires: ReactNode; equipements: ReactNode };
}) {
  const blocs =
    lecture.etat === 'pret'
      ? blocsDeLApercu(lecture.ecole, {
          aujourdhui: jourDuCongo(),
          plusieursSites: plusieursSites || !!lecture.ecole?.etiquette,
        })
      : [];
  const avant = (rubriques: readonly string[]) =>
    blocs
      .filter((b) => rubriques.includes(b.rubrique))
      .map((b) => <BlocPublie key={b.rubrique} bloc={b} numeroPublic={numeroPublic} />);
  return (
    <>
      {lecture.etat === 'lecture' && (
        <p className="m-0 text-muted-foreground" role="status">
          Lecture de la version publiée…
        </p>
      )}
      {lecture.etat === 'erreur' && (
        <div className={cn(v2.bandeAttention, 'flex-col items-start')} role="status">
          <p className="m-0">
            {lecture.reseau
              ? 'Pas de réseau : la version publiée de votre page n’a pas pu être lue.'
              : 'La lecture de la version publiée de votre page a échoué.'}{' '}
            Vos horaires et vos équipements restent à corriger ci-dessous.
          </p>
          <button type="button" className={v2.lien} onClick={relire}>
            Réessayer
          </button>
        </div>
      )}
      <div className="grid items-stretch gap-3 lg:grid-cols-2">
        {avant(['identite', 'presentation', 'frais', 'contacts'])}
        {branches.horaires}
        {avant(['niveaux', 'admission'])}
        {branches.equipements}
        {avant(['adresse', 'photos', 'nouvelles'])}
      </div>
    </>
  );
}
