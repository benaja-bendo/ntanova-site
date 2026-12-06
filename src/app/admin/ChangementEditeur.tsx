import { useEffect, useState } from 'react';
import type { PortAdministration } from '../../modele/ports';
import type { PropositionARelire } from '../../modele/relecture-vitrine';
import { distanceMetres } from '../../modele/editeur-page';
import { lienGoogleMaps } from '../../modele/coordonnees';
import {
  libelleDiplome,
  libelleEtapeAdmission,
  libelleEtatPlaces,
  libelleGenreAgrement,
  libelleGenreNouvelle,
  libelleLangue,
  libelleNiveau,
  libelleSujetMedia,
  libelleTrancheEffectif,
  libelleTypeEcole,
} from '../../modele/libelles';
import { dateLongue } from '../../modele/pointe-noire';
import { v2 } from '@/ui/v2/classes';

function ApercuImagePrivee({
  admin,
  chemin,
  alt,
}: {
  admin: PortAdministration;
  chemin: string;
  alt?: string | null;
}) {
  const [url, setUrl] = useState<string | null>(null);
  useEffect(() => {
    let actif = true;
    void admin.urlMediaProposition?.(chemin).then(
      (u) => {
        if (actif) setUrl(u);
      },
      () => {},
    );
    return () => {
      actif = false;
    };
  }, [admin, chemin]);

  return (
    <div className="flex flex-col gap-1">
      {url ? (
        <img
          src={url}
          alt={alt ?? ''}
          className="max-h-40 w-auto rounded-lg border border-border object-contain bg-muted"
        />
      ) : (
        <div className="flex h-24 w-36 items-center justify-center rounded-lg border border-dashed border-border bg-muted text-xs text-muted-foreground">
          Aperçu privé…
        </div>
      )}
      <span className="text-xs text-muted-foreground break-all">{chemin}</span>
    </div>
  );
}

