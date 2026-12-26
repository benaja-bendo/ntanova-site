/** Étape 2 : l'établissement (nom, type, niveaux, repère, formations). */
import { useEffect, useMemo } from 'react';
import {
  demandeLesFormations,
  erreursEtape2,
  fichierDeLaPhoto,
  photoEnseigne,
  type FicheLocale,
} from '@/domain/fiche';
import { lireFormationsVues, sansLesFormationsDuCycle } from '@/domain/formations-rapides';
import { listes, type Valeur } from '@/domain/listes';
import { normaliserTelephone, numeroCongolaisSuspect } from '@/domain/telephone';
import { libelleNiveau, libelleTypeEcole } from '@/domain/libelles';
import { aller } from '@/lib/navigation';
import { EnteteEtape } from '@/components/relais/composants';
import { IconeAgrandir, IconeGalerie } from '@/components/ui/icones';
import { Dialog, DialogContent, DialogTitle, DialogTrigger } from '@/components/ui/dialog';
import { DisqueCycle, TitreAvecAide } from '@/components/shared/choix';
import { CYCLES } from '@/domain/carte/cycles';
import { Champ, Choix, classeChamp } from '@/components/shared/formulaire';
import { FormationsRapides } from '@/features/ajouter/FormationsRapides';
import { DejaSurNTanova } from '@/features/ajouter/DejaSurNTanova';
import { type Modifier } from '@/features/ajouter/fiche-en-cours';
import { PiedEtape, BoutonAbandonner, BoutonSuivant } from '@/features/ajouter/composants-etape';
import { useErreurs } from '@/features/ajouter/useErreurs';

export function Etape2({ fiche, modifier }: { fiche: FicheLocale; modifier: Modifier }) {
  const { erreurs, valider } = useErreurs(erreursEtape2(fiche));
  // Un numéro congolais a 9 chiffres après +242 : le relais est prévenu, sans être bloqué (ticket #95).
  const numeroSuspect = numeroCongolaisSuspect(normaliserTelephone(fiche.numeroEnseigne));
  const suivant = () => {
    if (valider()) aller('ajouter/3');
  };
  const basculerNiveau = (n: Valeur<'niveau'>) => {
    const retire = fiche.niveaux.includes(n);
    modifier({
      niveaux: retire
        ? fiche.niveaux.filter((x) => x !== n)
        : listes.niveau.filter((x) => x === n || fiche.niveaux.includes(x)),
      // Décocher un niveau retire ses séries et filières : la base refuse d'accepter une filière orpheline.
      ...(retire
        ? { formationsVues: sansLesFormationsDuCycle(lireFormationsVues(fiche.formationsVues), n) }
        : {}),
    });
  };

  return (
    <div className="ecran">
      <EnteteEtape etape={2} titre="L'établissement" retour="ajouter/1" type={fiche.type} />
      <main className="flex flex-1 flex-col gap-[18px] px-4 py-3.5">
        {fiche.taches && (
          <p className="m-0 text-[13px] text-muted-foreground">
            {fiche.taches.informations
              ? 'Ces informations viennent de la fiche de NTanova. Vérifiez-les sur place et corrigez ce qui est faux.'
              : 'Ces informations viennent de la fiche. Corrigez-les seulement si elles sont fausses.'}
          </p>
        )}

        <Champ libelle="Nom de l'établissement" erreur={erreurs.nomEnseigne}>
          {(a) => (
            <div className="flex gap-2">
              <VignetteEnseigne fiche={fiche} />
              <input
                {...a}
                className={classeChamp}
                type="text"
                autoComplete="off"
                placeholder="Tel qu’il est écrit"
                value={fiche.nomEnseigne}
                onChange={(e) => modifier({ nomEnseigne: e.target.value })}
              />
            </div>
          )}
        </Champ>

        {fiche.type === 'releve' && <DejaSurNTanova fiche={fiche} modifier={modifier} />}

        <Champ libelle="Sigle" facultatif>
          {(a) => (
            <input
              {...a}
              className={classeChamp}
              type="text"
              autoComplete="off"
              autoCapitalize="characters"
              maxLength={20}
              placeholder="Ex. : CSLP"
              value={fiche.sigle ?? ''}
              onChange={(e) => modifier({ sigle: e.target.value })}
            />
          )}
        </Champ>

        <div className="flex flex-col gap-2">
          <TitreAvecAide
            niveau="b"
            titre="Type"
            libelleAide="Aide : le type"
            aide={
              <p>
                Notez seulement ce qui se voit de la rue. <b>Pas indiqué</b>&nbsp;: rien d'écrit.{' '}
                <b>Autre</b>&nbsp;: c'est écrit mais ça ne rentre pas&nbsp;; dites-le plus bas.
              </p>
            }
          />
          <Choix
            legende="Type"
            cacherLegende
            options={(Object.keys(libelleTypeEcole) as Valeur<'type_ecole'>[]).map((t) => ({
              valeur: t,
              libelle: libelleTypeEcole[t],
            }))}
            valeurs={[fiche.typeEcole]}
            surChoix={(t) => modifier({ typeEcole: t })}
            colonnes={2}
            erreur={erreurs.typeEcole}
          />
        </div>

        <Choix
          legende="Niveaux affichés"
          options={listes.niveau.map((n) => ({ valeur: n, libelle: libelleNiveau[n] }))}
          valeurs={fiche.niveaux}
          surChoix={basculerNiveau}
          colonnes={2}
          erreur={erreurs.niveaux}
          avant={(n) => {
            const l = CYCLES.find((c) => c.cycle === n)?.lettre;
            return l ? <DisqueCycle lettre={l} /> : null;
          }}
        />

        {demandeLesFormations(fiche.niveaux) && (
          <section
            className="flex flex-col gap-2.5 rounded-lg border border-border bg-card p-3.5"
            aria-label="Séries et formations"
          >
            <FormationsRapides
              niveaux={fiche.niveaux}
              formations={lireFormationsVues(fiche.formationsVues, fiche.niveaux)}
              surChangement={(liste) => modifier({ formationsVues: liste })}
            />
            <Champ
              libelle="Précisions sur les séries ou filières"
              facultatif
              aide="Ce que les puces ne disent pas : une série rare, une filière qui n'est pas dans la liste."
              erreur={erreurs.programmesVus}
            >
              {(a) => (
                <input
                  {...a}
                  className={classeChamp}
                  type="text"
                  autoComplete="off"
                  placeholder="Ex. : séries C et D, BTS gestion"
                  value={fiche.programmesVus ?? ''}
                  onChange={(e) => modifier({ programmesVus: e.target.value })}
                />
              )}
            </Champ>
            <label className="flex cursor-pointer items-start gap-3 text-[15px] [&>input]:mt-0.5 [&>input]:size-[22px] [&>input]:shrink-0 [&>input]:accent-[var(--marque)]">
              <input
                type="checkbox"
                checked={fiche.programmesEnPhoto ?? false}
                onChange={(e) => modifier({ programmesEnPhoto: e.target.checked })}
              />
              Je les ai prises en photo (panneau, affiche ou prospectus)
            </label>
            {fiche.programmesEnPhoto &&
              !fiche.photos.some((p) => p.role === 'programs_board' || p.role === 'brochure') && (
                <p className="m-0 text-[13px] text-muted-foreground">
                  Vous ajouterez cette photo dans le bonus («&nbsp;Programmes&nbsp;»), après la
                  rencontre.
                </p>
              )}
          </section>
        )}

        <Champ
          libelle="Programme, langues ou autre mention écrite"
          facultatif
          erreur={erreurs.programme}
        >
          {(a) => (
            <input
              {...a}
              className={classeChamp}
              type="text"
              autoComplete="off"
              placeholder="Ex. : français-congolais, bilingue"
              value={fiche.programme ?? ''}
              onChange={(e) => modifier({ programme: e.target.value })}
            />
          )}
        </Champ>

        <Champ
          libelle="Numéro écrit sur l'enseigne"
          facultatif
          aide="S'il y en a un. C'est le numéro public de l'école."
          erreur={erreurs.numeroEnseigne}
        >
          {(a) => (
            <input
              {...a}
              className={classeChamp}
              type="tel"
              inputMode="tel"
              autoComplete="off"
              placeholder="+242 …"
              value={fiche.numeroEnseigne}
              onChange={(e) => modifier({ numeroEnseigne: e.target.value })}
            />
          )}
        </Champ>
        {numeroSuspect && (
          <p
            className="m-0 rounded-md bg-attention px-3 py-2.5 text-sm text-attention-foreground"
            role="status"
          >
            Ce numéro a {numeroSuspect.chiffres} chiffres après +242 : un numéro congolais en a 9.
            Relisez-le sur l’enseigne.
          </p>
        )}

        <BoutonAbandonner fiche={fiche} />
      </main>
      <PiedEtape>
        <BoutonSuivant surClic={suivant} />
      </PiedEtape>
    </div>
  );
}

