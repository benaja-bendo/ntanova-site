import {
  versSqlAdmission,
  versSqlAgrement,
  versSqlEnseignement,
  versSqlFormationsSuperieur,
  versSqlFrais,
  versSqlIdentiteEtablissement,
  versSqlIdentiteSite,
  versSqlNouvelles,
  versSqlPlacesEffectifs,
  type AdmissionSite,
  type AgrementsSite,
  type EnseignementSite,
  type EtatEditeurSite,
  type FormationsSuperieurSite,
  type FraisSite,
  type IdentiteEtablissement,
  type NouvellesSite,
  type PlacesEffectifsSite,
  type PropositionGenerique,
} from '../../modele/editeur-page';
import { libelleLangue, libelleNiveau, libelleTypeEcole } from '../../modele/libelles';
import { EN_COURS, type RubriqueVitrine } from '../../modele/vitrine-ecole';
import type { ChangementARelire } from './RecapitulatifEnvoi';
import type { BrouillonLogo, BrouillonMediasSite } from './RubriqueImages';
import type { BrouillonLocalisation } from './RubriqueLocalisation';

export interface BrouillonsLot1 {
  identiteEtab?: IdentiteEtablissement;
  identiteSite?: { etiquette: string | null };
  logo?: BrouillonLogo;
  mediasSite?: BrouillonMediasSite;
  localisation?: BrouillonLocalisation;
  enseignement?: EnseignementSite;
  placesEffectifs?: PlacesEffectifsSite;
  formationsSuperieur?: FormationsSuperieurSite;
  admission?: AdmissionSite;
  agrement?: AgrementsSite;
  frais?: FraisSite;
  nouvelles?: NouvellesSite;
  /** Identifiants stables par rubrique + lot tant que le contenu ne change pas (idempotence réseau). */
  envoiIds?: Partial<Record<RubriqueVitrine, string>>;
  batchId?: string;
}

export function resumeEnseignement(v: EnseignementSite): string {
  const parts: string[] = [];
  if (v.cycles.length) parts.push(v.cycles.map((c) => libelleNiveau[c]).join(', '));
  if (v.langues.length) parts.push(v.langues.map((l) => libelleLangue[l]).join(', '));
  if (v.series.length) parts.push(`${v.series.length} série${v.series.length > 1 ? 's' : ''}`);
  if (v.programme) parts.push(v.programme);
  return parts.join(' · ') || 'Non renseigné';
}

export function resumePlacesEffectifs(v: PlacesEffectifsSite): string {
  const parts: string[] = [];
  if (v.places.length)
    parts.push(
      `${v.places.length} ligne${v.places.length > 1 ? 's' : ''} de places (${v.afficherPlacesPublic ? 'affichées' : 'masquées'})`,
    );
  else parts.push(v.afficherPlacesPublic ? 'Places activées (0 ligne)' : 'Places non affichées');
  if (v.effectifs.length)
    parts.push(
      `${v.effectifs.length} tranche${v.effectifs.length > 1 ? 's' : ''} d’effectifs (${v.afficherEffectifsPublic ? 'affichées' : 'masquées'})`,
    );
  else
    parts.push(
      v.afficherEffectifsPublic ? 'Effectifs activés (0 ligne)' : 'Effectifs non affichés',
    );
  return parts.join(' · ');
}

export function resumeIdentiteEtab(v: IdentiteEtablissement): string {
  const parts = [v.nom];
  if (v.sigle) parts.push(`(${v.sigle})`);
  parts.push(libelleTypeEcole[v.typeEcole]);
  if (v.fondeeEn) parts.push(`fondée en ${v.fondeeEn}`);
  if (v.siteWeb) parts.push(v.siteWeb);
  if (v.facebookUrl && v.facebookPublic) parts.push(`Facebook public`);
  return parts.join(' · ');
}

export function resumeFormationsSuperieur(v: FormationsSuperieurSite): string {
  if (!v.formations.length) return 'Aucune formation du supérieur';
  const noms = v.formations.slice(0, 3).map((f) => f.titre);
  const reste = v.formations.length - noms.length;
  return `${v.formations.length} formation${v.formations.length > 1 ? 's' : ''} : ${noms.join(', ')}${reste > 0 ? ` (+${reste})` : ''}`;
}

export function resumeAdmission(v: AdmissionSite): string {
  if (!v.campagnes.length) return 'Aucune campagne d’admission';
  const c = v.campagnes[0]!;
  return `Année ${c.anneeScolaire} · ${c.pieces.length} pièce${c.pieces.length > 1 ? 's' : ''} · ${c.etapes.length} étape${c.etapes.length > 1 ? 's' : ''}`;
}

export function resumeAgrement(v: AgrementsSite): string {
  if (!v.agrements.length) return 'Aucune référence renseignée';
  return v.agrements.map((a) => a.reference).join(' · ');
}

