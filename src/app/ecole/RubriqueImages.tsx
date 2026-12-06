import { useRef, useState } from 'react';
import { deplacerElement, GALERIE_MAX, type EtatEditeurSite } from '../../modele/editeur-page';
import type { Valeur } from '../../modele/listes';
import { libelleSujetMedia } from '../../modele/libelles';
import type { PortEspaceEcole } from '../../modele/espace-ecole';
import { estSvg, ImageIllisible, preparerImage, svgVersPng } from '../commun/image';
import {
  IconeAlerte,
  IconeBas,
  IconeCadenas,
  IconeCamera,
  IconeCorbeille,
  IconeFait,
  IconeHaut,
  IconeRetour,
  IconeSansEnfant,
} from '@/ui/shadcn/icones';
import { Bandeau, Champ } from '@/ui/v2/formulaire';
import { v2 } from '@/ui/v2/classes';
import { cn } from '@/lib/utils';

type SujetMedia = Valeur<'media_subject'>;

const SUJETS_LIEU: readonly SujetMedia[] = [
  'batiment',
  'portail',
  'cour',
  'salle',
  'activite',
  'terrain',
  'enseigne',
  'autre',
];

export type BrouillonLogo =
  | { action: 'retirer' }
  | {
      action: 'remplacer';
      storagePath: string;
      thumbPath: string | null;
      apercuUrl: string;
      mime: string;
      largeur: number | null;
      hauteur: number | null;
      altText: string | null;
      sansEnfant: boolean;
    };

export type BrouillonCouverture =
  | { action: 'retirer' }
  | {
      action: 'remplacer';
      storagePath: string;
      thumbPath: string | null;
      apercuUrl: string;
      mime: string;
      largeur: number | null;
      hauteur: number | null;
      sujet: SujetMedia;
      legende: string | null;
      altText: string | null;
      sansEnfant: boolean;
    };

export type EntreeGalerieBrouillon =
  | {
      kind: 'existant';
      mediaId: string;
      chemin: string;
      apercuUrl: string | null;
      sujet: SujetMedia;
      legende: string | null;
      altText: string | null;
    }
  | {
      kind: 'nouveau';
      tempId: string;
      storagePath: string;
      thumbPath: string | null;
      apercuUrl: string;
      mime: string;
      largeur: number | null;
      hauteur: number | null;
      sujet: SujetMedia;
      legende: string | null;
      altText: string | null;
      sansEnfant: boolean;
    };

export interface BrouillonMediasSite {
  couverture: BrouillonCouverture | null;
  galerie: EntreeGalerieBrouillon[] | null;
}

