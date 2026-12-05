/**
 * « Utilisateurs » au faux serveur (lot C des retours du 03/12/2026) : de quoi jouer la liste, la recherche, les filtres
 * et la fiche dans les parcours, avec des personnes fictives : un compte simple sans accès, un ancien relais d'origine à
 * vérifier, une candidate datée, deux homonymes, une administratrice et un relais mandaté par deux écoles. Le compte
 * connecté et le relais « en attente » du faux serveur s'y ajoutent, lus dans la liste « Relais » : une seule fiche par
 * compte, d'où qu'on arrive.
 *
 * Comme la base, il refuse une session sans second facteur vérifié (`ErreurSecondFacteur`), même quand l'exigence globale
 * est éteinte. Ce faux ne prouve rien des droits : `supabase/tests/utilisateurs_admin.supabase.test.sql` et
 * `outils/recette/exercice-utilisateurs.mjs` le font.
 *
 * `localStorage['ntanova-faux-utilisateurs']` garde l'état (activations, suspensions, accès changés).
 */
import {
  ErreurDecision,
  ErreurIntrouvable,
  ErreurSecondFacteur,
  type RelaisVu,
} from '../../modele/ports';
import {
  FILTRES_UTILISATEURS,
  TAILLE_PAGE_UTILISATEURS,
  origineDuRelais,
  texteCherche,
  type FicheUtilisateur,
  type FiltreUtilisateurs,
  type LigneUtilisateur,
  type PortUtilisateursAdmin,
} from '../../modele/utilisateurs';
import { niveauFaux } from './double-verification';

const CLE = 'ntanova-faux-utilisateurs';

export interface SiteConnu {
  id: string;
  etablissementId: string;
  nom: string;
}

const id = (n: string) => `00000000-0000-4000-8000-0000000c00${n}`;

function depart(sites: SiteConnu[]): FicheUtilisateur[] {
  // Les écoles du faux serveur d'abord (le lien « Accès de l'école » s'y ouvre), complétées d'écoles d'exemple sans site
  // à ouvrir : le relais de démonstration est toujours mandaté par deux écoles.
  const exemples: (SiteConnu & { ouvrir: boolean })[] = [
    ...[...new Map(sites.map((s) => [s.etablissementId, s])).values()].map((s) => ({
      ...s,
      ouvrir: true,
    })),
    { id: id('51'), etablissementId: id('71'), nom: '[Exemple] Complexe scolaire', ouvrir: false },
    { id: id('52'), etablissementId: id('72'), nom: '[Exemple] Groupe scolaire', ouvrir: false },
  ];
  const [premier, second] = exemples;
  const vide = {
    compteCreeLe: null,
    derniereConnexion: null,
    relais: null,
    mandats: [],
    invitations: [],
  };
  return [
    {
      ...vide,
      id: id('a1'),
      nom: 'Ada Exemple',
      email: 'ada@exemple.test',
      compteCreeLe: '2026-10-30T08:00:00Z',
      derniereConnexion: '2026-12-03T07:30:00Z',
      admin: true,
    },
    {
      ...vide,
      id: id('b1'),
      nom: 'Bruno Exemple',
      email: 'bruno@exemple.test',
      compteCreeLe: '2026-11-20T10:00:00Z',
      admin: false,
      // Inscrit à sa première connexion, avant que la candidature soit exigée : aucune date de candidature.
      relais: {
        statut: 'en_attente',
        prenom: 'Bruno',
        lotId: null,
        lot: null,
        inscritLe: '2026-11-20T10:00:00Z',
        candidatureLe: null,
        activeLe: null,
        fiches: 0,
      },
    },
    {
      ...vide,
      id: id('c1'),
      nom: 'Claire Exemple',
      email: 'claire@exemple.test',
      compteCreeLe: '2026-12-03T08:40:00Z',
      admin: false,
      relais: {
        statut: 'en_attente',
        prenom: 'Claire',
        lotId: null,
        lot: null,
        inscritLe: '2026-12-03T09:00:00Z',
        candidatureLe: '2026-12-03T09:00:00Z',
        activeLe: null,
        fiches: 0,
      },
    },
    {
      ...vide,
      id: id('d1'),
      nom: 'Zoé Exemple',
      email: 'zoe@exemple.test',
      compteCreeLe: '2026-12-02T15:00:00Z',
      admin: false,
    },
    {
      ...vide,
      id: id('f1'),
      nom: 'Jean Exemple',
      email: 'jean.exemple@exemple.test',
      compteCreeLe: '2026-11-28T09:00:00Z',
      admin: false,
    },
    {
      ...vide,
      id: id('f2'),
      nom: 'Jean Exemple',
      email: 'j.exemple@exemple.test',
      compteCreeLe: '2026-12-01T09:00:00Z',
      admin: false,
      invitations: premier
        ? [
            {
              id: id('91'),
              etablissementId: premier.etablissementId,
              etablissement: premier.nom,
              siteId: premier.id,
              site: premier.nom,
              role: 'tient_la_page',
              creeeLe: '2026-12-02T10:00:00Z',
              expireLe: '2099-12-09T10:00:00Z',
              echue: false,
              siteAOuvrir: premier.ouvrir ? premier.id : null,
            },
          ]
        : [],
    },
    {
      ...vide,
      id: id('e1'),
      nom: 'Rémi Exemple',
      email: 'remi@exemple.test',
      compteCreeLe: '2026-11-05T09:00:00Z',
      derniereConnexion: '2026-12-02T18:00:00Z',
      admin: false,
      relais: {
        statut: 'actif',
        prenom: 'Rémi',
        lotId: null,
        lot: null,
        inscritLe: '2026-11-05T09:00:00Z',
        candidatureLe: null,
        activeLe: '2026-11-06T09:00:00Z',
        fiches: 12,
      },
      mandats: [premier, second]
        .filter((s) => !!s)
        .map((s, i) => ({
          id: id(`8${i + 1}`),
          etablissementId: s.etablissementId,
          etablissement: s.nom,
          siteId: i === 0 ? s.id : null,
          site: i === 0 ? s.nom : null,
          role: 'responsable' as const,
          statut: 'actif' as const,
          accordeLe: '2026-12-02T12:00:00Z',
          changeLe: '2026-12-02T12:00:00Z',
          retireLe: null,
          siteAOuvrir: s.ouvrir ? s.id : null,
        })),
    },
  ];
}

