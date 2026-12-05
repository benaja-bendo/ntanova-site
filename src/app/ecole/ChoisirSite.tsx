/**
 * « Quelle école, quel site ? » (lot B de Mon école, 05/12 ; planche `Cn-p2-choisir-tel`) : les accès ouverts à la personne,
 * groupés par école, le rôle qu'elle tient sur chaque site, la correction commencée d'un site, et « Demander un accès à
 * une autre école » (Contact). Un site choisi ouvre son Accueil ; la saisie commencée de chaque site reste gardée
 * (`brouillons`, App). Les sites et rôles viennent de la base (`sitesProposables`, `mesMandats`) : rien n'est écrit ici.
 */
import { libelleRoleEcole, type MandatEcole } from '../../modele/espace-ecole';
import type { SiteProposable } from '../../modele/vitrine-ecole';
import { cn } from '@/lib/utils';
import { v2 } from '@/ui/v2/classes';
import { groupesDEcoles, libelleSite } from './CadreEcole';

/**
 * Le rôle de la personne sur un site : son accès au site même, sinon son accès à l'établissement entier. Un accès
 * suspendu ne donne aucun rôle (le site n'est d'ailleurs plus proposé).
 */
export function roleSurLeSite(
  mandats: readonly MandatEcole[],
  site: Pick<SiteProposable, 'siteId' | 'etablissementId'>,
): string | null {
  const actifs = mandats.filter(
    (m) => m.statut === 'actif' && m.etablissementId === site.etablissementId,
  );
  const m = actifs.find((x) => x.siteId === site.siteId) ?? actifs.find((x) => x.siteId === null);
  return m ? libelleRoleEcole[m.role] : null;
}

export function ChoisirSite({
  sites,
  site,
  mandats,
  details,
  saisies,
  choisir,
  aide,
}: {
  sites: readonly SiteProposable[];
  /** Le site ouvert en ce moment. */
  site: SiteProposable;
  mandats: readonly MandatEcole[];
  details: Map<string, string | null>;
  /** Les sites qui gardent une correction commencée. */
  saisies: ReadonlySet<string>;
  /** Ouvre l'Accueil du site choisi (le même site : retour à l'Accueil). */
  choisir: (siteId: string) => void;
  /** Le lien vers Contact (« Demander un accès »). */
  aide: string;
}) {
  const groupes = groupesDEcoles(sites, details);
  return (
    <div className="flex flex-col gap-4">
      {groupes.map((g) => (
        <section
          key={g.id}
          aria-labelledby={`ecole-${g.id}`}
          className="flex flex-col gap-2"
          data-ecole-groupe
        >
          <h2 id={`ecole-${g.id}`} className={cn(v2.titreSection, '[overflow-wrap:anywhere]')}>
            {g.nom}
            {g.detail && (
              <small className="block font-sans text-sm font-normal text-muted-foreground">
                {g.detail}
              </small>
            )}
          </h2>
          <ul className="m-0 flex list-none flex-col gap-2 p-0">
            {g.sites.map((s) => {
              const ouvert = s.siteId === site.siteId;
              const role = roleSurLeSite(mandats, s);
              return (
                <li key={s.siteId}>
                  <button
                    type="button"
                    aria-current={ouvert ? 'true' : undefined}
                    onClick={() => choisir(s.siteId)}
                    className={cn(
                      'flex min-h-16 w-full cursor-pointer items-center gap-3 rounded-xl border bg-card px-4 py-2.5 text-left font-sans text-foreground outline-none focus-visible:ring-[3px] focus-visible:ring-ring [@media(hover:hover)]:hover:bg-muted',
                      ouvert ? 'border-2 border-primary' : 'border-border',
                    )}
                  >
                    <span className="flex min-w-0 flex-1 flex-col leading-tight">
                      <b className="text-base [overflow-wrap:anywhere]">{libelleSite(s)}</b>
                      <span className="text-sm text-muted-foreground">
                        {[role, saisies.has(s.siteId) ? 'correction commencée' : null]
                          .filter(Boolean)
                          .join(' · ')}
                      </span>
                    </span>
                    {ouvert && <span className={v2.pastilleSucces}>Ouvert</span>}
                  </button>
                </li>
              );
            })}
          </ul>
        </section>
      ))}
      <a className={cn(v2.boutonSecondaire, 'w-full lg:w-fit')} href={aide}>
        Demander un accès à une autre école
      </a>
    </div>
  );
}
