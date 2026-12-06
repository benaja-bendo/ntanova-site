import { useState } from 'react';
import {
  erreurPlacesEffectifs,
  type EffectifClasse,
  type OuverturePlace,
  type PlacesEffectifsSite,
} from '../../modele/editeur-page';
import { libelleEtatPlaces, libelleNiveau, libelleTrancheEffectif } from '../../modele/libelles';
import { listes, type Valeur } from '../../modele/listes';
import { dateLongue } from '../../modele/pointe-noire';
import { Bandeau } from '@/ui/v2/formulaire';
import { v2 } from '@/ui/v2/classes';

export function RubriquePlacesEffectifs({
  actuel,
  brouillon,
  cyclesActifs,
  enAttente,
  onEnregistrerBrouillon,
  onEffacerBrouillon,
  onRetour,
}: {
  actuel: PlacesEffectifsSite;
  brouillon: PlacesEffectifsSite | null;
  cyclesActifs: readonly Valeur<'niveau'>[];
  enAttente: boolean;
  onEnregistrerBrouillon: (v: PlacesEffectifsSite) => void;
  onEffacerBrouillon: () => void;
  onRetour: () => void;
}) {
  const initial = brouillon ?? actuel;
  const cyclesDisponibles = cyclesActifs.length > 0 ? cyclesActifs : listes.niveau;

  const [afficherPlacesPublic, setAfficherPlacesPublic] = useState(initial.afficherPlacesPublic);
  const [afficherEffectifsPublic, setAfficherEffectifsPublic] = useState(
    initial.afficherEffectifsPublic,
  );
  const [places, setPlaces] = useState<OuverturePlace[]>(initial.places);
  const [effectifs, setEffectifs] = useState<EffectifClasse[]>(initial.effectifs);

  // Formulaire ajout/édition d'une ligne de places.
  const [pIdx, setPIdx] = useState<number | null>(null);
  const [pCycle, setPCycle] = useState<Valeur<'niveau'>>(cyclesDisponibles[0] ?? 'primaire');
  const [pClasse, setPClasse] = useState('');
  const [pEtat, setPEtat] = useState<Valeur<'opening_state'>>('disponibles');
  const [pPrecision, setPPrecision] = useState('');
  const [errPlace, setErrPlace] = useState<string | null>(null);

  // Formulaire ajout/édition d'une tranche d'effectif.
  const [eIdx, setEIdx] = useState<number | null>(null);
  const [eCycle, setECycle] = useState<Valeur<'niveau'>>(cyclesDisponibles[0] ?? 'primaire');
  const [eClasse, setEClasse] = useState('');
  const [eTranche, setETranche] = useState<Valeur<'class_size_band'>>('20_a_34');
  const [ePrecision, setEPrecision] = useState('');
  const [errEffectif, setErrEffectif] = useState<string | null>(null);

  const [erreur, setErreur] = useState<string | null>(null);

  const validerPlace = () => {
    const classe = pClasse.trim() || null;
    const precision = pPrecision.trim() || null;
    if (classe && classe.length > 40) {
      setErrPlace('Le nom de classe tient en 40 caractères au plus.');
      return;
    }
    if (pEtat === 'autre' && !precision) {
      setErrPlace('Précisez la situation des places lorsque vous choisissez « Autre ».');
      return;
    }
    const cle = `${pCycle}::${classe ?? ''}`;
    if (places.some((p, i) => i !== pIdx && `${p.cycle}::${p.classe ?? ''}` === cle)) {
      setErrPlace('Cette classe possède déjà une ligne de places.');
      return;
    }
    const ligne: OuverturePlace = { cycle: pCycle, classe, etat: pEtat, precision };
    if (pIdx !== null) setPlaces((prev) => prev.map((x, i) => (i === pIdx ? ligne : x)));
    else setPlaces((prev) => [...prev, ligne]);
    setPIdx(null);
    setPClasse('');
    setPEtat('disponibles');
    setPPrecision('');
    setErrPlace(null);
    setErreur(null);
  };

  const validerEffectif = () => {
    const classe = eClasse.trim() || null;
    const precision = ePrecision.trim() || null;
    if (classe && classe.length > 40) {
      setErrEffectif('Le nom de classe tient en 40 caractères au plus.');
      return;
    }
    if (eTranche === 'autre' && !precision) {
      setErrEffectif('Précisez l’effectif lorsque vous choisissez « Autre ».');
      return;
    }
    const cle = `${eCycle}::${classe ?? ''}`;
    if (effectifs.some((s, i) => i !== eIdx && `${s.cycle}::${s.classe ?? ''}` === cle)) {
      setErrEffectif('Cette classe possède déjà une tranche d’effectif.');
      return;
    }
    const ligne: EffectifClasse = { cycle: eCycle, classe, tranche: eTranche, precision };
    if (eIdx !== null) setEffectifs((prev) => prev.map((x, i) => (i === eIdx ? ligne : x)));
    else setEffectifs((prev) => [...prev, ligne]);
    setEIdx(null);
    setEClasse('');
    setETranche('20_a_34');
    setEPrecision('');
    setErrEffectif(null);
    setErreur(null);
  };

  const valeurActuelle: PlacesEffectifsSite = {
    afficherPlacesPublic,
    afficherEffectifsPublic,
    places,
    effectifs,
  };

  const validerRubrique = () => {
    const err = erreurPlacesEffectifs(valeurActuelle, actuel, cyclesActifs);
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
        <h2
          id="rubrique-places-effectifs"
          tabIndex={-1}
          className="m-0 font-serif text-xl font-bold"
        >
          Places disponibles et effectifs par classe
        </h2>
        <button type="button" className={v2.boutonSecondaire} onClick={onRetour}>
          Retour à Ma page
        </button>
      </div>

      {enAttente && (
        <Bandeau ton="attente">
          Une proposition sur les places et effectifs attend déjà la relecture de NTanova.
        </Bandeau>
      )}

      {erreur && <Bandeau ton="erreur">{erreur}</Bandeau>}

      <section className="flex flex-col gap-3 rounded-xl border border-border bg-card p-4">
        <div className="flex flex-col gap-1">
          <h3 className="m-0 text-base font-bold">Places disponibles</h3>
          <p className="m-0 text-sm text-muted-foreground">
            Chaque annonce de places reste visible pendant 30 jours après la date d’envoi, puis
            disparaît automatiquement si elle n’est pas renouvelée.
          </p>
        </div>

        <label className="flex min-h-11 cursor-pointer items-center gap-3 rounded-lg border border-border px-3 py-2 text-sm font-semibold">
          <input
            type="checkbox"
            checked={afficherPlacesPublic}
            disabled={enAttente}
            onChange={(ev) => {
              setAfficherPlacesPublic(ev.target.checked);
              setErreur(null);
            }}
            className="h-5 w-5"
          />
          <span>Afficher les places disponibles sur notre page publique</span>
        </label>

        {places.length > 0 ? (
          <ul className="m-0 flex list-none flex-col gap-2 p-0">
            {places.map((p, idx) => (
              <li
                key={`${p.cycle}-${p.classe ?? 'all'}-${idx}`}
                className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-border px-3 py-2 text-sm"
              >
                <div className="flex flex-col gap-0.5">
                  <span className="font-bold">
                    {libelleNiveau[p.cycle]}
                    {p.classe ? ` · ${p.classe}` : ''} — {libelleEtatPlaces[p.etat]}
                  </span>
                  {p.precision && (
                    <span className="text-xs text-muted-foreground">{p.precision}</span>
                  )}
                  {p.expireLe && (
                    <span className="text-xs text-muted-foreground">
                      Expiration actuelle : {dateLongue(p.expireLe)}
                    </span>
                  )}
                </div>
                <div className="flex gap-2">
                  <button
                    type="button"
                    disabled={enAttente}
                    className={v2.boutonSecondaire}
                    onClick={() => {
                      setPIdx(idx);
                      setPCycle(p.cycle);
                      setPClasse(p.classe ?? '');
                      setPEtat(p.etat);
                      setPPrecision(p.precision ?? '');
                      setErrPlace(null);
                    }}
                  >
                    Modifier
                  </button>
                  <button
                    type="button"
                    disabled={enAttente}
                    className={v2.boutonRefus}
                    onClick={() => {
                      setPlaces((prev) => prev.filter((_, i) => i !== idx));
                      if (pIdx === idx) setPIdx(null);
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
          <p className="m-0 text-sm text-muted-foreground">Aucune annonce de places renseignée.</p>
        )}

        {!enAttente && (
          <div className="flex flex-col gap-3 rounded-lg border border-dashed border-border p-3">
            <p className="m-0 text-sm font-bold">
              {pIdx !== null ? 'Modifier cette ligne de places' : 'Ajouter une ligne de places'}
            </p>
            {errPlace && <Bandeau ton="erreur">{errPlace}</Bandeau>}
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
              <label className="flex flex-col gap-1 text-sm font-semibold">
                <span>Cycle</span>
                <select
                  value={pCycle}
                  onChange={(ev) => setPCycle(ev.target.value as Valeur<'niveau'>)}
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
                <span>Classe (facultatif)</span>
                <input
                  type="text"
                  maxLength={40}
                  value={pClasse}
                  onChange={(ev) => setPClasse(ev.target.value)}
                  placeholder="Ex. 6e, Terminale C, Tout le primaire"
                  className={v2.champ}
                />
              </label>
              <label className="flex flex-col gap-1 text-sm font-semibold">
                <span>État</span>
                <select
                  value={pEtat}
                  onChange={(ev) => setPEtat(ev.target.value as Valeur<'opening_state'>)}
                  className={v2.champ}
                >
                  {listes.opening_state.map((o) => (
                    <option key={o} value={o}>
                      {libelleEtatPlaces[o]}
                    </option>
                  ))}
                </select>
              </label>
              <label className="flex flex-col gap-1 text-sm font-semibold">
                <span>Précision ({pEtat === 'autre' ? 'obligatoire' : 'facultative'})</span>
                <input
                  type="text"
                  maxLength={120}
                  value={pPrecision}
                  onChange={(ev) => setPPrecision(ev.target.value)}
                  placeholder="Ex. Rentrée d’octobre, internat complet"
                  className={v2.champ}
                />
              </label>
            </div>
            <div className="flex flex-wrap gap-2">
              <button type="button" className={v2.boutonSecondaire} onClick={validerPlace}>
                {pIdx !== null ? 'Enregistrer cette ligne' : 'Ajouter ces places'}
              </button>
              {pIdx !== null && (
                <button
                  type="button"
                  className={v2.lien}
                  onClick={() => {
                    setPIdx(null);
                    setPClasse('');
                    setPPrecision('');
                  }}
                >
                  Annuler
                </button>
              )}
            </div>
          </div>
        )}
      </section>

      <section className="flex flex-col gap-3 rounded-xl border border-border bg-card p-4">
        <div className="flex flex-col gap-1">
          <h3 className="m-0 text-base font-bold">Effectifs indicatifs par classe</h3>
          <p className="m-0 text-sm text-muted-foreground">
            Les effectifs s’affichent en tranches (jamais un nombre exact), uniquement si vous
            activez leur publication.
          </p>
        </div>

        <label className="flex min-h-11 cursor-pointer items-center gap-3 rounded-lg border border-border px-3 py-2 text-sm font-semibold">
          <input
            type="checkbox"
            checked={afficherEffectifsPublic}
            disabled={enAttente}
            onChange={(ev) => {
              setAfficherEffectifsPublic(ev.target.checked);
              setErreur(null);
            }}
            className="h-5 w-5"
          />
          <span>Afficher les tranches d’effectifs sur notre page publique</span>
        </label>

        {effectifs.length > 0 ? (
          <ul className="m-0 flex list-none flex-col gap-2 p-0">
            {effectifs.map((s, idx) => (
              <li
                key={`${s.cycle}-${s.classe ?? 'all'}-${idx}`}
                className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-border px-3 py-2 text-sm"
              >
                <div className="flex flex-col gap-0.5">
                  <span className="font-bold">
                    {libelleNiveau[s.cycle]}
                    {s.classe ? ` · ${s.classe}` : ''} — {libelleTrancheEffectif[s.tranche]}
                  </span>
                  {s.precision && (
                    <span className="text-xs text-muted-foreground">{s.precision}</span>
                  )}
                </div>
                <div className="flex gap-2">
                  <button
                    type="button"
                    disabled={enAttente}
                    className={v2.boutonSecondaire}
                    onClick={() => {
                      setEIdx(idx);
                      setECycle(s.cycle);
                      setEClasse(s.classe ?? '');
                      setETranche(s.tranche);
                      setEPrecision(s.precision ?? '');
                      setErrEffectif(null);
                    }}
                  >
                    Modifier
                  </button>
                  <button
                    type="button"
                    disabled={enAttente}
                    className={v2.boutonRefus}
                    onClick={() => {
                      setEffectifs((prev) => prev.filter((_, i) => i !== idx));
                      if (eIdx === idx) setEIdx(null);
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
          <p className="m-0 text-sm text-muted-foreground">Aucune tranche d’effectif renseignée.</p>
        )}

        {!enAttente && (
          <div className="flex flex-col gap-3 rounded-lg border border-dashed border-border p-3">
            <p className="m-0 text-sm font-bold">
              {eIdx !== null
                ? 'Modifier cette tranche d’effectif'
                : 'Ajouter une tranche d’effectif'}
            </p>
            {errEffectif && <Bandeau ton="erreur">{errEffectif}</Bandeau>}
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
              <label className="flex flex-col gap-1 text-sm font-semibold">
                <span>Cycle</span>
                <select
                  value={eCycle}
                  onChange={(ev) => setECycle(ev.target.value as Valeur<'niveau'>)}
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
                <span>Classe (facultatif)</span>
                <input
                  type="text"
                  maxLength={40}
                  value={eClasse}
                  onChange={(ev) => setEClasse(ev.target.value)}
                  placeholder="Ex. Primaire, 3e"
                  className={v2.champ}
                />
              </label>
              <label className="flex flex-col gap-1 text-sm font-semibold">
                <span>Tranche par classe</span>
                <select
                  value={eTranche}
                  onChange={(ev) => setETranche(ev.target.value as Valeur<'class_size_band'>)}
                  className={v2.champ}
                >
                  {listes.class_size_band.map((b) => (
                    <option key={b} value={b}>
                      {libelleTrancheEffectif[b]}
                    </option>
                  ))}
                </select>
              </label>
              <label className="flex flex-col gap-1 text-sm font-semibold">
                <span>Précision ({eTranche === 'autre' ? 'obligatoire' : 'facultative'})</span>
                <input
                  type="text"
                  maxLength={120}
                  value={ePrecision}
                  onChange={(ev) => setEPrecision(ev.target.value)}
                  placeholder="Ex. Groupes dédoublés en TP"
                  className={v2.champ}
                />
              </label>
            </div>
            <div className="flex flex-wrap gap-2">
              <button type="button" className={v2.boutonSecondaire} onClick={validerEffectif}>
                {eIdx !== null ? 'Enregistrer cet effectif' : 'Ajouter cet effectif'}
              </button>
              {eIdx !== null && (
                <button
                  type="button"
                  className={v2.lien}
                  onClick={() => {
                    setEIdx(null);
                    setEClasse('');
                    setEPrecision('');
                  }}
                >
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