export function ChangementEditeur({
  p,
  admin,
}: {
  p: PropositionARelire;
  admin: PortAdministration;
}) {
  const depart = (p.departGenerique ?? {}) as Record<string, unknown>;
  const propose = (p.proposeGenerique ?? {}) as Record<string, unknown>;

  const meta = (
    <p className={v2.mention}>
      Envoyée le {dateLongue(p.envoyeeLe)}
      {p.auteur ? ` par ${p.auteur}` : ''}.
    </p>
  );

  const sitesTouches = p.sitesAffectes && p.sitesAffectes.length > 0 && (
    <p className="m-0 text-sm text-muted-foreground">
      Rubrique commune · touche{' '}
      <b>
        {p.sitesAffectes.length} site{p.sitesAffectes.length > 1 ? 's' : ''}
      </b>{' '}
      ({p.sitesAffectes.map((s) => s.site).join(' · ')}).
    </p>
  );

  if (p.rubrique === 'identite_etablissement') {
    const lignes: { libelle: string; avant: string; apres: string }[] = [
      { libelle: 'Nom', avant: String(depart.name ?? '—'), apres: String(propose.name ?? '—') },
      {
        libelle: 'Sigle',
        avant: String(depart.acronym ?? '—'),
        apres: String(propose.acronym ?? '—'),
      },
      {
        libelle: 'Type',
        avant: depart.kind
          ? (libelleTypeEcole[depart.kind as keyof typeof libelleTypeEcole] ?? String(depart.kind))
          : '—',
        apres: propose.kind
          ? (libelleTypeEcole[propose.kind as keyof typeof libelleTypeEcole] ??
            String(propose.kind))
          : '—',
      },
      {
        libelle: 'Fondée en',
        avant: depart.founded_year ? String(depart.founded_year) : '—',
        apres: propose.founded_year ? String(propose.founded_year) : '—',
      },
      {
        libelle: 'Site web',
        avant: String(depart.website_url ?? '—'),
        apres: String(propose.website_url ?? '—'),
      },
      {
        libelle: 'Facebook',
        avant: depart.facebook_url
          ? `${String(depart.facebook_url)} (${depart.facebook_public ? 'public' : 'privé'})`
          : '—',
        apres: propose.facebook_url
          ? `${String(propose.facebook_url)} (${propose.facebook_public ? 'public' : 'privé'})`
          : '—',
      },
    ];
    return (
      <div className={v2.pileSerree} data-diff="identite_etablissement">
        {sitesTouches}
        <dl className="m-0 flex flex-col divide-y divide-border rounded-lg border border-border p-3 text-sm">
          {lignes
            .filter((l) => l.avant !== l.apres || l.libelle === 'Nom')
            .map((l) => (
              <div key={l.libelle} className="grid grid-cols-1 gap-1 py-1.5 sm:grid-cols-3">
                <dt className="font-semibold text-muted-foreground">{l.libelle}</dt>
                <dd className="m-0 break-words">{l.avant}</dd>
                <dd className="m-0 font-bold break-words">→ {l.apres}</dd>
              </div>
            ))}
        </dl>
        <p className={v2.mention}>
          Un renommage met à jour les adresses des sites en gardant les anciennes URLs en
          redirection et le même numéro public (QR code inchangé).
        </p>
        {meta}
      </div>
    );
  }

  if (p.rubrique === 'identite_site') {
    return (
      <div className={v2.pileSerree} data-diff="identite_site">
        <p className="m-0 text-sm">
          Nom du site : {String(depart.label ?? 'aucun')} →{' '}
          <b>{propose.label ? String(propose.label) : 'retiré'}</b>
        </p>
        {meta}
      </div>
    );
  }

  if (p.rubrique === 'logo') {
    const ancien = depart.storage_path ? String(depart.storage_path) : null;
    const action = String(propose.action ?? '');
    return (
      <div className={v2.pileSerree} data-diff="logo">
        {sitesTouches}
        {action === 'retirer' ? (
          <p className="m-0 text-sm font-bold">
            Retrait du logo commun (les fiches reviendront aux initiales).
          </p>
        ) : (
          <div className="flex flex-wrap gap-4">
            <div>
              <p className="m-0 mb-1 text-xs font-semibold text-muted-foreground">Avant</p>
              {ancien ? (
                <ApercuImagePrivee admin={admin} chemin={ancien} />
              ) : (
                <p className="m-0 text-sm text-muted-foreground">Aucun logo</p>
              )}
            </div>
            <div>
              <p className="m-0 mb-1 text-xs font-semibold text-primary">Nouveau logo proposé</p>
              {typeof propose.storage_path === 'string' && (
                <ApercuImagePrivee
                  admin={admin}
                  chemin={propose.storage_path}
                  alt={typeof propose.alt_text === 'string' ? propose.alt_text : null}
                />
              )}
              {typeof propose.alt_text === 'string' && propose.alt_text && (
                <p className="m-0 mt-1 text-xs">Texte alternatif : « {propose.alt_text} »</p>
              )}
              <p className="m-0 mt-1 text-xs text-muted-foreground">
                École : « sans enfant ni visage » confirmé. Vérifie l’image avant d’accepter.
              </p>
            </div>
          </div>
        )}
        {meta}
      </div>
    );
  }

  if (p.rubrique === 'medias_site') {
    const urgId =
      typeof propose.urgent_remove_media_id === 'string' ? propose.urgent_remove_media_id : null;
    const cc = propose.cover_change as Record<string, unknown> | null | undefined;
    const gal = Array.isArray(propose.gallery_items)
      ? (propose.gallery_items as Record<string, unknown>[])
      : null;
    return (
      <div className={v2.pileSerree} data-diff="medias_site">
        {urgId ? (
          <p className="m-0 text-sm font-bold">
            Retrait urgent de l’image <code>{urgId}</code>
          </p>
        ) : (
          <>
            {cc && (
              <div className="rounded-lg border border-border p-3">
                <p className="m-0 mb-2 text-sm font-bold">
                  Couverture : {cc.action === 'retirer' ? 'Retrait demandé' : 'Nouvelle couverture'}
                </p>
                {cc.action === 'remplacer' && typeof cc.storage_path === 'string' && (
                  <div className="flex flex-col gap-1">
                    <ApercuImagePrivee
                      admin={admin}
                      chemin={cc.storage_path}
                      alt={typeof cc.alt_text === 'string' ? cc.alt_text : null}
                    />
                    {typeof cc.caption === 'string' && cc.caption && (
                      <p className="m-0 text-xs">Légende : « {cc.caption} »</p>
                    )}
                    {typeof cc.alt_text === 'string' && cc.alt_text && (
                      <p className="m-0 text-xs">Alt : « {cc.alt_text} »</p>
                    )}
                  </div>
                )}
              </div>
            )}
            {gal && (
              <div className="rounded-lg border border-border p-3">
                <p className="m-0 mb-2 text-sm font-bold">
                  Galerie proposée : {gal.length} photo{gal.length > 1 ? 's' : ''}
                </p>
                <ol className="m-0 flex list-none flex-wrap gap-3 p-0">
                  {gal.map((it, idx) => (
                    <li
                      key={idx}
                      className="flex max-w-[200px] flex-col gap-1 rounded border border-border p-2 text-xs"
                    >
                      <span className="font-semibold">
                        #{idx + 1} · {it.kind === 'nouveau' ? 'Nouvelle' : 'Existante'}
                        {typeof it.subject === 'string'
                          ? ` (${libelleSujetMedia[it.subject as keyof typeof libelleSujetMedia] ?? it.subject})`
                          : ''}
                      </span>
                      {it.kind === 'nouveau' && typeof it.storage_path === 'string' && (
                        <ApercuImagePrivee admin={admin} chemin={it.storage_path} />
                      )}
                      {typeof it.caption === 'string' && it.caption && (
                        <span>Légende : « {it.caption} »</span>
                      )}
                      {typeof it.alt_text === 'string' && it.alt_text && (
                        <span>Alt : « {it.alt_text} »</span>
                      )}
                    </li>
                  ))}
                </ol>
              </div>
            )}
          </>
        )}
        {meta}
      </div>
    );
  }

  if (p.rubrique === 'localisation') {
    const oldLat = typeof depart.latitude === 'number' ? depart.latitude : null;
    const oldLon = typeof depart.longitude === 'number' ? depart.longitude : null;
    const newLat =
      propose.mode === 'point' && typeof propose.latitude === 'number' ? propose.latitude : null;
    const newLon =
      propose.mode === 'point' && typeof propose.longitude === 'number' ? propose.longitude : null;
    const dist =
      oldLat !== null && oldLon !== null && newLat !== null && newLon !== null
        ? distanceMetres(
            { latitude: oldLat, longitude: oldLon },
            { latitude: newLat, longitude: newLon },
          )
        : null;
    return (
      <div className={v2.pileSerree} data-diff="localisation">
        <dl className="m-0 flex flex-col divide-y divide-border rounded-lg border border-border p-3 text-sm">
          <div className="grid grid-cols-1 gap-1 py-1.5 sm:grid-cols-3">
            <dt className="font-semibold text-muted-foreground">Quartier</dt>
            <dd className="m-0">{String(depart.neighbourhood ?? '—')}</dd>
            <dd className="m-0 font-bold">→ {String(propose.neighbourhood ?? '—')}</dd>
          </div>
          <div className="grid grid-cols-1 gap-1 py-1.5 sm:grid-cols-3">
            <dt className="font-semibold text-muted-foreground">Repère</dt>
            <dd className="m-0">{String(depart.landmark ?? '—')}</dd>
            <dd className="m-0 font-bold">→ {String(propose.landmark ?? '—')}</dd>
          </div>
          {typeof propose.directions_note === 'string' && propose.directions_note && (
            <div className="grid grid-cols-1 gap-1 py-1.5 sm:grid-cols-3">
              <dt className="font-semibold text-muted-foreground">Indications école</dt>
              <dd className="m-0 sm:col-span-2">{propose.directions_note}</dd>
            </div>
          )}
          <div className="grid grid-cols-1 gap-1 py-1.5 sm:grid-cols-3">
            <dt className="font-semibold text-muted-foreground">Position</dt>
            <dd className="m-0">
              {oldLat !== null && oldLon !== null ? (
                <a
                  href={lienGoogleMaps({ latitude: oldLat, longitude: oldLon })}
                  target="_blank"
                  rel="noopener noreferrer"
                  className="underline"
                >
                  {oldLat.toFixed(5)}, {oldLon.toFixed(5)}
                </a>
              ) : (
                'Aucune'
              )}
            </dd>
            <dd className="m-0 font-bold">
              {propose.mode === 'texte_seul' ? (
                'Texte seul (point actuel conservé)'
              ) : newLat !== null && newLon !== null ? (
                <>
                  →{' '}
                  <a
                    href={lienGoogleMaps({ latitude: newLat, longitude: newLon })}
                    target="_blank"
                    rel="noopener noreferrer"
                    className="underline"
                  >
                    {newLat.toFixed(5)}, {newLon.toFixed(5)}
                  </a>
                  {dist !== null && ` (déplacement : ${dist} m)`}
                  {propose.gps_used === true && ' · GPS école'}
                </>
              ) : (
                '—'
              )}
            </dd>
          </div>
        </dl>
        {meta}
      </div>
    );
  }

  if (p.rubrique === 'enseignement') {
    const cycles = (arr: unknown) =>
      Array.isArray(arr)
        ? arr.map((c) => libelleNiveau[c as keyof typeof libelleNiveau] ?? String(c)).join(', ') ||
          '—'
        : '—';
    const langues = (arr: unknown) =>
      Array.isArray(arr)
        ? arr.map((l) => libelleLangue[l as keyof typeof libelleLangue] ?? String(l)).join(', ') ||
          '—'
        : '—';
    const series = (arr: unknown) =>
      Array.isArray(arr) && arr.length > 0
        ? (arr as Record<string, unknown>[])
            .map(
              (s) =>
                `${libelleNiveau[s.cycle as keyof typeof libelleNiveau] ?? String(s.cycle)} : ${String(s.title ?? '')}`,
            )
            .join(' ; ')
        : 'Aucune';
    return (
      <div className={v2.pileSerree} data-diff="enseignement">
        <dl className="m-0 flex flex-col divide-y divide-border rounded-lg border border-border p-3 text-sm">
          <div className="grid grid-cols-1 gap-1 py-1.5 sm:grid-cols-3">
            <dt className="font-semibold text-muted-foreground">Cycles</dt>
            <dd className="m-0">{cycles(depart.cycles)}</dd>
            <dd className="m-0 font-bold">→ {cycles(propose.cycles)}</dd>
          </div>
          <div className="grid grid-cols-1 gap-1 py-1.5 sm:grid-cols-3">
            <dt className="font-semibold text-muted-foreground">Programme</dt>
            <dd className="m-0">{String(depart.curriculum_note ?? '—')}</dd>
            <dd className="m-0 font-bold">→ {String(propose.curriculum_note ?? '—')}</dd>
          </div>
          <div className="grid grid-cols-1 gap-1 py-1.5 sm:grid-cols-3">
            <dt className="font-semibold text-muted-foreground">Langues</dt>
            <dd className="m-0">{langues(depart.teaching_languages)}</dd>
            <dd className="m-0 font-bold">→ {langues(propose.teaching_languages)}</dd>
          </div>
          <div className="grid grid-cols-1 gap-1 py-1.5 sm:grid-cols-3">
            <dt className="font-semibold text-muted-foreground">Séries</dt>
            <dd className="m-0">{series(depart.series)}</dd>
            <dd className="m-0 font-bold">→ {series(propose.series)}</dd>
          </div>
        </dl>
        {meta}
      </div>
    );
  }

  if (p.rubrique === 'places_effectifs') {
    const formatPlaces = (arr: unknown) =>
      Array.isArray(arr) && arr.length > 0
        ? (arr as Record<string, unknown>[])
            .map(
              (o) =>
                `${libelleNiveau[o.cycle as keyof typeof libelleNiveau] ?? String(o.cycle)}${o.level_label ? ` ${String(o.level_label)}` : ''} : ${libelleEtatPlaces[o.state as keyof typeof libelleEtatPlaces] ?? String(o.state)}${o.detail ? ` (${String(o.detail)})` : ''}`,
            )
            .join(' ; ')
        : 'Aucune';
    const formatEffectifs = (arr: unknown) =>
      Array.isArray(arr) && arr.length > 0
        ? (arr as Record<string, unknown>[])
            .map(
              (s) =>
                `${libelleNiveau[s.cycle as keyof typeof libelleNiveau] ?? String(s.cycle)}${s.level_label ? ` ${String(s.level_label)}` : ''} : ${libelleTrancheEffectif[s.band as keyof typeof libelleTrancheEffectif] ?? String(s.band)}${s.detail ? ` (${String(s.detail)})` : ''}`,
            )
            .join(' ; ')
        : 'Aucune';
    return (
      <div className={v2.pileSerree} data-diff="places_effectifs">
        <dl className="m-0 flex flex-col divide-y divide-border rounded-lg border border-border p-3 text-sm">
          <div className="grid grid-cols-1 gap-1 py-1.5 sm:grid-cols-3">
            <dt className="font-semibold text-muted-foreground">Affichage places</dt>
            <dd className="m-0">{depart.show_openings_public ? 'Public' : 'Masqué'}</dd>
            <dd className="m-0 font-bold">
              → {propose.show_openings_public ? 'Public (30 j)' : 'Masqué'}
            </dd>
          </div>
          <div className="grid grid-cols-1 gap-1 py-1.5 sm:grid-cols-3">
            <dt className="font-semibold text-muted-foreground">Places</dt>
            <dd className="m-0">{formatPlaces(depart.openings)}</dd>
            <dd className="m-0 font-bold">→ {formatPlaces(propose.openings)}</dd>
          </div>
          <div className="grid grid-cols-1 gap-1 py-1.5 sm:grid-cols-3">
            <dt className="font-semibold text-muted-foreground">Affichage effectifs</dt>
            <dd className="m-0">{depart.show_class_sizes_public ? 'Public' : 'Masqué'}</dd>
            <dd className="m-0 font-bold">
              → {propose.show_class_sizes_public ? 'Public' : 'Masqué'}
            </dd>
          </div>
          <div className="grid grid-cols-1 gap-1 py-1.5 sm:grid-cols-3">
            <dt className="font-semibold text-muted-foreground">Effectifs</dt>
            <dd className="m-0">{formatEffectifs(depart.class_sizes)}</dd>
            <dd className="m-0 font-bold">→ {formatEffectifs(propose.class_sizes)}</dd>
          </div>
        </dl>
        {meta}
      </div>
    );
  }

  if (p.rubrique === 'formations_superieur') {
    const formater = (arr: unknown) =>
      Array.isArray(arr) && arr.length > 0
        ? (arr as Record<string, unknown>[])
            .map((f) => {
              const dip =
                typeof f.diploma === 'string'
                  ? `${libelleDiplome[f.diploma as keyof typeof libelleDiplome] ?? f.diploma} · `
                  : '';
              const frais =
                typeof f.application_fee_xaf === 'number'
                  ? ` (dossier ${f.application_fee_xaf.toLocaleString('fr-FR')} FCFA${f.application_fee_confirmed ? ', OUI daté' : ''})`
                  : '';
              return `${dip}${String(f.title ?? '')}${frais}`;
            })
            .join(' ; ')
        : 'Aucune';
    return (
      <div className={v2.pileSerree} data-diff="formations_superieur">
        <dl className="m-0 flex flex-col divide-y divide-border rounded-lg border border-border p-3 text-sm">
          <div className="grid grid-cols-1 gap-1 py-1.5 sm:grid-cols-3">
            <dt className="font-semibold text-muted-foreground">Formations</dt>
            <dd className="m-0">{formater(depart.programs)}</dd>
            <dd className="m-0 font-bold">→ {formater(propose.programs)}</dd>
          </div>
        </dl>
        {meta}
      </div>
    );
  }

  if (p.rubrique === 'admission') {
    const formater = (arr: unknown) =>
      Array.isArray(arr) && arr.length > 0
        ? (arr as Record<string, unknown>[])
            .map((a) => {
              const etapes = Array.isArray(a.steps)
                ? (a.steps as Record<string, unknown>[])
                    .map(
                      (s) =>
                        `${libelleEtapeAdmission[s.step as keyof typeof libelleEtapeAdmission] ?? String(s.step)}${s.label ? ` (${String(s.label)})` : ''} : ${String(s.starts_on ?? '')}${s.ends_on ? `→${String(s.ends_on)}` : ''}`,
                    )
                    .join(', ')
                : '';
              const pieces = Array.isArray(a.documents) ? a.documents.length : 0;
              return `${String(a.school_year ?? '')} (${pieces} pièce${pieces > 1 ? 's' : ''}${a.where_to_apply ? `, dépôt : ${String(a.where_to_apply)}` : ''}${etapes ? ` · ${etapes}` : ''})`;
            })
            .join(' ; ')
        : 'Aucune';
    return (
      <div className={v2.pileSerree} data-diff="admission">
        <dl className="m-0 flex flex-col divide-y divide-border rounded-lg border border-border p-3 text-sm">
          <div className="grid grid-cols-1 gap-1 py-1.5 sm:grid-cols-3">
            <dt className="font-semibold text-muted-foreground">Admissions</dt>
            <dd className="m-0">{formater(depart.admissions)}</dd>
            <dd className="m-0 font-bold">→ {formater(propose.admissions)}</dd>
          </div>
        </dl>
        {meta}
      </div>
    );
  }

  if (p.rubrique === 'agrement') {
    const items = Array.isArray(propose.accreditations)
      ? (propose.accreditations as Record<string, unknown>[])
      : [];
    const avant = Array.isArray(depart.accreditations)
      ? (depart.accreditations as Record<string, unknown>[])
          .map((a) => String(a.reference ?? ''))
          .join(' · ') || 'Aucun'
      : 'Aucun';
    return (
      <div className={v2.pileSerree} data-diff="agrement">
        <p className="m-0 text-sm">
          Avant : {avant} →{' '}
          <b>
            {items.length} référence{items.length > 1 ? 's' : ''}
          </b>
        </p>
        {items.length > 0 && (
          <ul className="m-0 flex list-none flex-col gap-2 p-0 text-sm">
            {items.map((a, idx) => (
              <li key={idx} className="flex flex-col gap-1 rounded-lg border border-border p-2.5">
                <span className="font-bold">
                  {a.kind === 'autre' && a.custom_kind
                    ? String(a.custom_kind)
                    : (libelleGenreAgrement[a.kind as keyof typeof libelleGenreAgrement] ??
                      String(a.kind))}{' '}
                  · {String(a.reference ?? '')}
                </span>
                <span className="text-xs text-muted-foreground">
                  {String(a.source_label ?? '')}
                  {a.issued_on ? ` · délivré le ${String(a.issued_on)}` : ''}
                </span>
                {typeof a.proof_path === 'string' && a.proof_path && (
                  <ApercuImagePrivee admin={admin} chemin={a.proof_path} alt="Justificatif privé" />
                )}
              </li>
            ))}
          </ul>
        )}
        {meta}
      </div>
    );
  }

  if (p.rubrique === 'frais') {
    const formater = (arr: unknown) =>
      Array.isArray(arr) && arr.length > 0
        ? (arr as Record<string, unknown>[])
            .map((f) => {
              const cyc =
                libelleNiveau[f.cycle as keyof typeof libelleNiveau] ?? String(f.cycle ?? '');
              const min = typeof f.minimum === 'number' ? f.minimum.toLocaleString('fr-FR') : '?';
              const max =
                typeof f.maximum === 'number' && f.maximum !== f.minimum
                  ? `–${f.maximum.toLocaleString('fr-FR')}`
                  : f.maximum === null
                    ? '+'
                    : '';
              return `${cyc}${f.level_label ? ` ${String(f.level_label)}` : ''} : ${min}${max} FCFA/${String(f.period ?? '')}${f.school_year ? ` (${String(f.school_year)})` : ''}`;
            })
            .join(' ; ')
        : 'Aucun frais';
    return (
      <div className={v2.pileSerree} data-diff="frais">
        <dl className="m-0 flex flex-col divide-y divide-border rounded-lg border border-border p-3 text-sm">
          <div className="grid grid-cols-1 gap-1 py-1.5 sm:grid-cols-3">
            <dt className="font-semibold text-muted-foreground">Tarifs</dt>
            <dd className="m-0">{formater(depart.fees)}</dd>
            <dd className="m-0 font-bold">→ {formater(propose.fees)}</dd>
          </div>
          <div className="grid grid-cols-1 gap-1 py-1.5 sm:grid-cols-3">
            <dt className="font-semibold text-muted-foreground">Accord daté (OUI)</dt>
            <dd className="m-0 sm:col-span-2 font-bold">
              {propose.consent === true
                ? 'Confirmé par un compte habilité (P10) à l’envoi'
                : 'Retrait des frais'}
            </dd>
          </div>
        </dl>
        {meta}
      </div>
    );
  }

  if (p.rubrique === 'nouvelles') {
    const items = Array.isArray(propose.posts) ? (propose.posts as Record<string, unknown>[]) : [];
    const avant = Array.isArray(depart.posts) ? depart.posts.length : 0;
    return (
      <div className={v2.pileSerree} data-diff="nouvelles">
        <p className="m-0 text-sm">
          Avant : {avant} nouvelle{avant > 1 ? 's' : ''} →{' '}
          <b>
            {items.length} nouvelle{items.length > 1 ? 's' : ''}
          </b>
        </p>
        {items.length > 0 && (
          <ul className="m-0 flex list-none flex-col gap-2 p-0 text-sm">
            {items.map((n, idx) => (
              <li key={idx} className="flex flex-col gap-1 rounded-lg border border-border p-2.5">
                <span className="font-bold">
                  {libelleGenreNouvelle[n.kind as keyof typeof libelleGenreNouvelle] ??
                    String(n.kind ?? '')}{' '}
                  · {String(n.title ?? '')} ({String(n.published_on ?? '')})
                </span>
                <p className="m-0 text-xs">{String(n.body ?? '')}</p>
                {typeof n.new_media_path === 'string' && n.new_media_path && (
                  <ApercuImagePrivee
                    admin={admin}
                    chemin={n.new_media_path}
                    alt={typeof n.media_caption === 'string' ? n.media_caption : null}
                  />
                )}
              </li>
            ))}
          </ul>
        )}
        {meta}
      </div>
    );
  }

  return (
    <div className={v2.pileSerree}>
      <pre className="m-0 overflow-x-auto rounded bg-muted p-2 text-xs">
        {JSON.stringify(propose, null, 2)}
      </pre>
      {meta}
    </div>
  );
}
