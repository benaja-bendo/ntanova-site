import { useEffect, useState, type MouseEvent } from 'react';
import {
  dansLeCongo,
  distanceMetres,
  type DivisionOption,
  type EtatEditeurSite,
} from '../../modele/editeur-page';
import { lienGoogleMaps } from '../../modele/coordonnees';
import { lireChampPosition } from '../../modele/correction-ecole';
import type { PortEspaceEcole } from '../../modele/espace-ecole';
import {
  IconeAlerte,
  IconeAller,
  IconeFait,
  IconeLieu,
  IconeRepere,
  IconeRetour,
} from '@/ui/shadcn/icones';
import { Bandeau, Champ } from '@/ui/v2/formulaire';
import { v2 } from '@/ui/v2/classes';
import { cn } from '@/lib/utils';

export interface BrouillonLocalisation {
  mode: 'point' | 'texte_seul';
  divisionId: string | null;
  quartier: string | null;
  repere: string | null;
  indications: string | null;
  latitude: number | null;
  longitude: number | null;
  gpsUtilise: boolean;
}

export function RubriqueLocalisation({
  port,
  etat,
  brouillon,
  surEnregistrer,
  surEffacer,
  surEnvoyerMaintenant,
  surRetour,
  bloquee,
}: {
  port: PortEspaceEcole;
  etat: EtatEditeurSite;
  brouillon: BrouillonLocalisation | null;
  surEnregistrer: (v: BrouillonLocalisation) => void;
  surEffacer: () => void;
  surEnvoyerMaintenant: () => void;
  surRetour: () => void;
  bloquee: string | null;
}) {
  const init = brouillon ?? {
    mode: etat.localisation.latitude !== null ? ('point' as const) : ('texte_seul' as const),
    divisionId: etat.localisation.divisionId,
    quartier: etat.localisation.quartier,
    repere: etat.localisation.repere,
    indications: null,
    latitude: etat.localisation.latitude,
    longitude: etat.localisation.longitude,
    gpsUtilise: false,
  };

  const [divisions, setDivisions] = useState<DivisionOption[]>([]);
  const [mode, setMode] = useState<'point' | 'texte_seul'>(init.mode);
  const [divisionId, setDivisionId] = useState<string>(init.divisionId ?? '');
  const [quartier, setQuartier] = useState<string>(init.quartier ?? '');
  const [repere, setRepere] = useState<string>(init.repere ?? '');
  const [indications, setIndications] = useState<string>(init.indications ?? '');
  const [coordTexte, setCoordTexte] = useState<string>(
    init.latitude !== null && init.longitude !== null
      ? `${init.latitude.toFixed(6)}, ${init.longitude.toFixed(6)}`
      : '',
  );
  const [lat, setLat] = useState<number | null>(init.latitude);
  const [lon, setLon] = useState<number | null>(init.longitude);
  const [gpsUtilise, setGpsUtilise] = useState<boolean>(init.gpsUtilise);
  const [gpsAttente, setGpsAttente] = useState(false);
  const [gpsInfo, setGpsInfo] = useState<string | null>(null);
  const [erreur, setErreur] = useState<string | null>(null);
  const [sauveMsg, setSauveMsg] = useState<string | null>(null);

  useEffect(() => {
    let actif = true;
    void port.divisionsGeographiques?.().then(
      (d) => {
        if (actif) setDivisions(d);
      },
      () => {},
    );
    return () => {
      actif = false;
    };
  }, [port]);

  const centreLat = etat.localisation.latitude ?? -4.2634;
  const centreLon = etat.localisation.longitude ?? 15.2429;
  // Fenêtre locale autour du site (±0,012° ≈ ±1,3 km) pour placer l'entrée avec précision sans charger de tuiles externes.
  const demiLargeur = 0.012;
  const demiHauteur = 0.01;

  const versPourcent = (la: number, lo: number) => ({
    x: Math.max(4, Math.min(96, ((lo - (centreLon - demiLargeur)) / (2 * demiLargeur)) * 100)),
    y: Math.max(4, Math.min(96, ((centreLat + demiHauteur - la) / (2 * demiHauteur)) * 100)),
  });

  const auClicCarte = (ev: MouseEvent<HTMLDivElement>) => {
    const rect = ev.currentTarget.getBoundingClientRect();
    const rx = (ev.clientX - rect.left) / rect.width;
    const ry = (ev.clientY - rect.top) / rect.height;
    const nLon = Number((centreLon - demiLargeur + rx * 2 * demiLargeur).toFixed(6));
    const nLat = Number((centreLat + demiHauteur - ry * 2 * demiHauteur).toFixed(6));
    setMode('point');
    setLat(nLat);
    setLon(nLon);
    setCoordTexte(`${nLat.toFixed(6)}, ${nLon.toFixed(6)}`);
    setGpsUtilise(false);
    setGpsInfo(null);
  };

  const auTexteCoord = (txt: string) => {
    setCoordTexte(txt);
    const { position } = lireChampPosition(txt);
    if (position) {
      setLat(Number(position.latitude.toFixed(6)));
      setLon(Number(position.longitude.toFixed(6)));
    } else if (!txt.trim()) {
      setLat(null);
      setLon(null);
    }
  };

  const demanderGps = () => {
    setErreur(null);
    setGpsInfo(null);
    if (typeof navigator === 'undefined' || !navigator.geolocation) {
      setErreur(
        'Votre appareil ne propose pas la position GPS ici : utilisez la carte ou le repère en mots.',
      );
      return;
    }
    setGpsAttente(true);
    navigator.geolocation.getCurrentPosition(
      (pos) => {
        setGpsAttente(false);
        const nLat = Number(pos.coords.latitude.toFixed(6));
        const nLon = Number(pos.coords.longitude.toFixed(6));
        if (!dansLeCongo(nLat, nLon)) {
          setErreur(
            'La position reçue est en dehors de la République du Congo. Placez l’entrée manuellement ou décrivez-la en mots.',
          );
          return;
        }
        setMode('point');
        setLat(nLat);
        setLon(nLon);
        setCoordTexte(`${nLat.toFixed(6)}, ${nLon.toFixed(6)}`);
        setGpsUtilise(true);
        setGpsInfo(
          `Position GPS proposée (précision ±${Math.round(pos.coords.accuracy)} m). Vérifiez qu’elle correspond bien à l’entrée avant d’envoyer.`,
        );
      },
      () => {
        setGpsAttente(false);
        setErreur(
          'Position GPS indisponible ou refusée. Vous pouvez placer le point sur la carte ou décrire l’accès en mots.',
        );
      },
      { enableHighAccuracy: true, timeout: 10000 },
    );
  };

  const deplacement =
    mode === 'point' &&
    lat !== null &&
    lon !== null &&
    etat.localisation.latitude !== null &&
    etat.localisation.longitude !== null
      ? distanceMetres(
          { latitude: etat.localisation.latitude, longitude: etat.localisation.longitude },
          { latitude: lat, longitude: lon },
        )
      : null;

  const enregistrer = (puisEnvoyer: boolean) => {
    setErreur(null);
    setSauveMsg(null);
    if (mode === 'point') {
      if (lat === null || lon === null) {
        setErreur(
          'Placez l’entrée sur la carte, saisissez des coordonnées ou choisissez « Sans carte ni GPS ».',
        );
        return;
      }
      if (!dansLeCongo(lat, lon)) {
        setErreur(
          'Coordonnées hors de République du Congo (latitude -5,5 à 4,0, longitude 11,0 à 19,0).',
        );
        return;
      }
    }
    const valeur: BrouillonLocalisation = {
      mode,
      divisionId: divisionId || null,
      quartier: quartier.trim() || null,
      repere: repere.trim() || null,
      indications: indications.trim() || null,
      latitude: mode === 'point' ? lat : null,
      longitude: mode === 'point' ? lon : null,
      gpsUtilise: mode === 'point' ? gpsUtilise : false,
    };
    surEnregistrer(valeur);
    if (puisEnvoyer) {
      surEnvoyerMaintenant();
    } else {
      setSauveMsg('Adresse et entrée gardées dans votre brouillon.');
    }
  };

  const pointVerifie =
    etat.localisation.latitude !== null && etat.localisation.longitude !== null
      ? versPourcent(etat.localisation.latitude, etat.localisation.longitude)
      : null;
  const pointPropose =
    mode === 'point' && lat !== null && lon !== null ? versPourcent(lat, lon) : null;

  return (
    <div className="flex flex-col gap-5" data-editeur-rubrique="localisation">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <button type="button" onClick={surRetour} className={v2.boutonSecondaire}>
          <IconeRetour className="size-4" aria-hidden />
          Retour à Ma page
        </button>
        <span className={v2.pastilleNeutre}>Ce site uniquement</span>
      </div>

      <div>
        <h2 className="m-0 font-serif text-xl font-bold">Adresse, repère et entrée sur la carte</h2>
        <p className={v2.mention}>
          Aidez les familles à trouver le bon portail. NTanova relit toujours le point proposé avant
          de mettre à jour la carte et le bouton « Y aller ».
        </p>
      </div>

      {bloquee ? (
        <Bandeau ton="attente">{bloquee}</Bandeau>
      ) : (
        <>
          <section className={v2.carte} aria-labelledby="titre-adresse-texte">
            <h3 id="titre-adresse-texte" className="m-0 font-serif text-lg font-bold">
              Adresse et repère en mots
            </h3>
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
              {divisions.length > 0 && (
                <Champ libelle="Ville ou arrondissement" facultatif>
                  {(a) => (
                    <select
                      {...a}
                      className={v2.champ}
                      value={divisionId}
                      onChange={(e) => setDivisionId(e.target.value)}
                      data-champ="localisation-division"
                    >
                      <option value="">Conserver la localité actuelle</option>
                      {divisions.map((d) => (
                        <option key={d.id} value={d.id}>
                          {d.chemin}
                        </option>
                      ))}
                    </select>
                  )}
                </Champ>
              )}

              <Champ libelle="Quartier" facultatif aide="Exemple : Moungali, Plateau, Tié-Tié.">
                {(a) => (
                  <input
                    {...a}
                    type="text"
                    maxLength={100}
                    className={v2.champ}
                    value={quartier}
                    onChange={(e) => setQuartier(e.target.value)}
                    data-champ="localisation-quartier"
                  />
                )}
              </Champ>

              <div className="sm:col-span-2">
                <Champ
                  libelle="Repère visible pour les familles"
                  facultatif
                  aide="Exemple : Face au marché Total, portail bleu à côté de la pharmacie."
                >
                  {(a) => (
                    <input
                      {...a}
                      type="text"
                      maxLength={200}
                      className={v2.champ}
                      value={repere}
                      onChange={(e) => setRepere(e.target.value)}
                      data-champ="localisation-repere"
                    />
                  )}
                </Champ>
              </div>

              <div className="sm:col-span-2">
                <Champ
                  libelle="Indications d’accès pour NTanova"
                  facultatif
                  aide="Facultatif : précisez l’entrée principale si le bâtiment a plusieurs portails (400 caractères max)."
                >
                  {(a) => (
                    <textarea
                      {...a}
                      rows={2}
                      maxLength={400}
                      className={v2.champ}
                      value={indications}
                      onChange={(e) => setIndications(e.target.value)}
                      data-champ="localisation-indications"
                    />
                  )}
                </Champ>
              </div>
            </div>
          </section>

          <section className={v2.carte} aria-labelledby="titre-carte-entree">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <h3 id="titre-carte-entree" className="m-0 font-serif text-lg font-bold">
                Position de l’entrée
              </h3>
              <div className="flex flex-wrap gap-2" role="radiogroup" aria-label="Mode de position">
                <button
                  type="button"
                  role="radio"
                  aria-checked={mode === 'point'}
                  className={cn(
                    mode === 'point' ? v2.bouton : v2.boutonSecondaire,
                    'min-h-11 text-sm',
                  )}
                  onClick={() => setMode('point')}
                  data-action="mode-point"
                >
                  <IconeLieu className="size-4" aria-hidden />
                  Placer sur la carte
                </button>
                <button
                  type="button"
                  role="radio"
                  aria-checked={mode === 'texte_seul'}
                  className={cn(
                    mode === 'texte_seul' ? v2.bouton : v2.boutonSecondaire,
                    'min-h-11 text-sm',
                  )}
                  onClick={() => setMode('texte_seul')}
                  data-action="mode-texte-seul"
                >
                  <IconeRepere className="size-4" aria-hidden />
                  Sans carte ni GPS
                </button>
              </div>
            </div>

            {mode === 'texte_seul' ? (
              <Bandeau ton="prive">
                Sans carte ni GPS : vos indications en mots partent chez NTanova. Aucune coordonnée
                n’est inventée, et la position déjà vérifiée reste inchangée.
              </Bandeau>
            ) : (
              <div className="flex flex-col gap-3">
                <p className={v2.mention}>
                  Touchez le plan ci-dessous pour déplacer le point proposé sur le portail d’entrée,
                  collez des coordonnées Google Maps, ou utilisez le GPS de votre téléphone si vous
                  êtes sur place.
                </p>

                {/* Plan interactif sans dépendance à des tuiles tierces */}
                <div
                  role="application"
                  aria-label="Zone de placement de l’entrée sur la carte"
                  onClick={auClicCarte}
                  className="relative h-56 w-full cursor-crosshair overflow-hidden rounded-xl border border-border bg-muted select-none"
                  data-carte-entree
                >
                  <div className="pointer-events-none absolute inset-0 grid grid-cols-4 grid-rows-4 opacity-40">
                    {Array.from({ length: 16 }).map((_, i) => (
                      <div key={i} className="border border-border/60" />
                    ))}
                  </div>
                  <span className="pointer-events-none absolute top-2 left-2 rounded-md bg-card/90 px-2 py-1 text-xs font-semibold text-foreground">
                    N · Touchez pour placer l’entrée
                  </span>
                  {pointVerifie && (
                    <div
                      className="pointer-events-none absolute -translate-x-1/2 -translate-y-1/2"
                      style={{ left: `${pointVerifie.x}%`, top: `${pointVerifie.y}%` }}
                      data-point-verifie
                    >
                      <span className="flex size-5 items-center justify-center rounded-full border-2 border-card bg-muted-foreground text-[10px] font-bold text-card">
                        A
                      </span>
                      <span className="mt-0.5 block rounded bg-card/90 px-1 text-[10px] font-semibold whitespace-nowrap">
                        Actuel
                      </span>
                    </div>
                  )}
                  {pointPropose && (
                    <div
                      className="pointer-events-none absolute -translate-x-1/2 -translate-y-1/2"
                      style={{ left: `${pointPropose.x}%`, top: `${pointPropose.y}%` }}
                      data-point-propose
                    >
                      <span className="flex size-6 items-center justify-center rounded-full border-2 border-card bg-primary text-xs font-bold text-primary-foreground shadow">
                        P
                      </span>
                      <span className="mt-0.5 block rounded bg-primary px-1.5 py-0.5 text-[10px] font-bold text-primary-foreground whitespace-nowrap">
                        Proposé
                      </span>
                    </div>
                  )}
                </div>

                <div className="flex flex-wrap items-end gap-3">
                  <div className="min-w-[220px] flex-1">
                    <Champ
                      libelle="Coordonnées (latitude, longitude)"
                      aide="Exemple : -4.271500, 15.272500 (ou collez un lien Google Maps)."
                    >
                      {(a) => (
                        <input
                          {...a}
                          type="text"
                          inputMode="text"
                          className={v2.champ}
                          placeholder="-4.271500, 15.272500"
                          value={coordTexte}
                          onChange={(e) => auTexteCoord(e.target.value)}
                          data-champ="localisation-coords"
                        />
                      )}
                    </Champ>
                  </div>
                  <button
                    type="button"
                    className={cn(v2.boutonSecondaire, 'min-h-11')}
                    disabled={gpsAttente}
                    onClick={demanderGps}
                    data-action="utiliser-gps"
                  >
                    <IconeAller className="size-4" aria-hidden />
                    {gpsAttente ? 'Recherche GPS…' : 'Utiliser ma position GPS'}
                  </button>
                </div>

                {gpsInfo && <Bandeau ton="prive">{gpsInfo}</Bandeau>}

                {lat !== null && lon !== null && (
                  <p className={v2.mention} aria-live="polite" data-resume-position>
                    Point proposé :{' '}
                    <strong>
                      {lat.toFixed(6)}, {lon.toFixed(6)}
                    </strong>
                    {deplacement !== null && deplacement > 0 && (
                      <>
                        {' '}
                        · déplacé d’environ <strong>{deplacement} m</strong>
                      </>
                    )}
                    {' · '}
                    <a
                      href={lienGoogleMaps({ latitude: lat, longitude: lon })}
                      target="_blank"
                      rel="noopener noreferrer"
                      className="underline"
                    >
                      Vérifier sur Google Maps
                    </a>
                  </p>
                )}
              </div>
            )}
          </section>

          {erreur && (
            <Bandeau ton="erreur">
              <IconeAlerte className="mr-1 inline size-4" aria-hidden />
              {erreur}
            </Bandeau>
          )}
          {sauveMsg && (
            <Bandeau ton="envoye">
              <IconeFait className="mr-1 inline size-4" aria-hidden />
              {sauveMsg}
            </Bandeau>
          )}

          <div className="flex flex-wrap items-center justify-end gap-3">
            {brouillon && (
              <button
                type="button"
                className={cn(v2.lien, 'min-h-11')}
                onClick={() => {
                  surEffacer();
                  surRetour();
                }}
              >
                Abandonner ce brouillon
              </button>
            )}
            <button
              type="button"
              className={cn(v2.boutonSecondaire, 'min-h-11')}
              onClick={() => enregistrer(false)}
              data-action="garder-brouillon-localisation"
            >
              Garder dans mes changements
            </button>
            <button
              type="button"
              className={cn(v2.bouton, 'min-h-11')}
              onClick={() => enregistrer(true)}
              data-action="verifier-envoyer-localisation"
            >
              Prévisualiser et envoyer
            </button>
          </div>
        </>
      )}
    </div>
  );
}
