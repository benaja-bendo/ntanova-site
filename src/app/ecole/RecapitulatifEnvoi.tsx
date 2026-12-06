import { useState } from 'react';
import {
  estRubriqueCommune,
  libelleRubrique,
  type RubriqueVitrine,
} from '../../modele/vitrine-ecole';
import { IconeAlerte, IconeCorriger, IconeEnvoi, IconeRetour } from '@/ui/shadcn/icones';
import { Bandeau } from '@/ui/v2/formulaire';
import { v2 } from '@/ui/v2/classes';
import { cn } from '@/lib/utils';

export interface ChangementARelire {
  rubrique: RubriqueVitrine;
  resumeAvant: string;
  resumeApres: string;
  porteeTexte: string;
  sitesAffectes?: string[];
  /** Identifiant stable pour l'idempotence d'envoi tant que le contenu ne change pas. */
  envoiId: string;
  base: unknown;
  propose: unknown;
}

export function RecapitulatifEnvoi({
  siteNom,
  changements,
  enCours,
  erreur,
  surModifier,
  surExclure,
  surEnvoyer,
  surRetour,
}: {
  siteNom: string;
  changements: ChangementARelire[];
  enCours: boolean;
  erreur: string | null;
  surModifier: (rubrique: RubriqueVitrine) => void;
  surExclure: (rubrique: RubriqueVitrine) => void;
  surEnvoyer: () => void;
  surRetour: () => void;
}) {
  const [confirme, setConfirme] = useState(false);

  return (
    <div className="flex flex-col gap-5" data-recapitulatif-envoi>
      <div className="flex flex-wrap items-center justify-between gap-2">
        <button type="button" onClick={surRetour} className={v2.boutonSecondaire}>
          <IconeRetour className="size-4" aria-hidden />
          Retour à Ma page
        </button>
        <span className={v2.pastilleAttention}>
          {changements.length} changement{changements.length > 1 ? 's' : ''} prêt
          {changements.length > 1 ? 's' : ''}
        </span>
      </div>

      <div>
        <h2 className="m-0 font-serif text-xl font-bold">Vérifier avant d’envoyer à NTanova</h2>
        <p className={v2.mention}>
          Relisez chaque rubrique ci-dessous. Chaque changement est relu séparément par NTanova : un
          point accepté peut passer en ligne même si une précision est demandée sur un autre.
        </p>
      </div>

      {changements.length === 0 ? (
        <Bandeau ton="prive">
          Aucun changement sélectionné pour l’envoi. Retournez sur Ma page pour modifier une
          rubrique.
        </Bandeau>
      ) : (
        <ol className="m-0 flex list-none flex-col gap-3 p-0">
          {changements.map((c) => {
            const commune = estRubriqueCommune(c.rubrique);
            return (
              <li key={c.rubrique} className={v2.carte} data-recap-item={c.rubrique}>
                <div className="flex flex-wrap items-start justify-between gap-2">
                  <div>
                    <h3 className="m-0 font-serif text-base font-bold">
                      {libelleRubrique[c.rubrique]}
                    </h3>
                    <span
                      className={cn(
                        commune ? v2.pastilleAttention : v2.pastilleNeutre,
                        'mt-1 inline-flex',
                      )}
                    >
                      {c.porteeTexte}
                    </span>
                  </div>
                  <div className="flex flex-wrap gap-2">
                    <button
                      type="button"
                      className={cn(v2.boutonSecondaire, 'min-h-11 text-sm')}
                      disabled={enCours}
                      onClick={() => surModifier(c.rubrique)}
                      data-action={`recap-modifier-${c.rubrique}`}
                    >
                      <IconeCorriger className="size-4" aria-hidden />
                      Modifier
                    </button>
                    <button
                      type="button"
                      className={cn(v2.lien, 'min-h-11 text-sm')}
                      disabled={enCours}
                      onClick={() => surExclure(c.rubrique)}
                      data-action={`recap-exclure-${c.rubrique}`}
                    >
                      Exclure de cet envoi
                    </button>
                  </div>
                </div>

                {c.sitesAffectes && c.sitesAffectes.length > 1 && (
                  <p className="m-0 text-xs text-muted-foreground">
                    Sites touchés : <strong>{c.sitesAffectes.join(' · ')}</strong>
                  </p>
                )}

                <dl className="m-0 grid grid-cols-1 gap-2 rounded-lg bg-muted/50 p-3 text-sm sm:grid-cols-2">
                  <div>
                    <dt className="text-xs font-semibold text-muted-foreground">Avant</dt>
                    <dd className="m-0 mt-0.5 break-words">{c.resumeAvant}</dd>
                  </div>
                  <div>
                    <dt className="text-xs font-semibold text-primary">Proposé</dt>
                    <dd className="m-0 mt-0.5 font-semibold break-words">{c.resumeApres}</dd>
                  </div>
                </dl>
              </li>
            );
          })}
        </ol>
      )}

      {erreur && (
        <Bandeau ton="erreur">
          <IconeAlerte className="mr-1 inline size-4" aria-hidden />
          {erreur}
        </Bandeau>
      )}

      {changements.length > 0 && (
        <div className="flex flex-col gap-4 rounded-xl border border-border bg-card p-4">
          <label className="flex min-h-11 cursor-pointer items-start gap-3 text-sm">
            <input
              type="checkbox"
              className="mt-0.5 size-5 shrink-0"
              checked={confirme}
              onChange={(e) => setConfirme(e.target.checked)}
              data-champ="recap-confirmation"
            />
            <span>
              Je confirme que ces informations pour <strong>{siteNom}</strong> sont exactes et que
              je suis habilité à les soumettre à NTanova.
            </span>
          </label>

          <div className="flex flex-wrap items-center justify-end gap-3">
            <button
              type="button"
              className={cn(v2.boutonSecondaire, 'min-h-11')}
              disabled={enCours}
              onClick={surRetour}
            >
              Continuer à éditer
            </button>
            <button
              type="button"
              className={cn(v2.bouton, 'min-h-11')}
              disabled={!confirme || enCours}
              onClick={surEnvoyer}
              data-action="confirmer-envoi-lot"
            >
              <IconeEnvoi className="size-4" aria-hidden />
              {enCours
                ? 'Envoi en cours…'
                : changements.length > 1
                  ? `Envoyer les ${changements.length} changements à NTanova`
                  : 'Envoyer à NTanova'}
            </button>
          </div>
        </div>
      )}
    </div>
  );
}
