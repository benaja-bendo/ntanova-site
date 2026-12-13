// Lot C1 de « Mon école » : l'aperçu de « Ma page » d'après la version publiée. Ce qui est protégé ici : aucun bloc ne
// dit « Publié » ce que les familles ne voient pas (mot de la direction d'une fiche non confirmée, admission passée), rien
// n'est inventé quand rien n'est publié, la porte vers Contact ne porte que des codes fermés et le numéro public, et une
// rubrique à circuit ne dit « Sur votre page » qu'après le constat, en gardant l'ancienne valeur tant qu'une correction
// acceptée attend sa mise en ligne (reprise du 05/12).
// La lecture elle-même (projection publique, droits d'un visiteur) : `outils/recette/` sur une pile éphémère.
import { describe, expect, it } from 'vitest';
import {
  admissionOuverte,
  blocDeCircuit,
  ligneDuSite,
  PAGE_ILLISIBLE,
  PAGE_PAS_CONSTRUITE,
  blocsDeLApercu,
  initialesDeLEcole,
  lienDemandeDeChangement,
  ORDRE_DES_RUBRIQUES,
  MOT_PAS_SUR_CETTE_PAGE,
  blocsDesCircuits,
  communDuMot,
} from '../../src/modele/apercu-page';
import type { PropositionContact } from '../../src/modele/contact-propose';
import type { PropositionMot, SiteDuMot } from '../../src/modele/mot-propose';
import {
  ATTRIBUT_CONTACT_SERVI,
  ATTRIBUT_EQUIPEMENTS_SERVIS,
  ATTRIBUT_HORAIRES_SERVIS,
  ATTRIBUT_MOT_SERVI,
  cheminDuRenvoi,
  encoderContactPublic,
  encoderContactServi,
  encoderEquipementsServis,
  encoderHorairesServis,
  encoderMotServi,
  lireValeursServies,
} from '../../src/modele/page-servie';
import type { EntreeCircuit } from '../../src/modele/apercu-page';
import type { EcolePubliee } from '../../src/modele/ports';

const AUJOURDHUI = '2026-12-05';
const ctx = { aujourdhui: AUJOURDHUI, plusieursSites: false };

const ecole = (e: Partial<EcolePubliee> = {}): EcolePubliee => ({
  id: 's',
  institutionId: 'i',
  divisionId: 'd',
  slug: 'ecole',
  numero: '731406',
  nom: '[Exemple] École',
  etiquette: null,
  arrondissement: 'plateau',
  adresse: ['congo', 'brazzaville', 'plateau'],
  divisionNoms: ['Congo', 'Brazzaville', 'Plateau'],
  quartier: null,
  typeEcole: 'privee',
  niveaux: ['primaire'],
  programme: null,
  formations: [],
  repere: null,
  numeroEnseigne: null,
  latitude: null,
  longitude: null,
  etat: 'relevee',
  verifieeLe: null,
  releveeLe: null,
  situeeLe: null,
  misAJourLe: '2026-12-01T00:00:00Z',
  ...e,
});

const blocDe = (e: EcolePubliee | null, rubrique: string, c = ctx) =>
  blocsDeLApercu(e, c).find((b) => b.rubrique === rubrique);

describe('les blocs de l’aperçu', () => {
  it('suivent l’ordre des planches, sans les rubriques à circuit, ni l’admission hors du supérieur', () => {
    expect(blocsDeLApercu(ecole(), ctx).map((b) => b.rubrique)).toEqual(
      ORDRE_DES_RUBRIQUES.filter(
        (r) => !['mot', 'horaires', 'equipements', 'contact', 'admission'].includes(r),
      ),
    );
    expect(admissionOuverte(ecole({ niveaux: ['superieur'] }))).toBe(true);
    expect(blocDe(ecole({ niveaux: ['superieur'] }), 'admission')?.etat).toBe('absent');
  });

  it('un seul site : rien n’est dit « commun »', () => {
    expect(blocsDeLApercu(ecole(), ctx).some((b) => b.commun)).toBe(false);
  });

  it('rien de publié : chaque bloc le dit, sans contenu', () => {
    const blocs = blocsDeLApercu(null, { ...ctx, plusieursSites: true });
    expect(blocs.every((b) => b.etat === 'sans_page' && b.lignes.length === 0)).toBe(true);
    expect(blocs.filter((b) => b.commun).map((b) => b.rubrique)).toEqual(['identite', 'photos']);
  });

  it('les frais : les lignes de l’école ; au supérieur, ceux des formations se disent sans être recopiés', () => {
    const ligne = {
      id: 'f',
      cycle: 'primaire' as const,
      minimum: 15_000,
      maximum: 15_000,
      periode: 'mois' as const,
      precisionPeriode: null,
      inscription: 10_000,
      anneeScolaire: '2026-2027',
      declaresLe: '2026-11-01',
      note: null,
      confirmeLe: '2026-11-01',
    };
    const frais = blocDe(ecole({ frais: [ligne] }), 'frais')!;
    expect(frais.etat).toBe('publie');
    expect(frais.lignes.map((l) => l.libelle)).toEqual(['Primaire', 'Inscription']);
    const superieur = blocDe(
      ecole({
        niveaux: ['superieur'],
        frais: [{ ...ligne, cycle: 'superieur', formationId: 'p' }],
      }),
      'frais',
    )!;
    expect(superieur).toMatchObject({ etat: 'publie', lignes: [] });
    expect(superieur.phrase).toMatch(/1 formation/);
    expect(blocDe(ecole(), 'frais')?.etat).toBe('absent');
  });

  it('une admission ou une date d’inscription passée ne paraît plus', () => {
    const admission = {
      anneeScolaire: '2025-2026',
      pieces: [],
      ouDeposer: null,
      surPlaceSeulement: false,
      declareeLe: '2025-05-01',
      etapes: [{ etape: 'rentree' as const, debut: '2025-10-01', fin: null }],
    };
    expect(blocDe(ecole({ niveaux: ['superieur'], admission }), 'admission')?.etat).toBe('masque');
    const passee = {
      id: 'd',
      anneeScolaire: '2025-2026',
      limite: '2025-09-01',
      declareeLe: '2025-05-01',
    };
    const circuitContact = blocsDesCircuits({
      publiee: ecole({ inscriptions: [passee] }),
      propositions: [],
      propositionsEquipements: [],
      propositionsMot: [],
      propositionsContact: [],
      saisies: [],
      servie: {
        etat: 'lue',
        horaires: [],
        equipements: [],
        contact: {
          telephonePublic: null,
          numeroEnseigne: null,
          confirme: false,
          inscriptions: [],
          inscriptionAffichee: null,
        },
      },
      aujourdhui: AUJOURDHUI,
    }).contact;
    expect(circuitContact.pastille).toBe('Absent');
  });
});

