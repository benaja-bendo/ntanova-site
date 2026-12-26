import { type FicheLocale } from '@/domain/fiche';
import { Badge } from '@/components/ui/badge';

/** Ce que NTanova attend du relais sur cette école, en tête de la première étape. */
export function EncartTaches({ fiche }: { fiche: FicheLocale }) {
  const taches = fiche.taches;
  if (!taches) return null;
  if (taches.libre)
    return (
      <section
        className="flex flex-col gap-1 rounded-lg border border-border bg-card p-3.5"
        aria-label="L’école"
      >
        <b className="font-serif text-lg leading-snug">{fiche.nomEnseigne}</b>
        <p className="m-0">{taches.titre} Restez dehors&nbsp;: tout se voit depuis la rue.</p>
      </section>
    );
  const lignes = [
    {
      nom: 'Photo de l’enseigne',
      faire: taches.photo,
      fait: 'Déjà chez NTanova · facultative',
      a: 'À prendre',
    },
    {
      nom: 'Position devant l’entrée',
      faire: taches.position,
      fait: 'Déjà connue · facultative',
      a: 'À prendre',
    },
    {
      nom: 'Informations (étape 2/3)',
      faire: taches.informations,
      fait: 'Reprises de la fiche · à corriger au besoin',
      a: 'À vérifier',
    },
    {
      nom: 'La direction (étape 3/3)',
      faire: taches.direction,
      fait: 'Rien à refaire',
      a: fiche.type === 'correction' ? 'Contact à redonner' : 'À voir',
    },
  ];
  return (
    <section
      className="flex flex-col gap-2.5 rounded-lg border-2 border-primary bg-card p-3.5"
      aria-label="À faire sur cette école"
    >
      <p className="m-0 text-xs font-bold tracking-[0.08em] text-muted-foreground uppercase">
        À faire sur cette école
      </p>
      <p>
        <b>
          {fiche.type === 'correction' ? 'Corriger' : 'Compléter'}&nbsp;: {fiche.nomEnseigne}.
        </b>{' '}
        {taches.titre}
      </p>
      {taches.consigne && (
        <p className="m-0 rounded-md bg-attention px-3 py-2.5 text-sm">
          <b>NTanova&nbsp;:</b> {taches.consigne}
        </p>
      )}
      <ul className="m-0 flex list-none flex-col p-0">
        {lignes.map((l) => (
          <li
            key={l.nom}
            className="flex items-center justify-between gap-2 border-t border-border py-2 first:border-t-0"
          >
            <span>{l.nom}</span>
            <Badge variant={l.faire ? 'attention' : 'succes'} className="text-xs">
              {l.faire ? l.a : l.fait}
            </Badge>
          </li>
        ))}
      </ul>
    </section>
  );
}
