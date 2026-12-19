import type { PortRelais } from '@/api/contrats';
import { ErreurRejet, ErreurReseau } from '@/domain/erreurs';
import type { EcoleACompleter, MaPaie, Reponse } from '@/domain/types';
import { ecrire, ID_RELAIS, lireEtat, reseau, sansSecteur } from './etat';

const LOT = { id: '00000000-0000-4000-8000-0000000000e1', nom: 'Tié-Tié' };
/** Un carré autour de Tié-Tié. */
const CONTOUR = [
  [
    [
      [11.85, -4.83],
      [11.95, -4.83],
      [11.95, -4.75],
      [11.85, -4.75],
      [11.85, -4.83],
    ],
  ],
];

const MISSION: EcoleACompleter = {
  id: '40000000-0000-4000-8000-000000000001',
  nom: '[École à situer]',
  etiquette: null,
  quartier: 'Tié-Tié',
  typeEcole: 'privee',
  niveaux: ['primaire'],
  programme: null,
  repere: null,
  numeroEnseigne: null,
  note: 'Situer l’école et relever son enseigne.',
  genre: 'locate',
  position: null,
  etatVerification: 'relevee',
  photos: [],
  contactConfirme: false,
  missionId: 'm-40000000-0000-4000-8000-000000000001',
  tache: 'Situer l’école',
  raison: 'Elle est connue sans position.',
  avantLe: null,
  paieXaf: 1000,
  confieeLe: '2026-11-20',
};

function ajouter<T>(table: Record<string, T>, id: string, valeur: T): Reponse {
  if (id in table) return 'deja_recu';
  table[id] = valeur;
  return 'recu';
}

