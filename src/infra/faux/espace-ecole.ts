/**
 * Le faux serveur de l'espace école (parcours Playwright, `PUBLIC_ADAPTATEUR=faux`). Il rejoue en petit les règles de
 * `20261201230000_lot_1_mandats_et_invitations.sql` : invitation nominative, acceptation par la seule adresse invitée,
 * rejouable par elle, refusée close ; mandats relus à chaque appel ; frais toujours fermés.
 *
 * Le SERVEUR imité vit dans `localStorage` (`ntanova-faux-ecole`), comme celui de l'espace relais ; la SESSION de l'école,
 * elle, ne vit qu'en mémoire, comme la vraie. Un parcours choisit le compte Google du prochain « Continuer » par
 * `localStorage['ntanova-faux-ecole-compte']` (une adresse), et peut faire expirer la session ouverte par
 * `localStorage['ntanova-faux-ecole-fin'] = '1'`.
 */
import {
  ErreurInvitation,
  type EvenementMandat,
  type MandatEcole,
  type PortEspaceEcole,
  type RoleEcole,
  type StatutInvitation,
  type StatutMandat,
  type CanalVerification,
} from '../../modele/espace-ecole';
import {
  ErreurReseau,
  ErreurSession,
  type PortSession,
  type Utilisateur,
} from '../../modele/ports';

export const CLE_ECOLE = 'ntanova-faux-ecole';

export interface InvitationFausse {
  id: string;
  jeton: string;
  email: string;
  etablissementId: string;
  etablissement: string;
  siteId: string | null;
  site: string | null;
  role: RoleEcole;
  statut: StatutInvitation;
  creeeLe: string;
  expireLe: string;
  canal: CanalVerification;
  verifieeLe: string;
  fonction: string;
  accepteePar: string | null;
  accepteeLe: string | null;
  mandatId: string | null;
  fermeeLe: string | null;
  motif: string | null;
}

export interface MandatFaux {
  id: string;
  compteId: string;
  email: string | null;
  etablissementId: string;
  etablissement: string;
  siteId: string | null;
  site: string | null;
  role: RoleEcole;
  statut: StatutMandat;
  accordeLe: string;
}

export interface SiteFaux {
  id: string;
  etablissementId: string;
  etablissement: string;
  site: string;
  actif: boolean;
}

export interface EtatEcoleFaux {
  sites: SiteFaux[];
  invitations: InvitationFausse[];
  mandats: MandatFaux[];
  journal: (EvenementMandat & { etablissementId: string })[];
}

/** Deux établissements fictifs : un mono-site, un multi-sites (recette commune des lots 1 et 2). */
export const PALMIERS = '30000000-0000-4000-8000-000000000001';
export const MANGUIERS = '30000000-0000-4000-8000-000000000002';
export const PALMIERS_CENTRE = '40000000-0000-4000-8000-000000000011';
export const MANGUIERS_CENTRE = '40000000-0000-4000-8000-000000000021';
export const MANGUIERS_MPITA = '40000000-0000-4000-8000-000000000022';

/** Les liens d'exemple des parcours : chacun son cas. */
export const JETONS_EXEMPLE = {
  palmiers: 'a'.repeat(64),
  manguiers: 'b'.repeat(64),
  expiree: 'c'.repeat(64),
  annulee: 'd'.repeat(64),
  secretaire: 'e'.repeat(64),
} as const;

const jour = (decalage: number) => new Date(Date.now() + decalage * 86_400_000).toISOString();