/** La photo de l'enseigne en vignette, à côté du nom : on recopie le nom en la regardant ; un toucher l'agrandit. */
function VignetteEnseigne({ fiche }: { fiche: FicheLocale }) {
  const photo = photoEnseigne(fiche);
  const adresse = useMemo(() => {
    const fichier = photo && fichierDeLaPhoto(photo);
    return fichier ? URL.createObjectURL(fichier) : null;
  }, [photo]);
  useEffect(() => () => void (adresse && URL.revokeObjectURL(adresse)), [adresse]);
  if (!adresse)
    return (
      <span className="flex size-[52px] shrink-0 items-center justify-center rounded-md bg-border text-muted-foreground">
        <IconeGalerie className="size-5" />
      </span>
    );
  return (
    <Dialog>
      <DialogTrigger
        aria-label="Voir votre photo en grand"
        className="relative size-[52px] shrink-0 cursor-pointer rounded-md border-0 bg-transparent p-0 outline-none focus-visible:ring-[3px] focus-visible:ring-ring"
      >
        <img src={adresse} alt="" className="size-full rounded-md object-cover" />
        <span className="absolute -right-1 -bottom-1 flex size-[22px] items-center justify-center rounded-full border border-border bg-card text-foreground">
          <IconeAgrandir className="size-3" />
        </span>
      </DialogTrigger>
      <DialogContent className="p-2">
        <DialogTitle className="sr-only">Votre photo de l’enseigne</DialogTitle>
        <img src={adresse} alt="Votre photo de l’enseigne" className="w-full rounded-md" />
      </DialogContent>
    </Dialog>
  );
}

// 3/3 : la direction --------------------------------------------------------------