export function resumeFrais(v: FraisSite): string {
  if (!v.lignes.length) return 'Aucun frais publié';
  const prem = v.lignes[0]!;
  return `${v.lignes.length} ligne${v.lignes.length > 1 ? 's' : ''} de frais (ex. ${libelleNiveau[prem.cycle]} : ${prem.minimum.toLocaleString('fr-FR')} FCFA)`;
}

export function resumeNouvelles(v: NouvellesSite): string {
  if (!v.nouvelles.length) return 'Aucune nouvelle publiée';
  return `${v.nouvelles.length} nouvelle${v.nouvelles.length > 1 ? 's' : ''} : ${v.nouvelles[0]!.titre}`;
}

export function resumeLocalisation(v: {
  quartier: string | null;
  repere: string | null;
  latitude: number | null;
  longitude: number | null;
  mode?: 'point' | 'texte_seul';
}): string {
  const parts: string[] = [];
  if (v.quartier) parts.push(v.quartier);
  if (v.repere) parts.push(v.repere);
  if (v.mode === 'texte_seul') parts.push('repère en mots (point conservé)');
  else if (v.latitude !== null && v.longitude !== null)
    parts.push(`${v.latitude.toFixed(5)}, ${v.longitude.toFixed(5)}`);
  else parts.push('sans point sur la carte');
  return parts.join(' · ') || 'Non renseignée';
}

export function resumePropositionGenerique(p: PropositionGenerique): string {
  const prop = (p.propose ?? {}) as Record<string, unknown>;
  switch (p.rubrique) {
    case 'identite_etablissement':
      return String(prop.name ?? 'Identité de l’établissement');
    case 'identite_site':
      return prop.label ? `Nom du site : ${String(prop.label)}` : 'Retrait du nom du site';
    case 'logo':
      return prop.action === 'retirer' ? 'Retrait du logo' : 'Nouveau logo commun';
    case 'medias_site': {
      if (prop.urgent_remove_media_id) return 'Retrait urgent d’une photo';
      const parts: string[] = [];
      const cc = prop.cover_change as Record<string, unknown> | null | undefined;
      if (cc?.action === 'remplacer') parts.push('nouvelle couverture');
      else if (cc?.action === 'retirer') parts.push('retrait de la couverture');
      if (Array.isArray(prop.gallery_items))
        parts.push(
          `galerie (${prop.gallery_items.length} photo${prop.gallery_items.length > 1 ? 's' : ''})`,
        );
      return parts.join(' · ') || 'Images du site';
    }
    case 'localisation':
      return prop.mode === 'point'
        ? `Nouvelle entrée (${Number(prop.latitude).toFixed(4)}, ${Number(prop.longitude).toFixed(4)})`
        : 'Adresse et repère en mots';
    case 'enseignement': {
      const cyc = Array.isArray(prop.cycles) ? prop.cycles.length : 0;
      const ser = Array.isArray(prop.series) ? prop.series.length : 0;
      return `${cyc} cycle${cyc > 1 ? 's' : ''}${ser ? ` · ${ser} série${ser > 1 ? 's' : ''}` : ''}`;
    }
    case 'places_effectifs': {
      const pl = Array.isArray(prop.openings) ? prop.openings.length : 0;
      const ef = Array.isArray(prop.class_sizes) ? prop.class_sizes.length : 0;
      return `${pl} annonce${pl > 1 ? 's' : ''} de places · ${ef} effectif${ef > 1 ? 's' : ''}`;
    }
    case 'formations_superieur': {
      const n = Array.isArray(prop.programs) ? prop.programs.length : 0;
      return `${n} formation${n > 1 ? 's' : ''} du supérieur`;
    }
    case 'admission': {
      const n = Array.isArray(prop.admissions) ? prop.admissions.length : 0;
      return n
        ? `Calendrier d’admission (${n} année${n > 1 ? 's' : ''})`
        : 'Retrait de l’admission';
    }
    case 'agrement': {
      const n = Array.isArray(prop.accreditations) ? prop.accreditations.length : 0;
      return n ? `${n} référence${n > 1 ? 's' : ''} d’agrément` : 'Retrait d’agrément';
    }
    case 'frais': {
      const n = Array.isArray(prop.fees) ? prop.fees.length : 0;
      return n ? `${n} ligne${n > 1 ? 's' : ''} de frais (accord daté)` : 'Retrait des frais';
    }
    case 'nouvelles': {
      const n = Array.isArray(prop.posts) ? prop.posts.length : 0;
      return n ? `${n} nouvelle${n > 1 ? 's' : ''}` : 'Retrait des nouvelles';
    }
    default:
      return p.rubrique;
  }
}