function etatInitial(): EtatEcoleFaux {
  const sites: SiteFaux[] = [
    {
      id: PALMIERS_CENTRE,
      etablissementId: PALMIERS,
      etablissement: '[Exemple] École les Palmiers',
      site: 'Centre',
      actif: true,
    },
    {
      id: MANGUIERS_CENTRE,
      etablissementId: MANGUIERS,
      etablissement: '[Exemple] Lycée les Manguiers',
      site: 'Centre-ville',
      actif: true,
    },
    {
      id: MANGUIERS_MPITA,
      etablissementId: MANGUIERS,
      etablissement: '[Exemple] Lycée les Manguiers',
      site: 'Mpita',
      actif: true,
    },
  ];
  const invitation = (
    id: string,
    jeton: string,
    email: string,
    site: SiteFaux,
    portee: 'site' | 'etablissement',
    role: RoleEcole,
    statut: StatutInvitation,
    expireLe: string,
  ): InvitationFausse => ({
    id,
    jeton,
    email,
    etablissementId: site.etablissementId,
    etablissement: site.etablissement,
    siteId: portee === 'site' ? site.id : null,
    site: portee === 'site' ? site.site : null,
    role,
    statut,
    creeeLe: jour(-1),
    expireLe,
    canal: 'appel',
    verifieeLe: jour(-1),
    fonction: 'Directrice',
    accepteePar: null,
    accepteeLe: null,
    mandatId: null,
    fermeeLe: statut === 'annulee' ? jour(-1) : null,
    motif: statut === 'annulee' ? 'Exemple annulé' : null,
  });
  const [palmiers, manguiers, mpita] = sites as [SiteFaux, SiteFaux, SiteFaux];
  return {
    sites,
    invitations: [
      invitation(
        'i-1',
        JETONS_EXEMPLE.palmiers,
        'directrice@exemple.test',
        palmiers,
        'site',
        'responsable',
        'en_attente',
        jour(7),
      ),
      invitation(
        'i-2',
        JETONS_EXEMPLE.manguiers,
        'directrice@exemple.test',
        manguiers,
        'etablissement',
        'responsable',
        'en_attente',
        jour(7),
      ),
      invitation(
        'i-3',
        JETONS_EXEMPLE.expiree,
        'directrice@exemple.test',
        palmiers,
        'site',
        'tient_la_page',
        'en_attente',
        jour(-1),
      ),
      invitation(
        'i-4',
        JETONS_EXEMPLE.annulee,
        'directrice@exemple.test',
        palmiers,
        'site',
        'tient_la_page',
        'annulee',
        jour(7),
      ),
      invitation(
        'i-5',
        JETONS_EXEMPLE.secretaire,
        'secretaire@exemple.test',
        mpita,
        'site',
        'tient_la_page',
        'en_attente',
        jour(7),
      ),
    ],
    mandats: [],
    journal: [],
  };
}

export function lireEtatEcole(): EtatEcoleFaux {
  const garde = localStorage.getItem(CLE_ECOLE);
  return garde ? (JSON.parse(garde) as EtatEcoleFaux) : etatInitial();
}

export function ecrireEtatEcole(modifier: (e: EtatEcoleFaux) => void): void {
  const e = lireEtatEcole();
  modifier(e);
  localStorage.setItem(CLE_ECOLE, JSON.stringify(e));
}

export function noter(
  e: EtatEcoleFaux,
  action: EvenementMandat['action'],
  x: Pick<MandatFaux, 'etablissementId' | 'etablissement' | 'site' | 'role'> & {
    email?: string | null;
  },
  motif: string | null = null,
): void {
  e.journal.push({
    le: new Date().toISOString(),
    action,
    compte: x.email ?? null,
    etablissementId: x.etablissementId,
    etablissement: x.etablissement,
    site: x.site,
    role: x.role,
    motif,
  });
}

/** Un identifiant stable par adresse : la même personne retrouve le même compte. */
const idDuCompte = (email: string) =>
  `00000000-0000-4000-9000-${[...email]
    .reduce((h, c) => (h * 31 + c.charCodeAt(0)) >>> 0, 7)
    .toString(16)
    .padStart(12, '0')
    .slice(-12)}`;

async function reseau(): Promise<void> {
  const latence = Number(localStorage.getItem('ntanova-faux-latence') ?? 50);
  await new Promise((fin) => setTimeout(fin, latence));
  if (!navigator.onLine) throw new ErreurReseau('hors ligne');
}