describe('« Demander un changement à NTanova »', () => {
  it('ouvre Contact avec le motif et le numéro public, rien d’autre', () => {
    const lien = new URL(lienDemandeDeChangement('frais', '731406'), 'https://ntanova.com');
    expect(lien.pathname).toBe('/contact/fiche/731406/');
    expect([...lien.searchParams.keys()].sort()).toEqual(['depuis', 'motif', 'sujet']);
    expect(lien.searchParams.get('motif')).toBe('frais');
  });

  it('sans fiche, « Mettre à jour cette fiche » n’a pas de sens : le sujet seul ; un numéro douteux est tu', () => {
    expect(lienDemandeDeChangement('maj', null)).toBe('/contact/?sujet=ecole&depuis=direct');
    expect(lienDemandeDeChangement('photos', 'abc')).toBe(
      '/contact/?sujet=ecole&motif=photos&depuis=direct',
    );
  });
});

describe('les rubriques à circuit (horaires, équipements)', () => {
  // A : la page servie ; C : le catalogue au début de la saisie (enregistré par NTanova, pas reconstruit) ; B : la
  // correction de l'école.
  const entree = (
    projection: string | null,
    servie: string | null | 'absente' | 'indisponible' | 'lecture',
  ): Omit<EntreeCircuit, 'suivie'> => ({
    publiee: { texte: projection },
    servie:
      servie === 'absente' || servie === 'indisponible' || servie === 'lecture'
        ? servie
        : { texte: servie },
    sansPage: false,
    saisie: false,
  });
  const suivie = (
    statut: 'envoyee' | 'precision_demandee' | 'acceptee' | 'en_ligne' | 'refusee',
    proposeePubliee = false,
  ) => ({ statut, depart: 'C', propose: 'B', proposeePubliee });

  it('A servie, C au catalogue, B acceptée : A pour les familles, B en attente, jamais C pris pour la page', () => {
    const b = blocDeCircuit({ ...entree('B', 'A'), suivie: suivie('acceptee', true) });
    expect(b.pastille).toBe('Acceptée, en attente de mise en ligne');
    expect(b.famille).toEqual({ legende: 'Sur votre page', texte: 'A' });
    expect(b.correction).toEqual({
      legende: 'Acceptée par NTanova, attend sa mise en ligne',
      texte: 'B',
    });
    expect(b.enregistre).toBeNull();
    expect(JSON.stringify(b)).not.toContain('"C"');
    expect(b.commande).toBe('voir');
  });

  it('acceptée, page servie illisible : on le dit, B reste en attente, le départ n’est pas présenté comme la page', () => {
    const b = blocDeCircuit({ ...entree('B', 'indisponible'), suivie: suivie('acceptee', true) });
    expect(b).toMatchObject({
      pastille: 'Acceptée, en attente de mise en ligne',
      famille: null,
      enregistre: null,
      correction: { texte: 'B' },
      avertissement: PAGE_ILLISIBLE,
      commande: 'voir',
    });
  });

  it('acceptée et déjà lue sur la page servie : « Sur votre page » avec B', () => {
    expect(blocDeCircuit({ ...entree('B', 'B'), suivie: suivie('acceptee', true) })).toMatchObject({
      pastille: 'Sur votre page',
      famille: { legende: 'Sur votre page', texte: 'B' },
      correction: null,
    });
  });

  it('proposée sur C pendant que A est servie : A, C enregistré à part, B chez NTanova ; une question attend l’école', () => {
    const b = blocDeCircuit({ ...entree('C', 'A'), suivie: suivie('envoyee') });
    expect(b).toMatchObject({
      pastille: 'Correction proposée',
      famille: { legende: 'Sur votre page', texte: 'A' },
      enregistre: {
        legende: 'Enregistré par NTanova, à la prochaine mise à jour du site',
        texte: 'C',
      },
      correction: { texte: 'B' },
    });
    expect(
      blocDeCircuit({ ...entree('C', 'A'), suivie: suivie('precision_demandee') }),
    ).toMatchObject({ pastille: 'À vous de répondre', ton: 'attention' });
  });

  it('sans correction : « Sur votre page » si la page servie porte le catalogue, sinon la mise à jour à venir', () => {
    expect(blocDeCircuit({ ...entree('A', 'A'), suivie: null })).toMatchObject({
      pastille: 'Sur votre page',
      famille: { texte: 'A' },
      enregistre: null,
    });
    expect(blocDeCircuit({ ...entree('C', 'A'), suivie: null })).toMatchObject({
      pastille: 'Mise à jour du site à venir',
      famille: { texte: 'A' },
      enregistre: { texte: 'C' },
    });
    // En ligne, puis remplacée par NTanova et reconstruite : la page servie fait foi.
    expect(blocDeCircuit({ ...entree('C', 'C'), suivie: suivie('en_ligne') })).toMatchObject({
      pastille: 'Sur votre page',
      famille: { texte: 'C' },
    });
  });

  it('page servie illisible : « Publié » d’après le catalogue, dit comme tel, et l’avertissement ; un constat de NTanova reste', () => {
    expect(blocDeCircuit({ ...entree('A', 'indisponible'), suivie: null })).toMatchObject({
      pastille: 'Publié',
      famille: null,
      enregistre: { legende: 'Version publiée', texte: 'A' },
      avertissement: PAGE_ILLISIBLE,
    });
    expect(
      blocDeCircuit({ ...entree('B', 'indisponible'), suivie: suivie('en_ligne', true) }),
    ).toMatchObject({
      pastille: 'Dernier constat de mise en ligne',
      famille: { legende: 'Constaté sur votre page par NTanova', texte: 'B' },
      avertissement: PAGE_ILLISIBLE,
    });
    expect(
      blocDeCircuit({ ...entree('B', 'absente'), suivie: suivie('en_ligne', true) }),
    ).toMatchObject({
      pastille: 'Pas encore sur votre page',
      famille: null,
      avertissement: PAGE_PAS_CONSTRUITE,
    });
    expect(blocDeCircuit({ ...entree('A', 'lecture'), suivie: null }).avertissement).toBeNull();
  });

  it('vide, page pas encore construite, sans page, aperçu illisible, saisie commencée : chacun le dit, la commande reste', () => {
    expect(blocDeCircuit({ ...entree(null, null), suivie: null })).toMatchObject({
      pastille: 'Absent',
      famille: null,
      vide: 'Votre page en ligne n’en dit rien.',
    });
    expect(blocDeCircuit({ ...entree('A', 'absente'), suivie: null })).toMatchObject({
      pastille: 'Pas encore sur votre page',
      avertissement: PAGE_PAS_CONSTRUITE,
    });
    expect(
      blocDeCircuit({
        publiee: null,
        servie: 'lecture',
        sansPage: true,
        saisie: false,
        suivie: null,
      }),
    ).toMatchObject({ pastille: 'Pas encore sur votre page', avertissement: null });
    expect(
      blocDeCircuit({
        publiee: null,
        servie: 'indisponible',
        sansPage: false,
        saisie: false,
        suivie: null,
      }),
    ).toMatchObject({ pastille: 'Aperçu indisponible', commande: 'modifier' });
    expect(blocDeCircuit({ ...entree('A', 'A'), saisie: true, suivie: null }).commande).toBe(
      'reprendre',
    );
  });

  it('la ligne du site : le lieu tombe s’il répète le nom du site', () => {
    expect(ligneDuSite('Plateau', 'Plateau')).toBe('Site Plateau');
    expect(ligneDuSite('Poto-Poto', 'Poto-poto')).toBe('Site Poto-Poto');
    expect(ligneDuSite('Centre', 'Moungali')).toBe('Site Centre · Moungali');
    expect(ligneDuSite('Centre', null)).toBe('Site Centre');
  });

  it('la ligne du site : jamais « Site Site » ; un site sans libellé dit son lieu, sinon « Site sans nom »', () => {
    expect(ligneDuSite('Site Lycée', 'Moungali')).toBe('Site Lycée · Moungali');
    expect(ligneDuSite('Site Plateau', 'Plateau')).toBe('Site Plateau');
    expect(ligneDuSite('annexe', null)).toBe('Site annexe');
    expect(ligneDuSite('', 'Moungali')).toBe('Moungali');
    expect(ligneDuSite('', null)).toBe('Site sans nom');
  });

  it('les initiales : le sigle, sinon les premiers mots du nom, sans « [Exemple] » ni petits mots', () => {
    expect(initialesDeLEcole('[Exemple] Groupe scolaire Les Acacias', 'gsa')).toBe('GSA');
    expect(initialesDeLEcole('[Exemple] Groupe scolaire Les Acacias', null)).toBe('GSA');
    expect(initialesDeLEcole('École de la Paix', '')).toBe('ÉP');
  });
});

