import { useId, useState } from 'react';
import {
  CYCLES_AVEC_SERIES,
  erreurEnseignement,
  type EnseignementSite,
  type SerieSite,
} from '../../modele/editeur-page';
import {
  libelleDiplome,
  libelleLangue,
  libelleNiveau,
  libelleRythme,
  libelleSerie,
} from '../../modele/libelles';
import { listes, type Valeur } from '../../modele/listes';
import { Bandeau } from '@/ui/v2/formulaire';
import { v2 } from '@/ui/v2/classes';

const SERIES_BAC_COURANTES: readonly Valeur<'bac_track'>[] = [
  'a',
  'c',
  'd',
  'e',
  'f1',
  'f2',
  'f3',
  'f4',
  'g1',
  'g2',
  'g3',
  'h',
  'autre',
];

const DIPLOMES_SECONDAIRE: readonly Valeur<'diploma_kind'>[] = [
  'bac',
  'bt',
  'cap',
  'cqp',
  'certificat',
  'autre',
];

export function RubriqueEnseignement({
  actuel,
  brouillon,
  enAttente,
  onEnregistrerBrouillon,
  onEffacerBrouillon,
  onRetour,
}: {
  actuel: EnseignementSite;
  brouillon: EnseignementSite | null;
  enAttente: boolean;
  onEnregistrerBrouillon: (v: EnseignementSite) => void;
  onEffacerBrouillon: () => void;
  onRetour: () => void;
}) {
  const idProg = useId();
  const initial = brouillon ?? actuel;

  const [cycles, setCycles] = useState<Valeur<'niveau'>[]>(initial.cycles);
  const [programme, setProgramme] = useState(initial.programme ?? '');
  const [langues, setLangues] = useState<Valeur<'teaching_language'>[]>(initial.langues);
  const [series, setSeries] = useState<SerieSite[]>(initial.series);

  // Formulaire d'ajout/modification d'une série secondaire/technique.
  const [editionIndex, setEditionIndex] = useState<number | null>(null);
  const [serieCycle, setSerieCycle] = useState<SerieSite['cycle']>('lycee');
  const [serieTitre, setSerieTitre] = useState('');
  const [serieBac, setSerieBac] = useState<Valeur<'bac_track'> | ''>('');
  const [serieDiplome, setSerieDiplome] = useState<Valeur<'diploma_kind'> | ''>('');
  const [serieRythmes, setSerieRythmes] = useState<Valeur<'study_rhythm'>[]>([]);
  const [erreurSerie, setErreurSerie] = useState<string | null>(null);
  const [erreur, setErreur] = useState<string | null>(null);

  const cyclesSeriesActifs = CYCLES_AVEC_SERIES.filter((c) => cycles.includes(c));

  const basculerCycle = (c: Valeur<'niveau'>) => {
    setErreur(null);
    if (cycles.includes(c)) {
      const restants = cycles.filter((x) => x !== c);
      setCycles(restants);
      // Retirer les séries rattachées à ce cycle dans le brouillon local.
      if (CYCLES_AVEC_SERIES.includes(c as SerieSite['cycle'])) {
        setSeries((prev) => prev.filter((s) => s.cycle !== c));
      }
    } else {
      setCycles(listes.niveau.filter((x) => x === c || cycles.includes(x)));
    }
  };

  const basculerLangue = (l: Valeur<'teaching_language'>) => {
    setErreur(null);
    setLangues((prev) => (prev.includes(l) ? prev.filter((x) => x !== l) : [...prev, l]));
  };

  const basculerRythme = (r: Valeur<'study_rhythm'>) => {
    setSerieRythmes((prev) => (prev.includes(r) ? prev.filter((x) => x !== r) : [...prev, r]));
  };

  const ouvrirEditionSerie = (idx: number) => {
    const s = series[idx];
    if (!s) return;
    setEditionIndex(idx);
    setSerieCycle(s.cycle);
    setSerieTitre(s.titre);
    setSerieBac(s.serieBac ?? '');
    setSerieDiplome(s.diplome ?? '');
    setSerieRythmes(s.rythmes);
    setErreurSerie(null);
  };

  const reinitialiserFormulaireSerie = () => {
    setEditionIndex(null);
    setSerieCycle(cyclesSeriesActifs[0] ?? 'lycee');
    setSerieTitre('');
    setSerieBac('');
    setSerieDiplome('');
    setSerieRythmes([]);
    setErreurSerie(null);
  };

  const validerSerie = () => {
    const t = serieTitre.trim();
    if (!cycles.includes(serieCycle)) {
      setErreurSerie('Cochez d’abord le cycle correspondant ci-dessus.');
      return;
    }
    if (!t || t.length > 160) {
      setErreurSerie(
        'Indiquez l’intitulé de la série ou filière (ex. Série C, F3 Électrotechnique).',
      );
      return;
    }
    const nouvelle: SerieSite = {
      cycle: serieCycle,
      titre: t,
      serieBac: serieBac || null,
      diplome: serieDiplome || null,
      rythmes: serieRythmes,
    };
    const doublon = series.some(
      (s, i) =>
        i !== editionIndex &&
        s.cycle === nouvelle.cycle &&
        s.titre.trim().toLowerCase() === t.toLowerCase(),
    );
    if (doublon) {
      setErreurSerie('Cette série figure déjà dans ce cycle.');
      return;
    }
    if (editionIndex !== null) {
      setSeries((prev) => prev.map((s, i) => (i === editionIndex ? nouvelle : s)));
    } else {
      setSeries((prev) => [...prev, nouvelle]);
    }
    reinitialiserFormulaireSerie();
    setErreur(null);
  };

  const valeurActuelle: EnseignementSite = {
    cycles,
    programme: programme.trim() || null,
    langues,
    series,
  };

  const validerRubrique = () => {
    const err = erreurEnseignement(valeurActuelle, actuel);
    if (err) {
      setErreur(err);
      return;
    }
    onEnregistrerBrouillon(valeurActuelle);
    onRetour();
  };

  return (
    <div className={v2.pile}>
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h2 id="rubrique-enseignement" tabIndex={-1} className="m-0 font-serif text-xl font-bold">
          Niveaux, langues et séries
        </h2>
        <button type="button" className={v2.boutonSecondaire} onClick={onRetour}>
          Retour à Ma page
        </button>
      </div>

      {enAttente && (
        <Bandeau ton="attente">
          Une correction de l’enseignement est déjà en cours chez NTanova. Attendez sa relecture ou
          retirez-la dans « Suivi » avant d’en envoyer une autre.
        </Bandeau>
      )}

      {erreur && <Bandeau ton="erreur">{erreur}</Bandeau>}

      <fieldset
        className="m-0 flex flex-col gap-3 rounded-xl border border-border bg-card p-4"
        disabled={enAttente}
      >
        <legend className="px-1 text-base font-bold">Cycles enseignés sur ce site</legend>
        <p className="m-0 text-sm text-muted-foreground">
          Cochez tous les niveaux réellement ouverts sur ce site. Un cycle rattaché à des frais, des
          formations du supérieur, des places ou des effectifs ne peut pas être retiré tant que ces
          lignes existent.
        </p>
        <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
          {listes.niveau.map((c) => {
            const coche = cycles.includes(c);
            return (
              <label
                key={c}
                className="flex min-h-11 cursor-pointer items-center gap-3 rounded-lg border border-border px-3 py-2 text-sm font-semibold"
              >
                <input
                  type="checkbox"
                  checked={coche}
                  onChange={() => basculerCycle(c)}
                  className="h-5 w-5"
                />
                <span>{libelleNiveau[c]}</span>
              </label>
            );
          })}
        </div>
      </fieldset>

      <div className="flex flex-col gap-3 rounded-xl border border-border bg-card p-4">
        <div className="flex flex-col gap-1.5">
          <label htmlFor={idProg} className="text-sm font-bold">
            Programme et particularité pédagogique (facultatif)
          </label>
          <input
            id={idProg}
            type="text"
            maxLength={200}
            value={programme}
            disabled={enAttente}
            onChange={(ev) => {
              setProgramme(ev.target.value);
              setErreur(null);
            }}
            placeholder="Ex. Programme congolais, parcours bilingue français-anglais"
            className={v2.champ}
          />
          <p className="m-0 text-xs text-muted-foreground">
            200 caractères maximum. Laissez vide pour retirer cette mention.
          </p>
        </div>

        <fieldset className="m-0 flex flex-col gap-2 border-0 p-0" disabled={enAttente}>
          <legend className="text-sm font-bold">Langues d’enseignement</legend>
          <div className="flex flex-wrap gap-2">
            {listes.teaching_language.map((l) => {
              const coche = langues.includes(l);
              return (
                <label
                  key={l}
                  className="flex min-h-11 cursor-pointer items-center gap-2 rounded-lg border border-border px-3 py-2 text-sm font-semibold"
                >
                  <input
                    type="checkbox"
                    checked={coche}
                    onChange={() => basculerLangue(l)}
                    className="h-4 w-4"
                  />
                  <span>{libelleLangue[l]}</span>
                </label>
              );
            })}
          </div>
        </fieldset>
      </div>

      {cyclesSeriesActifs.length > 0 && (
        <section className="flex flex-col gap-3 rounded-xl border border-border bg-card p-4">
          <div className="flex flex-col gap-1">
            <h3 className="m-0 text-base font-bold">Séries du lycée et filières techniques</h3>
            <p className="m-0 text-sm text-muted-foreground">
              Ajoutez, modifiez ou retirez les séries (A, C, D, F, G…) et filières techniques. Les
              formations du supérieur se gèrent dans leur propre rubrique.
            </p>
          </div>

          {series.length > 0 ? (
            <ul className="m-0 flex list-none flex-col gap-2 p-0">
              {series.map((s, idx) => (
                <li
                  key={`${s.cycle}-${s.titre}-${idx}`}
                  className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-border px-3 py-2 text-sm"
                >
                  <div className="flex flex-col gap-0.5">
                    <span className="font-bold">
                      {libelleNiveau[s.cycle]} · {s.titre}
                    </span>
                    <span className="text-xs text-muted-foreground">
                      {[
                        s.serieBac ? libelleSerie[s.serieBac] : null,
                        s.diplome ? libelleDiplome[s.diplome] : null,
                        s.rythmes.length ? s.rythmes.map((r) => libelleRythme[r]).join(', ') : null,
                      ]
                        .filter(Boolean)
                        .join(' · ') || 'Sans détail complémentaire'}
                    </span>
                  </div>
                  <div className="flex gap-2">
                    <button
                      type="button"
                      disabled={enAttente}
                      className={v2.boutonSecondaire}
                      onClick={() => ouvrirEditionSerie(idx)}
                    >
                      Modifier
                    </button>
                    <button
                      type="button"
                      disabled={enAttente}
                      className={v2.boutonRefus}
                      onClick={() => {
                        setSeries((prev) => prev.filter((_, i) => i !== idx));
                        if (editionIndex === idx) reinitialiserFormulaireSerie();
                        setErreur(null);
                      }}
                    >
                      Retirer
                    </button>
                  </div>
                </li>
              ))}
            </ul>
          ) : (
            <p className="m-0 text-sm text-muted-foreground">
              Aucune série renseignée pour le moment.
            </p>
          )}

          {!enAttente && (
            <div className="flex flex-col gap-3 rounded-lg border border-dashed border-border p-3">
              <p className="m-0 text-sm font-bold">
                {editionIndex !== null ? 'Modifier cette série' : 'Ajouter une série ou filière'}
              </p>
              {erreurSerie && <Bandeau ton="erreur">{erreurSerie}</Bandeau>}

              <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <label className="flex flex-col gap-1 text-sm font-semibold">
                  <span>Cycle</span>
                  <select
                    value={
                      cyclesSeriesActifs.includes(serieCycle) ? serieCycle : cyclesSeriesActifs[0]
                    }
                    onChange={(ev) => setSerieCycle(ev.target.value as SerieSite['cycle'])}
                    className={v2.champ}
                  >
                    {cyclesSeriesActifs.map((c) => (
                      <option key={c} value={c}>
                        {libelleNiveau[c]}
                      </option>
                    ))}
                  </select>
                </label>

                <label className="flex flex-col gap-1 text-sm font-semibold">
                  <span>Intitulé affiché</span>
                  <input
                    type="text"
                    maxLength={160}
                    value={serieTitre}
                    onChange={(ev) => {
                      setSerieTitre(ev.target.value);
                      setErreurSerie(null);
                    }}
                    placeholder="Ex. Série C, F3 Électrotechnique"
                    className={v2.champ}
                  />
                </label>

                <label className="flex flex-col gap-1 text-sm font-semibold">
                  <span>Série du bac (facultatif)</span>
                  <select
                    value={serieBac}
                    onChange={(ev) => setSerieBac(ev.target.value as Valeur<'bac_track'> | '')}
                    className={v2.champ}
                  >
                    <option value="">Aucune</option>
                    {SERIES_BAC_COURANTES.map((b) => (
                      <option key={b} value={b}>
                        {libelleSerie[b]}
                      </option>
                    ))}
                  </select>
                </label>

                <label className="flex flex-col gap-1 text-sm font-semibold">
                  <span>Diplôme préparé (facultatif)</span>
                  <select
                    value={serieDiplome}
                    onChange={(ev) =>
                      setSerieDiplome(ev.target.value as Valeur<'diploma_kind'> | '')
                    }
                    className={v2.champ}
                  >
                    <option value="">Aucun</option>
                    {DIPLOMES_SECONDAIRE.map((d) => (
                      <option key={d} value={d}>
                        {libelleDiplome[d]}
                      </option>
                    ))}
                  </select>
                </label>
              </div>

              <div className="flex flex-wrap gap-2">
                {listes.study_rhythm.map((r) => (
                  <label
                    key={r}
                    className="flex min-h-11 cursor-pointer items-center gap-2 rounded-lg border border-border px-3 py-1.5 text-sm"
                  >
                    <input
                      type="checkbox"
                      checked={serieRythmes.includes(r)}
                      onChange={() => basculerRythme(r)}
                      className="h-4 w-4"
                    />
                    <span>{libelleRythme[r]}</span>
                  </label>
                ))}
              </div>

              <div className="flex flex-wrap gap-2">
                <button type="button" className={v2.boutonSecondaire} onClick={validerSerie}>
                  {editionIndex !== null ? 'Enregistrer cette série' : 'Ajouter cette série'}
                </button>
                {editionIndex !== null && (
                  <button type="button" className={v2.lien} onClick={reinitialiserFormulaireSerie}>
                    Annuler
                  </button>
                )}
              </div>
            </div>
          )}
        </section>
      )}

      <div className="flex flex-wrap items-center gap-3">
        <button type="button" className={v2.bouton} disabled={enAttente} onClick={validerRubrique}>
          Garder ce changement pour l’envoi
        </button>
        {brouillon && (
          <button
            type="button"
            className={v2.boutonSecondaire}
            onClick={() => {
              onEffacerBrouillon();
              onRetour();
            }}
          >
            Annuler le brouillon
          </button>
        )}
      </div>
    </div>
  );
}
