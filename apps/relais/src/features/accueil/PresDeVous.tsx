/**
 * « Près de vous, si vous passez devant » : cinq écoles en ligne à qui il manque une chose qu'on voit depuis la rue. Rien n'est
 * confié : ni délai, ni réservation, ni compteur. La position se demande sur un appui, reste dans le téléphone et n'est pas gardée.
 */
import { useEffect, useRef, useState } from 'react';
import { classeBouton, classeChamp } from '@/components/shared/formulaire';
import { IconeAller, IconeChargement, IconeOuvrir } from '@/components/ui/icones';
import { base, compteConnecte, garder, lireMemoire } from '@/db/base-locale';
import { appartientAuCompte } from '@/domain/compte';
import { lireErreurPosition } from '@/domain/aide-position';
import type { ErreurPosition, Point } from '@/domain/geo';
import {
  autourDeMoi,
  dansLaVille,
  direDistance,
  phraseDuManque,
  villesDe,
  type EcoleAVoir,
} from '@/domain/pres-de-vous';
import { useRequete } from '@/hooks/useRequete';
import { cn } from '@/lib/utils';
import { mesurerPosition } from '@/services/position';

/** Pour trier des écoles, un quartier suffit : on n'attend pas la mesure fine du portail. */
const PRECISION_SUFFISANTE_M = 200;

type Recherche =
  | { etat: 'repos' | 'en_cours' }
  | { etat: 'ici'; ici: Point }
  | { etat: 'echec'; erreur: ErreurPosition };

export function PresDeVous({ surChoisir }: { surChoisir: (ecole: EcoleAVoir) => void }) {
  const lecture = useRequete(async () => {
    const compte = await compteConnecte();
    const siennes = (await base.fiches.toArray()).filter(
      (f) => f.type === 'contre_visite' && appartientAuCompte(f, compte),
    );
    return {
      ecoles: await lireMemoire('ecolesAVoir'),
      ville: (await lireMemoire('villeAVoir')) ?? '',
      // Celles déjà commencées ou envoyées depuis ce téléphone, même sans réseau.
      dejaVues: new Set(siennes.map((f) => f.doublonPropose?.ecoleId)),
    };
  });
  const [recherche, chercher] = useState<Recherche>({ etat: 'repos' });
  const arreter = useRef<() => void>(() => {});
  useEffect(() => () => arreter.current(), []);

  if (!lecture?.ecoles) return null;
  const ecoles = lecture.ecoles.filter((e) => !lecture.dejaVues.has(e.id));
  const villes = villesDe(ecoles);
  const ville = villes.includes(lecture.ville) ? lecture.ville : '';

  const voirPresDeMoi = () => {
    chercher({ etat: 'en_cours' });
    const mesure = mesurerPosition((m) => {
      if (m.precisionM <= PRECISION_SUFFISANTE_M) mesure.arreter();
    });
    let actif = true;
    arreter.current = () => {
      actif = false;
      mesure.arreter();
    };
    mesure.fin.then(
      ({ latitude, longitude }) => actif && chercher({ etat: 'ici', ici: { latitude, longitude } }),
      (e: unknown) =>
        actif &&
        chercher({
          etat: 'echec',
          erreur: lireErreurPosition(e instanceof Error ? e.message : undefined),
        }),
    );
  };

  const proposees =
    recherche.etat === 'ici'
      ? autourDeMoi(ecoles, recherche.ici)
      : ville
        ? dansLaVille(ecoles, ville)
        : [];

  return (
    <section
      className="flex flex-col gap-3 rounded-lg border border-border bg-card p-4"
      aria-labelledby="titre-pres-de-vous"
    >
      <div className="flex flex-col gap-1">
        <h2 id="titre-pres-de-vous" className="m-0 font-serif text-xl font-bold">
          Près de vous, si vous passez devant
        </h2>
        {ecoles.length > 0 && (
          <p className="m-0 text-muted-foreground">
            Des pages à compléter depuis la rue. Sans obligation.
          </p>
        )}
      </div>

      {ecoles.length === 0 ? (
        <p className="m-0">
          Rien à compléter pour le moment. Vous connaissez une école qui manque&nbsp;? Ajoutez-la.
        </p>
      ) : (
        <>
          <div aria-live="polite" className="flex flex-col gap-3 empty:hidden">
            {recherche.etat === 'echec' && (
              <p className="m-0">
                {recherche.erreur === 'refusee'
                  ? 'La position est bloquée sur ce téléphone.'
                  : 'Votre position reste introuvable.'}{' '}
                Choisissez une ville.
              </p>
            )}
            {recherche.etat === 'ici' && proposees.length === 0 && (
              <p className="m-0">Rien à compléter à moins de 10&nbsp;km. Choisissez une ville.</p>
            )}
          </div>

          {proposees.length > 0 && (
            <ul className="m-0 -my-1 list-none p-0">
              {proposees.map(({ ecole, distance }) => (
                <li key={ecole.id} className="border-b border-border last:border-b-0">
                  <button
                    type="button"
                    className="flex min-h-16 w-full cursor-pointer items-center gap-3 border-0 bg-transparent px-0 py-2.5 text-left [font:inherit] text-foreground outline-none focus-visible:ring-[3px] focus-visible:ring-ring"
                    onClick={() => surChoisir(ecole)}
                  >
                    <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                      <b className="leading-snug wrap-anywhere">{ecole.nom}</b>
                      <span className="text-sm text-muted-foreground">
                        {[
                          distance === null ? null : direDistance(distance),
                          ecole.etiquette,
                          ecole.quartier,
                          distance === null && !ecole.quartier ? ecole.ville : null,
                        ]
                          .filter(Boolean)
                          .join(' · ')}
                      </span>
                      <span className="text-sm">{phraseDuManque(ecole.manque)}</span>
                    </span>
                    <IconeOuvrir className="size-5 shrink-0 text-muted-foreground" />
                  </button>
                </li>
              ))}
            </ul>
          )}

          <button
            type="button"
            className={classeBouton({ variant: 'outline', size: 'lg', className: 'w-full' })}
            disabled={recherche.etat === 'en_cours'}
            onClick={voirPresDeMoi}
          >
            {recherche.etat === 'en_cours' ? (
              <IconeChargement className="size-5 animate-spin motion-reduce:animate-none" />
            ) : (
              <IconeAller className="size-5" />
            )}
            {recherche.etat === 'en_cours'
              ? 'Recherche de votre position…'
              : recherche.etat === 'ici'
                ? 'Reprendre ma position'
                : 'Voir près de moi'}
          </button>
          {villes.length > 0 && (
            <select
              className={cn(classeChamp, 'min-h-11')}
              aria-label="Choisir une ville"
              value={recherche.etat === 'ici' ? '' : ville}
              onChange={(e) => {
                chercher({ etat: 'repos' });
                void garder('villeAVoir', e.target.value);
              }}
            >
              <option value="">Ou choisir une ville</option>
              {villes.map((v) => (
                <option key={v}>{v}</option>
              ))}
            </select>
          )}
        </>
      )}
    </section>
  );
}