export function RubriqueImages({
  port,
  etat,
  sectionInitiale = 'toutes',
  brouillonLogo,
  brouillonMedias,
  surEnregistrerLogo,
  surEnregistrerMedias,
  surEffacerLogo,
  surEffacerMedias,
  surRetraitUrgentMedia,
  surEnvoyerMaintenant,
  surRetour,
  bloqueeLogo,
  bloqueeMedias,
}: {
  port: PortEspaceEcole;
  etat: EtatEditeurSite;
  sectionInitiale?: 'toutes' | 'logo' | 'couverture' | 'galerie';
  brouillonLogo: BrouillonLogo | null;
  brouillonMedias: BrouillonMediasSite | null;
  surEnregistrerLogo: (v: BrouillonLogo) => void;
  surEnregistrerMedias: (v: BrouillonMediasSite) => void;
  surEffacerLogo: () => void;
  surEffacerMedias: () => void;
  surRetraitUrgentMedia: (mediaId: string, description: string) => void;
  surEnvoyerMaintenant: () => void;
  surRetour: () => void;
  bloqueeLogo: string | null;
  bloqueeMedias: string | null;
}) {
  const [logoState, setLogoState] = useState<BrouillonLogo | null>(brouillonLogo);
  const [couvState, setCouvState] = useState<BrouillonCouverture | null>(
    brouillonMedias?.couverture ?? null,
  );
  const [galerieState, setGalerieState] = useState<EntreeGalerieBrouillon[]>(() =>
    brouillonMedias?.galerie
      ? brouillonMedias.galerie
      : etat.mediasSite.galerie.map((g) => ({
          kind: 'existant' as const,
          mediaId: g.mediaId,
          chemin: g.storagePath,
          apercuUrl: null,
          sujet: g.sujet ?? 'cour',
          legende: g.legende ?? null,
          altText: g.altText,
        })),
  );
  const [galerieModifiee, setGalerieModifiee] = useState(Boolean(brouillonMedias?.galerie));
  const [televersement, setTeleversement] = useState<'logo' | 'couverture' | 'galerie' | null>(
    null,
  );
  const [erreur, setErreur] = useState<string | null>(null);
  const [sauveMsg, setSauveMsg] = useState<string | null>(null);
  const inputLogo = useRef<HTMLInputElement>(null);
  const inputCouv = useRef<HTMLInputElement>(null);
  const inputGal = useRef<HTMLInputElement>(null);

  const plusieursSites = etat.sites.length > 1;
  const aLogoPublie = Boolean(etat.logo.mediaId);

  const preparerEtTeleverser = async (fichier: File, accepterSvg: boolean) => {
    if (!port.televerserImageEcole)
      throw new Error('Téléversement indisponible dans cette session.');
    let source: Blob = fichier;
    if (estSvg(fichier)) {
      if (!accepterSvg) {
        throw new ImageIllisible('Choisissez une photo JPEG, PNG ou WebP (SVG réservé au logo).');
      }
      source = await svgVersPng(fichier, 1024);
    }
    const prep = await preparerImage(source);
    const up = await port.televerserImageEcole(etat.siteId, prep);
    return {
      storagePath: up.storagePath,
      thumbPath: up.thumbPath,
      apercuUrl: up.apercuUrl,
      mime: prep.mime,
      largeur: prep.largeur,
      hauteur: prep.hauteur,
    };
  };

  const choisirLogo = async (fichier: File | undefined) => {
    if (!fichier) return;
    setErreur(null);
    setTeleversement('logo');
    try {
      const up = await preparerEtTeleverser(fichier, true);
      setLogoState({
        action: 'remplacer',
        ...up,
        altText: etat.logo.altText ?? `Logo de ${etat.identiteEtablissement.nom}`,
        sansEnfant: true,
      });
    } catch (e) {
      setErreur(e instanceof Error ? e.message : 'Impossible de préparer ce logo.');
    } finally {
      setTeleversement(null);
      if (inputLogo.current) inputLogo.current.value = '';
    }
  };

  const choisirCouverture = async (fichier: File | undefined) => {
    if (!fichier) return;
    setErreur(null);
    setTeleversement('couverture');
    try {
      const up = await preparerEtTeleverser(fichier, false);
      setCouvState({
        action: 'remplacer',
        ...up,
        sujet: etat.mediasSite.couverture?.sujet ?? 'batiment',
        legende: etat.mediasSite.couverture?.legende ?? null,
        altText: etat.mediasSite.couverture?.altText ?? null,
        sansEnfant: false,
      });
    } catch (e) {
      setErreur(e instanceof Error ? e.message : 'Impossible de préparer cette couverture.');
    } finally {
      setTeleversement(null);
      if (inputCouv.current) inputCouv.current.value = '';
    }
  };

  const ajouterPhotoGalerie = async (fichier: File | undefined) => {
    if (!fichier) return;
    if (galerieState.length >= GALERIE_MAX) {
      setErreur('Douze photos au plus dans la galerie d’un site.');
      return;
    }
    setErreur(null);
    setTeleversement('galerie');
    try {
      const up = await preparerEtTeleverser(fichier, false);
      setGalerieState((prev) => [
        ...prev,
        {
          kind: 'nouveau',
          tempId: crypto.randomUUID(),
          ...up,
          sujet: 'cour',
          legende: null,
          altText: null,
          sansEnfant: false,
        },
      ]);
      setGalerieModifiee(true);
    } catch (e) {
      setErreur(e instanceof Error ? e.message : 'Impossible de préparer cette photo.');
    } finally {
      setTeleversement(null);
      if (inputGal.current) inputGal.current.value = '';
    }
  };

  const enregistrer = (puisEnvoyer: boolean) => {
    setErreur(null);
    setSauveMsg(null);
    if (logoState?.action === 'remplacer' && !logoState.sansEnfant) {
      setErreur(
        'Confirmez qu’aucun enfant ni aucune personne reconnaissable n’apparaît sur le logo.',
      );
      return;
    }
    if (couvState?.action === 'remplacer' && !couvState.sansEnfant) {
      setErreur(
        'Confirmez qu’aucun enfant ni aucune personne reconnaissable n’apparaît sur la couverture.',
      );
      return;
    }
    if (galerieModifiee && galerieState.some((g) => g.kind === 'nouveau' && !g.sansEnfant)) {
      setErreur(
        'Confirmez la règle « sans enfant ni visage reconnaissable » pour chaque photo ajoutée.',
      );
      return;
    }

    if (etat.peutProposerCommun && !bloqueeLogo) {
      if (logoState) surEnregistrerLogo(logoState);
      else if (brouillonLogo) surEffacerLogo();
    }
    if (!bloqueeMedias) {
      if (couvState || galerieModifiee) {
        surEnregistrerMedias({
          couverture: couvState,
          galerie: galerieModifiee ? galerieState : null,
        });
      } else if (brouillonMedias) {
        surEffacerMedias();
      }
    }

    if (puisEnvoyer) {
      surEnvoyerMaintenant();
    } else {
      setSauveMsg('Changements d’images gardés dans votre brouillon.');
    }
  };

  const aChangement = Boolean(
    logoState || couvState || galerieModifiee || brouillonLogo || brouillonMedias,
  );

  return (
    <div className="flex flex-col gap-5" data-editeur-rubrique="images">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <button type="button" onClick={surRetour} className={v2.boutonSecondaire}>
          <IconeRetour className="size-4" aria-hidden />
          Retour à Ma page
        </button>
        <span className={v2.pastilleNeutre}>
          <IconeSansEnfant className="size-3.5" aria-hidden />
          Sans enfant ni visage reconnaissable
        </span>
      </div>

      <div>
        <h2 className="m-0 font-serif text-xl font-bold">Logo, couverture et photos</h2>
        <p className={v2.mention}>
          Les métadonnées (EXIF, position GPS) sont automatiquement retirées avant l’envoi. Les
          images restent privées tant que NTanova ne les a pas contrôlées et publiées.
        </p>
      </div>

      {erreur && (
        <Bandeau ton="erreur">
          <IconeAlerte className="mr-1 inline size-4" aria-hidden />
          {erreur}
        </Bandeau>
      )}

      {/* 1. LOGO COMMUN */}
      <section
        className={cn(v2.carte, sectionInitiale === 'logo' && 'ring-2 ring-primary')}
        aria-labelledby="titre-editeur-logo"
      >
        <div className="flex flex-wrap items-center justify-between gap-2">
          <h3 id="titre-editeur-logo" className="m-0 font-serif text-lg font-bold">
            Logo de l’établissement
          </h3>
          <span className={v2.pastilleNeutre}>
            {plusieursSites ? `Commun aux ${etat.sites.length} sites` : 'Commun à l’école'}
          </span>
        </div>

        {!etat.peutProposerCommun ? (
          <Bandeau ton="prive">
            <span className="inline-flex items-center gap-1.5 font-semibold">
              <IconeCadenas className="size-4" aria-hidden />
              Accès limité à ce site
            </span>
            <p className="m-0 mt-1 text-sm">
              Le logo est commun à tout l’établissement. Un accès établissement est nécessaire pour
              le remplacer ou le retirer.
            </p>
          </Bandeau>
        ) : bloqueeLogo ? (
          <Bandeau ton="attente">{bloqueeLogo}</Bandeau>
        ) : (
          <div className="flex flex-col gap-3">
            <div className="flex flex-wrap items-center gap-4">
              <div className="flex size-20 shrink-0 items-center justify-center overflow-hidden rounded-xl border border-border bg-muted">
                {logoState?.action === 'remplacer' ? (
                  <img
                    src={logoState.apercuUrl}
                    alt={logoState.altText ?? ''}
                    className="size-full object-contain"
                  />
                ) : logoState?.action === 'retirer' ? (
                  <span className="px-2 text-center text-xs text-muted-foreground">
                    Logo retiré
                  </span>
                ) : aLogoPublie ? (
                  <span className="px-2 text-center text-xs font-semibold">Logo publié</span>
                ) : (
                  <span className="px-2 text-center text-xs text-muted-foreground">Aucun logo</span>
                )}
              </div>
              <div className="flex flex-wrap gap-2">
                <input
                  ref={inputLogo}
                  type="file"
                  accept="image/png,image/jpeg,image/webp,image/svg+xml"
                  className="sr-only"
                  onChange={(e) => void choisirLogo(e.target.files?.[0])}
                  data-input-fichier="logo"
                />
                <button
                  type="button"
                  className={cn(v2.boutonSecondaire, 'min-h-11')}
                  disabled={televersement !== null}
                  onClick={() => inputLogo.current?.click()}
                  data-action="choisir-logo"
                >
                  <IconeCamera className="size-4" aria-hidden />
                  {televersement === 'logo'
                    ? 'Préparation…'
                    : aLogoPublie || logoState?.action === 'remplacer'
                      ? 'Remplacer le logo'
                      : 'Ajouter un logo'}
                </button>
                {(aLogoPublie || logoState?.action === 'remplacer') && (
                  <button
                    type="button"
                    className={cn(v2.boutonSecondaire, 'min-h-11')}
                    onClick={() => setLogoState(aLogoPublie ? { action: 'retirer' } : null)}
                    data-action="retirer-logo"
                  >
                    <IconeCorbeille className="size-4" aria-hidden />
                    Retirer le logo
                  </button>
                )}
                {logoState && (
                  <button
                    type="button"
                    className={cn(v2.lien, 'min-h-11')}
                    onClick={() => setLogoState(null)}
                  >
                    Annuler ce changement
                  </button>
                )}
              </div>
            </div>

            {logoState?.action === 'remplacer' && (
              <div className="flex flex-col gap-3 rounded-lg border border-border bg-muted/40 p-3">
                <Champ
                  libelle="Texte alternatif du logo"
                  facultatif
                  aide="Lu à voix haute par les lecteurs d’écran (160 caractères max)."
                >
                  {(a) => (
                    <input
                      {...a}
                      type="text"
                      maxLength={160}
                      className={v2.champ}
                      value={logoState.altText ?? ''}
                      onChange={(e) =>
                        setLogoState({ ...logoState, altText: e.target.value || null })
                      }
                    />
                  )}
                </Champ>
                <label className="flex min-h-11 cursor-pointer items-start gap-3 text-sm">
                  <input
                    type="checkbox"
                    className="mt-0.5 size-5 shrink-0"
                    checked={logoState.sansEnfant}
                    onChange={(e) => setLogoState({ ...logoState, sansEnfant: e.target.checked })}
                    data-champ="logo-sans-enfant"
                  />
                  <span>
                    Je confirme qu’aucun enfant ni aucune personne reconnaissable n’apparaît sur ce
                    visuel.
                  </span>
                </label>
              </div>
            )}
          </div>
        )}
      </section>

      {/* 2. COUVERTURE DU SITE */}
      <section
        className={cn(v2.carte, sectionInitiale === 'couverture' && 'ring-2 ring-primary')}
        aria-labelledby="titre-editeur-couverture"
      >
        <div className="flex flex-wrap items-center justify-between gap-2">
          <h3 id="titre-editeur-couverture" className="m-0 font-serif text-lg font-bold">
            Couverture de ce site
          </h3>
          <span className={v2.pastilleNeutre}>Ce site uniquement</span>
        </div>

        {bloqueeMedias ? (
          <Bandeau ton="attente">{bloqueeMedias}</Bandeau>
        ) : (
          <div className="flex flex-col gap-3">
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
              <div>
                <p className="m-0 mb-1 text-xs font-semibold text-muted-foreground">
                  Aperçu téléphone
                </p>
                <div className="flex h-28 items-center justify-center overflow-hidden rounded-lg border border-border bg-muted">
                  {couvState?.action === 'remplacer' ? (
                    <img
                      src={couvState.apercuUrl}
                      alt={couvState.altText ?? ''}
                      className="size-full object-cover"
                    />
                  ) : couvState?.action === 'retirer' ? (
                    <span className="text-sm text-muted-foreground">Couverture retirée</span>
                  ) : etat.mediasSite.couverture ? (
                    <span className="text-sm font-medium">Couverture actuelle publiée</span>
                  ) : (
                    <span className="text-sm text-muted-foreground">Pas de couverture</span>
                  )}
                </div>
              </div>
              <div>
                <p className="m-0 mb-1 text-xs font-semibold text-muted-foreground">
                  Aperçu ordinateur
                </p>
                <div className="flex h-28 items-center justify-center overflow-hidden rounded-lg border border-border bg-muted">
                  {couvState?.action === 'remplacer' ? (
                    <img
                      src={couvState.apercuUrl}
                      alt={couvState.altText ?? ''}
                      className="size-full object-cover"
                    />
                  ) : couvState?.action === 'retirer' ? (
                    <span className="text-sm text-muted-foreground">Couverture retirée</span>
                  ) : etat.mediasSite.couverture ? (
                    <span className="text-sm font-medium">Couverture actuelle publiée</span>
                  ) : (
                    <span className="text-sm text-muted-foreground">Pas de couverture</span>
                  )}
                </div>
              </div>
            </div>

            <div className="flex flex-wrap gap-2">
              <input
                ref={inputCouv}
                type="file"
                accept="image/png,image/jpeg,image/webp"
                className="sr-only"
                onChange={(e) => void choisirCouverture(e.target.files?.[0])}
                data-input-fichier="couverture"
              />
              <button
                type="button"
                className={cn(v2.boutonSecondaire, 'min-h-11')}
                disabled={televersement !== null}
                onClick={() => inputCouv.current?.click()}
                data-action="choisir-couverture"
              >
                <IconeCamera className="size-4" aria-hidden />
                {televersement === 'couverture'
                  ? 'Préparation…'
                  : etat.mediasSite.couverture || couvState?.action === 'remplacer'
                    ? 'Remplacer la couverture'
                    : 'Ajouter une couverture'}
              </button>
              {(etat.mediasSite.couverture || couvState?.action === 'remplacer') && (
                <button
                  type="button"
                  className={cn(v2.boutonSecondaire, 'min-h-11')}
                  onClick={() =>
                    setCouvState(etat.mediasSite.couverture ? { action: 'retirer' } : null)
                  }
                  data-action="retirer-couverture"
                >
                  <IconeCorbeille className="size-4" aria-hidden />
                  Retirer la couverture
                </button>
              )}
              {etat.mediasSite.couverture && (
                <button
                  type="button"
                  className={cn(v2.lien, 'min-h-11')}
                  onClick={() =>
                    surRetraitUrgentMedia(
                      etat.mediasSite.couverture!.mediaId,
                      'Couverture publiée du site',
                    )
                  }
                  data-action="retrait-urgent-couverture"
                >
                  Retrait urgent
                </button>
              )}
              {couvState && (
                <button
                  type="button"
                  className={cn(v2.lien, 'min-h-11')}
                  onClick={() => setCouvState(null)}
                >
                  Annuler
                </button>
              )}
            </div>

            {couvState?.action === 'remplacer' && (
              <div className="grid grid-cols-1 gap-3 rounded-lg border border-border bg-muted/40 p-3 sm:grid-cols-2">
                <Champ libelle="Ce que montre la photo">
                  {(a) => (
                    <select
                      {...a}
                      className={v2.champ}
                      value={couvState.sujet}
                      onChange={(e) =>
                        setCouvState({
                          ...couvState,
                          sujet: e.target.value as SujetMedia,
                        })
                      }
                    >
                      {SUJETS_LIEU.map((s) => (
                        <option key={s} value={s}>
                          {libelleSujetMedia[s]}
                        </option>
                      ))}
                    </select>
                  )}
                </Champ>
                <Champ libelle="Légende" facultatif aide="60 caractères max.">
                  {(a) => (
                    <input
                      {...a}
                      type="text"
                      maxLength={60}
                      className={v2.champ}
                      value={couvState.legende ?? ''}
                      onChange={(e) =>
                        setCouvState({ ...couvState, legende: e.target.value || null })
                      }
                      data-champ="couverture-legende"
                    />
                  )}
                </Champ>
                <div className="sm:col-span-2">
                  <Champ
                    libelle="Texte alternatif (accessibilité)"
                    facultatif
                    aide="Décrivez brièvement le lieu pour les lecteurs d’écran (160 caractères max)."
                  >
                    {(a) => (
                      <input
                        {...a}
                        type="text"
                        maxLength={160}
                        className={v2.champ}
                        value={couvState.altText ?? ''}
                        onChange={(e) =>
                          setCouvState({ ...couvState, altText: e.target.value || null })
                        }
                        data-champ="couverture-alt"
                      />
                    )}
                  </Champ>
                </div>
                <label className="flex min-h-11 cursor-pointer items-start gap-3 text-sm sm:col-span-2">
                  <input
                    type="checkbox"
                    className="mt-0.5 size-5 shrink-0"
                    checked={couvState.sansEnfant}
                    onChange={(e) => setCouvState({ ...couvState, sansEnfant: e.target.checked })}
                    data-champ="couverture-sans-enfant"
                  />
                  <span>
                    Je confirme qu’aucun enfant ni aucune personne reconnaissable n’apparaît sur
                    cette couverture.
                  </span>
                </label>
              </div>
            )}
          </div>
        )}
      </section>

      {/* 3. GALERIE DU SITE (jusqu'à 12 photos) */}
      <section
        className={cn(v2.carte, sectionInitiale === 'galerie' && 'ring-2 ring-primary')}
        aria-labelledby="titre-editeur-galerie"
      >
        <div className="flex flex-wrap items-center justify-between gap-2">
          <h3 id="titre-editeur-galerie" className="m-0 font-serif text-lg font-bold">
            Galerie de ce site ({galerieState.length} / {GALERIE_MAX})
          </h3>
          <span className={v2.pastilleNeutre}>4 premières sur la fiche</span>
        </div>
        <p className={v2.mention}>
          Les 4 premières photos s’affichent directement sur la fiche des familles ; les suivantes
          s’ouvrent depuis la galerie. Utilisez « Monter » et « Descendre » pour choisir l’ordre.
        </p>

        {bloqueeMedias ? (
          <Bandeau ton="attente">{bloqueeMedias}</Bandeau>
        ) : (
          <div className="flex flex-col gap-3">
            <input
              ref={inputGal}
              type="file"
              accept="image/png,image/jpeg,image/webp"
              className="sr-only"
              onChange={(e) => void ajouterPhotoGalerie(e.target.files?.[0])}
              data-input-fichier="galerie"
            />
            <div>
              <button
                type="button"
                className={cn(v2.boutonSecondaire, 'min-h-11')}
                disabled={televersement !== null || galerieState.length >= GALERIE_MAX}
                onClick={() => inputGal.current?.click()}
                data-action="ajouter-photo-galerie"
              >
                <IconeCamera className="size-4" aria-hidden />
                {televersement === 'galerie' ? 'Préparation…' : 'Ajouter une photo'}
              </button>
            </div>

            {galerieState.length === 0 ? (
              <p className={v2.mention}>Aucune photo dans la galerie de ce site.</p>
            ) : (
              <ol className="m-0 flex list-none flex-col gap-3 p-0">
                {galerieState.map((item, idx) => {
                  const key = item.kind === 'existant' ? item.mediaId : item.tempId;
                  return (
                    <li
                      key={key}
                      className="flex flex-col gap-3 rounded-lg border border-border p-3"
                      data-galerie-item={idx}
                    >
                      <div className="flex flex-wrap items-center justify-between gap-2">
                        <div className="flex items-center gap-3">
                          <div className="flex size-16 shrink-0 items-center justify-center overflow-hidden rounded-md bg-muted">
                            {item.apercuUrl ? (
                              <img
                                src={item.apercuUrl}
                                alt={item.altText ?? ''}
                                className="size-full object-cover"
                              />
                            ) : (
                              <span className="text-xs text-muted-foreground">#{idx + 1}</span>
                            )}
                          </div>
                          <div>
                            <p className="m-0 text-sm font-semibold">
                              Photo {idx + 1} · {libelleSujetMedia[item.sujet]}
                            </p>
                            <p className="m-0 text-xs text-muted-foreground">
                              {idx < 4
                                ? 'Affichée dans les 4 premières sur votre page'
                                : 'Accessible en ouvrant la galerie'}
                            </p>
                          </div>
                        </div>

                        <div className="flex flex-wrap items-center gap-1.5">
                          <button
                            type="button"
                            className={cn(v2.boutonSecondaire, 'min-h-11 px-2.5')}
                            disabled={idx === 0}
                            aria-label={`Monter la photo ${idx + 1}`}
                            onClick={() => {
                              setGalerieState((g) => deplacerElement(g, idx, -1));
                              setGalerieModifiee(true);
                            }}
                          >
                            <IconeHaut className="size-4" aria-hidden />
                            Monter
                          </button>
                          <button
                            type="button"
                            className={cn(v2.boutonSecondaire, 'min-h-11 px-2.5')}
                            disabled={idx === galerieState.length - 1}
                            aria-label={`Descendre la photo ${idx + 1}`}
                            onClick={() => {
                              setGalerieState((g) => deplacerElement(g, idx, 1));
                              setGalerieModifiee(true);
                            }}
                          >
                            <IconeBas className="size-4" aria-hidden />
                            Descendre
                          </button>
                          {item.kind === 'existant' && (
                            <button
                              type="button"
                              className={cn(v2.lien, 'min-h-11 px-2.5')}
                              onClick={() =>
                                surRetraitUrgentMedia(
                                  item.mediaId,
                                  item.legende ||
                                    `Photo ${idx + 1} (${libelleSujetMedia[item.sujet]})`,
                                )
                              }
                            >
                              Retrait urgent
                            </button>
                          )}
                          <button
                            type="button"
                            className={cn(v2.boutonSecondaire, 'min-h-11 px-2.5')}
                            aria-label={`Retirer la photo ${idx + 1}`}
                            onClick={() => {
                              setGalerieState((g) => g.filter((_, i) => i !== idx));
                              setGalerieModifiee(true);
                            }}
                            data-action={`retirer-galerie-${idx}`}
                          >
                            <IconeCorbeille className="size-4" aria-hidden />
                            Retirer
                          </button>
                        </div>
                      </div>

                      <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <Champ libelle="Légende" facultatif>
                          {(a) => (
                            <input
                              {...a}
                              type="text"
                              maxLength={60}
                              className={v2.champ}
                              value={item.legende ?? ''}
                              onChange={(e) => {
                                const val = e.target.value || null;
                                setGalerieState((g) =>
                                  g.map((x, i) => (i === idx ? { ...x, legende: val } : x)),
                                );
                                setGalerieModifiee(true);
                              }}
                            />
                          )}
                        </Champ>
                        <Champ libelle="Texte alternatif" facultatif>
                          {(a) => (
                            <input
                              {...a}
                              type="text"
                              maxLength={160}
                              className={v2.champ}
                              value={item.altText ?? ''}
                              onChange={(e) => {
                                const val = e.target.value || null;
                                setGalerieState((g) =>
                                  g.map((x, i) => (i === idx ? { ...x, altText: val } : x)),
                                );
                                setGalerieModifiee(true);
                              }}
                            />
                          )}
                        </Champ>
                      </div>

                      {item.kind === 'nouveau' && (
                        <label className="flex min-h-11 cursor-pointer items-start gap-3 text-sm">
                          <input
                            type="checkbox"
                            className="mt-0.5 size-5 shrink-0"
                            checked={item.sansEnfant}
                            onChange={(e) => {
                              const checked = e.target.checked;
                              setGalerieState((g) =>
                                g.map((x, i) =>
                                  i === idx && x.kind === 'nouveau'
                                    ? { ...x, sansEnfant: checked }
                                    : x,
                                ),
                              );
                            }}
                            data-champ={`galerie-sans-enfant-${idx}`}
                          />
                          <span>
                            Aucun enfant ni aucune personne reconnaissable n’apparaît sur cette
                            photo.
                          </span>
                        </label>
                      )}
                    </li>
                  );
                })}
              </ol>
            )}
          </div>
        )}
      </section>

      {sauveMsg && (
        <Bandeau ton="envoye">
          <IconeFait className="mr-1 inline size-4" aria-hidden />
          {sauveMsg}
        </Bandeau>
      )}

      <div className="flex flex-wrap items-center justify-end gap-3">
        <button
          type="button"
          className={cn(v2.boutonSecondaire, 'min-h-11')}
          disabled={!aChangement}
          onClick={() => enregistrer(false)}
          data-action="garder-brouillon-images"
        >
          Garder dans mes changements
        </button>
        <button
          type="button"
          className={cn(v2.bouton, 'min-h-11')}
          disabled={!aChangement}
          onClick={() => enregistrer(true)}
          data-action="verifier-envoyer-images"
        >
          Prévisualiser et envoyer
        </button>
      </div>
    </div>
  );
}
