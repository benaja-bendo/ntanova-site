/**
 * Le faux serveur de la relecture (lot 2 SaaS, deuxième PR), sur l'état de l'espace école (`ntanova-faux-ecole`) : il
 * rejoue en petit `20261202200000_lot_2_relecture_publication.sql`. Préciser et refuser disent une phrase ; accepter relit
 * la fiche et n'écrit que les horaires, avec une nouvelle révision ; une décision rejouée ne réécrit rien.
 *
 * Le constat ne lit aucune page : la révision « servie » d'un site se règle par
 * `localStorage['ntanova-faux-ecole-servie'] = '{"<site>": "<révision>"}'` (rien : une construction échouée). Le moment de
 * construction de la page servie (lot D) : `localStorage['ntanova-faux-ecole-construite'] = '<ISO>'`, sinon maintenant.
 * L'adresse publique (`origine_publique` de la base) : `localStorage['ntanova-faux-ecole-origine']` ; rien : toute origine.
 *
 * Lot 3 : les équipements (`20261206100000`). Accepter relit la fiche (égale au départ : on écrit ; déjà égale au résultat :
 * rien) et n'écrit que les équipements nommés, déclarés par l'école le jour de l'envoi. Leur révision servie se règle par
 * `localStorage['ntanova-faux-ecole-servie-equipements']`, comme celle des horaires.
 *
 * Lot C2-a : le mot de la direction (`20261207100000`), commun à l'établissement. Accepter relit le mot (égal au départ :
 * on l'écrit, daté du jour de l'envoi ; déjà égal : rien) ; le constat se fait sur une fiche confirmée. Sa révision servie :
 * `localStorage['ntanova-faux-ecole-servie-mot']`.
 */
import { ErreurDecision, ErreurIntrouvable, ErreurReseau } from '../../modele/ports';
import type {
  FileRelecture,
  PortRelectureVitrine,
  PropositionARelire,
} from '../../modele/relecture-vitrine';
import {
  construiteLeServie,
  estRubriqueCommune,
  revisionServie,
  type RubriqueVitrine,
  type StatutProposition,
} from '../../modele/vitrine-ecole';
import { lireValeursServies, type ContactServi } from '../../modele/page-servie';
import { jourDuCongo } from '../../modele/date-declaration';
import {
  contactApres,
  contactDeLaBase,
  contactEncoreServi,
  memeBaseContact,
  repartirInscriptions,
} from '../../modele/contact-propose';
import { apercuApres, lignesEncoreServies, memesLignes } from '../../modele/equipements-proposes';
import {
  depuisSqlAdmission,
  depuisSqlAgrement,
  depuisSqlEnseignement,
  depuisSqlFormationsSuperieur,
  depuisSqlFrais,
  depuisSqlNouvelles,
  depuisSqlPlacesEffectifs,
} from '../../modele/editeur-page';
import { jourDeBrazzaville } from '../../modele/relecture-vitrine';
import {
  baseContactDe,
  baseDe,
  baseGeneriqueDe,
  DIVISIONS_FAUSSES,
  etatEtablissementFaux,
  lireHtmlServi,
  localisationSiteFaux,
  mediasSiteFaux,
  reconstruirePageServie,
  rubriqueDe,
  ecrireEtatEcole,
  lireEtatEcole,
  pagesInitiales,
  type EtatEcoleFaux,
} from './espace-ecole';

export const CLE_SERVIE = 'ntanova-faux-ecole-servie';
export const CLE_SERVIE_EQUIPEMENTS = 'ntanova-faux-ecole-servie-equipements';
export const CLE_SERVIE_MOT = 'ntanova-faux-ecole-servie-mot';
export const CLE_SERVIE_CONTACT = 'ntanova-faux-ecole-servie-contact';
const CLES_SERVIE: Record<RubriqueVitrine, string> = {
  horaires: CLE_SERVIE,
  equipements: CLE_SERVIE_EQUIPEMENTS,
  mot: CLE_SERVIE_MOT,
  contact: CLE_SERVIE_CONTACT,
  identite_etablissement: 'ntanova-faux-ecole-servie-identite-etablissement',
  identite_site: 'ntanova-faux-ecole-servie-identite-site',
  logo: 'ntanova-faux-ecole-servie-logo',
  medias_site: 'ntanova-faux-ecole-servie-medias-site',
  localisation: 'ntanova-faux-ecole-servie-localisation',
  enseignement: 'ntanova-faux-ecole-servie-enseignement',
  places_effectifs: 'ntanova-faux-ecole-servie-places-effectifs',
  formations_superieur: 'ntanova-faux-ecole-servie-formations-superieur',
  admission: 'ntanova-faux-ecole-servie-admission',
  agrement: 'ntanova-faux-ecole-servie-agrement',
  frais: 'ntanova-faux-ecole-servie-frais',
  nouvelles: 'ntanova-faux-ecole-servie-nouvelles',
};

