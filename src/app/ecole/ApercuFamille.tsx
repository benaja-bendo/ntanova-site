import { useState } from 'react';
import type { EcolePubliee } from '../../modele/ports';
import type { EtatEditeurSite, IdentiteEtablissement } from '../../modele/editeur-page';
import { imagesDeLEnTete, initialesDeLEcole, ligneDuSite } from '../../modele/apercu-page';
import { lienGoogleMaps } from '../../modele/coordonnees';
import { siteWebLisible } from '../../modele/vitrine';
import type { BrouillonLogo, BrouillonMediasSite } from './RubriqueImages';
import type { BrouillonLocalisation } from './RubriqueLocalisation';
import { IconeAller, IconeCamera, IconeOeil } from '@/ui/shadcn/icones';
import { v2 } from '@/ui/v2/classes';
import { cn } from '@/lib/utils';

export function ApercuFamille({
  etat,
  ecolePubliee,
  brouillonEtab,
  brouillonSite,
  brouillonLogo,
  brouillonMedias,
  brouillonLocalisation,
}: {
  etat: EtatEditeurSite;
  ecolePubliee: EcolePubliee | null;
  brouillonEtab: IdentiteEtablissement | null;
  brouillonSite: { etiquette: string | null } | null;
  brouillonLogo: BrouillonLogo | null;
  brouillonMedias: BrouillonMediasSite | null;
  brouillonLocalisation: BrouillonLocalisation | null;
}) {
  const [onglet, setOnglet] = useState<'changements' | 'en_ligne'>('changements');
  const aDesBrouillons = Boolean(
    brouillonEtab || brouillonSite || brouillonLogo || brouillonMedias || brouillonLocalisation,
  );
  const montrerBrouillon = onglet === 'changements' && aDesBrouillons;

  const imagesActuelles = imagesDeLEnTete(ecolePubliee);

  const nom =
    montrerBrouillon && brouillonEtab ? brouillonEtab.nom : etat.identiteEtablissement.nom;
  const sigle =
    montrerBrouillon && brouillonEtab ? brouillonEtab.sigle : etat.identiteEtablissement.sigle;
  const etiquette =
    montrerBrouillon && brouillonSite !== null
      ? (brouillonSite.etiquette ?? '')
      : (etat.identiteSite.etiquette ?? '');
  const siteWeb =
    montrerBrouillon && brouillonEtab ? brouillonEtab.siteWeb : etat.identiteEtablissement.siteWeb;
  const facebookUrl =
    montrerBrouillon && brouillonEtab
      ? brouillonEtab.facebookPublic
        ? brouillonEtab.facebookUrl
        : null
      : etat.identiteEtablissement.facebookPublic
        ? etat.identiteEtablissement.facebookUrl
        : null;

  const logoSrc =
    montrerBrouillon && brouillonLogo
      ? brouillonLogo.action === 'remplacer'
        ? brouillonLogo.apercuUrl
        : null
      : imagesActuelles.logo;

  const couvSrc =
    montrerBrouillon && brouillonMedias?.couverture
      ? brouillonMedias.couverture.action === 'remplacer'
        ? brouillonMedias.couverture.apercuUrl
        : null
      : imagesActuelles.couverture;

  const quartier =
    montrerBrouillon && brouillonLocalisation
      ? brouillonLocalisation.quartier
      : etat.localisation.quartier;
  const repere =
    montrerBrouillon && brouillonLocalisation
      ? brouillonLocalisation.repere
      : etat.localisation.repere;
  const lat =
    montrerBrouillon && brouillonLocalisation && brouillonLocalisation.mode === 'point'
      ? brouillonLocalisation.latitude
      : etat.localisation.latitude;
  const lon =
    montrerBrouillon && brouillonLocalisation && brouillonLocalisation.mode === 'point'
      ? brouillonLocalisation.longitude
      : etat.localisation.longitude;

  const lieu = [quartier, etat.localisation.divisionNom].filter(Boolean).join(' · ');

  return (
    <aside
      className={cn(v2.carte, 'overflow-hidden p-0')}
      aria-label="Aperçu comme une famille"
      data-apercu-famille
    >
      <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border bg-muted/40 px-4 py-3">
        <span className="inline-flex items-center gap-1.5 text-sm font-bold">
          <IconeOeil className="size-4" aria-hidden />
          Comme une famille la verra
        </span>
        {aDesBrouillons && (
          <div className="flex gap-1" role="tablist">
            <button
              type="button"
              role="tab"
              aria-selected={onglet === 'changements'}
              className={cn(
                'min-h-9 rounded-md px-2.5 text-xs font-semibold',
                onglet === 'changements'
                  ? 'bg-primary text-primary-foreground'
                  : 'bg-card text-foreground border border-border',
              )}
              onClick={() => setOnglet('changements')}
            >
              Mes changements
            </button>
            <button
              type="button"
              role="tab"
              aria-selected={onglet === 'en_ligne'}
              className={cn(
                'min-h-9 rounded-md px-2.5 text-xs font-semibold',
                onglet === 'en_ligne'
                  ? 'bg-primary text-primary-foreground'
                  : 'bg-card text-foreground border border-border',
              )}
              onClick={() => setOnglet('en_ligne')}
            >
              En ligne
            </button>
          </div>
        )}
      </div>

      {/* Couverture */}
      <div className="relative h-32 w-full bg-muted">
        {couvSrc ? (
          <img src={couvSrc} alt="" className="size-full object-cover" />
        ) : (
          <div className="flex size-full items-center justify-center gap-1.5 text-xs text-muted-foreground">
            <IconeCamera className="size-4" aria-hidden />
            Pas de couverture
          </div>
        )}
      </div>

      <div className="flex flex-col gap-3 p-4">
        <div className="-mt-10 flex items-end gap-3">
          <span className="flex size-16 shrink-0 items-center justify-center overflow-hidden rounded-full border-4 border-card bg-primary font-serif text-lg font-bold text-primary-foreground">
            {logoSrc ? (
              <img src={logoSrc} alt="" className="size-full bg-card object-contain" />
            ) : (
              initialesDeLEcole(nom, sigle)
            )}
          </span>
        </div>

        <div>
          <p className="m-0 font-serif text-lg leading-tight font-bold" data-apercu-nom>
            {nom}
          </p>
          <p className="m-0 text-sm text-muted-foreground">
            {ligneDuSite(etiquette, lieu || null)}
          </p>
        </div>

        {(repere || (lat !== null && lon !== null)) && (
          <div className="rounded-lg border border-border bg-muted/30 p-3 text-sm">
            {repere && <p className="m-0">{repere}</p>}
            {lat !== null && lon !== null && (
              <a
                href={lienGoogleMaps({ latitude: lat, longitude: lon })}
                target="_blank"
                rel="noopener noreferrer"
                className="mt-1.5 inline-flex items-center gap-1 text-xs font-semibold text-primary underline"
              >
                <IconeAller className="size-3.5" aria-hidden />Y aller ({lat.toFixed(4)},{' '}
                {lon.toFixed(4)})
              </a>
            )}
          </div>
        )}

        {(siteWeb || facebookUrl) && (
          <div className="flex flex-wrap gap-2 text-xs">
            {siteWeb && (
              <span className="rounded-md border border-border px-2 py-1">
                Site web : {siteWebLisible(siteWeb)}
              </span>
            )}
            {facebookUrl && (
              <span className="rounded-md border border-border px-2 py-1">
                Facebook : {siteWebLisible(facebookUrl)}
              </span>
            )}
          </div>
        )}
      </div>
    </aside>
  );
}
