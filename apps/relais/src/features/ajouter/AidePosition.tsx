import { collecteLocale } from '@/config/env';
/**
 * La position est bloquée : ce qui se passe, pourquoi, et quoi faire sur CE téléphone (ticket #72). Le texte est écrit
 * pour le téléphone et le navigateur que le relais utilise (`src/modele/aide-position.ts`) : un iPhone avec Chrome se
 * règle dans les Réglages de l'iPhone, pas par un cadenas à gauche de l'adresse. Un bouton relance la mesure ; elle se
 * relance aussi toute seule quand le relais revient des réglages (`reprise-position.ts`).
 */
import { classeBouton } from '@/components/shared/formulaire';
import { useMemo, useState } from 'react';
import type { ErreurPosition } from '@/domain/geo';
import { aideDePosition, messageDeSupport } from '@/domain/aide-position';
import { lienContact } from '@/domain/liens-demandes';
import { environnementActuel } from '@/services/environnement';

const LIEN_CONTACT_POSITION = lienContact({
  depuis: 'direct',
  sujet: 'site',
  motif: 'relais-position',
});

export function AidePosition({
  erreur,
  surReessayer,
}: {
  erreur: ErreurPosition;
  surReessayer: () => void;
}) {
  const env = useMemo(() => environnementActuel(), []);
  const aide = aideDePosition(erreur, env);
  const diagnostic = messageDeSupport(erreur, env);
  const [etatCopie, setEtatCopie] = useState('');
  const copierDiagnostic = async () => {
    try {
      await navigator.clipboard.writeText(diagnostic);
      setEtatCopie('Détail copié. Collez-le dans votre message sur Contact.');
    } catch {
      setEtatCopie(
        'Copie impossible ici : indiquez votre téléphone et votre navigateur sur Contact.',
      );
    }
  };
  if (collecteLocale) {
    return (
      <p className="rounded-lg border border-border bg-card p-3 text-sm" role="status">
        Pour cet essai, gardez la localisation désactivée. Choisissez « Je ne suis pas devant
        l’école » et saisissez les coordonnées fictives <strong>-4.79105, 11.92500</strong>.
      </p>
    );
  }
  return (
    <section
      className="flex flex-col gap-2.5 rounded-md bg-danger px-3 py-2.5 text-sm text-danger-foreground [&_p]:m-0"
      role="alert"
      aria-label="La position est bloquée"
    >
      <div className="flex flex-col gap-2">
        <p className="m-0 font-bold">{aide.titre}</p>
        <p>{aide.cause}</p>
        <ol className="m-0 flex flex-col gap-1 pl-5">
          {aide.etapes.map((etape) => (
            <li key={etape}>{etape}</li>
          ))}
        </ol>
        {aide.conseil && <p>{aide.conseil}</p>}
        <button
          type="button"
          className={classeBouton({ size: 'lg', className: 'w-full' })}
          onClick={surReessayer}
        >
          Reprendre la position
        </button>
        <div className="flex flex-wrap gap-2">
          <a
            className={classeBouton({ variant: 'outline', size: 'sm' })}
            href={LIEN_CONTACT_POSITION}
            target="_blank"
            rel="noopener noreferrer"
          >
            Écrire à NTanova
          </a>
          <button
            type="button"
            className={classeBouton({ variant: 'outline', size: 'sm' })}
            onClick={() => void copierDiagnostic()}
          >
            Copier le détail technique
          </button>
        </div>
        {etatCopie && (
          <p role="status" className="text-xs">
            {etatCopie}
          </p>
        )}
      </div>
    </section>
  );
}