/** La révision au catalogue d'une rubrique, pour un site. */
function revisionDe(e: EtatEcoleFaux, siteId: string, rubrique: RubriqueVitrine): string | null {
  const site = e.sites.find((s) => s.id === siteId);
  if (rubrique === 'mot') {
    return (site && e.mots?.[site.etablissementId]?.revision) ?? null;
  }
  if (rubrique === 'identite_etablissement' || rubrique === 'logo') {
    return (site && e.etablissements?.[site.etablissementId]?.revisions?.[rubrique]) ?? null;
  }
  const page = (e.pages ?? {})[siteId];
  return (
    (rubrique === 'equipements'
      ? page?.revisionEquipements
      : rubrique === 'contact'
        ? page?.revisionContact
        : rubrique === 'horaires'
          ? page?.revision
          : page?.revisionsVitrine?.[rubrique]) ?? null
  );
}

/** L'établissement a encore un site actif : le mot de la proposition peut s'accepter. */
const etablissementActif = (e: EtatEcoleFaux, etablissementId: string) =>
  e.sites.some((s) => s.etablissementId === etablissementId && s.actif);
export const CLE_CONSTRUITE = 'ntanova-faux-ecole-construite';
export const CLE_ORIGINE = 'ntanova-faux-ecole-origine';

const FILES: Record<FileRelecture, StatutProposition[]> = {
  a_traiter: ['envoyee', 'a_reverifier'],
  attente_ecole: ['precision_demandee'],
  a_publier: ['acceptee'],
  closes: ['refusee', 'en_ligne', 'retiree', 'remplacee'],
};

/** La fin du prochain jour ouvré (lundi à vendredi), à Brazzaville (UTC+1, sans heure d'été). */
export function echeanceFausse(acceptee: string): string {
  const local = new Date(Date.parse(acceptee) + 3_600_000);
  const d = new Date(Date.UTC(local.getUTCFullYear(), local.getUTCMonth(), local.getUTCDate() + 1));
  while (d.getUTCDay() === 0 || d.getUTCDay() === 6) d.setUTCDate(d.getUTCDate() + 1);
  d.setUTCDate(d.getUTCDate() + 1);
  return new Date(d.getTime() - 3_600_000).toISOString();
}

const cheminDe = (siteId: string) => `/ecoles/exemple-${siteId.slice(-4)}/`;

async function reseau(): Promise<void> {
  if (!navigator.onLine) throw new ErreurReseau('hors ligne');
  const latence = Number(localStorage.getItem('ntanova-faux-latence') ?? '0');
  if (latence > 0) await new Promise((r) => setTimeout(r, latence));
}

function ligne(
  e: EtatEcoleFaux,
  p: NonNullable<EtatEcoleFaux['propositions']>[number],
): PropositionARelire {
  const site = e.sites.find((s) => s.id === p.siteId);
  const page = (e.pages ?? pagesInitiales())[p.siteId];
  const auteur = e.mandats.find((m) => m.compteId === p.auteur)?.email ?? null;
  const r = rubriqueDe(p);
  const equipements = r === 'equipements';
  const estMot = r === 'mot';
  const estContact = r === 'contact';
  const estNouvelle = !['horaires', 'equipements', 'mot', 'contact'].includes(r);
  const mot = e.mots?.[p.etablissementId];
  const sitesAffectes = estRubriqueCommune(r)
    ? e.sites
        .filter((s) => s.etablissementId === p.etablissementId && s.actif)
        .map((s) => ({
          siteId: s.id,
          site: s.site,
          publie: s.publie !== false,
          confirme: s.confirme === true,
          montreLeMot: s.publie !== false && s.confirme === true,
          cheminPublic: s.publie !== false ? cheminDe(s.id) : null,
        }))
    : null;
  return {
    id: p.id,
    statut: p.statut,
    rubrique: r,
    batchId: p.batchId ?? null,
    urgent: p.urgent === true,
    motifUrgent: p.motifUrgent ?? null,
    etablissementId: p.etablissementId,
    etablissement: site?.etablissement ?? '',
    siteId: p.siteId,
    site: site?.site ?? '',
    siteParti: estRubriqueCommune(r)
      ? !etablissementActif(e, p.etablissementId)
      : !site || !site.actif || site.etablissementId !== p.etablissementId,
    sitePublie: site?.publie ?? true,
    cheminPublic: site ? cheminDe(site.id) : null,
    auteur,
    depart: p.depart,
    propose: p.propose,
    catalogue: equipements || estMot || estContact || estNouvelle ? [] : (page?.horaires ?? []),
    departEquipements: p.departEquipements ?? [],
    changements: p.changements ?? [],
    catalogueEquipements: equipements ? (page?.equipements ?? []) : [],
    departGenerique: p.departGenerique ?? null,
    proposeGenerique: p.proposeGenerique ?? null,
    catalogueGenerique: estNouvelle && site ? baseGeneriqueDe(e, site, r) : null,
    ...(sitesAffectes ? { sitesAffectes } : {}),
    revisionCatalogue: revisionDe(e, p.siteId, r),
    revisionAcceptee: p.revisionAcceptee ?? null,
    envoyeeLe: p.envoyeeLe,
    changeeLe: p.changeeLe,
    motif: p.message,
    accepteeLe: p.accepteeLe ?? null,
    echeance: p.accepteeLe ? echeanceFausse(p.accepteeLe) : null,
    enLigneLe: p.enLigneLe ?? null,
    adresseEnLigne: p.adresseEnLigne ?? null,
    construiteLe: p.construiteLe ?? null,
    version: p.version,
    dialogue: p.dialogue ?? [],
    mot: estMot
      ? {
          depart: p.departMot ?? { texte: null, ditLe: null },
          propose: p.proposeMot ?? null,
          catalogue: { texte: mot?.texte ?? null, ditLe: mot?.ditLe ?? null },
          pages: e.sites
            .filter((s) => s.etablissementId === p.etablissementId && s.actif)
            .map((s) => ({
              siteId: s.id,
              site: s.site,
              cheminPublic: (s.publie ?? true) ? cheminDe(s.id) : null,
              publie: s.publie ?? true,
              confirme: s.confirme === true,
              montreLeMot: (s.publie ?? true) && s.confirme === true,
            })),
        }
      : null,
    contact: estContact
      ? {
          depart: p.departContact ?? { telephonePublic: null, accordLe: null, inscriptions: [] },
          propose: p.proposeContact ?? { telephone: null, inscriptions: [] },
          catalogue: contactDeLaBase(baseContactDe(page)),
          confirme: site?.confirme === true,
          numeroEnseigne: page?.numeroEnseigne ?? null,
        }
      : null,
  };
}