export function construireChangementsLot1(
  etat: EtatEditeurSite,
  b: BrouillonsLot1,
  idPour: (r: RubriqueVitrine) => string,
): ChangementARelire[] {
  const liste: ChangementARelire[] = [];
  const nomsSites = etat.sites.map((s) => s.site);
  const porteeCommune =
    etat.sites.length > 1 ? `Commun aux ${etat.sites.length} sites` : 'Établissement';
  const porteeSite = etat.identiteSite.etiquette
    ? `Site : ${etat.identiteSite.etiquette}`
    : 'Ce site uniquement';

  if (b.identiteEtab) {
    liste.push({
      rubrique: 'identite_etablissement',
      resumeAvant: resumeIdentiteEtab(etat.identiteEtablissement),
      resumeApres: resumeIdentiteEtab(b.identiteEtab),
      porteeTexte: porteeCommune,
      sitesAffectes: nomsSites,
      envoiId: idPour('identite_etablissement'),
      base: etat.bases.identite_etablissement,
      propose: versSqlIdentiteEtablissement(b.identiteEtab),
    });
  }

  if (b.identiteSite) {
    liste.push({
      rubrique: 'identite_site',
      resumeAvant: etat.identiteSite.etiquette || 'Aucun nom de site',
      resumeApres: b.identiteSite.etiquette || 'Retiré',
      porteeTexte: porteeSite,
      envoiId: idPour('identite_site'),
      base: etat.bases.identite_site,
      propose: versSqlIdentiteSite(b.identiteSite),
    });
  }

  if (b.logo) {
    liste.push({
      rubrique: 'logo',
      resumeAvant: etat.logo ? 'Logo publié' : 'Aucun logo (initiales)',
      resumeApres:
        b.logo.action === 'retirer'
          ? 'Logo retiré (retour aux initiales)'
          : `Nouveau logo${b.logo.altText ? ` · ${b.logo.altText}` : ''}`,
      porteeTexte: porteeCommune,
      sitesAffectes: nomsSites,
      envoiId: idPour('logo'),
      base: etat.bases.logo,
      propose:
        b.logo.action === 'retirer'
          ? { action: 'retirer' }
          : {
              action: 'remplacer',
              storage_path: b.logo.storagePath,
              thumb_path: b.logo.thumbPath,
              mime: b.logo.mime,
              width: b.logo.largeur,
              height: b.logo.hauteur,
              alt_text: b.logo.altText,
              no_children_confirmed: true,
            },
    });
  }

  if (b.mediasSite && (b.mediasSite.couverture || b.mediasSite.galerie)) {
    const avantParts: string[] = [
      etat.mediasSite.couverture ? 'Couverture publiée' : 'Sans couverture',
      `${etat.mediasSite.galerie.length} photo${etat.mediasSite.galerie.length > 1 ? 's' : ''} en galerie`,
    ];
    const apresParts: string[] = [];
    if (b.mediasSite.couverture) {
      apresParts.push(
        b.mediasSite.couverture.action === 'retirer' ? 'Couverture retirée' : 'Nouvelle couverture',
      );
    }
    if (b.mediasSite.galerie) {
      apresParts.push(
        `Galerie : ${b.mediasSite.galerie.length} photo${b.mediasSite.galerie.length > 1 ? 's' : ''}`,
      );
    }
    liste.push({
      rubrique: 'medias_site',
      resumeAvant: avantParts.join(' · '),
      resumeApres: apresParts.join(' · '),
      porteeTexte: porteeSite,
      envoiId: idPour('medias_site'),
      base: etat.bases.medias_site,
      propose: {
        cover_change: b.mediasSite.couverture
          ? b.mediasSite.couverture.action === 'retirer'
            ? { action: 'retirer' }
            : {
                action: 'remplacer',
                storage_path: b.mediasSite.couverture.storagePath,
                thumb_path: b.mediasSite.couverture.thumbPath,
                mime: b.mediasSite.couverture.mime,
                width: b.mediasSite.couverture.largeur,
                height: b.mediasSite.couverture.hauteur,
                subject: b.mediasSite.couverture.sujet,
                caption: b.mediasSite.couverture.legende,
                alt_text: b.mediasSite.couverture.altText,
                no_children_confirmed: true,
              }
          : null,
        gallery_items: b.mediasSite.galerie
          ? b.mediasSite.galerie.map((g, idx) =>
              g.kind === 'existant'
                ? {
                    kind: 'existant',
                    media_id: g.mediaId,
                    caption: g.legende,
                    alt_text: g.altText,
                    sort_order: idx,
                  }
                : {
                    kind: 'nouveau',
                    storage_path: g.storagePath,
                    thumb_path: g.thumbPath,
                    mime: g.mime,
                    width: g.largeur,
                    height: g.hauteur,
                    subject: g.sujet,
                    caption: g.legende,
                    alt_text: g.altText,
                    sort_order: idx,
                    no_children_confirmed: true,
                  },
            )
          : null,
      },
    });
  }

  if (b.localisation) {
    liste.push({
      rubrique: 'localisation',
      resumeAvant: resumeLocalisation(etat.localisation),
      resumeApres: resumeLocalisation(b.localisation),
      porteeTexte: porteeSite,
      envoiId: idPour('localisation'),
      base: etat.bases.localisation,
      propose: {
        mode: b.localisation.mode,
        division_id: b.localisation.divisionId,
        neighbourhood: b.localisation.quartier,
        landmark: b.localisation.repere,
        directions_note: b.localisation.indications,
        latitude: b.localisation.mode === 'point' ? b.localisation.latitude : null,
        longitude: b.localisation.mode === 'point' ? b.localisation.longitude : null,
        gps_used: b.localisation.gpsUtilise,
      },
    });
  }

  if (b.enseignement && etat.enseignement) {
    liste.push({
      rubrique: 'enseignement',
      resumeAvant: resumeEnseignement(etat.enseignement),
      resumeApres: resumeEnseignement(b.enseignement),
      porteeTexte: porteeSite,
      envoiId: idPour('enseignement'),
      base: etat.bases.enseignement,
      propose: versSqlEnseignement(b.enseignement),
    });
  }

  if (b.placesEffectifs && etat.placesEffectifs) {
    liste.push({
      rubrique: 'places_effectifs',
      resumeAvant: resumePlacesEffectifs(etat.placesEffectifs),
      resumeApres: resumePlacesEffectifs(b.placesEffectifs),
      porteeTexte: porteeSite,
      envoiId: idPour('places_effectifs'),
      base: etat.bases.places_effectifs,
      propose: versSqlPlacesEffectifs(b.placesEffectifs),
    });
  }

  if (b.formationsSuperieur && etat.formationsSuperieur) {
    liste.push({
      rubrique: 'formations_superieur',
      resumeAvant: resumeFormationsSuperieur(etat.formationsSuperieur),
      resumeApres: resumeFormationsSuperieur(b.formationsSuperieur),
      porteeTexte: porteeSite,
      envoiId: idPour('formations_superieur'),
      base: etat.bases.formations_superieur,
      propose: versSqlFormationsSuperieur(b.formationsSuperieur),
    });
  }

  if (b.admission && etat.admission) {
    liste.push({
      rubrique: 'admission',
      resumeAvant: resumeAdmission(etat.admission),
      resumeApres: resumeAdmission(b.admission),
      porteeTexte: porteeSite,
      envoiId: idPour('admission'),
      base: etat.bases.admission,
      propose: versSqlAdmission(b.admission),
    });
  }

  if (b.agrement && etat.agrement) {
    liste.push({
      rubrique: 'agrement',
      resumeAvant: resumeAgrement(etat.agrement),
      resumeApres: resumeAgrement(b.agrement),
      porteeTexte: porteeSite,
      envoiId: idPour('agrement'),
      base: etat.bases.agrement,
      propose: versSqlAgrement(b.agrement),
    });
  }

  if (b.frais && etat.frais) {
    liste.push({
      rubrique: 'frais',
      resumeAvant: resumeFrais(etat.frais),
      resumeApres: resumeFrais(b.frais),
      porteeTexte: porteeSite,
      envoiId: idPour('frais'),
      base: etat.bases.frais,
      propose: versSqlFrais(b.frais),
    });
  }

  if (b.nouvelles && etat.nouvelles) {
    liste.push({
      rubrique: 'nouvelles',
      resumeAvant: resumeNouvelles(etat.nouvelles),
      resumeApres: resumeNouvelles(b.nouvelles),
      porteeTexte: porteeSite,
      envoiId: idPour('nouvelles'),
      base: etat.bases.nouvelles,
      propose: versSqlNouvelles(b.nouvelles),
    });
  }

  return liste;
}

export function propositionOuverteSur(
  propositions: readonly PropositionGenerique[],
  rubrique: RubriqueVitrine,
): PropositionGenerique | null {
  return (
    propositions.find(
      (p) =>
        p.rubrique === rubrique &&
        !p.urgent &&
        (p.statut === 'envoyee' || p.statut === 'precision_demandee'),
    ) ?? null
  );
}

export function dernierePropositionDe(
  propositions: readonly PropositionGenerique[],
  rubrique: RubriqueVitrine,
): PropositionGenerique | null {
  const candidates = propositions.filter((p) => p.rubrique === rubrique);
  return (
    candidates.find((p) => p.statut === 'precision_demandee') ??
    candidates.find((p) => EN_COURS.includes(p.statut)) ??
    candidates[0] ??
    null
  );
}
