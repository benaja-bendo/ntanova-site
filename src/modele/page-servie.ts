/**
 * Lot C1 de « Mon école », reprise du 05/12 : ce que la page SERVIE d'un site montre aux familles, pour les deux rubriques
 * à circuit (horaires, équipements et services). TypeScript pur.
 *
 * Trois valeurs ne se confondent pas : la valeur servie (la fiche construite, que lisent les familles), la valeur au
 * catalogue (la projection publique, que la prochaine construction reprendra) et la correction acceptée. La fiche construite
 * porte ses valeurs dans deux attributs (`data-horaires-servis`, `data-equipements-servis`) ; « Ma page » lit la fiche à son
 * adresse publique, sur le même site web, et ne dit « Sur votre page » que d'une valeur lue là.
 */
import { listes } from './listes';

export const ATTRIBUT_HORAIRES_SERVIS = 'data-horaires-servis';
export const ATTRIBUT_EQUIPEMENTS_SERVIS = 'data-equipements-servis';
/** Lot C2-a (ticket 288) : le mot de la direction que la fiche montre (encodé ; vide : elle n'en montre pas). */
export const ATTRIBUT_MOT_SERVI = 'data-mot-servi';
/** Lot C2-b : le contact et les dates limites d'inscription servis par la fiche (encodé ; vide : aucun). */
export const ATTRIBUT_CONTACT_SERVI = 'data-contact-servi';
/** Lot 1 éditeur complet : identité, médias et position réellement servis par la fiche construite (JSON encodé). */
export const ATTRIBUT_VITRINE_SERVIE = 'data-vitrine-servie';

export interface VitrineServie {
  nom: string;
  sigle: string | null;
  typeEcole: string;
  fondeeEn: number | null;
  siteWeb: string | null;
  facebookUrl: string | null;
  etiquette: string | null;
  logoId: string | null;
  couvertureId: string | null;
  galerieIds: string[];
  quartier: string | null;
  repere: string | null;
  latitude: number | null;
  longitude: number | null;
}

/** Une date limite d'inscription portée par une fiche servie. */
export interface InscriptionServie {
  anneeScolaire: string;
  limite: string;
}

/** Le contact et les inscriptions servis par la fiche construite. */
export interface ContactServi {
  telephonePublic: string | null;
  numeroEnseigne: string | null;
  confirme: boolean;
  /** Toutes les dates limites enregistrées au catalogue au moment de la construction. */
  inscriptions: InscriptionServie[];
  /**
   * L'échéance effectivement affichée sur la fiche construite (figée à la construction) :
   * - `{ anneeScolaire, limite }` : cette échéance paraît dans le HTML statique servi ;
   * - `null` : aucune échéance ne paraît dans le HTML statique servi ;
   * - `undefined` : ancienne fiche ne transmettant pas cette information (non vérifiée).
   */
  inscriptionAffichee?: InscriptionServie | null;
}

/** Une ligne d'équipement servie : la clé, le nom d'un « autre », l'état. */
export interface LigneServie {
  cle: (typeof listes.equipment_key)[number];
  nom: string | null;
  etat: (typeof listes.equipment_state)[number];
}

export interface ValeursServies {
  horaires: (typeof listes.study_shift)[number][];
  equipements: LigneServie[];
  /** Lot C2-a : le mot de la direction affiché ; nul : la fiche n'en montre pas ; absent : la fiche ne le dit pas
   *  (construction d'avant ce lot). */
  mot?: string | null;
  /** Lot C2-b : le contact et les dates limites servis ; absent : la fiche ne les dit pas (construction d'avant). */
  contact?: ContactServi;
  /** Lot 1 éditeur complet : identité, médias et position servis par la fiche construite. */
  vitrine?: VitrineServie;
}

/** `absente` : l'adresse publique ne sert pas encore de fiche (site publié depuis la dernière construction). */
export type PageServie = ({ etat: 'lue' } & ValeursServies) | { etat: 'absente' };

