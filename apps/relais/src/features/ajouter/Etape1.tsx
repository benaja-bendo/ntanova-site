/** Étape 1 : la photo de l'école et sa position, devant l'entrée. */
import { demonstration } from '@/config/env';
import { useEffect, useMemo, useRef, useState } from 'react';
import {
  basculerCeQuOnVoit,
  ON_Y_VOIT,
  erreursEtape1,
  photoEnseigne,
  type FicheLocale,
} from '@/domain/fiche';
import { REPERES_RAPIDES, basculerRepere, repereCoche, repereManquant } from '@/domain/repere';
import { plusProche, PRECISION_SUFFISANTE_M, type Point } from '@/domain/geo';
import { ecrirePosition, lirePositionRelais } from '@/domain/coordonnees';
import { appartientAuCompte } from '@/domain/compte';
import { base, compteConnecte, lireMemoire } from '@/db/base-locale';
import { aller } from '@/lib/navigation';
import { EnteteEtape } from '@/components/relais/composants';
import { Button } from '@/components/ui/button';
import {
  IconeAlerte,
  IconeCamera,
  IconeChargement,
  IconeFait,
  IconeGalerie,
  IconeInfo,
  IconeLieu,
  IconeRepere,
} from '@/components/ui/icones';
import { TitreAvecAide } from '@/components/shared/choix';
import { Bande } from '@/components/relais/etats';
import { MiniCarte } from '@/components/relais/mini-carte';
import { Champ, Choix, Erreur, classeBouton, classeChamp } from '@/components/shared/formulaire';
import { journaliser } from '@/db/journal';
import { mesurerPosition, type ErreurPosition, type Mesure } from '@/services/position';
import { AidePosition } from '@/features/ajouter/AidePosition';
import { aideDePrecision, lireErreurPosition } from '@/domain/aide-position';
import { environnementActuel, etatDeLAutorisation } from '@/services/environnement';
import { useReprisePosition } from '@/services/reprise-position';
import { PhotosRecues, PositionRecue, VoirSurLaCarte } from '@/features/ajouter/DejaRecu';
import { type Modifier } from '@/features/ajouter/fiche-en-cours';
import { PiedEtape, BoutonAbandonner, BoutonSuivant } from '@/features/ajouter/composants-etape';
import { EncartTaches } from '@/features/ajouter/EncartTaches';
import { useErreurs } from '@/features/ajouter/useErreurs';
import { usePhotosDeLaFiche } from '@/features/ajouter/usePhotosDeLaFiche';

/** Les fiches qui ont déjà eu leur relance sur le repère (l'étape 2/3 en fait une seule par fiche). */
const fichesDejaRelancees = new Set<string>();
/** Les fiches où « Suivant » a déjà prévenu que la position n'est pas encore trouvée. */
const positionsDejaAttendues = new Set<string>();

