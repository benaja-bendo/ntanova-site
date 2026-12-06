import { useState } from 'react';
import {
  erreurFrais,
  type FormationSuperieurSite,
  type FraisSite,
  type LigneFraisSite,
  type PeriodeCantine,
  type PeriodeFrais,
} from '../../modele/editeur-page';
import { libelleNiveau } from '../../modele/libelles';
import { listes, type Valeur } from '../../modele/listes';
import { Bandeau } from '@/ui/v2/formulaire';
import { v2 } from '@/ui/v2/classes';

const LIB_PERIODE: Record<PeriodeFrais, string> = {
  mois: 'par mois',
  trimestre: 'par trimestre',
  annee: 'par an',
  autre: 'autre période',
};

const LIB_CANTINE: Record<PeriodeCantine, string> = {
  jour: 'par jour',
  mois: 'par mois',
  trimestre: 'par trimestre',
  annee: 'par an',
};

function formaterMontant(l: LigneFraisSite): string {
  const f = (n: number) => `${n.toLocaleString('fr-FR')} FCFA`;
  const per =
    l.periode === 'autre' && l.precisionPeriode ? l.precisionPeriode : LIB_PERIODE[l.periode];
  if (l.maximum === null) return `À partir de ${f(l.minimum)} ${per}`;
  if (l.maximum === l.minimum) return `${f(l.minimum)} ${per}`;
  return `De ${f(l.minimum)} à ${f(l.maximum)} ${per}`;
}