/** Le port Relais du faux serveur : de quoi faire marcher tous les écrans, hors de toute base. */
export const relaisFaux: PortRelais = {
  async monProfil() {
    await reseau();
    if (localStorage.getItem('ntanova-faux-panne-lecture'))
      throw new Error('503 : service indisponible');
    const { statut } = lireEtat();
    return {
      id: ID_RELAIS,
      prenom: '[Prénom]',
      statut,
      lotId: statut === 'actif' && !sansSecteur() ? LOT.id : null,
    };
  },

  async devenirRelais() {
    await reseau();
    ecrire((e) => {
      if (e.statut === 'sans_candidature') e.statut = 'en_attente';
    });
    const { statut } = lireEtat();
    return statut === 'sans_candidature' ? 'en_attente' : statut;
  },

  async monLot() {
    await reseau();
    return lireEtat().statut === 'actif' && !sansSecteur()
      ? { ...LOT, essai: false, aRendreLe: null, contour: CONTOUR }
      : null;
  },

  async zonesOuvertes() {
    await reseau();
    return ['Ngoyo', 'Tié-Tié'];
  },

  async ecolesDuPays() {
    await reseau();
    return [
      {
        id: '10000000-0000-4000-8000-000000000001',
        nom: '[École exemple publiée]',
        sigle: 'EEP',
        ville: 'Pointe-Noire',
        sites: 1,
      },
      {
        id: '10000000-0000-4000-8000-0000000000aa',
        nom: '[Groupe scolaire Les Palmiers]',
        sigle: 'GSLP',
        ville: 'Brazzaville',
        sites: 2,
      },
    ];
  },

  async lieuxConnus() {
    await reseau();
    return [
      {
        id: '20000000-0000-4000-8000-000000000001',
        nom: '[École exemple publiée]',
        latitude: -4.79105,
        longitude: 11.925,
        genre: 'campus' as const,
        sigle: 'EEP',
        institutionId: '10000000-0000-4000-8000-000000000001',
        sites: 1,
        vignette: null,
      },
    ];
  },

  async mesReleves() {
    await reseau();
    const e = lireEtat();
    return Object.values(e.releves).map((r) => ({
      id: r.id,
      type: r.type,
      nomEnseigne: r.nomEnseigne,
      prisLe: r.prisLe,
      statut: 'a_valider' as const,
      motif: null,
      messageAuRelais: null,
      direction: r.direction,
      ficheLiaisonRemise: false,
      repasser: r.repasser,
      contactConfirmeLe: null,
      contactFonction: null,
      campusId: null,
      niveaux: r.niveaux,
      typeEcole: r.typeEcole,
      programme: r.programme,
      programmesVus: r.programmesVus,
      programmesEnPhoto: r.programmesEnPhoto,
      formationsVues: r.formationsVues,
      repere: r.repere,
      numeroEnseigne: r.numeroEnseigne,
      position: r.position,
      precisionM: r.precisionM,
      photos: [
        ...new Set(
          Object.values(e.photos)
            .filter((p) => p.releveId === r.id)
            .map((p) => p.role),
        ),
      ].sort(),
      aContact: Object.values(e.contacts).some((c) => c.releveId === r.id),
      corrigeReleveId: r.corrigeReleveId,
      pageEnLigne: null,
    }));
  },

  async mesPhotos() {
    await reseau();
    return [];
  },

  async adresseDeVignette() {
    await reseau();
    const reglage = localStorage.getItem('ntanova-faux-vignette');
    if (reglage === 'aucune') return null;
    // Une adresse qui ne mène à rien : l'écran garde alors son repli.
    return reglage === 'cassee' ? 'data:image/png;base64,AAAA' : null;
  },

  async mesMissions() {
    await reseau();
    const supplementaire = localStorage.getItem('ntanova-faux-mission');
    const missions = supplementaire
      ? [MISSION, { ...MISSION, ...(JSON.parse(supplementaire) as Partial<EcoleACompleter>) }]
      : [MISSION];
    const fermees = lireEtat().missionsFermees;
    return missions.filter((m) => !fermees.includes(m.missionId ?? ''));
  },

  async missionPasPu(missionId, motif, note) {
    await reseau();
    if (motif === 'autre' && !note?.trim()) {
      throw new ErreurRejet('22023', 'Dites ce qui vous a empêché (et précisez « autre »).');
    }
    ecrire((e) => {
      if (!e.missionsFermees.includes(missionId)) e.missionsFermees.push(missionId);
    });
  },

  async maPaie(): Promise<MaPaie> {
    await reseau();
    const e = lireEtat();
    const fiches = Object.keys(e.releves).length;
    return {
      acquis: {
        vendredi: '2026-12-25',
        etat: 'acquis',
        fiches,
        contacts: 0,
        essais: 0,
        totalXaf: fiches * 500,
        nonPayables: 0,
        payeLe: null,
        reference: null,
        lignes:
          fiches > 0
            ? [{ genre: 'fiche', tarifXaf: 500, nombre: fiches, fiches: Object.keys(e.releves) }]
            : [],
      },
      historique: [],
      numeroConnu: e.numeroDePaie !== null,
    };
  },

  async monNumeroDePaie() {
    await reseau();
    return lireEtat().numeroDePaie;
  },

  async enregistrerMonNumeroDePaie(operateur, numero, titulaire) {
    await reseau();
    ecrire((e) => {
      e.numeroDePaie = { operateur, numero, titulaire, majLe: new Date().toISOString() };
    });
  },

  async envoyerReleve(releve) {
    await reseau();
    const rejet = localStorage.getItem('ntanova-faux-rejet');
    if (rejet) {
      localStorage.setItem(
        'ntanova-faux-refus',
        String(Number(localStorage.getItem('ntanova-faux-refus') ?? 0) + 1),
      );
      const [code = '22023', ...message] = rejet.split('|');
      throw new ErreurRejet(code, message.join('|') || 'Fiche refusée.');
    }
    if (localStorage.getItem('ntanova-faux-panne')) throw new Error('503 : service indisponible');
    let reponse: Reponse = 'recu';
    ecrire((e) => {
      reponse = ajouter(e.releves, releve.id, releve);
    });
    return reponse;
  },

  async envoyerPhoto(releveId, photo) {
    await reseau();
    if (localStorage.getItem('ntanova-faux-reseau-photo')) throw new ErreurReseau('Load failed');
    if (localStorage.getItem('ntanova-faux-panne')) throw new Error('503 : service indisponible');
    const e = lireEtat();
    if (!(releveId in e.releves)) throw new Error('Relevé inconnu');
    if (photo.id in e.photos) return 'deja_recu';
    if (photo.octets >= 200_000) throw new Error('photo trop lourde');
    const duReleve = Object.values(e.photos).filter((p) => p.releveId === releveId);
    if (photo.role === 'signboard' && duReleve.some((p) => p.role === 'signboard')) {
      throw new Error('23505 : une fiche n’a qu’une photo d’enseigne');
    }
    if (photo.role !== 'signboard' && duReleve.filter((p) => p.role !== 'signboard').length >= 5) {
      throw new ErreurRejet('22023', 'Au plus cinq photos en plus de l’enseigne.');
    }
    let reponse: Reponse = 'recu';
    ecrire((s) => {
      reponse = ajouter(s.photos, photo.id, {
        releveId,
        role: photo.role,
        octets: photo.octets,
        mime: photo.mime,
      });
    });
    return reponse;
  },

  async envoyerContact(contact) {
    await reseau();
    if (localStorage.getItem('ntanova-faux-panne')) throw new Error('503 : service indisponible');
    if (!(contact.releveId in lireEtat().releves)) throw new Error('Relevé inconnu');
    let reponse: Reponse = 'recu';
    ecrire((e) => {
      reponse = ajouter(e.contacts, contact.contactId ?? contact.releveId, contact);
    });
    return reponse;
  },

  async signalerErreur(erreur) {
    await reseau();
    let reponse: Reponse = 'recu';
    ecrire((e) => {
      if (e.erreurs.some((x) => x.id === erreur.id)) reponse = 'deja_recu';
      else e.erreurs.push(erreur);
    });
    return reponse;
  },
};