export function Etape1({ fiche, modifier }: { fiche: FicheLocale; modifier: Modifier }) {
  const { erreurs, valider, oublier } = useErreurs(erreursEtape1(fiche));
  const [mesure, setMesure] = useState<Mesure | null>(null);
  const [erreurPosition, setErreurPosition] = useState<ErreurPosition | null>(null);
  // Le téléphone et le navigateur du relais : l'aide de la position est écrite pour eux.
  const environnement = useMemo(() => environnementActuel(), []);
  // Ce que NTanova attend du relais (absent d'une école nouvelle : tout est demandé).
  const photoExigee = fiche.taches?.photo ?? true;
  const positionAttendue = fiche.taches?.position ?? true;
  const aDistance = fiche.modePosition === 'a_distance';
  const [recherche, setRecherche] = useState(!fiche.position && positionAttendue && !aDistance);
  const arret = useRef<() => void>(() => {});
  const generationGps = useRef(0);
  const generationSaisie = useRef(0);
  const monte = useRef(true);

  const { apercus, allegement, erreurPhoto, prendrePhoto } = usePhotosDeLaFiche(fiche, modifier);
  const enseigne = photoEnseigne(fiche);

  const trouverDoublon = async (point: Point) => {
    // La fiche qu'on corrige n'est pas un doublon d'elle-même : ni son relevé du téléphone, ni sa ligne du cache.
    const corrigee = fiche.corrigeReleveId;
    const ecoles = ((await lireMemoire('ecoles')) ?? []).filter((e) => e.id !== corrigee);
    // Ses seules fiches : sur un téléphone partagé, celles d'un autre relais ne se nomment pas.
    const compte = await compteConnecte();
    const autres = (await base.fiches.toArray())
      .filter((f) => appartientAuCompte(f, compte))
      .filter((f) => f.id !== fiche.id && f.id !== corrigee && f.position && f.type === 'releve')
      .map((f) => ({
        ...(f.position as Point),
        id: null,
        nom: f.nomEnseigne || 'une de vos fiches',
      }));
    // Un relevé pas encore accepté n'est pas un campus : si c'est « la même », son identifiant ne part jamais comme
    // identifiant de campus (la base le refuserait). Seul un campus connu est désigné par son identifiant.
    const connues = ecoles.map((e) => ({ ...e, id: e.genre === 'releve' ? null : e.id }));
    return plusProche(point, [...connues, ...autres]);
  };

  const verifier = async (m: Mesure, gen: number) => {
    const proche = await trouverDoublon(m);
    if (gen !== generationGps.current) return;
    const champs: Partial<FicheLocale> = {
      position: { latitude: m.latitude, longitude: m.longitude },
      precisionM: m.precisionM,
      prisLe: m.prisLe,
      // Une contre-visite sait déjà quelle école elle visite : pas de question de doublon.
      ...(fiche.type === 'contre_visite'
        ? {}
        : {
            doublonPropose: proche ? { ecoleId: proche.id, nom: proche.nom } : null,
            reponseDoublon: null,
          }),
    };
    // Si le relais est déjà passé à l'étape 2, la position est gardée quand même.
    if (monte.current) modifier(champs);
    else await base.fiches.update(fiche.id, champs);
    return champs;
  };

  const demarrerMesure = (gen: number) => {
    const { fin, arreter } = mesurerPosition((m) => {
      if (gen === generationGps.current) setMesure(m);
    });
    arret.current = arreter;
    fin
      .then((m) => {
        if (gen !== generationGps.current) return;
        return verifier(m, gen);
      })
      .catch((e: unknown) => {
        if (gen !== generationGps.current) return;
        const code = lireErreurPosition(e instanceof Error ? e.message : undefined);
        setErreurPosition(code);
        // L'état de l'autorisation et l'écran d'accueil, sans rien de personnel : de quoi comprendre le blocage ensuite.
        void etatDeLAutorisation().then((etat) =>
          journaliser(
            'ajouter-1',
            `position_${code}`,
            `autorisation : ${etat}${environnement.installee ? ' ; écran d’accueil' : ''}`,
          ),
        );
      })
      .finally(() => {
        if (gen === generationGps.current) setRecherche(false);
      });
  };

  /** Une autorisation ou une mesure tardive ne doit pas écraser une position saisie. */
  const ecouterGps = () => {
    const gen = ++generationGps.current;
    arret.current();
    if (!demonstration) return demarrerMesure(gen);
    // La démonstration ne sollicite jamais une autorisation de localisation sur l’appareil.
    // Les profils de recette munis de positions simulées ont déjà cette autorisation.
    void etatDeLAutorisation().then((etat) => {
      if (gen !== generationGps.current) return;
      if (etat === 'granted') return demarrerMesure(gen);
      setErreurPosition('refusee');
      setRecherche(false);
    });
  };

  const prendrePosition = () => {
    setErreurPosition(null);
    setRecherche(true);
    ecouterGps();
  };

  /**
   * Le relais n'est pas devant l'école : on coupe le GPS, on efface une éventuelle position GPS prise par erreur
   * (chez lui) et on garde ce choix dans le brouillon pour ne pas relancer le GPS au retour de Google Maps.
   */
  const passerADistance = () => {
    generationGps.current += 1;
    generationSaisie.current += 1;
    arret.current();
    setRecherche(false);
    setMesure(null);
    setErreurPosition(null);
    oublier('position');
    modifier((f) => ({
      modePosition: 'a_distance',
      positionTexte: '',
      position: null,
      precisionM: null,
      prisLe: null,
      ...(f.type === 'contre_visite' ? {} : { doublonPropose: null, reponseDoublon: null }),
    }));
  };

  /** Retour au GPS si le relais a choisi le mode à distance par erreur ou s'il arrive finalement sur place. */
  const revenirAuGps = () => {
    generationSaisie.current += 1;
    setErreurPosition(null);
    setMesure(null);
    oublier('position');
    modifier((f) => ({
      modePosition: 'gps',
      positionTexte: '',
      position: null,
      precisionM: null,
      prisLe: null,
      ...(f.type === 'contre_visite' ? {} : { doublonPropose: null, reponseDoublon: null }),
    }));
    setRecherche(true);
    ecouterGps();
  };

  /** Lecture immédiate d'une position collée (coordonnées ou lien Google Maps), gardée dans le brouillon. */
  const surSaisiePosition = (texte: string) => {
    const gen = ++generationSaisie.current;
    const lecture = lirePositionRelais(texte);
    oublier('position');
    if (!lecture.position) {
      modifier((f) => ({
        modePosition: 'a_distance',
        positionTexte: texte,
        position: null,
        precisionM: null,
        prisLe: null,
        ...(f.type === 'contre_visite' ? {} : { doublonPropose: null, reponseDoublon: null }),
      }));
      return;
    }
    const point = lecture.position;
    const prisLe = new Date().toISOString();
    modifier({
      modePosition: 'a_distance',
      positionTexte: texte,
      position: point,
      precisionM: null,
      prisLe,
    });
    if (fiche.type !== 'contre_visite') {
      void trouverDoublon(point).then((proche) => {
        if (gen !== generationSaisie.current || !monte.current) return;
        modifier({
          doublonPropose: proche ? { ecoleId: proche.id, nom: proche.nom } : null,
          reponseDoublon: null,
        });
      });
    }
  };

  // Le relais va dans les réglages du téléphone, puis revient : la mesure se relance toute seule (sauf s'il est passé à distance).
  useReprisePosition(
    !demonstration && !aDistance && erreurPosition !== null && erreurPosition !== 'absente',
    prendrePosition,
  );

  useEffect(() => {
    monte.current = true;
    if (!fiche.position && positionAttendue && fiche.modePosition !== 'a_distance') ecouterGps();
    return () => {
      monte.current = false;
      generationGps.current += 1;
      generationSaisie.current += 1;
      arret.current();
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  const champRepere = useRef<HTMLInputElement>(null);
  // Une seule relance sur le repère **par fiche**, jamais un blocage : le deuxième « Suivant » passe quoi qu'il arrive,
  // et revenir à l'étape 1 depuis la 2 ne la répète pas.
  const [relanceRepere, setRelanceRepere] = useState(false);
  const [relancePosition, setRelancePosition] = useState(false);
  const suivant = async () => {
    if (!valider()) return;
    if (repereManquant(fiche.repere) && !fichesDejaRelancees.has(fiche.id)) {
      fichesDejaRelancees.add(fiche.id);
      setRelanceRepere(true);
      return;
    }
    // Le téléphone cherche encore une mesure plus fine : la meilleure reçue est gardée, jamais perdue en route.
    if (recherche && mesure) {
      const champs = await verifier(mesure, generationGps.current);
      generationGps.current += 1;
      arret.current();
      setRecherche(false);
      // Une école connue est tout près : la question du doublon se pose avant de continuer.
      if (champs?.doublonPropose) return;
    } else if (recherche && !positionsDejaAttendues.has(fiche.id)) {
      positionsDejaAttendues.add(fiche.id);
      setRelancePosition(true);
      return;
    }
    aller('ajouter/2');
  };

  const precision = fiche.precisionM ?? mesure?.precisionM ?? null;
  const lectureSaisie = aDistance ? lirePositionRelais(fiche.positionTexte ?? '') : null;

  const libellePrendre =
    fiche.position || fiche.dejaRecu?.position ? 'Reprendre' : 'Prendre la position';

  return (
    <div className="ecran">
      <EnteteEtape etape={1} titre="Photo et lieu" retour="missions" type={fiche.type} />
      <main className="flex flex-1 flex-col gap-[18px] px-4 py-3.5">
        <EncartTaches fiche={fiche} />

        <section className="flex flex-col gap-2.5" aria-label="La photo de l'école">
          <TitreAvecAide
            titre={
              <>
                La photo de l’école{' '}
                {!photoExigee && (
                  <span className="font-sans text-sm font-normal text-muted-foreground">
                    (facultatif)
                  </span>
                )}
              </>
            }
            libelleAide="Aide : la photo"
            aide={
              <p>
                Cadrez l’enseigne et l’entrée, sans enfant. Le plus sûr&nbsp;: photographiez avec
                l’appareil du téléphone, puis choisissez la photo dans la galerie.
              </p>
            }
          />
          {fiche.dejaRecu ? (
            <PhotosRecues fiche={fiche} />
          ) : (
            !photoExigee &&
            !enseigne && (
              <p className="m-0 text-[13px] text-muted-foreground">
                {fiche.taches?.libre
                  ? 'La page a déjà une photo. Reprenez-la seulement si elle est fausse.'
                  : 'NTanova a déjà la photo de l’enseigne. Reprenez-la seulement si elle est fausse.'}
              </p>
            )
          )}
          {enseigne && apercus[enseigne.id] ? (
            <div className="relative h-[170px] overflow-hidden rounded-lg bg-border">
              <img
                src={apercus[enseigne.id]}
                alt="La photo de l'enseigne"
                className="size-full object-cover"
              />
              <span className="absolute bottom-2 left-2 rounded-full bg-card px-2.5 py-0.5 text-[13px] font-bold">
                Votre photo
              </span>
              <label
                className={classeBouton({
                  variant: 'ghost',
                  className: 'absolute right-2 bottom-2 bg-card shadow-sm',
                })}
              >
                <IconeCamera />
                Reprendre
                <input
                  type="file"
                  accept="image/*"
                  className="sr-only"
                  onChange={(e) => void prendrePhoto(e.target.files?.[0], 'signboard')}
                />
              </label>
            </div>
          ) : (
            <div className="flex h-[170px] flex-col items-center justify-center gap-3 rounded-lg border-2 border-dashed border-input bg-muted">
              <IconeGalerie className="size-8 text-muted-foreground" />
              <div className="flex gap-2">
                <label className={classeBouton({ size: 'default' })}>
                  <IconeCamera />
                  Appareil photo
                  <input
                    type="file"
                    accept="image/*"
                    capture="environment"
                    className="sr-only"
                    onChange={(e) => void prendrePhoto(e.target.files?.[0], 'signboard')}
                  />
                </label>
                <label className={classeBouton({ variant: 'outline' })}>
                  Galerie
                  <input
                    type="file"
                    accept="image/*"
                    className="sr-only"
                    onChange={(e) => void prendrePhoto(e.target.files?.[0], 'signboard')}
                  />
                </label>
              </div>
            </div>
          )}
          {enseigne && (
            <Choix
              legende="On y voit"
              options={ON_Y_VOIT}
              valeurs={enseigne.onYVoit ?? []}
              surChoix={(cle) => modifier((f) => ({ photos: basculerCeQuOnVoit(f, cle).photos }))}
            />
          )}
          {allegement > 0 && (
            <p className="m-0 flex items-center gap-2 text-sm text-muted-foreground" role="status">
              <IconeChargement className="size-4 animate-spin motion-reduce:animate-none" />
              Préparation de la photo…
            </p>
          )}
          {(erreurPhoto ?? erreurs.photo) && <Erreur>{erreurPhoto ?? erreurs.photo}</Erreur>}
        </section>

        <section className="flex flex-col gap-2.5" aria-label="La position, devant l'entrée">
          <TitreAvecAide
            titre="La position, devant l’entrée"
            libelleAide="Aide : la position"
            aide={
              demonstration ? (
                <p>
                  Pour cet essai, saisissez la position fictive -4.79105, 11.92500 sans activer la
                  localisation.
                </p>
              ) : (
                <p>
                  Placez-vous devant l’entrée, à découvert. Si vous remplissez la fiche plus tard,
                  touchez «&nbsp;Je ne suis pas devant l’école&nbsp;» pour coller sa position depuis
                  Google Maps.
                </p>
              )
            }
          />
          {fiche.dejaRecu && <PositionRecue fiche={fiche} />}
          {aDistance ? (
            <>
              <div className="flex flex-col overflow-hidden rounded-lg border border-border bg-card">
                {fiche.position && (
                  <MiniCarte position={fiche.position} libelle="La position saisie" />
                )}
                <div className="flex flex-col gap-3 px-3 py-3">
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <div className="flex min-w-0 items-center gap-2.5">
                      {fiche.position ? (
                        <IconeFait className="size-5 shrink-0 text-primary" />
                      ) : (
                        <IconeLieu className="size-5 shrink-0 text-muted-foreground" />
                      )}
                      <span className="flex min-w-0 flex-col" aria-live="polite">
                        <b>
                          {fiche.position ? 'Position saisie à distance' : 'Pas devant l’école'}
                        </b>
                        {fiche.position && (
                          <span className="text-[13px] text-muted-foreground tabular-nums">
                            {ecrirePosition(fiche.position)}
                          </span>
                        )}
                      </span>
                    </div>
                    <Button type="button" variant="quiet" size="default" onClick={revenirAuGps}>
                      Je suis sur place (GPS)
                    </Button>
                  </div>
                  <Champ
                    libelle={
                      demonstration
                        ? 'Position fictive de l’école'
                        : 'Position de l’école (Google Maps)'
                    }
                    facultatif
                    aide={
                      demonstration
                        ? 'Saisissez -4.79105, 11.92500 pour cet essai.'
                        : 'Dans Google Maps, faites un appui long sur le portail de l’école puis copiez les chiffres (ex. : -4.79105, 11.92500). Un lien Google Maps complet marche aussi.'
                    }
                    erreur={lectureSaisie?.erreur ?? erreurs.position}
                  >
                    {(a) => (
                      <input
                        {...a}
                        className={classeChamp}
                        type="text"
                        inputMode="text"
                        autoComplete="off"
                        placeholder={
                          demonstration
                            ? '-4.79105, 11.92500'
                            : '-4.79105, 11.92500 ou lien Google Maps'
                        }
                        value={fiche.positionTexte ?? ''}
                        onChange={(e) => surSaisiePosition(e.target.value)}
                      />
                    )}
                  </Champ>
                </div>
              </div>
              {fiche.position ? (
                <VoirSurLaCarte
                  position={fiche.position}
                  precisionM={null}
                  legende="Position saisie à distance"
                />
              ) : (
                (fiche.positionTexte ?? '').trim() === '' && (
                  <p className="m-0 text-[13px] text-muted-foreground">
                    Sans position, vous pouvez continuer&nbsp;: NTanova le verra.
                  </p>
                )
              )}
            </>
          ) : (
            <>
              {erreurPosition ? (
                <AidePosition erreur={erreurPosition} surReessayer={prendrePosition} />
              ) : (
                <div className="flex flex-col overflow-hidden rounded-lg border border-border bg-card">
                  {fiche.position && !recherche && (
                    <MiniCarte position={fiche.position} libelle="La position prise" />
                  )}
                  <div className="flex min-h-[64px] items-center gap-3 px-3 py-2.5">
                    {recherche ? (
                      <IconeChargement className="size-5 animate-spin text-primary motion-reduce:animate-none" />
                    ) : fiche.position ? (
                      <IconeFait className="size-5 text-primary" />
                    ) : (
                      <IconeLieu className="size-5 text-muted-foreground" />
                    )}
                    <span className="flex min-w-0 flex-1 flex-col" aria-live="polite">
                      {recherche ? (
                        <>
                          <b>Recherche de la position…</b>
                          {mesure && (
                            <span className="text-[13px] text-muted-foreground">
                              précision {Math.round(mesure.precisionM)}&nbsp;m
                            </span>
                          )}
                        </>
                      ) : fiche.position && precision !== null ? (
                        <>
                          <b>Position prise</b>
                          <span className="text-[13px] text-muted-foreground">
                            à {Math.round(precision)}&nbsp;m près
                          </span>
                        </>
                      ) : (
                        <span className="text-[15px] text-muted-foreground">
                          {positionAttendue
                            ? 'Pas encore de position.'
                            : 'NTanova connaît déjà la position. Reprenez-la seulement si elle est fausse.'}
                        </span>
                      )}
                    </span>
                    {!recherche && (
                      <Button
                        variant="quiet"
                        size="default"
                        aria-label={
                          fiche.position || fiche.dejaRecu?.position
                            ? 'Reprendre la position'
                            : undefined
                        }
                        onClick={prendrePosition}
                      >
                        {libellePrendre}
                      </Button>
                    )}
                  </div>
                </div>
              )}
              {!recherche && fiche.position && (
                <VoirSurLaCarte
                  position={fiche.position}
                  precisionM={precision}
                  legende="Position prise maintenant"
                />
              )}
              {!recherche &&
                fiche.position &&
                precision !== null &&
                precision > PRECISION_SUFFISANTE_M && (
                  <Bande ton="attention" icone={<IconeAlerte />}>
                    <p>
                      La précision est faible. Placez-vous devant l’entrée, à découvert, puis
                      reprenez la position.
                    </p>
                  </Bande>
                )}
              {!recherche && precision !== null && aideDePrecision(precision, environnement) && (
                <Bande ton="attention" icone={<IconeInfo />}>
                  <p>{aideDePrecision(precision, environnement)}</p>
                </Bande>
              )}
              {erreurPosition && !fiche.position && (
                <p className="m-0 text-[13px] text-muted-foreground">
                  Sans position, vous pouvez continuer&nbsp;: NTanova le verra.
                </p>
              )}
              {relancePosition && recherche && !mesure && (
                <Bande ton="attention" role="status" icone={<IconeAlerte />}>
                  <p>
                    La position n’est pas encore prise. Attendez quelques secondes devant l’entrée,
                    ou touchez de nouveau «&nbsp;Suivant&nbsp;» pour continuer sans elle.
                  </p>
                </Bande>
              )}
              <Button
                type="button"
                variant="quiet"
                size="default"
                className="self-start"
                onClick={passerADistance}
              >
                Je ne suis pas devant l’école
              </Button>
            </>
          )}
        </section>

        {/* v2 (13/11, canevas) : le repère vient avec le lieu, à l'étape 1 ; les puces remplissent le champ. */}
        <section className="flex flex-col gap-2.5" aria-label="Comment la trouver">
          <TitreAvecAide
            titre="Comment la trouver&nbsp;?"
            libelleAide="Aide : le repère"
            aide={
              <p>
                Un repère que tout le quartier connaît, pour trouver l’entrée sans adresse. Touchez
                un mot, puis complétez.
              </p>
            }
          />
          <Choix
            legende="Repères rapides"
            cacherLegende
            options={REPERES_RAPIDES.map((r) => ({ valeur: r.cle, libelle: r.libelle }))}
            valeurs={REPERES_RAPIDES.filter((r) => repereCoche(fiche.repere, r.phrase)).map(
              (r) => r.cle,
            )}
            surChoix={(cle) => {
              const r = REPERES_RAPIDES.find((x) => x.cle === cle);
              if (r) modifier({ repere: basculerRepere(fiche.repere, r.phrase) });
            }}
          />
          <input
            ref={champRepere}
            aria-label="Comment la trouver ?"
            aria-invalid={!!erreurs.repere}
            className={classeChamp}
            type="text"
            autoComplete="off"
            placeholder="Ex. : face au marché, derrière la pharmacie"
            value={fiche.repere}
            onChange={(e) => modifier({ repere: e.target.value })}
          />
          {erreurs.repere && <Erreur>{erreurs.repere}</Erreur>}
        </section>

        {fiche.type !== 'contre_visite' && fiche.doublonPropose && (
          <Bande ton="attention" region="Doublon possible" icone={<IconeAlerte />}>
            <p>
              <b>Une école est déjà relevée à 40&nbsp;m&nbsp;:</b> {fiche.doublonPropose.nom}.
            </p>
            <Choix
              legende="Est-ce la même école ?"
              options={[
                { valeur: 'la_meme', libelle: 'Oui, la même' },
                { valeur: 'une_autre', libelle: 'Non, une autre' },
              ]}
              valeurs={fiche.reponseDoublon ? [fiche.reponseDoublon] : []}
              surChoix={(v) => modifier({ reponseDoublon: v })}
              colonnes={2}
              erreur={erreurs.reponseDoublon}
            />
          </Bande>
        )}

        <BoutonAbandonner fiche={fiche} />
      </main>
      <PiedEtape>
        {relanceRepere && repereManquant(fiche.repere) && (
          <Bande
            ton="attention"
            region="Un repère aide"
            icone={<IconeRepere />}
            action={
              <>
                <Button
                  variant="outline"
                  size="sm"
                  onClick={() => {
                    champRepere.current?.scrollIntoView({ block: 'center' });
                    champRepere.current?.focus();
                  }}
                >
                  Ajouter un repère
                </Button>
                <Button variant="ghost" size="sm" onClick={() => aller('ajouter/2')}>
                  Continuer sans
                </Button>
              </>
            }
          >
            <p>
              <b>Un repère aide les familles.</b> Même un seul mot (le marché, la pharmacie).
            </p>
          </Bande>
        )}
        <BoutonSuivant surClic={() => void suivant()} occupe={allegement > 0} />
      </PiedEtape>
    </div>
  );
}

// 2/3 : ce qui se voit de la rue -----------------------------------------------