// Un nom libre dans un attribut : rien qui demande un échappement HTML, rien qui coupe la liste.
const encoder = (n: string) =>
  encodeURIComponent(n).replace(
    /[!'()*~]/g,
    (c) => `%${c.charCodeAt(0).toString(16).toUpperCase()}`,
  );

/** La valeur de `data-horaires-servis` : les horaires du site, séparés par une espace. */
export function encoderHorairesServis(horaires: readonly string[] | null | undefined): string {
  return (horaires ?? []).join(' ');
}

/** La valeur de `data-equipements-servis` : `cle:etat` (et `:nom` pour un « autre »), séparés par une espace. */
export function encoderEquipementsServis(
  equipements:
    readonly { cle: string; etat: string; precision?: string | null }[] | null | undefined,
): string {
  return (equipements ?? [])
    .map((q) =>
      [q.cle, q.etat, q.cle === 'autre' && q.precision ? encoder(q.precision) : null]
        .filter((x) => x !== null)
        .join(':'),
    )
    .join(' ');
}

/** La valeur de `data-mot-servi` : le mot affiché, encodé ; vide quand la fiche n'en montre pas. */
export function encoderMotServi(texte: string | null | undefined): string {
  return texte ? encoder(texte) : '';
}

/**
 * La valeur de `data-contact-servi` : `p=<tel> e=<enseigne> c=<0|1> d=<annee>:<limite>,... [v=<annee>:<limite>|]`
 * (tout encodé sans caractère qui coupe l'attribut ou demande un échappement HTML). `v=` est l'échéance effectivement
 * affichée sur cette fiche statique (vide quand aucune n'est affichée ; absent sur une ancienne construction).
 */
export function encoderContactServi(c: {
  telephonePublic: string | null | undefined;
  numeroEnseigne: string | null | undefined;
  confirme: boolean;
  inscriptions: readonly InscriptionServie[] | null | undefined;
  inscriptionAffichee?: InscriptionServie | null;
}): string {
  const dates = [...(c.inscriptions ?? [])]
    .sort((a, b) => a.anneeScolaire.localeCompare(b.anneeScolaire))
    .map((d) => `${encoder(d.anneeScolaire)}:${encoder(d.limite)}`)
    .join(',');
  const morceaux = [
    `p=${c.telephonePublic ? encoder(c.telephonePublic) : ''}`,
    `e=${c.numeroEnseigne ? encoder(c.numeroEnseigne) : ''}`,
    `c=${c.confirme ? '1' : '0'}`,
    `d=${dates}`,
  ];
  if (c.inscriptionAffichee !== undefined) {
    morceaux.push(
      `v=${
        c.inscriptionAffichee
          ? `${encoder(c.inscriptionAffichee.anneeScolaire)}:${encoder(c.inscriptionAffichee.limite)}`
          : ''
      }`,
    );
  }
  return morceaux.join(' ');
}

// Seule la fiche publique filtre le numéro de repli. Le lecteur doit encore reconnaître les anciennes fiches.
export function encoderContactPublic(c: Parameters<typeof encoderContactServi>[0]) {
  return encoderContactServi({
    ...c,
    numeroEnseigne:
      c.telephonePublic && c.telephonePublic !== c.numeroEnseigne ? null : c.numeroEnseigne,
  });
}

export function encoderVitrineServie(v: VitrineServie): string {
  return encoder(JSON.stringify(v));
}

export function decoderVitrineServie(brut: string): VitrineServie | null {
  try {
    const o = JSON.parse(decodeURIComponent(brut)) as Record<string, unknown>;
    if (typeof o?.nom !== 'string') return null;
    return {
      nom: o.nom,
      sigle: typeof o.sigle === 'string' ? o.sigle : null,
      typeEcole: typeof o.typeEcole === 'string' ? o.typeEcole : 'non_indique',
      fondeeEn: typeof o.fondeeEn === 'number' ? o.fondeeEn : null,
      siteWeb: typeof o.siteWeb === 'string' ? o.siteWeb : null,
      facebookUrl: typeof o.facebookUrl === 'string' ? o.facebookUrl : null,
      etiquette: typeof o.etiquette === 'string' ? o.etiquette : null,
      logoId: typeof o.logoId === 'string' ? o.logoId : null,
      couvertureId: typeof o.couvertureId === 'string' ? o.couvertureId : null,
      galerieIds: Array.isArray(o.galerieIds)
        ? o.galerieIds.filter((x): x is string => typeof x === 'string')
        : [],
      quartier: typeof o.quartier === 'string' ? o.quartier : null,
      repere: typeof o.repere === 'string' ? o.repere : null,
      latitude: typeof o.latitude === 'number' ? o.latitude : null,
      longitude: typeof o.longitude === 'number' ? o.longitude : null,
    };
  } catch {
    return null;
  }
}

// Un attribut vide est écrit sans valeur par Astro (`data-horaires-servis`, sans `=""`) : il vaut la chaîne vide.
const occurrences = (html: string, attribut: string) =>
  [...html.matchAll(new RegExp(`\\s${attribut}(?:="([^"]*)")?(?=[\\s/>])`, 'g'))].map(
    (m) => m[1] ?? '',
  );

const unSeul = (html: string, attribut: string): string | null => {
  const vues = new Set(occurrences(html, attribut));
  if (vues.size !== 1) return null;
  const [v] = vues;
  return v ?? null;
};

/** Valeur brute des horaires, vide comprise. Absence ou contradiction donne null. */
export function lireHorairesServis(html: string): string | null {
  return unSeul(html, ATTRIBUT_HORAIRES_SERVIS);
}

/**
 * Les valeurs que porte une fiche servie ; `null` : rien de sûr (construction d'avant ce lot, deux valeurs différentes,
 * un mot inconnu). Une liste vide se lit : la fiche n'en dit rien.
 */
export function lireValeursServies(html: string): ValeursServies | null {
  const h = lireHorairesServis(html);
  const q = unSeul(html, ATTRIBUT_EQUIPEMENTS_SERVIS);
  if (h === null || q === null) return null;
  const horaires: ValeursServies['horaires'] = [];
  for (const mot of h.split(' ').filter(Boolean)) {
    if (!(listes.study_shift as readonly string[]).includes(mot)) return null;
    horaires.push(mot as ValeursServies['horaires'][number]);
  }
  const equipements: LigneServie[] = [];
  for (const mot of q.split(' ').filter(Boolean)) {
    const [cle, etat, nom, ...reste] = mot.split(':');
    if (
      reste.length ||
      !(listes.equipment_key as readonly string[]).includes(cle ?? '') ||
      !(listes.equipment_state as readonly string[]).includes(etat ?? '')
    )
      return null;
    let nomLu: string | null = null;
    if (nom !== undefined) {
      try {
        nomLu = decodeURIComponent(nom);
      } catch {
        return null;
      }
    }
    equipements.push({
      cle: cle as LigneServie['cle'],
      etat: etat as LigneServie['etat'],
      nom: cle === 'autre' ? nomLu : null,
    });
  }
  const valeurs: ValeursServies = { horaires, equipements };
  if (occurrences(html, ATTRIBUT_MOT_SERVI).length > 0) {
    const m = unSeul(html, ATTRIBUT_MOT_SERVI);
    if (m === null) return null;
    try {
      valeurs.mot = m === '' ? null : decodeURIComponent(m);
    } catch {
      return null;
    }
  }
  if (occurrences(html, ATTRIBUT_CONTACT_SERVI).length > 0) {
    const brut = unSeul(html, ATTRIBUT_CONTACT_SERVI);
    if (brut === null) return null;
    const contact = decoderContactServi(brut);
    if (!contact) return null;
    valeurs.contact = contact;
  }
  if (occurrences(html, ATTRIBUT_VITRINE_SERVIE).length > 0) {
    const brut = unSeul(html, ATTRIBUT_VITRINE_SERVIE);
    if (brut === null) return null;
    const vitrine = decoderVitrineServie(brut);
    if (!vitrine) return null;
    valeurs.vitrine = vitrine;
  }
  return valeurs;
}

function decoderContactServi(brut: string): ContactServi | null {
  const champs = new Map<string, string>();
  for (const morceau of brut.split(' ').filter(Boolean)) {
    const eq = morceau.indexOf('=');
    if (eq === -1) return null;
    champs.set(morceau.slice(0, eq), morceau.slice(eq + 1));
  }
  const p = champs.get('p');
  const e = champs.get('e');
  const c = champs.get('c');
  const d = champs.get('d');
  const v = champs.get('v');
  if (p === undefined || e === undefined || (c !== '0' && c !== '1') || d === undefined)
    return null;
  try {
    const telephonePublic = p === '' ? null : decodeURIComponent(p);
    const numeroEnseigne = e === '' ? null : decodeURIComponent(e);
    const inscriptions: InscriptionServie[] = [];
    for (const item of d.split(',').filter(Boolean)) {
      const [annee, limite, ...reste] = item.split(':');
      if (reste.length || !annee || !limite) return null;
      inscriptions.push({
        anneeScolaire: decodeURIComponent(annee),
        limite: decodeURIComponent(limite),
      });
    }
    let inscriptionAffichee: InscriptionServie | null | undefined;
    if (v !== undefined) {
      if (v === '') {
        inscriptionAffichee = null;
      } else {
        const [annee, limite, ...reste] = v.split(':');
        if (reste.length || !annee || !limite) return null;
        inscriptionAffichee = {
          anneeScolaire: decodeURIComponent(annee),
          limite: decodeURIComponent(limite),
        };
      }
    }
    return {
      telephonePublic,
      numeroEnseigne,
      confirme: c === '1',
      inscriptions,
      ...(inscriptionAffichee !== undefined ? { inscriptionAffichee } : {}),
    };
  } catch {
    return null;
  }
}

/** Le chemin vers lequel renvoie la page courte `/ecoles/<numéro>/` (son `meta refresh`) ; `null` : ce n'en est pas une. */
export function cheminDuRenvoi(html: string): string | null {
  const m = /<meta http-equiv="refresh" content="0; url=(\/ecoles\/[a-z0-9-]+\/)"/.exec(html);
  return m?.[1] ?? null;
}