export function RubriqueFrais({
  actuel,
  brouillon,
  cyclesActifs,
  formationsSuperieur,
  peutAutoriserFrais,
  aide,
  enAttente,
  onEnregistrerBrouillon,
  onEffacerBrouillon,
  onRetour,
}: {
  actuel: FraisSite;
  brouillon: FraisSite | null;
  cyclesActifs: readonly Valeur<'niveau'>[];
  formationsSuperieur: readonly FormationSuperieurSite[];
  peutAutoriserFrais: boolean;
  aide: string;
  enAttente: boolean;
  onEnregistrerBrouillon: (v: FraisSite) => void;
  onEffacerBrouillon: () => void;
  onRetour: () => void;
}) {
  const initial = brouillon ?? actuel;
  const cyclesDisponibles = cyclesActifs.length > 0 ? cyclesActifs : listes.niveau;
  const formationsExistantes = formationsSuperieur.filter((f) => Boolean(f.id));

  const [lignes, setLignes] = useState<LigneFraisSite[]>(initial.lignes);
  const [consentement, setConsentement] = useState(initial.consentement);

  const [editIdx, setEditIdx] = useState<number | null>(null);
  const [annee, setAnnee] = useState('2026-2027');
  const [cycle, setCycle] = useState<Valeur<'niveau'>>(cyclesDisponibles[0] ?? 'primaire');
  const [classe, setClasse] = useState('');
  const [formationId, setFormationId] = useState('');
  const [modeMontant, setModeMontant] = useState<'exact' | 'fourchette' | 'a_partir_de'>('exact');
  const [minimum, setMinimum] = useState('');
  const [maximum, setMaximum] = useState('');
  const [periode, setPeriode] = useState<PeriodeFrais>('mois');
  const [precisionPeriode, setPrecisionPeriode] = useState('');
  const [moisFactures, setMoisFactures] = useState('9');
  const [inscription, setInscription] = useState('');
  const [reinscription, setReinscription] = useState('');
  const [cantine, setCantine] = useState('');
  const [periodeCantine, setPeriodeCantine] = useState<PeriodeCantine>('mois');
  const [note, setNote] = useState('');

  const [errLigne, setErrLigne] = useState<string | null>(null);
  const [erreur, setErreur] = useState<string | null>(null);

  const reinitForm = () => {
    setEditIdx(null);
    setClasse('');
    setFormationId('');
    setModeMontant('exact');
    setMinimum('');
    setMaximum('');
    setPeriode('mois');
    setPrecisionPeriode('');
    setMoisFactures('9');
    setInscription('');
    setReinscription('');
    setCantine('');
    setPeriodeCantine('mois');
    setNote('');
    setErrLigne(null);
  };

  const ouvrirEdition = (idx: number) => {
    const l = lignes[idx];
    if (!l) return;
    setEditIdx(idx);
    setAnnee(l.anneeScolaire ?? '2026-2027');
    setCycle(l.cycle);
    setClasse(l.classe ?? '');
    setFormationId(l.formationId ?? '');
    if (l.maximum === null) setModeMontant('a_partir_de');
    else if (l.maximum === l.minimum) setModeMontant('exact');
    else setModeMontant('fourchette');
    setMinimum(String(l.minimum));
    setMaximum(l.maximum !== null ? String(l.maximum) : '');
    setPeriode(l.periode);
    setPrecisionPeriode(l.precisionPeriode ?? '');
    setMoisFactures(l.moisFactures !== null ? String(l.moisFactures) : '');
    setInscription(l.inscription !== null ? String(l.inscription) : '');
    setReinscription(l.reinscription !== null ? String(l.reinscription) : '');
    setCantine(l.cantine !== null ? String(l.cantine) : '');
    setPeriodeCantine(l.periodeCantine ?? 'mois');
    setNote(l.note ?? '');
    setErrLigne(null);
  };

  const entier = (txt: string): number | null => {
    const t = txt.replace(/\s+/g, '');
    if (!t) return null;
    const n = Number(t);
    return Number.isInteger(n) && n >= 0 ? n : Number.NaN;
  };

  const validerLigne = () => {
    const min = entier(minimum);
    if (min === null || Number.isNaN(min) || min > 50_000_000) {
      setErrLigne('Indiquez un montant en FCFA (0 autorisé si la scolarité est prise en charge).');
      return;
    }
    let max: number | null = min;
    if (modeMontant === 'a_partir_de') max = null;
    else if (modeMontant === 'fourchette') {
      const m = entier(maximum);
      if (m === null || Number.isNaN(m) || m < min) {
        setErrLigne('Le montant maximum doit être supérieur ou égal au minimum.');
        return;
      }
      max = m;
    }
    if (periode === 'autre' && !precisionPeriode.trim()) {
      setErrLigne('Précisez la période choisie.');
      return;
    }
    const bm = periode === 'mois' ? entier(moisFactures) : null;
    if (bm !== null && (Number.isNaN(bm) || bm < 1 || bm > 12)) {
      setErrLigne('Indiquez un nombre de mois facturés entre 1 et 12.');
      return;
    }
    const ins = entier(inscription);
    if (ins !== null && Number.isNaN(ins)) {
      setErrLigne('Montant d’inscription invalide.');
      return;
    }
    const reins = entier(reinscription);
    if (reins !== null && Number.isNaN(reins)) {
      setErrLigne('Montant de réinscription invalide.');
      return;
    }
    const cant = entier(cantine);
    if (cant !== null && Number.isNaN(cant)) {
      setErrLigne('Montant de cantine invalide.');
      return;
    }

    const ligne: LigneFraisSite = {
      cycle,
      classe: classe.trim() || null,
      formationId: cycle === 'superieur' ? formationId || null : null,
      anneeScolaire: annee.trim() || null,
      minimum: min,
      maximum: max,
      periode,
      precisionPeriode: periode === 'autre' ? precisionPeriode.trim() : null,
      moisFactures: bm,
      inscription: ins,
      reinscription: reins,
      cantine: cant,
      periodeCantine: cant !== null ? periodeCantine : null,
      note: note.trim() || null,
    };

    const cle = [
      ligne.cycle,
      ligne.classe ?? '',
      ligne.formationId ?? '',
      ligne.periode,
      ligne.precisionPeriode ?? '',
      ligne.anneeScolaire ?? '',
    ].join('::');
    const doublon = lignes.some(
      (x, i) =>
        i !== editIdx &&
        [
          x.cycle,
          x.classe ?? '',
          x.formationId ?? '',
          x.periode,
          x.precisionPeriode ?? '',
          x.anneeScolaire ?? '',
        ].join('::') === cle,
    );
    if (doublon) {
      setErrLigne(
        'Une ligne existe déjà pour exactement la même classe, formation, période et année.',
      );
      return;
    }

    if (editIdx !== null) setLignes((prev) => prev.map((x, i) => (i === editIdx ? ligne : x)));
    else setLignes((prev) => [...prev, ligne]);
    // Modifier les montants impose de reconfirmer l'accord daté.
    setConsentement(false);
    reinitForm();
    setErreur(null);
  };

  const validerRubrique = () => {
    const val: FraisSite = { consentement: lignes.length > 0 ? consentement : false, lignes };
    const err = erreurFrais(val, actuel);
    if (err) {
      setErreur(err);
      return;
    }
    onEnregistrerBrouillon(val);
    onRetour();
  };

  const lectureSeule = enAttente || !peutAutoriserFrais;

  return (
    <div className={v2.pile}>
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h2 id="rubrique-frais" tabIndex={-1} className="m-0 font-serif text-xl font-bold">
          Frais de scolarité
        </h2>
        <button type="button" className={v2.boutonSecondaire} onClick={onRetour}>
          Retour à Ma page
        </button>
      </div>

      {!peutAutoriserFrais && (
        <Bandeau ton="prive">
          L’ajout, la modification ou le retrait des frais publics est réservé à la direction (ou à
          un compte « Tient la page » muni d’une délégation P10 explicite de NTanova).{' '}
          <a href={aide} className="underline font-semibold">
            Demander cette délégation à NTanova
          </a>
          .
        </Bandeau>
      )}

      {enAttente && (
        <Bandeau ton="attente">
          Une proposition sur les frais attend déjà la relecture de NTanova.
        </Bandeau>
      )}

      {erreur && <Bandeau ton="erreur">{erreur}</Bandeau>}

      <section className="flex flex-col gap-3 rounded-xl border border-border bg-card p-4">
        <p className="m-0 text-sm text-muted-foreground">
          Les frais ne paraissent jamais sans votre accord daté. Indiquez 0 FCFA seulement si la
          scolarité est effectivement prise en charge ; sinon retirez la ligne.
        </p>

        {lignes.length > 0 ? (
          <ul className="m-0 flex list-none flex-col gap-2 p-0">
            {lignes.map((l, idx) => (
              <li
                key={`${l.cycle}-${l.classe ?? 'all'}-${idx}`}
                className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-border px-3 py-2 text-sm"
              >
                <div className="flex flex-col gap-0.5">
                  <span className="font-bold">
                    {libelleNiveau[l.cycle]}
                    {l.classe ? ` · ${l.classe}` : ''}
                    {l.formationId
                      ? ` · ${formationsSuperieur.find((f) => f.id === l.formationId)?.titre ?? 'Formation'}`
                      : ''}
                    {l.anneeScolaire ? ` (${l.anneeScolaire})` : ''}
                  </span>
                  <span>{formaterMontant(l)}</span>
                  <span className="text-xs text-muted-foreground">
                    {[
                      l.moisFactures ? `${l.moisFactures} mois facturés` : null,
                      l.inscription !== null
                        ? `Inscription : ${l.inscription.toLocaleString('fr-FR')} FCFA`
                        : null,
                      l.reinscription !== null
                        ? `Réinscription : ${l.reinscription.toLocaleString('fr-FR')} FCFA`
                        : null,
                      l.cantine !== null && l.periodeCantine
                        ? `Cantine : ${l.cantine.toLocaleString('fr-FR')} FCFA ${LIB_CANTINE[l.periodeCantine]}`
                        : null,
                      l.note,
                    ]
                      .filter(Boolean)
                      .join(' · ')}
                  </span>
                </div>
                {!lectureSeule && (
                  <div className="flex gap-2">
                    <button
                      type="button"
                      className={v2.boutonSecondaire}
                      onClick={() => ouvrirEdition(idx)}
                    >
                      Modifier
                    </button>
                    <button
                      type="button"
                      className={v2.boutonRefus}
                      onClick={() => {
                        setLignes((prev) => prev.filter((_, i) => i !== idx));
                        setConsentement(false);
                        if (editIdx === idx) reinitForm();
                        setErreur(null);
                      }}
                    >
                      Retirer
                    </button>
                  </div>
                )}
              </li>
            ))}
          </ul>
        ) : (
          <p className="m-0 text-sm text-muted-foreground">Aucun frais publié pour ce site.</p>
        )}

        {!lectureSeule && (
          <div className="flex flex-col gap-3 rounded-lg border border-dashed border-border p-3">
            <p className="m-0 text-sm font-bold">
              {editIdx !== null ? 'Modifier cette ligne de frais' : 'Ajouter une ligne de frais'}
            </p>
            {errLigne && <Bandeau ton="erreur">{errLigne}</Bandeau>}

            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
              <label className="flex flex-col gap-1 text-sm font-semibold">
                <span>Année scolaire</span>
                <input
                  type="text"
                  maxLength={30}
                  value={annee}
                  onChange={(ev) => setAnnee(ev.target.value)}
                  placeholder="Ex. 2026-2027"
                  className={v2.champ}
                />
              </label>

              <label className="flex flex-col gap-1 text-sm font-semibold">
                <span>Cycle</span>
                <select
                  value={cycle}
                  onChange={(ev) => setCycle(ev.target.value as Valeur<'niveau'>)}
                  className={v2.champ}
                >
                  {cyclesDisponibles.map((c) => (
                    <option key={c} value={c}>
                      {libelleNiveau[c]}
                    </option>
                  ))}
                </select>
              </label>

              <label className="flex flex-col gap-1 text-sm font-semibold">
                <span>Classe ou groupe (facultatif)</span>
                <input
                  type="text"
                  maxLength={40}
                  value={classe}
                  onChange={(ev) => setClasse(ev.target.value)}
                  placeholder="Ex. CP1 à CM2, Terminale C"
                  className={v2.champ}
                />
              </label>

              {cycle === 'superieur' && formationsExistantes.length > 0 && (
                <label className="flex flex-col gap-1 text-sm font-semibold">
                  <span>Formation du supérieur (facultatif)</span>
                  <select
                    value={formationId}
                    onChange={(ev) => setFormationId(ev.target.value)}
                    className={v2.champ}
                  >
                    <option value="">Tout le supérieur</option>
                    {formationsExistantes.map((f) => (
                      <option key={f.id!} value={f.id!}>
                        {f.titre}
                      </option>
                    ))}
                  </select>
                </label>
              )}

              <label className="flex flex-col gap-1 text-sm font-semibold">
                <span>Forme du tarif</span>
                <select
                  value={modeMontant}
                  onChange={(ev) =>
                    setModeMontant(ev.target.value as 'exact' | 'fourchette' | 'a_partir_de')
                  }
                  className={v2.champ}
                >
                  <option value="exact">Montant fixe (FCFA)</option>
                  <option value="fourchette">Fourchette (de … à …)</option>
                  <option value="a_partir_de">À partir de …</option>
                </select>
              </label>

              <label className="flex flex-col gap-1 text-sm font-semibold">
                <span>{modeMontant === 'exact' ? 'Montant (FCFA)' : 'Montant minimum (FCFA)'}</span>
                <input
                  type="text"
                  inputMode="numeric"
                  value={minimum}
                  onChange={(ev) => setMinimum(ev.target.value)}
                  placeholder="Ex. 15000"
                  className={v2.champ}
                />
              </label>

              {modeMontant === 'fourchette' && (
                <label className="flex flex-col gap-1 text-sm font-semibold">
                  <span>Montant maximum (FCFA)</span>
                  <input
                    type="text"
                    inputMode="numeric"
                    value={maximum}
                    onChange={(ev) => setMaximum(ev.target.value)}
                    placeholder="Ex. 25000"
                    className={v2.champ}
                  />
                </label>
              )}

              <label className="flex flex-col gap-1 text-sm font-semibold">
                <span>Période</span>
                <select
                  value={periode}
                  onChange={(ev) => setPeriode(ev.target.value as PeriodeFrais)}
                  className={v2.champ}
                >
                  <option value="mois">Par mois</option>
                  <option value="trimestre">Par trimestre</option>
                  <option value="annee">Par an</option>
                  <option value="autre">Autre période</option>
                </select>
              </label>

              {periode === 'mois' && (
                <label className="flex flex-col gap-1 text-sm font-semibold">
                  <span>Mois facturés dans l’année (1 à 12)</span>
                  <input
                    type="text"
                    inputMode="numeric"
                    value={moisFactures}
                    onChange={(ev) => setMoisFactures(ev.target.value)}
                    placeholder="Ex. 9 ou 10"
                    className={v2.champ}
                  />
                </label>
              )}

              {periode === 'autre' && (
                <label className="flex flex-col gap-1 text-sm font-semibold">
                  <span>Précision sur la période</span>
                  <input
                    type="text"
                    maxLength={80}
                    value={precisionPeriode}
                    onChange={(ev) => setPrecisionPeriode(ev.target.value)}
                    placeholder="Ex. par semestre, par module"
                    className={v2.champ}
                  />
                </label>
              )}

              <label className="flex flex-col gap-1 text-sm font-semibold">
                <span>Inscription (FCFA, facultatif)</span>
                <input
                  type="text"
                  inputMode="numeric"
                  value={inscription}
                  onChange={(ev) => setInscription(ev.target.value)}
                  placeholder="Ex. 10000"
                  className={v2.champ}
                />
              </label>

              <label className="flex flex-col gap-1 text-sm font-semibold">
                <span>Réinscription (FCFA, facultatif)</span>
                <input
                  type="text"
                  inputMode="numeric"
                  value={reinscription}
                  onChange={(ev) => setReinscription(ev.target.value)}
                  placeholder="Ex. 5000"
                  className={v2.champ}
                />
              </label>

              <label className="flex flex-col gap-1 text-sm font-semibold">
                <span>Cantine (FCFA, facultatif)</span>
                <input
                  type="text"
                  inputMode="numeric"
                  value={cantine}
                  onChange={(ev) => setCantine(ev.target.value)}
                  placeholder="Ex. 25000"
                  className={v2.champ}
                />
              </label>

              {cantine.trim() !== '' && (
                <label className="flex flex-col gap-1 text-sm font-semibold">
                  <span>Période cantine</span>
                  <select
                    value={periodeCantine}
                    onChange={(ev) => setPeriodeCantine(ev.target.value as PeriodeCantine)}
                    className={v2.champ}
                  >
                    <option value="jour">Par jour</option>
                    <option value="mois">Par mois</option>
                    <option value="trimestre">Par trimestre</option>
                    <option value="annee">Par an</option>
                  </select>
                </label>
              )}

              <label className="flex flex-col gap-1 text-sm font-semibold sm:col-span-2">
                <span>Note pour les familles (facultatif)</span>
                <input
                  type="text"
                  maxLength={300}
                  value={note}
                  onChange={(ev) => setNote(ev.target.value)}
                  placeholder="Ex. Tenue et fournitures non comprises"
                  className={v2.champ}
                />
              </label>
            </div>

            <div className="flex flex-wrap gap-2">
              <button type="button" className={v2.boutonSecondaire} onClick={validerLigne}>
                {editIdx !== null ? 'Enregistrer cette ligne' : 'Ajouter cette ligne de frais'}
              </button>
              {editIdx !== null && (
                <button type="button" className={v2.lien} onClick={reinitForm}>
                  Annuler
                </button>
              )}
            </div>
          </div>
        )}

        {!lectureSeule && lignes.length > 0 && (
          <label className="flex min-h-11 cursor-pointer items-start gap-3 rounded-lg border-2 border-primary/40 bg-muted/30 p-3 text-sm font-semibold">
            <input
              type="checkbox"
              checked={consentement}
              onChange={(ev) => {
                setConsentement(ev.target.checked);
                setErreur(null);
              }}
              className="mt-0.5 h-5 w-5"
              data-champ="frais-accord-date"
            />
            <span>
              J’autorise NTanova à publier exactement ces montants en FCFA sur notre page publique
              (accord daté du jour de l’envoi, lié à ces montants).
            </span>
          </label>
        )}
      </section>

      {!lectureSeule && (
        <div className="flex flex-wrap items-center gap-3">
          <button type="button" className={v2.bouton} onClick={validerRubrique}>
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
      )}
    </div>
  );
}