function lire(sites: SiteConnu[]): FicheUtilisateur[] {
  try {
    const gardes = JSON.parse(localStorage.getItem(CLE) ?? 'null') as FicheUtilisateur[] | null;
    if (Array.isArray(gardes)) return gardes;
  } catch {
    // Un état illisible repart du départ.
  }
  return depart(sites);
}

function ecrire(sites: SiteConnu[], changer: (p: FicheUtilisateur[]) => boolean): boolean {
  const p = lire(sites);
  const change = changer(p);
  if (change) localStorage.setItem(CLE, JSON.stringify(p));
  return change;
}

const norm = (t: string) =>
  t.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().replace(/\s+/g, ' ').trim();

const ligne = (f: FicheUtilisateur): LigneUtilisateur => ({
  id: f.id,
  nom: f.nom,
  email: f.email,
  admin: f.admin,
  relais: f.relais?.statut ?? null,
  origine: f.relais ? origineDuRelais(f.relais) : null,
  prenomRelais: f.relais?.prenom ?? null,
  ecoles: new Set(
    f.mandats
      .filter((m) => m.statut === 'actif' || m.statut === 'suspendu')
      .map((m) => m.etablissementId),
  ).size,
  // Comme la base : un établissement dont tous les accès ouverts sont suspendus.
  ecolesSuspendues: [
    ...new Set(f.mandats.filter((m) => m.statut === 'suspendu').map((m) => m.etablissementId)),
  ].filter((e) => !f.mandats.some((m) => m.etablissementId === e && m.statut === 'actif')).length,
});

const dans: Record<FiltreUtilisateurs, (l: LigneUtilisateur) => boolean> = {
  sans_acces: (l) => !l.admin && !l.relais && l.ecoles === 0,
  candidatures: (l) => l.relais === 'en_attente',
  relais_actifs: (l) => l.relais === 'actif',
  avec_ecole: (l) => l.ecoles > 0,
  administration: (l) => l.admin,
};

export interface UtilisateursFaux extends PortUtilisateursAdmin {
  /** Vrai si le compte est une personne fictive d'ici (le geste est fait) ; faux sinon (au faux serveur principal). */
  activer(compteId: string, lotId: string | null): boolean;
  suspendre(compteId: string): boolean;
  /** Les relais en attente parmi les personnes fictives d'ici, sans exiger le second facteur : la vue d'ensemble les compte. */
  relaisEnAttente(): number;
  changerMandat(mandatId: string, geste: 'suspendre' | 'retablir' | 'retirer'): boolean;
}

