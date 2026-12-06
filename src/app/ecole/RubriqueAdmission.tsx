import { useState } from 'react';
import {
  erreurAdmission,
  type AdmissionSite,
  type CampagneAdmissionSite,
  type EtapeAdmissionSite,
} from '../../modele/editeur-page';
import { libelleEtapeAdmission } from '../../modele/libelles';
import { listes, type Valeur } from '../../modele/listes';
import { dateLongue } from '../../modele/pointe-noire';
import { Bandeau } from '@/ui/v2/formulaire';
import { v2 } from '@/ui/v2/classes';

export function RubriqueAdmission({
  actuel,
  brouillon,
  enAttente,
  onEnregistrerBrouillon,
  onEffacerBrouillon,
  onRetour,
}: {
  actuel: AdmissionSite;
  brouillon: AdmissionSite | null;
  enAttente: boolean;
  onEnregistrerBrouillon: (v: AdmissionSite) => void;
  onEffacerBrouillon: () => void;
  onRetour: () => void;
}) {
  const initial = brouillon ?? actuel;
  const [campagnes, setCampagnes] = useState<CampagneAdmissionSite[]>(initial.campagnes);

  const [editIdx, setEditIdx] = useState<number | null>(null);
  const [annee, setAnnee] = useState('2026-2027');
  const [piecesTexte, setPiecesTexte] = useState('');
  const [ouDeposer, setOuDeposer] = useState('');
  const [surPlace, setSurPlace] = useState(false);
  const [etapes, setEtapes] = useState<EtapeAdmissionSite[]>([]);

  // Ajout d'étape dans la campagne en cours d'édition.
  const [stType, setStType] = useState<Valeur<'admission_step'>>('dossiers');
  const [stDebut, setStDebut] = useState('');
  const [stFin, setStFin] = useState('');
  const [stLibelle, setStLibelle] = useState('');
  const [errEtape, setErrEtape] = useState<string | null>(null);

  const [errCampagne, setErrCampagne] = useState<string | null>(null);
  const [erreur, setErreur] = useState<string | null>(null);

  const reinitCampagne = () => {
    setEditIdx(null);
    setAnnee('2026-2027');
    setPiecesTexte('');
    setOuDeposer('');
    setSurPlace(false);
    setEtapes([]);
    setErrCampagne(null);
    setErrEtape(null);
  };

  const ouvrirCampagne = (idx: number) => {
    const c = campagnes[idx];
    if (!c) return;
    setEditIdx(idx);
    setAnnee(c.anneeScolaire);
    setPiecesTexte(c.pieces.join('\n'));
    setOuDeposer(c.ouDeposer ?? '');
    setSurPlace(c.surPlaceSeulement);
    setEtapes(c.etapes);
    setErrCampagne(null);
    setErrEtape(null);
  };

  const ajouterEtape = () => {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(stDebut)) {
      setErrEtape('Choisissez une date de début.');
      return;
    }
    if (stFin && stFin < stDebut) {
      setErrEtape('La date de fin ne peut pas précéder la date de début.');
      return;
    }
    const lib = stType === 'rentree' ? stLibelle.trim() || null : null;
    if (etapes.some((e) => e.etape === stType && (e.libelle ?? null) === lib)) {
      setErrEtape('Cette étape figure déjà dans cette année.');
      return;
    }
    setEtapes((prev) => [
      ...prev,
      { etape: stType, debut: stDebut, fin: stFin || null, libelle: lib },
    ]);
    setStDebut('');
    setStFin('');
    setStLibelle('');
    setErrEtape(null);
  };

  const validerCampagne = () => {
    const an = annee.trim();
    if (!an || an.length > 30) {
      setErrCampagne('Indiquez l’année scolaire (ex. 2026-2027).');
      return;
    }
    const pieces = piecesTexte
      .split('\n')
      .map((l) => l.trim())
      .filter(Boolean);
    if (pieces.length > 10) {
      setErrCampagne('Dix pièces du dossier au plus.');
      return;
    }
    if (campagnes.some((c, i) => i !== editIdx && c.anneeScolaire.trim() === an)) {
      setErrCampagne('Cette année scolaire existe déjà ci-dessus.');
      return;
    }
    const nouvelle: CampagneAdmissionSite = {
      anneeScolaire: an,
      pieces,
      ouDeposer: ouDeposer.trim() || null,
      surPlaceSeulement: surPlace,
      etapes,
    };
    if (editIdx !== null) {
      setCampagnes((prev) => prev.map((x, i) => (i === editIdx ? nouvelle : x)));
    } else {
      setCampagnes((prev) => [...prev, nouvelle]);
    }
    reinitCampagne();
    setErreur(null);
  };

  const validerRubrique = () => {
    const val: AdmissionSite = { campagnes };
    const err = erreurAdmission(val, actuel);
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
        <h2 id="rubrique-admission" tabIndex={-1} className="m-0 font-serif text-xl font-bold">
          Admission et calendrier
        </h2>
        <button type="button" className={v2.boutonSecondaire} onClick={onRetour}>
          Retour à Ma page
        </button>
      </div>

      {enAttente && (
        <Bandeau ton="attente">
          Une proposition d’admission attend déjà la relecture de NTanova.
        </Bandeau>
      )}

      {erreur && <Bandeau ton="erreur">{erreur}</Bandeau>}

      <section className="flex flex-col gap-3 rounded-xl border border-border bg-card p-4">
        <p className="m-0 text-sm text-muted-foreground">
          Renseignez les pièces du dossier, le lieu de dépôt et les dates clés (dossiers, concours
          ou entretien, résultats, rentrée principale et rentrées supplémentaires). Une campagne
          dont toutes les dates sont passées disparaît automatiquement de la fiche publique.
        </p>

        {campagnes.length > 0 ? (
          <ul className="m-0 flex list-none flex-col gap-2 p-0">
            {campagnes.map((c, idx) => (
              <li
                key={`${c.anneeScolaire}-${idx}`}
                className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-border px-3 py-2 text-sm"
              >
                <div className="flex flex-col gap-0.5">
                  <span className="font-bold">Année {c.anneeScolaire}</span>
                  <span className="text-xs text-muted-foreground">
                    {c.pieces.length} pièce{c.pieces.length > 1 ? 's' : ''} · {c.etapes.length}{' '}
                    étape{c.etapes.length > 1 ? 's' : ''}
                    {c.ouDeposer ? ` · ${c.ouDeposer}` : ''}
                    {c.surPlaceSeulement ? ' · Dépôt sur place uniquement' : ''}
                  </span>
                </div>
                <div className="flex gap-2">
                  <button
                    type="button"
                    disabled={enAttente}
                    className={v2.boutonSecondaire}
                    onClick={() => ouvrirCampagne(idx)}
                  >
                    Modifier
                  </button>
                  <button
                    type="button"
                    disabled={enAttente}
                    className={v2.boutonRefus}
                    onClick={() => {
                      setCampagnes((prev) => prev.filter((_, i) => i !== idx));
                      if (editIdx === idx) reinitCampagne();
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
            Aucune campagne d’admission renseignée.
          </p>
        )}

        {!enAttente && (
          <div className="flex flex-col gap-3 rounded-lg border border-dashed border-border p-3">
            <p className="m-0 text-sm font-bold">
              {editIdx !== null
                ? 'Modifier cette année d’admission'
                : 'Ajouter une année d’admission'}
            </p>
            {errCampagne && <Bandeau ton="erreur">{errCampagne}</Bandeau>}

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
                <span>Où déposer le dossier (facultatif)</span>
                <input
                  type="text"
                  maxLength={300}
                  value={ouDeposer}
                  onChange={(ev) => setOuDeposer(ev.target.value)}
                  placeholder="Ex. Scolarité bâtiment A, lun–ven 8h–15h"
                  className={v2.champ}
                />
              </label>
            </div>

            <label className="flex min-h-11 cursor-pointer items-center gap-2 text-sm font-semibold">
              <input
                type="checkbox"
                checked={surPlace}
                onChange={(ev) => setSurPlace(ev.target.checked)}
                className="h-4 w-4"
              />
              <span>Dépôt sur place uniquement (pas de pré-inscription en ligne)</span>
            </label>

            <label className="flex flex-col gap-1 text-sm font-semibold">
              <span>Pièces du dossier (une par ligne, 10 max)</span>
              <textarea
                rows={4}
                value={piecesTexte}
                onChange={(ev) => setPiecesTexte(ev.target.value)}
                placeholder={
                  'Copie légalisée du baccalauréat\nExtrait d’acte de naissance\n2 photos d’identité'
                }
                className={v2.champ}
              />
            </label>

            <div className="flex flex-col gap-2 rounded-lg border border-border p-3">
              <p className="m-0 text-sm font-bold">Calendrier des étapes</p>
              {etapes.length > 0 && (
                <ul className="m-0 flex list-none flex-col gap-1.5 p-0 text-sm">
                  {etapes.map((s, i) => (
                    <li
                      key={`${s.etape}-${s.libelle ?? 'main'}-${i}`}
                      className="flex flex-wrap items-center justify-between gap-2 rounded border border-border px-2.5 py-1.5"
                    >
                      <span>
                        <b>
                          {libelleEtapeAdmission[s.etape]}
                          {s.libelle ? ` (${s.libelle})` : ''}
                        </b>{' '}
                        : {dateLongue(s.debut)}
                        {s.fin ? ` → ${dateLongue(s.fin)}` : ''}
                      </span>
                      <button
                        type="button"
                        className={v2.boutonRefus}
                        onClick={() => setEtapes((prev) => prev.filter((_, j) => j !== i))}
                      >
                        Retirer
                      </button>
                    </li>
                  ))}
                </ul>
              )}
              {errEtape && <Bandeau ton="erreur">{errEtape}</Bandeau>}
              <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                <label className="flex flex-col gap-1 text-xs font-semibold">
                  <span>Étape</span>
                  <select
                    value={stType}
                    onChange={(ev) => setStType(ev.target.value as Valeur<'admission_step'>)}
                    className={v2.champ}
                  >
                    {listes.admission_step.map((s) => (
                      <option key={s} value={s}>
                        {libelleEtapeAdmission[s]}
                      </option>
                    ))}
                  </select>
                </label>
                {stType === 'rentree' && (
                  <label className="flex flex-col gap-1 text-xs font-semibold">
                    <span>Libellé rentrée supplémentaire (facultatif)</span>
                    <input
                      type="text"
                      maxLength={40}
                      value={stLibelle}
                      onChange={(ev) => setStLibelle(ev.target.value)}
                      placeholder="Ex. 2e rentrée, Master"
                      className={v2.champ}
                    />
                  </label>
                )}
                <label className="flex flex-col gap-1 text-xs font-semibold">
                  <span>Date de début</span>
                  <input
                    type="date"
                    value={stDebut}
                    onChange={(ev) => setStDebut(ev.target.value)}
                    className={v2.champ}
                  />
                </label>
                <label className="flex flex-col gap-1 text-xs font-semibold">
                  <span>Date de fin (facultatif)</span>
                  <input
                    type="date"
                    value={stFin}
                    onChange={(ev) => setStFin(ev.target.value)}
                    className={v2.champ}
                  />
                </label>
              </div>
              <button type="button" className={v2.boutonSecondaire} onClick={ajouterEtape}>
                Ajouter cette étape
              </button>
            </div>

            <div className="flex flex-wrap gap-2">
              <button type="button" className={v2.boutonSecondaire} onClick={validerCampagne}>
                {editIdx !== null ? 'Enregistrer cette campagne' : 'Ajouter cette campagne'}
              </button>
              {editIdx !== null && (
                <button type="button" className={v2.lien} onClick={reinitCampagne}>
                  Annuler
                </button>
              )}
            </div>
          </div>
        )}
      </section>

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