export function creerRelectureVitrineFausse(): PortRelectureVitrine {
  return {
    async propositionsARelire(file) {
      await reseau();
      const e = lireEtatEcole();
      return (e.propositions ?? [])
        .filter((p) => FILES[file].includes(p.statut))
        .sort((a, b) => {
          if (file !== 'closes' && Boolean(a.urgent) !== Boolean(b.urgent))
            return a.urgent ? -1 : 1;
          return file === 'closes'
            ? b.changeeLe.localeCompare(a.changeeLe)
            : a.envoyeeLe.localeCompare(b.envoyeeLe);
        })
        .map((p) => ligne(e, p));
    },

    async deciderProposition(id, version, decision, message) {
      await reseau();
      const vise: StatutProposition =
        decision === 'preciser'
          ? 'precision_demandee'
          : decision === 'refuser'
            ? 'refusee'
            : 'acceptee';
      const texte = message?.trim() ?? '';
      if (decision !== 'accepter' && (texte.length < 3 || texte.length > 500))
        throw new ErreurDecision('Écris la phrase que l’école lira (3 à 500 caractères).');
      let refus: Error | null = null;
      let rendu: { statut: StatutProposition; version: number; rejouee: boolean } | null = null;
      ecrireEtatEcole((e) => {
        e.pages ??= pagesInitiales();
        const p = (e.propositions ?? []).find((x) => x.id === id);
        if (!p) return void (refus = new ErreurIntrouvable('Proposition introuvable.'));
        if (
          p.statut === vise &&
          version === p.version - 1 &&
          (vise === 'acceptee' || texte === p.message)
        )
          return void (rendu = { statut: p.statut, version: p.version, rejouee: true });
        if (!['envoyee', 'precision_demandee', 'a_reverifier'].includes(p.statut))
          return void (refus = new ErreurDecision(
            `Cette proposition est déjà tranchée (« ${p.statut} »).`,
          ));
        if (p.version !== version)
          return void (refus = new ErreurDecision(
            'La proposition a changé depuis ta lecture : relis-la.',
          ));
        if (vise === 'precision_demandee' && p.statut === 'precision_demandee')
          return void (refus = new ErreurDecision(
            'Une question attend déjà la réponse de l’école.',
          ));
        const site = e.sites.find((s) => s.id === p.siteId);
        if (estRubriqueCommune(rubriqueDe(p))) {
          if (vise !== 'refusee' && !etablissementActif(e, p.etablissementId))
            return void (refus = new ErreurDecision(
              'L’établissement de cette proposition n’a plus de site actif.',
            ));
        } else if (
          vise !== 'refusee' &&
          (!site?.actif || site.etablissementId !== p.etablissementId)
        )
          return void (refus = new ErreurDecision(
            'Le site n’appartient plus à l’établissement de cette proposition.',
          ));
        const maintenant = new Date().toISOString();
        if (vise === 'acceptee' && rubriqueDe(p) === 'mot') {
          e.mots ??= {};
          const actuel = e.mots[p.etablissementId];
          const propose = p.proposeMot ?? null;
          if ((actuel?.texte ?? null) !== propose) {
            if ((actuel?.texte ?? null) !== (p.departMot?.texte ?? null))
              return void (refus = new ErreurDecision(
                'Le mot de la direction a changé depuis l’envoi : demande une précision ou refuse.',
              ));
            e.mots[p.etablissementId] = {
              texte: propose,
              ditLe: propose === null ? null : jourDeBrazzaville(p.envoyeeLe),
              source: propose === null ? null : 'ecole',
              revision: crypto.randomUUID(),
            };
          }
          Object.assign(p, {
            statut: 'acceptee',
            message: null,
            accepteeLe: maintenant,
            revisionAcceptee: e.mots[p.etablissementId]?.revision ?? null,
          });
        } else if (vise === 'acceptee' && rubriqueDe(p) === 'contact') {
          const page = e.pages[p.siteId] ?? { horaires: [], source: null, ditLe: null };
          const actuels = contactDeLaBase(baseContactDe(page));
          const depart = p.departContact ?? {
            telephonePublic: null,
            accordLe: null,
            inscriptions: [],
          };
          const propose = p.proposeContact ?? { telephone: null, inscriptions: [] };
          const apres = contactApres(depart, propose, jourDeBrazzaville(p.envoyeeLe));
          if (!memeBaseContact(actuels, apres)) {
            if (!memeBaseContact(actuels, depart))
              return void (refus = new ErreurDecision(
                'Le contact ou les inscriptions de la fiche ont changé depuis l’envoi : demande une précision ou refuse.',
              ));
            e.pages[p.siteId] = {
              ...page,
              telephonePublic: apres.telephonePublic,
              accordLe: apres.accordLe,
              sourceTelephone: propose.telephone
                ? apres.telephonePublic
                  ? 'ecole'
                  : null
                : (page.sourceTelephone ?? null),
              inscriptions: apres.inscriptions,
              revisionContact: crypto.randomUUID(),
            };
          }
          Object.assign(p, {
            statut: 'acceptee',
            message: null,
            accepteeLe: maintenant,
            revisionAcceptee: e.pages[p.siteId]?.revisionContact ?? null,
          });
        } else if (vise === 'acceptee' && rubriqueDe(p) === 'equipements') {
          const page = e.pages[p.siteId] ?? { horaires: [], source: null, ditLe: null };
          const actuels = page.equipements ?? [];
          const depart = p.departEquipements ?? [];
          const apres = apercuApres(depart, p.changements ?? [], jourDeBrazzaville(p.envoyeeLe));
          if (!memesLignes(actuels, apres)) {
            if (!memesLignes(actuels, depart))
              return void (refus = new ErreurDecision(
                'Les équipements de la fiche ont changé depuis l’envoi : demande une précision ou refuse.',
              ));
            e.pages[p.siteId] = {
              ...page,
              equipements: apres,
              revisionEquipements: crypto.randomUUID(),
            };
          }
          Object.assign(p, {
            statut: 'acceptee',
            message: null,
            accepteeLe: maintenant,
            revisionAcceptee: e.pages[p.siteId]?.revisionEquipements ?? null,
          });
        } else if (
          vise === 'acceptee' &&
          [
            'identite_etablissement',
            'identite_site',
            'logo',
            'medias_site',
            'localisation',
          ].includes(rubriqueDe(p))
        ) {
          const r = rubriqueDe(p);
          const rev = crypto.randomUUID();
          const prop = (p.proposeGenerique ?? {}) as Record<string, unknown>;
          if (r === 'identite_etablissement' && site) {
            e.etablissements ??= {};
            const etab = etatEtablissementFaux(e, site);
            const nom = String(prop.name ?? etab.identite.nom);
            e.etablissements[p.etablissementId] = {
              ...etab,
              identite: {
                nom,
                sigle: (prop.acronym as string | null) ?? null,
                typeEcole: (prop.kind as typeof etab.identite.typeEcole) ?? etab.identite.typeEcole,
                fondeeEn: typeof prop.founded_year === 'number' ? prop.founded_year : null,
                siteWeb: (prop.website_url as string | null) ?? null,
                facebookUrl: (prop.facebook_url as string | null) ?? null,
                facebookPublic: prop.facebook_public === true,
              },
              revisions: { ...(etab.revisions ?? {}), identite_etablissement: rev },
            };
            for (const s of e.sites) {
              if (s.etablissementId === p.etablissementId) {
                s.etablissement = nom;
                const pub = e.pagesPubliees?.[s.id];
                if (pub) {
                  pub.nom = nom;
                  pub.sigle = (prop.acronym as string | null) ?? null;
                  pub.siteWeb = (prop.website_url as string | null) ?? null;
                  pub.facebookUrl =
                    prop.facebook_public === true
                      ? ((prop.facebook_url as string | null) ?? null)
                      : null;
                }
              }
            }
          } else if (r === 'identite_site' && site) {
            const label = (prop.label as string | null) ?? '';
            site.site = label;
            const pub = e.pagesPubliees?.[site.id];
            if (pub) pub.etiquette = label || null;
            const page = e.pages[site.id] ?? { horaires: [], source: null, ditLe: null };
            e.pages[site.id] = {
              ...page,
              revisionsVitrine: { ...(page.revisionsVitrine ?? {}), identite_site: rev },
            };
          } else if (r === 'logo' && site) {
            e.etablissements ??= {};
            const etab = etatEtablissementFaux(e, site);
            const nouveauLogo =
              prop.action === 'retirer'
                ? {
                    mediaId: null,
                    storagePath: null,
                    thumbPath: null,
                    altText: null,
                    estPublic: false,
                  }
                : {
                    mediaId: crypto.randomUUID(),
                    storagePath: String(prop.storage_path ?? ''),
                    thumbPath: (prop.thumb_path as string | null) ?? null,
                    altText: (prop.alt_text as string | null) ?? null,
                    estPublic: true,
                  };
            e.etablissements[p.etablissementId] = {
              ...etab,
              logo: nouveauLogo,
              revisions: { ...(etab.revisions ?? {}), logo: rev },
            };
          } else if (r === 'medias_site' && site) {
            const page = e.pages[site.id] ?? { horaires: [], source: null, ditLe: null };
            const actuel = mediasSiteFaux(e, site);
            let couverture = actuel.couverture;
            let galerie = [...actuel.galerie];
            if (typeof prop.urgent_remove_media_id === 'string') {
              if (couverture?.mediaId === prop.urgent_remove_media_id) couverture = null;
              galerie = galerie.filter((g) => g.mediaId !== prop.urgent_remove_media_id);
            } else {
              const cc = prop.cover_change as Record<string, unknown> | null | undefined;
              if (cc?.action === 'retirer') couverture = null;
              else if (cc?.action === 'remplacer') {
                couverture = {
                  mediaId: crypto.randomUUID(),
                  storagePath: String(cc.storage_path ?? ''),
                  thumbPath: (cc.thumb_path as string | null) ?? null,
                  sujet: (cc.subject as NonNullable<typeof couverture>['sujet']) ?? 'batiment',
                  legende: (cc.caption as string | null) ?? null,
                  altText: (cc.alt_text as string | null) ?? null,
                  source: 'ecole',
                  ordre: 0,
                  estPublic: true,
                };
              }
              if (Array.isArray(prop.gallery_items)) {
                galerie = prop.gallery_items.map((raw, idx) => {
                  const it = raw as Record<string, unknown>;
                  if (it.kind === 'existant') {
                    const ex = actuel.galerie.find((g) => g.mediaId === it.media_id);
                    return {
                      mediaId: String(it.media_id),
                      storagePath: ex?.storagePath ?? '',
                      thumbPath: ex?.thumbPath ?? null,
                      sujet: ex?.sujet ?? 'cour',
                      legende: (it.caption as string | null) ?? null,
                      altText: (it.alt_text as string | null) ?? null,
                      source: ex?.source ?? 'ecole',
                      ordre: idx,
                      estPublic: true,
                    };
                  }
                  return {
                    mediaId: crypto.randomUUID(),
                    storagePath: String(it.storage_path ?? ''),
                    thumbPath: (it.thumb_path as string | null) ?? null,
                    sujet: (it.subject as (typeof galerie)[number]['sujet']) ?? 'cour',
                    legende: (it.caption as string | null) ?? null,
                    altText: (it.alt_text as string | null) ?? null,
                    source: 'ecole',
                    ordre: idx,
                    estPublic: true,
                  };
                });
              }
            }
            e.pages[site.id] = {
              ...page,
              mediasSite: { couverture, galerie },
              revisionsVitrine: { ...(page.revisionsVitrine ?? {}), medias_site: rev },
            };
          } else if (r === 'localisation' && site) {
            const page = e.pages[site.id] ?? { horaires: [], source: null, ditLe: null };
            const actuel = localisationSiteFaux(e, site);
            const divId = (prop.division_id as string | null) ?? actuel.divisionId;
            const div = DIVISIONS_FAUSSES.find((d) => d.id === divId);
            const nouveau = {
              divisionId: divId,
              divisionNom: div ? div.nom : actuel.divisionNom,
              quartier: (prop.neighbourhood as string | null) ?? null,
              repere: (prop.landmark as string | null) ?? null,
              latitude:
                prop.mode === 'point' && typeof prop.latitude === 'number'
                  ? prop.latitude
                  : actuel.latitude,
              longitude:
                prop.mode === 'point' && typeof prop.longitude === 'number'
                  ? prop.longitude
                  : actuel.longitude,
              sourcePosition: prop.mode === 'point' ? 'ecole' : actuel.sourcePosition,
            };
            e.pages[site.id] = {
              ...page,
              localisation: nouveau,
              revisionsVitrine: { ...(page.revisionsVitrine ?? {}), localisation: rev },
            };
            const pub = e.pagesPubliees?.[site.id];
            if (pub) {
              pub.quartier = nouveau.quartier;
              pub.repere = nouveau.repere;
              pub.latitude = nouveau.latitude;
              pub.longitude = nouveau.longitude;
            }
          } else if (r === 'enseignement' && site) {
            const page = e.pages[site.id] ?? { horaires: [], source: null, ditLe: null };
            const ens = depuisSqlEnseignement(prop);
            e.pages[site.id] = {
              ...page,
              enseignement: ens,
              revisionsVitrine: { ...(page.revisionsVitrine ?? {}), enseignement: rev },
            };
            const pub = e.pagesPubliees?.[site.id];
            if (pub) {
              pub.niveaux = ens.cycles;
              pub.programme = ens.programme;
              pub.langues = ens.langues;
              pub.formations = [
                ...pub.formations.filter((f) => f.cycle === 'superieur'),
                ...ens.series.map((s) => ({
                  cycle: s.cycle,
                  titre: s.titre,
                  domaine: null,
                  serie: s.serieBac,
                  diplome: s.diplome,
                  rythmes: s.rythmes,
                })),
              ];
            }
          } else if (r === 'places_effectifs' && site) {
            const page = e.pages[site.id] ?? { horaires: [], source: null, ditLe: null };
            const pe = depuisSqlPlacesEffectifs(prop);
            const jour = jourDeBrazzaville(p.envoyeeLe);
            e.pages[site.id] = {
              ...page,
              placesEffectifs: pe,
              revisionsVitrine: { ...(page.revisionsVitrine ?? {}), places_effectifs: rev },
            };
            const pub = e.pagesPubliees?.[site.id];
            if (pub) {
              pub.placesPubliques = pe.afficherPlacesPublic
                ? pe.places.map((pl, idx) => ({
                    id: `pl-${idx}`,
                    cycle: pl.cycle,
                    classe: pl.classe,
                    etat: pl.etat,
                    precision: pl.precision,
                    ditLe: jour,
                    expireLe: jour,
                  }))
                : [];
              pub.effectifsPublics = pe.afficherEffectifsPublic
                ? pe.effectifs.map((ef, idx) => ({
                    id: `ef-${idx}`,
                    cycle: ef.cycle,
                    classe: ef.classe,
                    tranche: ef.tranche,
                    precision: ef.precision,
                    ditLe: jour,
                  }))
                : [];
            }
          } else if (r === 'formations_superieur' && site) {
            const page = e.pages[site.id] ?? { horaires: [], source: null, ditLe: null };
            const sup = depuisSqlFormationsSuperieur(prop);
            const avecIds = {
              formations: sup.formations.map((f) => ({
                ...f,
                id: f.id ?? crypto.randomUUID(),
              })),
            };
            e.pages[site.id] = {
              ...page,
              formationsSuperieur: avecIds,
              revisionsVitrine: { ...(page.revisionsVitrine ?? {}), formations_superieur: rev },
            };
            const pub = e.pagesPubliees?.[site.id];
            if (pub) {
              pub.formations = [
                ...pub.formations.filter((f) => f.cycle !== 'superieur'),
                ...avecIds.formations.map((f) => ({
                  id: f.id!,
                  cycle: 'superieur' as const,
                  titre: f.titre,
                  domaine: f.domaineSlug ? { slug: f.domaineSlug, nom: f.domaineSlug } : null,
                  serie: null,
                  diplome: f.diplome,
                  rythmes: f.rythmes,
                  dureeAnnees: f.dureeAnnees,
                  niveauDemande: f.niveauEntree,
                  selection: f.selection,
                  fraisDossier: f.fraisDossierConfirme ? f.fraisDossierXaf : null,
                  delivrePar: f.delivrePar,
                  detailsDitsLe: jourDeBrazzaville(p.envoyeeLe),
                })),
              ];
            }
          } else if (r === 'admission' && site) {
            const page = e.pages[site.id] ?? { horaires: [], source: null, ditLe: null };
            const adm = depuisSqlAdmission(prop);
            e.pages[site.id] = {
              ...page,
              admission: adm,
              revisionsVitrine: { ...(page.revisionsVitrine ?? {}), admission: rev },
            };
            const pub = e.pagesPubliees?.[site.id];
            const prem = adm.campagnes[0];
            if (pub) {
              pub.admission = prem
                ? {
                    anneeScolaire: prem.anneeScolaire,
                    pieces: prem.pieces,
                    ouDeposer: prem.ouDeposer,
                    surPlaceSeulement: prem.surPlaceSeulement,
                    declareeLe: jourDeBrazzaville(p.envoyeeLe),
                    etapes: prem.etapes,
                  }
                : null;
            }
          } else if (r === 'agrement' && site) {
            const page = e.pages[site.id] ?? { horaires: [], source: null, ditLe: null };
            const agr = depuisSqlAgrement(prop);
            e.pages[site.id] = {
              ...page,
              agrement: agr,
              revisionsVitrine: { ...(page.revisionsVitrine ?? {}), agrement: rev },
            };
            const pub = e.pagesPubliees?.[site.id];
            const etabAgr = agr.agrements.find((a) => a.formationId === null);
            if (pub) {
              pub.agrement = etabAgr
                ? {
                    genre: etabAgr.genre,
                    precision: etabAgr.precisionGenre,
                    reference: etabAgr.reference,
                    delivreLe: etabAgr.delivreLe,
                    sourceTexte: etabAgr.autorite,
                    sourceLien: etabAgr.lienOfficiel,
                    preuve: etabAgr.cheminPreuve ? 'photo' : 'dit_ecole',
                  }
                : null;
            }
          } else if (r === 'frais' && site) {
            const page = e.pages[site.id] ?? { horaires: [], source: null, ditLe: null };
            const fr = depuisSqlFrais(prop);
            const consent = prop.consent === true;
            const jour = jourDeBrazzaville(p.envoyeeLe);
            e.pages[site.id] = {
              ...page,
              frais: {
                consentement: consent,
                lignes: fr.lignes.map((l) => ({ ...l, confirme: consent })),
              },
              revisionsVitrine: { ...(page.revisionsVitrine ?? {}), frais: rev },
            };
            const pub = e.pagesPubliees?.[site.id];
            if (pub) {
              pub.frais = consent
                ? fr.lignes.map((l, idx) => ({
                    id: `f-${idx}`,
                    cycle: l.cycle,
                    classe: l.classe,
                    formationId: l.formationId,
                    anneeScolaire: l.anneeScolaire,
                    minimum: l.minimum,
                    maximum: l.maximum,
                    periode: l.periode,
                    precisionPeriode: l.precisionPeriode,
                    moisFactures: l.moisFactures,
                    inscription: l.inscription,
                    reinscription: l.reinscription,
                    cantine: l.cantine,
                    periodeCantine: l.periodeCantine,
                    note: l.note,
                    declaresLe: jour,
                    confirmeLe: jour,
                  }))
                : [];
            }
          } else if (r === 'nouvelles' && site) {
            const page = e.pages[site.id] ?? { horaires: [], source: null, ditLe: null };
            const nv = depuisSqlNouvelles(prop);
            const avecIds = {
              nouvelles: nv.nouvelles.map((n) => ({ ...n, id: n.id ?? crypto.randomUUID() })),
            };
            e.pages[site.id] = {
              ...page,
              nouvelles: avecIds,
              revisionsVitrine: { ...(page.revisionsVitrine ?? {}), nouvelles: rev },
            };
            const pub = e.pagesPubliees?.[site.id];
            if (pub) {
              pub.nouvelles = avecIds.nouvelles.map((n) => ({
                id: n.id!,
                genre: n.genre,
                titre: n.titre,
                texte: n.texte,
                publieeLe: n.publieeLe,
                fournieParLEcole: true,
                media: null,
              }));
            }
          }
          Object.assign(p, {
            statut: 'acceptee',
            message: null,
            accepteeLe: maintenant,
            revisionAcceptee: rev,
          });
        } else if (vise === 'acceptee') {
          const page = e.pages[p.siteId] ?? { horaires: [], source: null, ditLe: null };
          const actuels = baseDe(page).shifts.join();
          if (actuels !== [...p.propose].sort().join()) {
            if (actuels !== [...p.depart].sort().join())
              return void (refus = new ErreurDecision(
                'Les horaires de la fiche ont changé depuis l’envoi : demande une précision ou refuse.',
              ));
            e.pages[p.siteId] = {
              ...page,
              horaires: [...p.propose],
              source: 'ecole',
              ditLe: p.envoyeeLe.slice(0, 10),
              revision: crypto.randomUUID(),
            };
          }
          Object.assign(p, {
            statut: 'acceptee',
            message: null,
            accepteeLe: maintenant,
            revisionAcceptee: e.pages[p.siteId]?.revision ?? null,
          });
        } else {
          p.dialogue = [
            ...(p.dialogue ?? []),
            {
              id: crypto.randomUUID(),
              le: maintenant,
              auteur: 'ntanova',
              genre: vise === 'refusee' ? 'refus' : 'precision',
              texte,
            },
          ];
          Object.assign(p, { statut: vise, message: texte });
        }
        Object.assign(p, { changeeLe: maintenant, version: p.version + 1 });
        rendu = { statut: p.statut, version: p.version, rejouee: false };
      });
      if (refus) throw refus;
      if (!rendu) throw new Error('Réponse vide');
      return rendu;
    },

    async constaterMiseEnLigne(siteId, adresse, rubrique: RubriqueVitrine = 'horaires') {
      await reseau();
      // Comme `record_public_revision` : la seule adresse qui fait foi est celle de la production (l'essai est refusé).
      const origine = localStorage.getItem(CLE_ORIGINE);
      if (!adresse.endsWith(cheminDe(siteId)) || (origine && !adresse.startsWith(`${origine}/`)))
        throw new ErreurDecision(
          `Le constat se lit à l’adresse publique de la fiche (${origine ?? ''}${cheminDe(siteId)}).`,
        );
      const site = lireEtatEcole().sites.find((s) => s.id === siteId);
      if (site && site.publie === false) throw new ErreurDecision('Ce site n’est plus publié.');
      if (rubrique === 'mot' && site?.confirme !== true)
        throw new ErreurDecision(
          'Cette fiche n’est pas confirmée par la direction : le mot n’y paraît pas.',
        );
      const html = lireHtmlServi(siteId);
      const construiteLe =
        html !== null
          ? construiteLeServie(html)
          : (localStorage.getItem(CLE_CONSTRUITE) ?? new Date().toISOString());
      const servies = JSON.parse(localStorage.getItem(CLES_SERVIE[rubrique]) ?? '{}') as Record<
        string,
        string
      >;
      const vue = html !== null ? revisionServie(html, rubrique) : (servies[siteId] ?? null);
      const resultats: { propositionId: string; statut: StatutProposition }[] = [];
      let servieAJour = false;
      let contactServi: ContactServi | null | undefined =
        html !== null && rubrique === 'contact'
          ? (lireValeursServies(html)?.contact ?? null)
          : undefined;
      ecrireEtatEcole((e) => {
        const page = (e.pages ?? {})[siteId];
        const site = e.sites.find((s) => s.id === siteId);
        const actuelle = revisionDe(e, siteId, rubrique);
        servieAJour = !!vue && vue === actuelle;
        if (html === null && rubrique === 'contact' && servieAJour && page) {
          const inscriptions = (page.inscriptions ?? []).map((d) => ({
            anneeScolaire: d.anneeScolaire,
            limite: d.limite,
          }));
          const affichee = repartirInscriptions(inscriptions, jourDuCongo()).visible;
          contactServi = {
            telephonePublic: page.telephonePublic ?? null,
            numeroEnseigne: page.telephonePublic ? null : (page.numeroEnseigne ?? null),
            confirme: site?.confirme === true,
            inscriptions,
            inscriptionAffichee: affichee
              ? { anneeScolaire: affichee.anneeScolaire, limite: affichee.limite }
              : null,
          };
        }
        const etablissementId = site?.etablissementId;
        for (const p of (e.propositions ?? []).filter(
          (x) =>
            (rubrique === 'mot' ? x.etablissementId === etablissementId : x.siteId === siteId) &&
            x.statut === 'acceptee' &&
            rubriqueDe(x) === rubrique,
        )) {
          const maintenant = new Date().toISOString();
          if (vue && vue === p.revisionAcceptee) {
            Object.assign(p, {
              statut: 'en_ligne',
              enLigneLe: maintenant,
              adresseEnLigne: adresse,
              construiteLe: vue ? construiteLe : null,
            });
          } else if (
            vue &&
            vue === actuelle &&
            p.revisionAcceptee !== actuelle &&
            rubriqueDe(p) === 'equipements' &&
            lignesEncoreServies(
              page?.equipements ?? [],
              p.changements ?? [],
              jourDeBrazzaville(p.envoyeeLe),
            )
          ) {
            // Comme la base : un autre équipement a changé depuis, les lignes de la correction sont sur la page.
            Object.assign(p, {
              statut: 'en_ligne',
              enLigneLe: maintenant,
              adresseEnLigne: adresse,
              construiteLe,
            });
          } else if (
            vue &&
            vue === actuelle &&
            p.revisionAcceptee !== actuelle &&
            rubriqueDe(p) === 'mot' &&
            (e.mots?.[p.etablissementId]?.texte ?? null) === (p.proposeMot ?? null) &&
            (p.proposeMot === null ||
              e.mots?.[p.etablissementId]?.ditLe === jourDeBrazzaville(p.envoyeeLe))
          ) {
            // Comme la base : une révision plus récente garde le même texte, daté du jour de l'envoi.
            Object.assign(p, {
              statut: 'en_ligne',
              enLigneLe: maintenant,
              adresseEnLigne: adresse,
              construiteLe,
            });
          } else if (
            vue &&
            vue === actuelle &&
            p.revisionAcceptee !== actuelle &&
            rubriqueDe(p) === 'contact' &&
            contactEncoreServi(
              contactDeLaBase(baseContactDe(page)),
              p.proposeContact ?? { telephone: null, inscriptions: [] },
              jourDeBrazzaville(p.envoyeeLe),
            )
          ) {
            Object.assign(p, {
              statut: 'en_ligne',
              enLigneLe: maintenant,
              adresseEnLigne: adresse,
              construiteLe,
            });
          } else if (vue && vue === actuelle && p.revisionAcceptee !== actuelle) {
            Object.assign(p, {
              statut: 'remplacee',
              message: 'Une révision plus récente du catalogue est en ligne à sa place.',
            });
          }
          if (p.statut !== 'acceptee')
            Object.assign(p, { changeeLe: maintenant, version: p.version + 1 });
          resultats.push({ propositionId: p.id, statut: p.statut });
        }
      });
      // La page servie porte la révision du catalogue : elle a été reconstruite, « Ma page » la relira (lot C1).
      if (html === null && servieAJour) reconstruirePageServie(siteId);
      return {
        revisionVue: vue,
        construiteLe: html !== null ? construiteLe : vue ? construiteLe : null,
        resultats,
        ...(contactServi !== undefined ? { contactServi } : {}),
      };
    },

    async urlMediaProposition(chemin) {
      await reseau();
      const e = lireEtatEcole();
      return e.fichiersPrives?.[chemin] ?? null;
    },

    async nettoyerMediasRetires() {
      await reseau();
      return 0;
    },
  };
}