export function creerEspaceEcoleFaux(): PortEspaceEcole {
  let compte: Utilisateur | null = null;
  const rappels = new Set<() => void>();

  const oublier = () => {
    compte = null;
  };
  /** Un appel authentifié : la session expirée (`ntanova-faux-ecole-fin`) prévient l'écran, comme un 401. */
  const authentifie = async (): Promise<Utilisateur> => {
    await reseau();
    if (compte && localStorage.getItem('ntanova-faux-ecole-fin') === '1') {
      localStorage.removeItem('ntanova-faux-ecole-fin');
      oublier();
      for (const r of rappels) r();
    }
    if (!compte) throw new ErreurSession('session');
    return compte;
  };

  const session: PortSession = {
    async utilisateur() {
      return compte;
    },
    async connecterAvecGoogle() {
      await reseau();
      if (compte) oublier();
      const email = localStorage.getItem('ntanova-faux-ecole-compte') ?? 'directrice@exemple.test';
      compte = { id: idDuCompte(email), email };
      return compte;
    },
    async deconnecter() {
      oublier();
    },
    async etat() {
      if (!compte) return 'reconnecter';
      return navigator.onLine ? 'pret' : 'hors_ligne';
    },
  };

  const mandatsOuverts = (e: EtatEcoleFaux, compteId: string): MandatEcole[] =>
    e.mandats
      .filter((m) => m.compteId === compteId && m.statut !== 'retire')
      .map((m) => ({
        id: m.id,
        etablissementId: m.etablissementId,
        etablissement: m.etablissement,
        siteId: m.siteId,
        site: m.site,
        role: m.role,
        statut: m.statut as 'actif' | 'suspendu',
        accordeLe: m.accordeLe,
      }));

  return {
    session,
    compte: () => compte,
    surFinDeSession(rappel) {
      rappels.add(rappel);
      return () => void rappels.delete(rappel);
    },
    oublier,

    async accepterInvitation(jeton) {
      const moi = await authentifie();
      if (!/^[0-9a-f]{64}$/.test(jeton)) throw new ErreurInvitation('inconnue');
      let resultat: MandatFaux | null = null;
      let refus: ErreurInvitation | null = null;
      ecrireEtatEcole((e) => {
        const i = e.invitations.find((x) => x.jeton === jeton);
        if (!i) return void (refus = new ErreurInvitation('inconnue'));
        if (i.statut === 'acceptee') {
          const m = e.mandats.find((x) => x.id === i.mandatId);
          if (i.accepteePar === moi.id && m?.statut === 'actif') return void (resultat = m);
          return void (refus = new ErreurInvitation('autre_compte'));
        }
        if (i.statut !== 'en_attente' || new Date(i.expireLe) <= new Date())
          return void (refus = new ErreurInvitation('close'));
        const site = i.siteId ? e.sites.find((s) => s.id === i.siteId) : null;
        if (site && !site.actif) return void (refus = new ErreurInvitation('close'));
        if (moi.email?.toLowerCase() !== i.email)
          return void (refus = new ErreurInvitation('autre_compte'));
        let m = e.mandats.find(
          (x) =>
            x.compteId === moi.id &&
            x.etablissementId === i.etablissementId &&
            x.siteId === i.siteId &&
            x.role === i.role &&
            x.statut !== 'retire',
        );
        if (m?.statut === 'suspendu') return void (refus = new ErreurInvitation('suspendu'));
        if (!m) {
          m = {
            id: `m-${e.mandats.length + 1}`,
            compteId: moi.id,
            email: i.email,
            etablissementId: i.etablissementId,
            etablissement: i.etablissement,
            siteId: i.siteId,
            site: i.site,
            role: i.role,
            statut: 'actif',
            accordeLe: new Date().toISOString(),
          };
          e.mandats.push(m);
          noter(e, 'mandat_ouvert', m);
        }
        Object.assign(i, {
          statut: 'acceptee',
          accepteePar: moi.id,
          accepteeLe: new Date().toISOString(),
          mandatId: m.id,
        });
        noter(e, 'invitation_acceptee', i);
        resultat = m;
      });
      if (refus) throw refus;
      const m = resultat as MandatFaux | null;
      if (!m) throw new Error('Réponse vide');
      return { mandatId: m.id, etablissementId: m.etablissementId, siteId: m.siteId, role: m.role };
    },

    async mesMandats() {
      const moi = await authentifie();
      return mandatsOuverts(lireEtatEcole(), moi.id);
    },

    async permissions(siteId) {
      const moi = await authentifie();
      const e = lireEtatEcole();
      const site = e.sites.find((s) => s.id === siteId);
      const actifs = e.mandats.filter(
        (m) =>
          site?.actif &&
          m.compteId === moi.id &&
          m.statut === 'actif' &&
          m.etablissementId === site.etablissementId &&
          (m.siteId === null || m.siteId === site.id),
      );
      return {
        proposer_site: actifs.length > 0,
        proposer_commun: actifs.some((m) => m.siteId === null),
        engager_frais: false,
      };
    },
  };
}
