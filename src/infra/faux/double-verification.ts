/**
 * La double vérification du faux serveur (lot 0, volet 3) : de quoi jouer l'enrôlement et la vérification dans les
 * parcours. Le code juste est toujours `CODE_FAUX`. Ce faux ne prouve rien des droits : c'est la base qui décide
 * (`supabase/tests/lot_0_mfa.supabase.test.sql`, `outils/recette/exercice-mfa.mjs`).
 *
 * `localStorage['ntanova-faux-double']` pose un état de départ : `{"exige": true, "facteurs": [...]}`.
 */
import type { FacteurTotp, PortDoubleVerification } from '../../modele/ports';

const CLE = 'ntanova-faux-double';
export const CODE_FAUX = '123456';
const QR_FAUX =
  'data:image/svg+xml;utf8,' +
  encodeURIComponent(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 8 8"><path d="M0 0h3v3H0zM5 0h3v3H5zM0 5h3v3H0zM4 4h1v1H4zM6 6h2v2H6z"/></svg>',
  );

interface EtatDouble {
  exige: boolean;
  niveau: 'aal1' | 'aal2';
  facteurs: FacteurTotp[];
}

function lire(): EtatDouble {
  try {
    const e = JSON.parse(localStorage.getItem(CLE) ?? '{}') as Partial<EtatDouble>;
    return {
      exige: e.exige === true,
      niveau: e.niveau === 'aal2' ? 'aal2' : 'aal1',
      facteurs: e.facteurs ?? [],
    };
  } catch {
    return { exige: false, niveau: 'aal1', facteurs: [] };
  }
}
function ecrire(changer: (e: EtatDouble) => void) {
  const e = lire();
  changer(e);
  localStorage.setItem(CLE, JSON.stringify(e));
}

/** Le niveau de la session du faux serveur (lot C : « Utilisateurs » exige `aal2`, quel que soit le réglage). */
export const niveauFaux = (): 'aal1' | 'aal2' => lire().niveau;

/** Une nouvelle connexion (ou une déconnexion) repart en `aal1`, comme une vraie session. */
export function repartirEnAal1() {
  ecrire((e) => (e.niveau = 'aal1'));
}

export function creerDoubleFaux(d: {
  reseau: () => Promise<void>;
  estAdmin: () => boolean;
}): PortDoubleVerification {
  return {
    async acces() {
      await d.reseau();
      const e = lire();
      const administrateur = d.estAdmin();
      return {
        administrateur,
        niveau: e.niveau,
        aal2Exige: e.exige,
        acces: administrateur && (!e.exige || e.niveau === 'aal2'),
      };
    },
    async facteurs() {
      await d.reseau();
      return lire().facteurs;
    },
    async enroler(nom) {
      await d.reseau();
      const e = lire();
      // Comme Supabase Auth : un compte qui a déjà un facteur vérifié en ajoute un autre en `aal2` seulement.
      if (e.facteurs.some((f) => f.verifie) && e.niveau !== 'aal2')
        throw new Error('insufficient_aal');
      const facteurId = crypto.randomUUID();
      ecrire((x) => x.facteurs.push({ id: facteurId, nom, verifie: false }));
      return { facteurId, qr: QR_FAUX, secret: 'JBSWY3DPEHPK3PXP' };
    },
    async verifier(facteurId, code) {
      await d.reseau();
      if (code.replace(/\s/g, '') !== CODE_FAUX) return 'code_faux';
      ecrire((e) => {
        e.niveau = 'aal2';
        for (const f of e.facteurs) if (f.id === facteurId) f.verifie = true;
      });
      return 'verifie';
    },
    async abandonner(facteurId) {
      await d.reseau();
      ecrire((e) => (e.facteurs = e.facteurs.filter((f) => f.id !== facteurId || f.verifie)));
    },
  };
}
