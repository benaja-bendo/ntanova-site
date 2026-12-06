import { useState } from 'react';
import {
  erreurAgrement,
  type AgrementSite,
  type AgrementsSite,
  type FormationSuperieurSite,
} from '../../modele/editeur-page';
import type { PortEspaceEcole } from '../../modele/espace-ecole';
import { libelleGenreAgrement } from '../../modele/libelles';
import { listes, type Valeur } from '../../modele/listes';
import { dateLongue } from '../../modele/pointe-noire';
import { preparerImage } from '../commun/image';
import { Bandeau } from '@/ui/v2/formulaire';
import { v2 } from '@/ui/v2/classes';

export function RubriqueAgrement({
  port,
  siteId,
  actuel,
  brouillon,
  formationsSuperieur,
  enAttente,
  onEnregistrerBrouillon,
  onEffacerBrouillon,
  onRetour,
}: {
  port: PortEspaceEcole;
  siteId: string;
  actuel: AgrementsSite;
  brouillon: AgrementsSite | null;
  formationsSuperieur: readonly FormationSuperieurSite[];
  enAttente: boolean;
  onEnregistrerBrouillon: (v: AgrementsSite) => void;
  onEffacerBrouillon: () => void;
  onRetour: () => void;
}) {
  const initial = brouillon ?? actuel;
  const [agrements, setAgrements] = useState<AgrementSite[]>(initial.agrements);

  const [editIdx, setEditIdx] = useState<number | null>(null);
  const [formationId, setFormationId] = useState('');
  const [genre, setGenre] = useState<Valeur<'accreditation_kind'>>('agrement');
  const [precisionGenre, setPrecisionGenre] = useState('');
  const [reference, setReference] = useState('');
  const [delivreLe, setDelivreLe] = useState('');
  const [autorite, setAutorite] = useState('Ministère de l’Enseignement');
  const [lienOfficiel, setLienOfficiel] = useState('');
  const [cheminPreuve, setCheminPreuve] = useState<string | null>(null);
  const [envoiPreuve, setEnvoiPreuve] = useState(false);

  const [errForm, setErrForm] = useState<string | null>(null);
  const [erreur, setErreur] = useState<string | null>(null);

  const formationsExistantes = formationsSuperieur.filter((f) => Boolean(f.id));

  const reinitForm = () => {
    setEditIdx(null);
    setFormationId('');
    setGenre('agrement');
    setPrecisionGenre('');
    setReference('');
    setDelivreLe('');
    setAutorite('Ministère de l’Enseignement');
    setLienOfficiel('');
    setCheminPreuve(null);
    setErrForm(null);
  };

  const ouvrirEdition = (idx: number) => {
    const a = agrements[idx];
    if (!a) return;
    setEditIdx(idx);
    setFormationId(a.formationId ?? '');
    setGenre(a.genre);
    setPrecisionGenre(a.precisionGenre ?? '');
    setReference(a.reference);
    setDelivreLe(a.delivreLe ?? '');
    setAutorite(a.autorite);
    setLienOfficiel(a.lienOfficiel ?? '');
    setCheminPreuve(a.cheminPreuve);
    setErrForm(null);
  };

  const choisirPreuve = async (fichier: File | null) => {
    if (!fichier || !port.televerserImageEcole) return;
    setEnvoiPreuve(true);
    setErrForm(null);
    try {
      const preparee = await preparerImage(fichier);
      const depose = await port.televerserImageEcole(siteId, preparee);
      setCheminPreuve(depose.storagePath);
    } catch (e) {
      setErrForm(e instanceof Error ? e.message : 'Impossible de téléverser ce justificatif.');
    } finally {
      setEnvoiPreuve(false);
    }
  };

  const validerLigne = () => {
    const ref = reference.trim();
    if (!ref || ref.length > 160) {
      setErrForm('Indiquez la référence officielle (ex. Arrêté n° 2024-118 MESRS).');
      return;
    }
    if (genre === 'autre' && !precisionGenre.trim()) {
      setErrForm('Précisez l’intitulé du document.');
      return;
    }
    if (lienOfficiel.trim() && !/^https:\/\/\S+$/.test(lienOfficiel.trim())) {
      setErrForm('Le lien officiel doit commencer par https://.');
      return;
    }
    if (cheminPreuve && !delivreLe) {
      setErrForm('Indiquez la date de délivrance lorsque vous joignez un justificatif.');
      return;
    }
    const cible = formationId || null;
    if (agrements.some((a, i) => i !== editIdx && (a.formationId ?? null) === cible)) {
      setErrForm('Une référence existe déjà pour cet établissement ou cette formation.');
      return;
    }
    const ligne: AgrementSite = {
      formationId: cible,
      genre,
      precisionGenre: genre === 'autre' ? precisionGenre.trim() : null,
      reference: ref,
      delivreLe: delivreLe || null,
      autorite: autorite.trim() || 'Déclaré par l’école',
      lienOfficiel: lienOfficiel.trim() || null,
      cheminPreuve,
    };
    if (editIdx !== null) {
      setAgrements((prev) => prev.map((x, i) => (i === editIdx ? ligne : x)));
    } else {
      setAgrements((prev) => [...prev, ligne]);
    }
    reinitForm();
    setErreur(null);
  };

  const nomCible = (pid: string | null) =>
    pid
      ? (formationsSuperieur.find((f) => f.id === pid)?.titre ?? 'Formation')
      : 'Tout l’établissement';

  const validerRubrique = () => {
    const val: AgrementsSite = { agrements };
    const err = erreurAgrement(val, actuel);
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
        <h2 id="rubrique-agrement" tabIndex={-1} className="m-0 font-serif text-xl font-bold">
          Agrément et références officielles
        </h2>
        <button type="button" className={v2.boutonSecondaire} onClick={onRetour}>
          Retour à Ma page
        </button>
      </div>

      {enAttente && (
        <Bandeau ton="attente">
          Une proposition sur vos agréments attend déjà la vérification de NTanova.
        </Bandeau>
      )}

      {erreur && <Bandeau ton="erreur">{erreur}</Bandeau>}

      <section className="flex flex-col gap-3 rounded-xl border border-border bg-card p-4">
        <p className="m-0 text-sm text-muted-foreground">
          Déclarez votre arrêté d’agrément, autorisation d’ouverture ou reconnaissance officielle.
          Le justificatif photo est facultatif et reste strictement privé chez NTanova : seule la
          référence vérifiée paraît sur votre fiche publique.
        </p>

        {agrements.length > 0 ? (
          <ul className="m-0 flex list-none flex-col gap-2 p-0">
            {agrements.map((a, idx) => (
              <li
                key={`${a.formationId ?? 'etab'}-${idx}`}
                className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-border px-3 py-2 text-sm"
              >
                <div className="flex flex-col gap-0.5">
                  <span className="font-bold">
                    {a.genre === 'autre' && a.precisionGenre
                      ? a.precisionGenre
                      : libelleGenreAgrement[a.genre]}{' '}
                    · {a.reference}
                  </span>
                  <span className="text-xs text-muted-foreground">
                    {nomCible(a.formationId)} · {a.autorite}
                    {a.delivreLe ? ` · délivré le ${dateLongue(a.delivreLe)}` : ''}
                    {a.cheminPreuve ? ' · justificatif privé joint' : ''}
                  </span>
                </div>
                <div className="flex gap-2">
                  <button
                    type="button"
                    disabled={enAttente}
                    className={v2.boutonSecondaire}
                    onClick={() => ouvrirEdition(idx)}
                  >
                    Modifier
                  </button>
                  <button
                    type="button"
                    disabled={enAttente}
                    className={v2.boutonRefus}
                    onClick={() => {
                      setAgrements((prev) => prev.filter((_, i) => i !== idx));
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
            Aucune référence d’agrément renseignée.
          </p>
        )}

        {!enAttente && (
          <div className="flex flex-col gap-3 rounded-lg border border-dashed border-border p-3">
            <p className="m-0 text-sm font-bold">
              {editIdx !== null ? 'Modifier cette référence' : 'Ajouter une référence officielle'}
            </p>
            {errForm && <Bandeau ton="erreur">{errForm}</Bandeau>}

            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
              {formationsExistantes.length > 0 && (
                <label className="flex flex-col gap-1 text-sm font-semibold sm:col-span-2">
                  <span>Portée</span>
                  <select
                    value={formationId}
                    onChange={(ev) => setFormationId(ev.target.value)}
                    className={v2.champ}
                  >
                    <option value="">Tout l’établissement</option>
                    {formationsExistantes.map((f) => (
                      <option key={f.id!} value={f.id!}>
                        Filière : {f.titre}
                      </option>
                    ))}
                  </select>
                </label>
              )}

              <label className="flex flex-col gap-1 text-sm font-semibold">
                <span>Type de document</span>
                <select
                  value={genre}
                  onChange={(ev) => setGenre(ev.target.value as Valeur<'accreditation_kind'>)}
                  className={v2.champ}
                >
                  {listes.accreditation_kind.map((k) => (
                    <option key={k} value={k}>
                      {libelleGenreAgrement[k]}
                    </option>
                  ))}
                </select>
              </label>

              {genre === 'autre' && (
                <label className="flex flex-col gap-1 text-sm font-semibold">
                  <span>Intitulé exact</span>
                  <input
                    type="text"
                    maxLength={80}
                    value={precisionGenre}
                    onChange={(ev) => setPrecisionGenre(ev.target.value)}
                    placeholder="Ex. Homologation CAMES"
                    className={v2.champ}
                  />
                </label>
              )}

              <label className="flex flex-col gap-1 text-sm font-semibold">
                <span>Numéro / référence officielle</span>
                <input
                  type="text"
                  maxLength={160}
                  value={reference}
                  onChange={(ev) => setReference(ev.target.value)}
                  placeholder="Ex. Arrêté n° 2024-118 MESRS"
                  className={v2.champ}
                />
              </label>

              <label className="flex flex-col gap-1 text-sm font-semibold">
                <span>Date de délivrance</span>
                <input
                  type="date"
                  value={delivreLe}
                  onChange={(ev) => setDelivreLe(ev.target.value)}
                  className={v2.champ}
                />
              </label>

              <label className="flex flex-col gap-1 text-sm font-semibold">
                <span>Autorité ou source</span>
                <input
                  type="text"
                  maxLength={200}
                  value={autorite}
                  onChange={(ev) => setAutorite(ev.target.value)}
                  placeholder="Ex. Ministère de l’Enseignement Supérieur"
                  className={v2.champ}
                />
              </label>

              <label className="flex flex-col gap-1 text-sm font-semibold">
                <span>Lien officiel (facultatif, https://)</span>
                <input
                  type="url"
                  maxLength={500}
                  value={lienOfficiel}
                  onChange={(ev) => setLienOfficiel(ev.target.value)}
                  placeholder="https://…"
                  className={v2.champ}
                />
              </label>
            </div>

            {port.televerserImageEcole && (
              <div className="flex flex-col gap-1.5 rounded-lg border border-border bg-muted/30 p-3">
                <span className="text-sm font-semibold">
                  Photo du document (privée, réservée à la vérification NTanova)
                </span>
                <input
                  type="file"
                  accept="image/jpeg,image/png,image/webp"
                  disabled={envoiPreuve}
                  onChange={(ev) => void choisirPreuve(ev.target.files?.[0] ?? null)}
                />
                {envoiPreuve && <p className="m-0 text-xs">Envoi sécurisé en cours…</p>}
                {cheminPreuve && (
                  <div className="flex flex-wrap items-center gap-2 text-xs">
                    <span>Justificatif joint ({cheminPreuve.split('/').at(-1)})</span>
                    <button type="button" className={v2.lien} onClick={() => setCheminPreuve(null)}>
                      Retirer le justificatif
                    </button>
                  </div>
                )}
              </div>
            )}

            <div className="flex flex-wrap gap-2">
              <button type="button" className={v2.boutonSecondaire} onClick={validerLigne}>
                {editIdx !== null ? 'Enregistrer cette référence' : 'Ajouter cette référence'}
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