export function creerUtilisateursFaux(d: {
  reseau: () => Promise<void>;
  sites: () => SiteConnu[];
  /** Le compte connecté et le relais en attente du faux serveur, comme la liste « Relais » les rend. */
  relaisDuFaux: () => Promise<RelaisVu[]>;
  estAdmin: (compteId: string) => boolean;
}): UtilisateursFaux {
  const tous = async (): Promise<FicheUtilisateur[]> => {
    await d.reseau();
    if (niveauFaux() !== 'aal2')
      throw new ErreurSecondFacteur('Les comptes se lisent avec la double vérification.');
    const relais = await d.relaisDuFaux();
    const duFaux = relais.map((r): FicheUtilisateur => ({
      id: r.id,
      nom: r.prenom,
      email: r.email,
      compteCreeLe: r.creeLe,
      derniereConnexion: null,
      admin: d.estAdmin(r.id),
      relais: {
        statut: r.statut,
        prenom: r.prenom,
        lotId: r.lotId,
        lot: null,
        inscritLe: r.creeLe,
        candidatureLe: null,
        activeLe: r.activeLe,
        fiches: r.fiches,
      },
      mandats: [],
      invitations: [],
    }));
    return [...duFaux, ...lire(d.sites())];
  };

  return {
    async utilisateurs({ texte, filtre, page }) {
      const q = norm(texteCherche(texte));
      const trouves = (await tous())
        .map(ligne)
        .filter(
          (l) =>
            !q ||
            norm(l.nom).includes(q) ||
            norm(l.prenomRelais ?? '').includes(q) ||
            (l.email ?? '').toLowerCase().includes(q),
        )
        .sort(
          (a, b) =>
            Number(a.nom === '') - Number(b.nom === '') ||
            norm(a.nom).localeCompare(norm(b.nom), 'fr') ||
            (a.email ?? '').localeCompare(b.email ?? '') ||
            a.id.localeCompare(b.id),
        );
      const filtres = filtre ? trouves.filter(dans[filtre]) : trouves;
      const compteurs = Object.fromEntries([
        ['tous', trouves.length],
        ...FILTRES_UTILISATEURS.map((f) => [f, trouves.filter(dans[f]).length]),
      ]) as Record<FiltreUtilisateurs | 'tous', number>;
      const debut = Math.max(0, page) * TAILLE_PAGE_UTILISATEURS;
      return {
        total: filtres.length,
        compteurs,
        lignes: filtres.slice(debut, debut + TAILLE_PAGE_UTILISATEURS),
      };
    },

    async utilisateur(compteId) {
      const f = (await tous()).find((x) => x.id === compteId);
      if (!f) throw new ErreurIntrouvable('Ce compte est introuvable.');
      return f;
    },

    relaisEnAttente() {
      return lire(d.sites()).filter((f) => f.relais?.statut === 'en_attente').length;
    },

    activer(compteId, lotId) {
      return ecrire(d.sites(), (p) => {
        const r = p.find((x) => x.id === compteId)?.relais;
        if (!r) return false;
        r.statut = 'actif';
        r.lotId = lotId;
        r.activeLe ??= new Date().toISOString();
        return true;
      });
    },

    suspendre(compteId) {
      return ecrire(d.sites(), (p) => {
        const r = p.find((x) => x.id === compteId)?.relais;
        if (!r) return false;
        r.statut = 'suspendu';
        return true;
      });
    },

    changerMandat(mandatId, geste) {
      return ecrire(d.sites(), (p) => {
        const m = p.flatMap((x) => x.mandats).find((x) => x.id === mandatId);
        if (!m) return false;
        const permis =
          (geste === 'suspendre' && m.statut === 'actif') ||
          (geste === 'retablir' && m.statut === 'suspendu') ||
          (geste === 'retirer' && m.statut !== 'retire');
        if (!permis) throw new ErreurDecision('Ce mandat n’est pas dans un état qui le permet.');
        const maintenant = new Date().toISOString();
        m.statut = geste === 'suspendre' ? 'suspendu' : geste === 'retablir' ? 'actif' : 'retire';
        m.changeLe = maintenant;
        if (geste === 'retirer') m.retireLe = maintenant;
        return true;
      });
    },
  };
}
