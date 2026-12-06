import { useState } from 'react';
import { IconeAlerte, IconeEnvoi, IconeRetour } from '@/ui/shadcn/icones';
import { Bandeau, Champ } from '@/ui/v2/formulaire';
import { v2 } from '@/ui/v2/classes';
import { cn } from '@/lib/utils';

export type CibleRetraitUrgent =
  { type: 'media'; mediaId: string; description: string } | { type: 'telephone'; numero: string };

export function RetraitUrgent({
  cible,
  enCours,
  erreur,
  surEnvoyer,
  surAnnuler,
}: {
  cible: CibleRetraitUrgent;
  enCours: boolean;
  erreur: string | null;
  surEnvoyer: (motif: string) => void;
  surAnnuler: () => void;
}) {
  const [motif, setMotif] = useState('');
  const valide = motif.trim().length >= 3 && motif.trim().length <= 500;

  return (
    <div className="flex flex-col gap-5" data-ecran-retrait-urgent>
      <div className="flex items-center justify-between gap-2">
        <button type="button" onClick={surAnnuler} className={v2.boutonSecondaire}>
          <IconeRetour className="size-4" aria-hidden />
          Annuler
        </button>
        <span className={v2.pastilleAttention}>Prioritaire · Retrait urgent</span>
      </div>

      <div>
        <h2 className="m-0 font-serif text-xl font-bold">Demander un retrait urgent</h2>
        <p className={v2.mention}>
          Un retrait urgent passe en tête de file chez NTanova, même si une autre correction est
          déjà en attente sur cette rubrique.
        </p>
      </div>

      <section className={v2.carte}>
        <p className="m-0 text-sm">
          Élément concerné :{' '}
          <strong>
            {cible.type === 'media' ? cible.description : `Numéro public ${cible.numero}`}
          </strong>
        </p>

        <Champ
          libelle="Pourquoi retirer cet élément en urgence ?"
          aide="Exemple : visage d’un élève visible, ancien numéro attribué à une autre personne (3 à 500 caractères)."
        >
          {(a) => (
            <textarea
              {...a}
              rows={3}
              maxLength={500}
              className={v2.champ}
              value={motif}
              onChange={(e) => setMotif(e.target.value)}
              data-champ="motif-retrait-urgent"
            />
          )}
        </Champ>

        {erreur && (
          <Bandeau ton="erreur">
            <IconeAlerte className="mr-1 inline size-4" aria-hidden />
            {erreur}
          </Bandeau>
        )}

        <div className="flex flex-wrap justify-end gap-3">
          <button
            type="button"
            className={cn(v2.boutonSecondaire, 'min-h-11')}
            disabled={enCours}
            onClick={surAnnuler}
          >
            Annuler
          </button>
          <button
            type="button"
            className={cn(v2.bouton, 'min-h-11')}
            disabled={!valide || enCours}
            onClick={() => surEnvoyer(motif.trim())}
            data-action="envoyer-retrait-urgent"
          >
            <IconeEnvoi className="size-4" aria-hidden />
            {enCours ? 'Envoi…' : 'Envoyer le retrait urgent'}
          </button>
        </div>
      </section>
    </div>
  );
}