describe('les valeurs de la page servie', () => {
  it('se relisent telles que la fiche les écrit, nom libre compris', () => {
    const html = `<article ${ATTRIBUT_HORAIRES_SERVIS}="${encoderHorairesServis(['soir', 'matin'])}" ${ATTRIBUT_EQUIPEMENTS_SERVIS}="${encoderEquipementsServis(
      [
        { cle: 'eau', etat: 'present', precision: 'Forage' },
        { cle: 'autre', etat: 'present', precision: "Salle d'arts (peinture) & musique" },
        { cle: 'cantine', etat: 'absent' },
      ],
    )}">`;
    expect(lireValeursServies(html)).toEqual({
      horaires: ['soir', 'matin'],
      equipements: [
        { cle: 'eau', etat: 'present', nom: null },
        { cle: 'autre', etat: 'present', nom: "Salle d'arts (peinture) & musique" },
        { cle: 'cantine', etat: 'absent', nom: null },
      ],
    });
    expect(html).not.toMatch(/[&'()]/);
  });

  it('rien de sûr : construction d’avant, deux valeurs, un mot inconnu ; une liste vide se lit', () => {
    expect(lireValeursServies('<article data-revision-horaires="x">')).toBeNull();
    expect(
      lireValeursServies(
        `<a ${ATTRIBUT_HORAIRES_SERVIS}="matin" ${ATTRIBUT_EQUIPEMENTS_SERVIS}=""><b ${ATTRIBUT_HORAIRES_SERVIS}="soir">`,
      ),
    ).toBeNull();
    expect(
      lireValeursServies(
        `<a ${ATTRIBUT_HORAIRES_SERVIS}="nuit" ${ATTRIBUT_EQUIPEMENTS_SERVIS}="">`,
      ),
    ).toBeNull();
    expect(
      lireValeursServies(`<a ${ATTRIBUT_HORAIRES_SERVIS}="" ${ATTRIBUT_EQUIPEMENTS_SERVIS}="">`),
    ).toEqual({ horaires: [], equipements: [] });
  });

  it('un attribut vide se lit, même écrit sans valeur, comme Astro le construit', () => {
    // La fiche construite écrit `data-horaires-servis` sans `=""` quand la valeur est vide : une fiche sans horaires ni
    // équipements doit se lire (listes vides), pas passer pour illisible.
    const construite = `<article class="cadre page fiche" ${ATTRIBUT_HORAIRES_SERVIS} ${ATTRIBUT_EQUIPEMENTS_SERVIS}="eau:present" ${ATTRIBUT_MOT_SERVI} data-astro-cid-x>`;
    expect(lireValeursServies(construite)).toEqual({
      horaires: [],
      equipements: [{ cle: 'eau', etat: 'present', nom: null }],
      mot: null,
    });
    expect(lireValeursServies(`<article ${ATTRIBUT_HORAIRES_SERVIS}>`)).toBeNull();
  });

  it('lot C2-a : le mot affiché se relit tel quel ; vide, la fiche n’en montre pas ; absent, elle ne le dit pas', () => {
    const vide = `${ATTRIBUT_HORAIRES_SERVIS}="" ${ATTRIBUT_EQUIPEMENTS_SERVIS}=""`;
    const mot = 'Bienvenue « chez nous » : l’école (depuis 1998) & ses 3 sites 😊\nÀ bientôt.';
    const html = `<article ${vide} ${ATTRIBUT_MOT_SERVI}="${encoderMotServi(mot)}">`;
    expect(lireValeursServies(html)?.mot).toBe(mot);
    expect(html).not.toMatch(/[&'()«»\n]/);
    expect(
      lireValeursServies(`<a ${vide} ${ATTRIBUT_MOT_SERVI}="${encoderMotServi(null)}">`)?.mot,
    ).toBeNull();
    expect(lireValeursServies(`<a ${vide}>`)).not.toHaveProperty('mot');
    expect(
      lireValeursServies(`<a ${vide} ${ATTRIBUT_MOT_SERVI}="a"><b ${ATTRIBUT_MOT_SERVI}="b">`),
    ).toBeNull();
  });

  it('la fiche publique ne sérialise jamais un deuxième numéro masqué', () => {
    const contact = {
      telephonePublic: '123',
      numeroEnseigne: '456',
      confirme: true,
      inscriptions: [],
    };
    expect(encoderContactPublic(contact)).toBe(
      encoderContactServi({ ...contact, numeroEnseigne: null }),
    );
    for (const telephonePublic of [null, '456']) {
      const visible = { ...contact, telephonePublic };
      expect(encoderContactPublic(visible)).toBe(encoderContactServi(visible));
    }
  });

  it('lot C2-b : le contact servi (téléphone, enseigne, dates d’inscription, échéance affichée) se relit tel quel', () => {
    const vide = `${ATTRIBUT_HORAIRES_SERVIS}="" ${ATTRIBUT_EQUIPEMENTS_SERVIS}=""`;
    const contact = {
      telephonePublic: '242066001122',
      numeroEnseigne: '242055001122',
      confirme: true,
      inscriptions: [
        { anneeScolaire: '2026-2027', limite: '2026-12-30' },
        { anneeScolaire: '2027-2028', limite: '2027-09-30' },
      ],
      inscriptionAffichee: { anneeScolaire: '2026-2027', limite: '2026-12-30' },
    };
    const html = `<article ${vide} ${ATTRIBUT_CONTACT_SERVI}="${encoderContactServi(contact)}">`;
    expect(lireValeursServies(html)?.contact).toEqual(contact);
    expect(html).not.toMatch(/[&'()«»\n]/);

    // Aucune échéance affichée (explicitement vide : `v=`) -> `inscriptionAffichee: null`.
    const htmlSansDate = `<article ${vide} ${ATTRIBUT_CONTACT_SERVI}="${encoderContactServi({
      ...contact,
      inscriptionAffichee: null,
    })}">`;
    expect(lireValeursServies(htmlSansDate)?.contact?.inscriptionAffichee).toBeNull();

    // Ancienne fiche sans champ `v=` -> `inscriptionAffichee` absent (`undefined`), non vérifié.
    const htmlAncienne = `<article ${vide} ${ATTRIBUT_CONTACT_SERVI}="${encoderContactServi({
      telephonePublic: contact.telephonePublic,
      numeroEnseigne: contact.numeroEnseigne,
      confirme: contact.confirme,
      inscriptions: contact.inscriptions,
    })}">`;
    const luAncien = lireValeursServies(htmlAncienne)?.contact;
    expect(luAncien).toBeDefined();
    expect(luAncien).not.toHaveProperty('inscriptionAffichee');

    // Champ `v=` mal formé -> refusé.
    expect(
      lireValeursServies(`<article ${vide} ${ATTRIBUT_CONTACT_SERVI}="p= e= c=1 d= v=invalide">`),
    ).toBeNull();
    expect(lireValeursServies(`<a ${vide}>`)).not.toHaveProperty('contact');
    expect(
      lireValeursServies(
        `<a ${vide} ${ATTRIBUT_CONTACT_SERVI}="a"><b ${ATTRIBUT_CONTACT_SERVI}="b">`,
      ),
    ).toBeNull();
  });

  it('la page courte renvoie vers la fiche ; rien d’autre n’est suivi', () => {
    expect(
      cheminDuRenvoi('<meta http-equiv="refresh" content="0; url=/ecoles/ecole-158427/">'),
    ).toBe('/ecoles/ecole-158427/');
    expect(
      cheminDuRenvoi('<meta http-equiv="refresh" content="0; url=https://autre.test/">'),
    ).toBeNull();
  });
});

// Lot C2-a (ticket 288) : le mot de la direction, rubrique à circuit commune à l'établissement. Protégé : il ne paraît pas
// « Publié » sur une page non confirmée ; une page construite avant le lot ne passe pas pour une page sans mot ; accepté,
// l'ancien texte servi reste ce que lisent les familles jusqu'à la reconstruction ; la phrase « commun » dit où il paraît.
describe('le mot de la direction, rubrique à circuit', () => {
  const MOT = { texte: 'Bienvenue.', ditLe: '2026-11-20' };
  const confirmee = ecole({ motDirection: MOT, etat: 'verifiee', verifieeLe: '2026-11-21' });
  const servie = (mot: string | null | undefined) => ({
    etat: 'lue' as const,
    adresse: 'https://ntanova.com/ecoles/731406/',
    horaires: [],
    equipements: [],
    revisions: {},
    construiteLe: null,
    ...(mot !== undefined && { mot }),
  });
  const mot = (publiee: EcolePubliee, s: unknown, propositionsMot: PropositionMot[] = []) =>
    blocsDesCircuits({
      publiee,
      propositions: [],
      propositionsEquipements: [],
      propositionsMot,
      saisies: [],
      servie: s as Parameters<typeof blocsDesCircuits>[0]['servie'],
    }).mot;
  const proposition = (statut: PropositionMot['statut']): PropositionMot => ({
    id: 'p',
    statut,
    depart: MOT,
    propose: 'Un nouveau mot.',
    envoyeeLe: '2026-12-01T10:00:00Z',
    changeeLe: '2026-12-01T10:00:00Z',
    message: null,
    mienne: true,
    version: 1,
    accepteeLe: null,
    enLigneLe: null,
    dialogue: [],
  });

  it('page non confirmée : le mot publié pour l’établissement n’y paraît pas, et le bloc le dit', () => {
    const b = mot(ecole({ motDirection: MOT }), servie(null));
    expect(b.pastille).toBe('Absent');
    expect(b.enregistre).toBeNull();
    expect(b.avertissement).toBe(MOT_PAS_SUR_CETTE_PAGE);
  });

  it('page confirmée : le mot lu sur la page servie est « Sur votre page »', () => {
    const b = mot(confirmee, servie('Bienvenue.'));
    expect(b.pastille).toBe('Sur votre page');
    expect(b.famille?.texte).toBe('Bienvenue.');
  });

  it('une page construite avant le lot (sans `data-mot-servi`) ne passe pas pour une page sans mot', () => {
    const b = mot(confirmee, servie(undefined));
    expect(b.vide).toBeNull();
    expect(b.avertissement).toMatch(/ne se lit pas/);
  });

  it('proposé, puis accepté : l’ancien texte servi reste, la correction attend la reconstruction', () => {
    expect(mot(confirmee, servie('Bienvenue.'), [proposition('envoyee')]).pastille).toBe(
      'Correction proposée',
    );
    const acceptee = mot(confirmee, servie('Bienvenue.'), [proposition('acceptee')]);
    expect(acceptee.pastille).toBe('Acceptée, en attente de mise en ligne');
    expect(acceptee.famille?.texte).toBe('Bienvenue.');
    expect(acceptee.correction?.texte).toBe('Un nouveau mot.');
    // Reconstruite : la page sert le nouveau texte.
    expect(mot(confirmee, servie('Un nouveau mot.'), [proposition('acceptee')]).pastille).toBe(
      'Sur votre page',
    );
  });

  it('« commun » : rien pour un seul site ; sinon combien de pages le montrent', () => {
    const site = (montreLeMot: boolean): SiteDuMot => ({
      siteId: String(Math.random()),
      site: 'S',
      numeroPublic: null,
      publie: true,
      confirme: montreLeMot,
      montreLeMot,
    });
    expect(communDuMot([site(true)])).toBeNull();
    expect(communDuMot([site(true), site(false)])).toMatch(/\(2 sites\).*1 page sur 2/);
    expect(communDuMot([site(false), site(false)])).toMatch(/aucune page/);
  });
});

describe('contact et inscriptions, rubrique à circuit', () => {
  const A = '242066001111';
  const B = '242066002222';
  const servie = (
    contact:
      | {
          telephonePublic: string | null;
          numeroEnseigne: string | null;
          confirme: boolean;
          inscriptions: { anneeScolaire: string; limite: string }[];
          inscriptionAffichee?: { anneeScolaire: string; limite: string } | null;
        }
      | undefined,
  ) => ({
    etat: 'lue' as const,
    horaires: [],
    equipements: [],
    ...(contact !== undefined && { contact }),
  });

  const prop = (statut: PropositionContact['statut']): PropositionContact => ({
    id: 'pc',
    statut,
    depart: { telephonePublic: A, accordLe: '2026-11-01', inscriptions: [] },
    propose: { telephone: { telephone: B, accord: true }, inscriptions: [] },
    envoyeeLe: '2026-12-01T10:00:00Z',
    changeeLe: '2026-12-01T10:00:00Z',
    message: null,
    mienne: true,
    version: 1,
    accepteeLe: statut === 'acceptee' || statut === 'en_ligne' ? '2026-12-02T10:00:00Z' : null,
    enLigneLe: statut === 'en_ligne' ? '2026-12-03T10:00:00Z' : null,
    dialogue: [],
  });

  it('distingue A servi, B accepté en attente, puis B servi après reconstruction', () => {
    const publieeAvecB = ecole({
      contactPublic: { numero: B, accordLe: '2026-12-01' },
      etat: 'verifiee',
      verifieeLe: '2026-11-01',
    });
    const avant = blocsDesCircuits({
      publiee: publieeAvecB,
      propositions: [],
      propositionsEquipements: [],
      propositionsMot: [],
      propositionsContact: [prop('acceptee')],
      saisies: [],
      servie: servie({
        telephonePublic: A,
        numeroEnseigne: null,
        confirme: true,
        inscriptions: [],
        inscriptionAffichee: null,
      }),
      aujourdhui: AUJOURDHUI,
    }).contact;
    expect(avant.pastille).toBe('Acceptée, en attente de mise en ligne');
    expect(avant.famille?.texte).toContain('06 600 11 11');
    expect(avant.correction?.texte).toContain('06 600 22 22');

    const apres = blocsDesCircuits({
      publiee: publieeAvecB,
      propositions: [],
      propositionsEquipements: [],
      propositionsMot: [],
      propositionsContact: [prop('acceptee')],
      saisies: [],
      servie: servie({
        telephonePublic: B,
        numeroEnseigne: null,
        confirme: true,
        inscriptions: [],
        inscriptionAffichee: null,
      }),
      aujourdhui: AUJOURDHUI,
    }).contact;
    expect(apres.pastille).toBe('Sur votre page');
    expect(apres.famille?.texte).toContain('06 600 22 22');
    expect(apres.correction).toBeNull();
  });

  it('page servie illisible : garde le suivi accessible et indique que la publication reste à confirmer', () => {
    const b = blocsDesCircuits({
      publiee: ecole({ contactPublic: { numero: B, accordLe: '2026-12-01' } }),
      propositions: [],
      propositionsEquipements: [],
      propositionsMot: [],
      propositionsContact: [prop('acceptee')],
      saisies: [],
      servie: 'indisponible',
      aujourdhui: AUJOURDHUI,
    }).contact;
    expect(b.pastille).toBe('Acceptée, en attente de mise en ligne');
    expect(b.avertissement).toBe(PAGE_ILLISIBLE);
    expect(b.correction?.texte).toContain('06 600 22 22');
  });

  it('page construite avant le lot (sans `data-contact-servi`) : ne passe pas pour absente', () => {
    const b = blocsDesCircuits({
      publiee: ecole({ contactPublic: { numero: A, accordLe: '2026-11-01' } }),
      propositions: [],
      propositionsEquipements: [],
      propositionsMot: [],
      propositionsContact: [],
      saisies: [],
      servie: servie(undefined),
      aujourdhui: AUJOURDHUI,
    }).contact;
    expect(b.vide).toBeNull();
    expect(b.avertissement).toMatch(/ne se lit pas/);
  });

  it('même HTML statique quand l’horloge avance du 29 au 31 décembre : « Sur votre page » garde le 30 décembre jusqu’à la reconstruction', () => {
    const vide = `${ATTRIBUT_HORAIRES_SERVIS}="" ${ATTRIBUT_EQUIPEMENTS_SERVIS}=""`;
    const deuxDates = [
      { id: 'd1', anneeScolaire: '2026-2027', limite: '2026-12-30', declareeLe: '2026-11-10' },
      { id: 'd2', anneeScolaire: '2027-2028', limite: '2027-09-30', declareeLe: '2026-12-01' },
    ];
    const publiee = ecole({
      contactPublic: { numero: B, accordLe: '2026-12-01' },
      etat: 'verifiee',
      verifieeLe: '2026-11-01',
      inscriptions: deuxDates,
    });
    const html29Dec = `<article ${vide} ${ATTRIBUT_CONTACT_SERVI}="${encoderContactServi({
      telephonePublic: B,
      numeroEnseigne: null,
      confirme: true,
      inscriptions: deuxDates,
      inscriptionAffichee: { anneeScolaire: '2026-2027', limite: '2026-12-30' },
    })}">`;
    const servie29Dec = { etat: 'lue' as const, ...lireValeursServies(html29Dec)! };

    // Le 29 décembre : la page servie correspond au catalogue.
    const le29 = blocsDesCircuits({
      publiee,
      propositions: [],
      propositionsEquipements: [],
      propositionsMot: [],
      propositionsContact: [],
      saisies: [],
      servie: servie29Dec,
      aujourdhui: '2026-12-29',
    }).contact;
    expect(le29.pastille).toBe('Sur votre page');
    expect(le29.famille?.texte).toContain('30 décembre 2026');
    expect(le29.famille?.texte).toContain('Autre date enregistrée (non affichée) : 2027-2028');
    expect(le29.enregistre).toBeNull();

    // Le 31 décembre avec EXACTEMENT le même HTML : « Sur votre page » garde le 30 décembre,
    // tandis que la prochaine mise à jour annonce le 30 septembre.
    const le31AvantRebuild = blocsDesCircuits({
      publiee,
      propositions: [],
      propositionsEquipements: [],
      propositionsMot: [],
      propositionsContact: [],
      saisies: [],
      servie: { etat: 'lue' as const, ...lireValeursServies(html29Dec)! },
      aujourdhui: '2026-12-31',
    }).contact;
    expect(le31AvantRebuild.pastille).toBe('Mise à jour du site à venir');
    expect(le31AvantRebuild.famille?.texte).toBe(le29.famille?.texte);
    expect(le31AvantRebuild.famille?.texte).toContain('30 décembre 2026');
    expect(le31AvantRebuild.enregistre?.texte).toContain('30 septembre 2027');
    expect(le31AvantRebuild.enregistre?.texte).not.toContain('30 décembre 2026');

    // Après vraie reconstruction le 31 décembre : la fiche transmet `v=2027-2028:2027-09-30`.
    const html31Dec = `<article ${vide} ${ATTRIBUT_CONTACT_SERVI}="${encoderContactServi({
      telephonePublic: B,
      numeroEnseigne: null,
      confirme: true,
      inscriptions: deuxDates,
      inscriptionAffichee: { anneeScolaire: '2027-2028', limite: '2027-09-30' },
    })}">`;
    const le31ApresRebuild = blocsDesCircuits({
      publiee,
      propositions: [],
      propositionsEquipements: [],
      propositionsMot: [],
      propositionsContact: [],
      saisies: [],
      servie: { etat: 'lue' as const, ...lireValeursServies(html31Dec)! },
      aujourdhui: '2026-12-31',
    }).contact;
    expect(le31ApresRebuild.pastille).toBe('Sur votre page');
    expect(le31ApresRebuild.famille?.texte).toContain('30 septembre 2027');
    expect(le31ApresRebuild.famille?.texte).not.toContain('30 décembre 2026');
    expect(le31ApresRebuild.enregistre).toBeNull();
  });

  it('ancienne fiche sans champ `v=` : signale que l’échéance affichée n’a pas pu être vérifiée sans deviner', () => {
    const vide = `${ATTRIBUT_HORAIRES_SERVIS}="" ${ATTRIBUT_EQUIPEMENTS_SERVIS}=""`;
    const deuxDates = [
      { id: 'd1', anneeScolaire: '2026-2027', limite: '2026-12-30', declareeLe: '2026-11-10' },
      { id: 'd2', anneeScolaire: '2027-2028', limite: '2027-09-30', declareeLe: '2026-12-01' },
    ];
    const htmlAncienne = `<article ${vide} ${ATTRIBUT_CONTACT_SERVI}="${encoderContactServi({
      telephonePublic: B,
      numeroEnseigne: null,
      confirme: true,
      inscriptions: deuxDates,
    })}">`;
    const b = blocsDesCircuits({
      publiee: ecole({
        contactPublic: { numero: B, accordLe: '2026-12-01' },
        etat: 'verifiee',
        verifieeLe: '2026-11-01',
        inscriptions: deuxDates,
      }),
      propositions: [],
      propositionsEquipements: [],
      propositionsMot: [],
      propositionsContact: [],
      saisies: [],
      servie: { etat: 'lue' as const, ...lireValeursServies(htmlAncienne)! },
      aujourdhui: '2026-12-31',
    }).contact;
    expect(b.avertissement).toMatch(/n’a pas pu être vérifiée/);
    expect(b.famille?.texte).toBe('+242 06 600 22 22 (Appel et WhatsApp)');
    expect(b.famille?.texte).not.toContain('30 septembre 2027');

    // Sans téléphone non plus : ne dit jamais « Votre page en ligne n’en dit rien ».
    const htmlAncienneSansTel = `<article ${vide} ${ATTRIBUT_CONTACT_SERVI}="${encoderContactServi({
      telephonePublic: null,
      numeroEnseigne: null,
      confirme: false,
      inscriptions: deuxDates,
    })}">`;
    const sansTel = blocsDesCircuits({
      publiee: ecole({ inscriptions: deuxDates }),
      propositions: [],
      propositionsEquipements: [],
      propositionsMot: [],
      propositionsContact: [],
      saisies: [],
      servie: { etat: 'lue' as const, ...lireValeursServies(htmlAncienneSansTel)! },
      aujourdhui: '2026-12-31',
    }).contact;
    expect(sansTel.vide).toBeNull();
    expect(sansTel.avertissement).toMatch(/n’a pas pu être vérifiée/);
  });

  it('supérieur : dépôt des dossiers (Admission) et date limite d’inscription (Contact) coexistent en accord avec la fiche servie', () => {
    const vide = `${ATTRIBUT_HORAIRES_SERVIS}="" ${ATTRIBUT_EQUIPEMENTS_SERVIS}=""`;
    const superieur = ecole({
      niveaux: ['superieur'],
      contactPublic: { numero: B, accordLe: '2026-12-01' },
      etat: 'verifiee',
      verifieeLe: '2026-11-01',
      admission: {
        anneeScolaire: '2026-2027',
        pieces: ['Relevé de notes du bac'],
        ouDeposer: 'Au secrétariat',
        surPlaceSeulement: true,
        declareeLe: '2026-11-01',
        etapes: [{ etape: 'dossiers', debut: '2026-12-01', fin: '2026-12-28' }],
      },
      inscriptions: [
        { id: 'd1', anneeScolaire: '2026-2027', limite: '2026-12-30', declareeLe: '2026-11-10' },
        { id: 'd2', anneeScolaire: '2027-2028', limite: '2027-09-30', declareeLe: '2026-12-01' },
      ],
    });
    const adm = blocsDeLApercu(superieur, { aujourdhui: '2026-12-15', plusieursSites: false }).find(
      (b) => b.rubrique === 'admission',
    )!;
    expect(adm.etat).toBe('publie');
    expect(adm.lignes).toContainEqual({
      libelle: 'Dépôt des dossiers',
      valeur: 'jusqu’au 28 décembre 2026',
    });

    const html = `<article ${vide} ${ATTRIBUT_CONTACT_SERVI}="${encoderContactServi({
      telephonePublic: B,
      numeroEnseigne: null,
      confirme: true,
      inscriptions: superieur.inscriptions,
      inscriptionAffichee: { anneeScolaire: '2026-2027', limite: '2026-12-30' },
    })}">`;
    const contact = blocsDesCircuits({
      publiee: superieur,
      propositions: [],
      propositionsEquipements: [],
      propositionsMot: [],
      propositionsContact: [],
      saisies: [],
      servie: { etat: 'lue' as const, ...lireValeursServies(html)! },
      aujourdhui: '2026-12-15',
    }).contact;
    expect(contact.pastille).toBe('Sur votre page');
    expect(contact.famille?.texte).toContain(
      'Affichée : inscriptions 2026-2027 jusqu’au 30 décembre 2026',
    );
  });
});
