import { useState } from 'react';
import { jourDuCongo } from '../../modele/date-declaration';
import { erreurNouvelles, type NouvelleSite, type NouvellesSite } from '../../modele/editeur-page';
import type { PortEspaceEcole } from '../../modele/espace-ecole';
import { libelleGenreNouvelle } from '../../modele/libelles';
import { listes, type Valeur } from '../../modele/listes';
import { dateLongue } from '../../modele/pointe-noire';
import { preparerImage } from '../commun/image';
import { Bandeau } from '@/ui/v2/formulaire';
import { v2 } from '@/ui/v2/classes';

export function RubriqueNouvelles({
  port,
  siteId,
  actuel,
  brouillon,
  enAttente,
  onEnregistrerBrouillon,
  onEffacerBrouillon,
  onRetour,
}: {
  port: PortEspaceEcole;
  siteId: string;
  actuel: NouvellesSite;
  brouillon: NouvellesSite | null;
  enAttente: boolean;
  onEnregistrerBrouillon: (v: NouvellesSite) => void;
  onEffacerBrouillon: () => void;
  onRetour: () => void;
}) {
  const initial = brouillon ?? actuel;
  const [nouvelles, setNouvelles] = useState<NouvelleSite[]>(initial.nouvelles);

  const [editIdx, setEditIdx] = useState<number | null>(null);
  const [idCourant, setIdCourant] = useState<string | null>(null);
  const [genre, setGenre] = useState<Valeur<'post_kind'>>('inscriptions');
  const [titre, setTitre] = useState('');
  const [texte, setTexte] = useState('');
  const [publieeLe, setPublieeLe] = useState(jourDuCongo());
  const [mediaId, setMediaId] = useState<string | null>(null);
  const [nouveauMediaChemin, setNouveauMediaChemin] = useState<string | null>(null);
  const [nouveauMediaThumb, setNouveauMediaThumb] = useState<string | null>(null);
  const [legendeMedia, setLegendeMedia] = useState('');
  const [sansEnfant, setSansEnfant] = useState(false);
  const [envoiImage, setEnvoiImage] = useState(false);

  const [errForm, setErrForm] = useState<string | null>(null);
  const [erreur, setErreur] = useState<string | null>(null);

  const reinitForm = () => {
    setEditIdx(null);
    setIdCourant(null);
    setGenre('inscriptions');
    setTitre('');
    setTexte('');
    setPublieeLe(jourDuCongo());
    setMediaId(null);
    setNouveauMediaChemin(null);
    setNouveauMediaThumb(null);
    setLegendeMedia('');
    setSansEnfant(false);
    setErrForm(null);
  };

  const ouvrirEdition = (idx: number) => {
    const n = nouvelles[idx];
    if (!n) return;
    setEditIdx(idx);
    setIdCourant(n.id);
    setGenre(n.genre);
    setTitre(n.titre);
    setTexte(n.texte);
    setPublieeLe(n.publieeLe);
    setMediaId(n.mediaId);
    setNouveauMediaChemin(n.nouveauMediaChemin);
    setNouveauMediaThumb(n.nouveauMediaThumb);
    setLegendeMedia(n.legendeMedia ?? '');
    setSansEnfant(n.sansEnfantConfirme);
    setErrForm(null);
  };

  const choisirImage = async (fichier: File | null) => {
    if (!fichier || !port.televerserImageEcole) return;
    setEnvoiImage(true);
    setErrForm(null);
    try {
      const preparee = await preparerImage(fichier);
      const depose = await port.televerserImageEcole(siteId, preparee);
      setNouveauMediaChemin(depose.storagePath);
      setNouveauMediaThumb(depose.thumbPath);
      setMediaId(null);
      setSansEnfant(false);
    } catch (e) {
      setErrForm(e instanceof Error ? e.message : 'Impossible de téléverser cette image.');
    } finally {
      setEnvoiImage(false);
    }
  };

  const validerNouvelle = () => {
    const t = titre.trim();
    const b = texte.trim();
    if (!t || t.length > 80) {
      setErrForm('Indiquez un titre court (1 à 80 caractères).');
      return;
    }
    if (!b || b.length > 400) {
      setErrForm('Rédigez un texte factuel (1 à 400 caractères).');
      return;
    }
    if (!/^\d{4}-\d{2}-\d{2}$/.test(publieeLe)) {
      setErrForm('Indiquez une date de publication valide.');
      return;
    }
    if (nouveauMediaChemin && !sansEnfant) {
      setErrForm('Confirmez qu’aucun enfant n’est reconnaissable sur la photo.');
      return;
    }
    const ligne: NouvelleSite = {
      id: idCourant,
      genre,
      titre: t,
      texte: b,
      publieeLe,
      mediaId: nouveauMediaChemin ? null : mediaId,
      nouveauMediaChemin,
      nouveauMediaThumb,
      legendeMedia: legendeMedia.trim() || null,
      sansEnfantConfirme: Boolean(nouveauMediaChemin && sansEnfant),
    };
    if (editIdx !== null) setNouvelles((prev) => prev.map((x, i) => (i === editIdx ? ligne : x)));
    else setNouvelles((prev) => [...prev, ligne]);
    reinitForm();
    setErreur(null);
  };

  const validerRubrique = () => {
    const val: NouvellesSite = { nouvelles };
    const err = erreurNouvelles(val, actuel);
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
        <h2 id="rubrique-nouvelles" tabIndex={-1} className="m-0 font-serif text-xl font-bold">
          Nouvelles de l’école
        </h2>
        <button type="button" className={v2.boutonSecondaire} onClick={onRetour}>
          Retour à Ma page
        </button>
      </div>

      {enAttente && (
        <Bandeau ton="attente">
          Une proposition sur les nouvelles attend déjà la relecture de NTanova.
        </Bandeau>
      )}

      {erreur && <Bandeau ton="erreur">{erreur}</Bandeau>}

      <section className="flex flex-col gap-3 rounded-xl border border-border bg-card p-4">
        <p className="m-0 text-sm text-muted-foreground">
          Publiez des informations pratiques (rentrée, journées portes ouvertes, réunions de
          parents…). Chaque photo jointe doit être sans enfant reconnaissable.
        </p>

        {nouvelles.length > 0 ? (
          <ul className="m-0 flex list-none flex-col gap-2 p-0">
            {nouvelles.map((n, idx) => (
              <li
                key={n.id ?? `new-${idx}-${n.titre}`}
                className="flex flex-wrap items-start justify-between gap-2 rounded-lg border border-border px-3 py-2 text-sm"
              >
                <div className="flex flex-col gap-0.5">
                  <span className="font-bold">
                    {libelleGenreNouvelle[n.genre]} · {n.titre}
                  </span>
                  <span className="text-xs text-muted-foreground">{dateLongue(n.publieeLe)}</span>
                  <p className="m-0 text-sm">{n.texte}</p>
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
                      setNouvelles((prev) => prev.filter((_, i) => i !== idx));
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
          <p className="m-0 text-sm text-muted-foreground">Aucune nouvelle publiée pour ce site.</p>
        )}

        {!enAttente && (
          <div className="flex flex-col gap-3 rounded-lg border border-dashed border-border p-3">
            <p className="m-0 text-sm font-bold">
              {editIdx !== null ? 'Modifier cette nouvelle' : 'Ajouter une nouvelle'}
            </p>
            {errForm && <Bandeau ton="erreur">{errForm}</Bandeau>}

            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
              <label className="flex flex-col gap-1 text-sm font-semibold">
                <span>Catégorie</span>
                <select
                  value={genre}
                  onChange={(ev) => setGenre(ev.target.value as Valeur<'post_kind'>)}
                  className={v2.champ}
                >
                  {listes.post_kind.map((k) => (
                    <option key={k} value={k}>
                      {libelleGenreNouvelle[k]}
                    </option>
                  ))}
                </select>
              </label>

              <label className="flex flex-col gap-1 text-sm font-semibold">
                <span>Date</span>
                <input
                  type="date"
                  value={publieeLe}
                  onChange={(ev) => setPublieeLe(ev.target.value)}
                  className={v2.champ}
                />
              </label>

              <label className="flex flex-col gap-1 text-sm font-semibold sm:col-span-2">
                <span>Titre (80 caractères max)</span>
                <input
                  type="text"
                  maxLength={80}
                  value={titre}
                  onChange={(ev) => setTitre(ev.target.value)}
                  placeholder="Ex. Journée portes ouvertes le 15 septembre"
                  className={v2.champ}
                />
              </label>

              <label className="flex flex-col gap-1 text-sm font-semibold sm:col-span-2">
                <span>Texte (400 caractères max)</span>
                <textarea
                  rows={3}
                  maxLength={400}
                  value={texte}
                  onChange={(ev) => setTexte(ev.target.value)}
                  placeholder="Précisez les informations pratiques pour les familles…"
                  className={v2.champ}
                />
              </label>
            </div>

            {port.televerserImageEcole && (
              <div className="flex flex-col gap-2 rounded-lg border border-border bg-muted/30 p-3">
                <span className="text-sm font-semibold">Image d’illustration (facultative)</span>
                <input
                  type="file"
                  accept="image/jpeg,image/png,image/webp"
                  disabled={envoiImage}
                  onChange={(ev) => void choisirImage(ev.target.files?.[0] ?? null)}
                />
                {envoiImage && <p className="m-0 text-xs">Préparation et envoi en cours…</p>}
                {nouveauMediaChemin && (
                  <>
                    <label className="flex flex-col gap-1 text-xs font-semibold">
                      <span>Légende (60 caractères max, facultatif)</span>
                      <input
                        type="text"
                        maxLength={60}
                        value={legendeMedia}
                        onChange={(ev) => setLegendeMedia(ev.target.value)}
                        className={v2.champ}
                      />
                    </label>
                    <label className="flex min-h-11 cursor-pointer items-center gap-2 text-sm">
                      <input
                        type="checkbox"
                        checked={sansEnfant}
                        onChange={(ev) => setSansEnfant(ev.target.checked)}
                        className="h-4 w-4"
                      />
                      <span>Je confirme qu’aucun enfant n’est reconnaissable sur cette photo.</span>
                    </label>
                  </>
                )}
              </div>
            )}

            <div className="flex flex-wrap gap-2">
              <button type="button" className={v2.boutonSecondaire} onClick={validerNouvelle}>
                {editIdx !== null ? 'Enregistrer cette nouvelle' : 'Ajouter cette nouvelle'}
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
