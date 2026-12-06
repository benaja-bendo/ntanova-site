import { useState } from 'react';
import {
  erreurFormationsSuperieur,
  type DomaineOption,
  type FormationSuperieurSite,
  type FormationsSuperieurSite,
} from '../../modele/editeur-page';
import {
  libelleDiplome,
  libelleRythme,
  libelleSelection,
  libelleSerie,
} from '../../modele/libelles';
import { listes, type Valeur } from '../../modele/listes';
import { Bandeau } from '@/ui/v2/formulaire';
import { v2 } from '@/ui/v2/classes';

const DIPLOMES_SUP: readonly Valeur<'diploma_kind'>[] = [
  'bts',
  'dut',
  'bachelor',
  'licence',
  'master',
  'ingenieur',
  'doctorat',
  'certificat',
  'cqp',
  'autre',
];

const SERIES_BAC: readonly Valeur<'bac_track'>[] = [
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

export function RubriqueFormationsSuperieur({
  actuel,
  brouillon,
  domaines,
  cycleSuperieurActif,
  peutAutoriserFrais,
  enAttente,
  onEnregistrerBrouillon,
  onEffacerBrouillon,
  onRetour,
}: {
  actuel: FormationsSuperieurSite;
  brouillon: FormationsSuperieurSite | null;
  domaines: readonly DomaineOption[];
  cycleSuperieurActif: boolean;
  peutAutoriserFrais: boolean;
  enAttente: boolean;
  onEnregistrerBrouillon: (v: FormationsSuperieurSite) => void;
  onEffacerBrouillon: () => void;
  onRetour: () => void;
}) {
  const initial = brouillon ?? actuel;
  const [formations, setFormations] = useState<FormationSuperieurSite[]>(initial.formations);

  const [editIdx, setEditIdx] = useState<number | null>(null);
  const [idCourant, setIdCourant] = useState<string | null>(null);
  const [titre, setTitre] = useState('');
  const [diplome, setDiplome] = useState<Valeur<'diploma_kind'> | ''>('licence');
  const [domaineSlug, setDomaineSlug] = useState('');
  const [duree, setDuree] = useState('3');
  const [niveauEntree, setNiveauEntree] = useState('');
  const [seriesBac, setSeriesBac] = useState<Valeur<'bac_track'>[]>([]);
  const [selection, setSelection] = useState<Valeur<'selection_kind'> | ''>('');
  const [rythmes, setRythmes] = useState<Valeur<'study_rhythm'>[]>(['jour']);
  const [delivrePar, setDelivrePar] = useState('');
  const [fraisDossier, setFraisDossier] = useState('');
  const [fraisConfirme, setFraisConfirme] = useState(false);

  const [errForm, setErrForm] = useState<string | null>(null);
  const [erreur, setErreur] = useState<string | null>(null);

  const reinitForm = () => {
    setEditIdx(null);
    setIdCourant(null);
    setTitre('');
    setDiplome('licence');
    setDomaineSlug('');
    setDuree('3');
    setNiveauEntree('');
    setSeriesBac([]);
    setSelection('');
    setRythmes(['jour']);
    setDelivrePar('');
    setFraisDossier('');
    setFraisConfirme(false);
    setErrForm(null);
  };

  const ouvrirEdition = (idx: number) => {
    const f = formations[idx];
    if (!f) return;
    setEditIdx(idx);
    setIdCourant(f.id);
    setTitre(f.titre);
    setDiplome(f.diplome ?? '');
    setDomaineSlug(f.domaineSlug ?? '');
    setDuree(f.dureeAnnees != null ? String(f.dureeAnnees) : '');
    setNiveauEntree(f.niveauEntree ?? '');
    setSeriesBac(f.seriesBacAdmises);
    setSelection(f.selection ?? '');
    setRythmes(f.rythmes);
    setDelivrePar(f.delivrePar ?? '');
    setFraisDossier(f.fraisDossierXaf != null ? String(f.fraisDossierXaf) : '');
    setFraisConfirme(f.fraisDossierConfirme);
    setErrForm(null);
  };

  const validerFormation = () => {
    const t = titre.trim();
    if (!t || t.length > 160) {
      setErrForm('Indiquez l’intitulé de la formation (ex. Licence Génie logiciel).');
      return;
    }
    const durNum = duree.trim() ? Number(duree.replace(',', '.')) : null;
    if (durNum !== null && (!Number.isFinite(durNum) || durNum < 0.5 || durNum > 8)) {
      setErrForm('Indiquez une durée entre 0,5 et 8 ans.');
      return;
    }
    const fraisNum = fraisDossier.trim() ? Number(fraisDossier.replace(/\s+/g, '')) : null;
    if (
      fraisNum !== null &&
      (!Number.isInteger(fraisNum) || fraisNum < 0 || fraisNum > 5_000_000)
    ) {
      setErrForm('Indiquez des frais de dossier en FCFA (entier entre 0 et 5 000 000).');
      return;
    }
    const doublon = formations.some(
      (f, i) => i !== editIdx && f.titre.trim().toLowerCase() === t.toLowerCase(),
    );
    if (doublon) {
      setErrForm('Une formation portant cet intitulé existe déjà.');
      return;
    }
    const ligne: FormationSuperieurSite = {
      id: idCourant,
      titre: t,
      diplome: diplome || null,
      domaineSlug: domaineSlug || null,
      dureeAnnees: durNum,
      niveauEntree: niveauEntree.trim() || null,
      seriesBacAdmises: seriesBac,
      selection: selection || null,
      rythmes,
      fraisDossierXaf: fraisNum,
      fraisDossierConfirme: fraisNum !== null && peutAutoriserFrais && fraisConfirme,
      delivrePar: delivrePar.trim() || null,
    };
    if (editIdx !== null) {
      setFormations((prev) => prev.map((x, i) => (i === editIdx ? ligne : x)));
    } else {
      setFormations((prev) => [...prev, ligne]);
    }
    reinitForm();
    setErreur(null);
  };

  const validerRubrique = () => {
    const val: FormationsSuperieurSite = { formations };
    const err = erreurFormationsSuperieur(val, actuel);
    if (err) {
      setErreur(err);
      return;
    }
    onEnregistrerBrouillon(val);
    onRetour();
  };

  return (
    <div className={v2.pile}>
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h2
          id="rubrique-formations-superieur"
          tabIndex={-1}
          className="m-0 font-serif text-xl font-bold"
        >
          Formations du supérieur
        </h2>
        <button type="button" className={v2.boutonSecondaire} onClick={onRetour}>
          Retour à Ma page
        </button>
      </div>

      {!cycleSuperieurActif && (
        <Bandeau ton="attente">
          Activez d’abord le cycle « Supérieur » dans « Niveaux, langues et séries » pour gérer les
          formations du supérieur de ce site.
        </Bandeau>
      )}

      {enAttente && (
        <Bandeau ton="attente">
          Une proposition sur les formations du supérieur attend déjà la relecture de NTanova.
        </Bandeau>
      )}

      {erreur && <Bandeau ton="erreur">{erreur}</Bandeau>}

      <section className="flex flex-col gap-3 rounded-xl border border-border bg-card p-4">
        <p className="m-0 text-sm text-muted-foreground">
          Ajoutez, modifiez ou retirez vos filières (BTS, Licence, Master, Ingénieur…). Une
          formation liée à des frais ou à un agrément ne peut pas être retirée tant que ceux-ci
          existent.
        </p>

        {formations.length > 0 ? (
          <ul className="m-0 flex list-none flex-col gap-2 p-0">
            {formations.map((f, idx) => (
              <li
                key={f.id ?? `new-${idx}-${f.titre}`}
                className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-border px-3 py-2 text-sm"
              >
                <div className="flex flex-col gap-0.5">
                  <span className="font-bold">
                    {f.diplome ? `${libelleDiplome[f.diplome]} · ` : ''}
                    {f.titre}
                  </span>
                  <span className="text-xs text-muted-foreground">
                    {[
                      f.dureeAnnees ? `${f.dureeAnnees} an${f.dureeAnnees > 1 ? 's' : ''}` : null,
                      f.niveauEntree,
                      f.selection ? libelleSelection[f.selection] : null,
                      f.rythmes.length ? f.rythmes.map((r) => libelleRythme[r]).join(', ') : null,
                      f.fraisDossierXaf !== null
                        ? `Dossier : ${f.fraisDossierXaf.toLocaleString('fr-FR')} FCFA${f.fraisDossierConfirme ? ' (public)' : ' (sans OUI)'}`
                        : null,
                    ]
                      .filter(Boolean)
                      .join(' · ') || 'Sans détail complémentaire'}
                  </span>
                </div>
                <div className="flex gap-2">
                  <button
                    type="button"
                    disabled={enAttente || !cycleSuperieurActif}
                    className={v2.boutonSecondaire}
                    onClick={() => ouvrirEdition(idx)}
                  >
                    Modifier
                  </button>
                  <button
                    type="button"
                    disabled={enAttente || !cycleSuperieurActif}
                    className={v2.boutonRefus}
                    onClick={() => {
                      setFormations((prev) => prev.filter((_, i) => i !== idx));
                      if (editIdx === idx) reinitForm();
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
            Aucune formation du supérieur renseignée.
          </p>
        )}

        {!enAttente && cycleSuperieurActif && (
          <div className="flex flex-col gap-3 rounded-lg border border-dashed border-border p-3">
            <p className="m-0 text-sm font-bold">
              {editIdx !== null ? 'Modifier cette formation' : 'Ajouter une formation'}
            </p>
            {errForm && <Bandeau ton="erreur">{errForm}</Bandeau>}

            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
              <label className="flex flex-col gap-1 text-sm font-semibold sm:col-span-2">
                <span>Intitulé de la formation</span>
                <input
                  type="text"
                  maxLength={160}
                  value={titre}
                  onChange={(ev) => {
                    setTitre(ev.target.value);
                    setErrForm(null);
                  }}
                  placeholder="Ex. Licence Informatique et Réseaux"
                  className={v2.champ}
                />
              </label>

              <label className="flex flex-col gap-1 text-sm font-semibold">
                <span>Diplôme</span>
                <select
                  value={diplome}
                  onChange={(ev) => setDiplome(ev.target.value as Valeur<'diploma_kind'> | '')}
                  className={v2.champ}
                >
                  <option value="">Non précisé</option>
                  {DIPLOMES_SUP.map((d) => (
                    <option key={d} value={d}>
                      {libelleDiplome[d]}
                    </option>
                  ))}
                </select>
              </label>

              <label className="flex flex-col gap-1 text-sm font-semibold">
                <span>Domaine</span>
                <select
                  value={domaineSlug}
                  onChange={(ev) => setDomaineSlug(ev.target.value)}
                  className={v2.champ}
                >
                  <option value="">Non précisé</option>
                  {domaines.map((d) => (
                    <option key={d.slug} value={d.slug}>
                      {d.nom}
                    </option>
                  ))}
                </select>
              </label>

              <label className="flex flex-col gap-1 text-sm font-semibold">
                <span>Durée (années)</span>
                <input
                  type="text"
                  inputMode="decimal"
                  value={duree}
                  onChange={(ev) => setDuree(ev.target.value)}
                  placeholder="Ex. 3 ou 2"
                  className={v2.champ}
                />
              </label>

              <label className="flex flex-col gap-1 text-sm font-semibold">
                <span>Niveau d’entrée</span>
                <input
                  type="text"
                  maxLength={80}
                  value={niveauEntree}
                  onChange={(ev) => setNiveauEntree(ev.target.value)}
                  placeholder="Ex. Bac C ou D, Bac +2"
                  className={v2.champ}
                />
              </label>

              <label className="flex flex-col gap-1 text-sm font-semibold">
                <span>Mode de sélection</span>
                <select
                  value={selection}
                  onChange={(ev) => setSelection(ev.target.value as Valeur<'selection_kind'> | '')}
                  className={v2.champ}
                >
                  <option value="">Non précisé</option>
                  {listes.selection_kind.map((s) => (
                    <option key={s} value={s}>
                      {libelleSelection[s]}
                    </option>
                  ))}
                </select>
              </label>

              <label className="flex flex-col gap-1 text-sm font-semibold">
                <span>Diplôme délivré par (facultatif)</span>
                <input
                  type="text"
                  maxLength={120}
                  value={delivrePar}
                  onChange={(ev) => setDelivrePar(ev.target.value)}
                  placeholder="Ex. Université Marien Ngouabi, État"
                  className={v2.champ}
                />
              </label>
            </div>

            <fieldset className="m-0 flex flex-col gap-1.5 border-0 p-0">
              <legend className="text-xs font-bold text-muted-foreground">Rythmes proposés</legend>
              <div className="flex flex-wrap gap-2">
                {listes.study_rhythm.map((r) => (
                  <label
                    key={r}
                    className="flex min-h-11 cursor-pointer items-center gap-2 rounded-lg border border-border px-3 py-1.5 text-sm"
                  >
                    <input
                      type="checkbox"
                      checked={rythmes.includes(r)}
                      onChange={() =>
                        setRythmes((prev) =>
                          prev.includes(r) ? prev.filter((x) => x !== r) : [...prev, r],
                        )
                      }
                      className="h-4 w-4"
                    />
                    <span>{libelleRythme[r]}</span>
                  </label>
                ))}
              </div>
            </fieldset>

            <fieldset className="m-0 flex flex-col gap-1.5 border-0 p-0">
              <legend className="text-xs font-bold text-muted-foreground">
                Séries du bac admises (facultatif)
              </legend>
              <div className="flex flex-wrap gap-1.5">
                {SERIES_BAC.map((b) => (
                  <label
                    key={b}
                    className="flex min-h-11 cursor-pointer items-center gap-1.5 rounded border border-border px-2.5 py-1 text-xs font-semibold"
                  >
                    <input
                      type="checkbox"
                      checked={seriesBac.includes(b)}
                      onChange={() =>
                        setSeriesBac((prev) =>
                          prev.includes(b) ? prev.filter((x) => x !== b) : [...prev, b],
                        )
                      }
                      className="h-4 w-4"
                    />
                    <span>{libelleSerie[b]}</span>
                  </label>
                ))}
              </div>
            </fieldset>

            <div className="grid grid-cols-1 gap-2 rounded-lg border border-border bg-muted/30 p-3">
              <label className="flex flex-col gap-1 text-sm font-semibold">
                <span>Frais de dossier en FCFA (facultatif)</span>
                <input
                  type="text"
                  inputMode="numeric"
                  value={fraisDossier}
                  disabled={!peutAutoriserFrais}
                  onChange={(ev) => setFraisDossier(ev.target.value)}
                  placeholder="Ex. 15000 (laisser vide si non communiqué)"
                  className={v2.champ}
                />
              </label>
              {peutAutoriserFrais ? (
                fraisDossier.trim() !== '' && (
                  <label className="flex min-h-11 cursor-pointer items-center gap-2 text-sm">
                    <input
                      type="checkbox"
                      checked={fraisConfirme}
                      onChange={(ev) => setFraisConfirme(ev.target.checked)}
                      className="h-4 w-4"
                    />
                    <span>
                      J’autorise NTanova à publier ce montant de frais de dossier sur notre page
                      (accord daté du jour de l’envoi).
                    </span>
                  </label>
                )
              ) : (
                <p className="m-0 text-xs text-muted-foreground">
                  La publication d’un montant financier est réservée à la direction (ou à un compte
                  habilité pour les frais).
                </p>
              )}
            </div>

            <div className="flex flex-wrap gap-2">
              <button type="button" className={v2.boutonSecondaire} onClick={validerFormation}>
                {editIdx !== null ? 'Enregistrer cette formation' : 'Ajouter cette formation'}
              </button>
              {editIdx !== null && (
                <button type="button" className={v2.lien} onClick={reinitForm}>
                  Annuler
                </button>
              )}
            </div>
          </div>
        )}
      </section>

      <div className="flex flex-wrap items-center gap-3">
        <button
          type="button"
          className={v2.bouton}
          disabled={enAttente || !cycleSuperieurActif}
          onClick={validerRubrique}
        >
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
