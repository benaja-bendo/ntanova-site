import { describe, expect, it } from 'vitest';
import { estMotifContact } from '../../src/modele/contact-contexte';
import { lireArrivee } from '../../src/modele/envoi-public';
import { llmsTxt } from '../../src/modele/fichiers-standards';
import {
  adresseDArrivee,
  lienContact,
  lienContactSansFiche,
  PAGES_DES_FORMULAIRES,
  porte,
  type Arrivee,
} from '../../src/modele/liens-demandes';
import { entreesDuPlan } from '../../src/modele/plan-du-site';

// Contact centralise les moyens de joindre NTanova (formulaire, WhatsApp, e-mail) dans les deux positions du réglage (02/12).
// Les signalements annuaire (`/contribuer/`) restent pilotés par `PUBLIC_FORMULAIRES` : fermés, WhatsApp ; ouverts, le formulaire.

const WA = 'https://wa.me/242000000000?text=Bonjour';
const ARRIVEES_CONTACT: Arrivee[] = [
  { vers: 'contact', depuis: 'pied' },
  { vers: 'contact', depuis: 'fiche', ecole: '482913', sujet: 'ecole', motif: 'completer' },
  { vers: 'contact', depuis: 'fiche', ecole: '158427', sujet: 'ecole', motif: 'maj' },
  { vers: 'contact', depuis: 'fiche', ecole: '482913', sujet: 'ecole', motif: 'prospectus' },
  { vers: 'contact', depuis: 'pour-les-ecoles', sujet: 'ecole', motif: 'photos' },
  { vers: 'contact', depuis: 'pour-les-ecoles', sujet: 'ecole', motif: 'liaison' },
  { vers: 'contact', depuis: 'outils', sujet: 'outils', motif: 'raconter' },
  { vers: 'contact', depuis: 'direct', sujet: 'site', motif: 'relais-activation' },
];
const ARRIVEES_ANNUAIRE: Arrivee[] = [
  { vers: 'annuaire', depuis: 'contact' },
  { vers: 'manque', depuis: 'ecoles' },
  { vers: 'erreur', depuis: 'fiche', ecole: '482913' },
  { vers: 'retrait', depuis: 'confidentialite' },
];
const ARRIVEES: Arrivee[] = [...ARRIVEES_CONTACT, ...ARRIVEES_ANNUAIRE];

describe('fermé', () => {
  it('Contact mène toujours à /contact/ ; les signalements annuaire gardent WhatsApp ou disparaissent', () => {
    for (const a of ARRIVEES_CONTACT) {
      expect(porte(false, a, WA)).toEqual({ href: adresseDArrivee(a), parFormulaire: true });
      expect(porte(false, a, null)).toEqual({ href: adresseDArrivee(a), parFormulaire: true });
    }
    for (const a of ARRIVEES_ANNUAIRE) {
      expect(porte(false, a, WA)).toEqual({ href: WA, parFormulaire: false });
      expect(porte(false, a, null)).toBeNull();
    }
  });
  it('ni plan du site, ni llms.txt', () => {
    const plan = entreesDuPlan([], []).map((e) => e.chemin);
    const llms = llmsTxt('https://ntanova.com', [], []);
    for (const page of PAGES_DES_FORMULAIRES) {
      expect(plan).not.toContain(page);
      expect(llms).not.toContain(page);
    }
  });
});

describe('Contact sans la page préremplie de l’école (ticket 316)', () => {
  it('mène à /contact/ avec les mêmes codes et le numéro public, jamais à une page de fiche', () => {
    for (const a of ARRIVEES_CONTACT.filter((x) => x.ecole)) {
      const href = lienContactSansFiche(a);
      const url = new URL(href, 'https://ntanova.com');
      expect(url.pathname, href).toBe('/contact/');
      expect(href).not.toContain('/fiche/');
      // Le formulaire lit le numéro dans l’adresse et préremplit l’école s’il en trouve le fichier.
      expect(lireArrivee(url.searchParams, estMotifContact)).toEqual({
        nature: null,
        sujet: a.sujet ?? null,
        motif: a.motif ?? null,
        ecole: a.ecole,
        origine: a.depuis,
      });
      for (const nom of url.searchParams.keys())
        expect(['sujet', 'motif', 'ecole', 'depuis'], href).toContain(nom);
    }
  });
  it('porte les mêmes codes que le lien vers la page de l’école, rien de plus', () => {
    for (const a of ARRIVEES_CONTACT.filter((x) => x.ecole)) {
      const avec = new URL(lienContact(a), 'https://ntanova.com').searchParams;
      const sans = new URL(lienContactSansFiche(a), 'https://ntanova.com').searchParams;
      // Le numéro de l’école passe du chemin à l’adresse ; le reste est identique.
      expect(Object.fromEntries(sans)).toEqual({ ...Object.fromEntries(avec), ecole: a.ecole });
    }
    expect(lienContactSansFiche({ depuis: 'pied' })).toBe(lienContact({ depuis: 'pied' }));
  });
});

describe('ouvert', () => {
  it('chaque porte mène à sa page, qui comprend d’où l’on vient et le motif', () => {
    for (const a of ARRIVEES) {
      const p = porte(true, a, WA);
      expect(p?.parFormulaire).toBe(true);
      const url = new URL(p!.href, 'https://ntanova.com');
      const cheminAttendu =
        a.vers === 'contact'
          ? a.ecole
            ? `/contact/fiche/${a.ecole}/`
            : a.motif === 'liaison'
              ? '/contact/liaison/'
              : '/contact/'
          : '/contribuer/';
      expect(url.pathname).toBe(cheminAttendu);
      const lue = lireArrivee(url.searchParams, estMotifContact);
      expect(lue.origine).toBe(a.depuis);
      expect(lue.ecole).toBe(a.vers === 'contact' ? null : (a.ecole ?? null));
      expect(lue.sujet).toBe(a.sujet ?? null);
      expect(lue.motif).toBe(a.motif ?? null);
    }
    expect(adresseDArrivee({ vers: 'erreur', depuis: 'fiche', ecole: '482913' })).toBe(
      '/contribuer/?type=erreur&ecole=482913&depuis=fiche',
    );
    expect(
      lienContact({ depuis: 'fiche', ecole: '482913', sujet: 'ecole', motif: 'completer' }),
    ).toBe('/contact/fiche/482913/?sujet=ecole&motif=completer&depuis=fiche');
    expect(lienContact({ depuis: 'pour-les-ecoles', sujet: 'ecole', motif: 'liaison' })).toBe(
      '/contact/liaison/?sujet=ecole&motif=liaison&depuis=pour-les-ecoles',
    );
  });
  it('une adresse ne porte que des codes : aucun autre paramètre, jamais de code de liaison', () => {
    for (const a of ARRIVEES) {
      const noms = [...new URL(adresseDArrivee(a), 'https://x.test').searchParams.keys()];
      for (const n of noms) expect(['type', 'sujet', 'ecole', 'motif', 'depuis']).toContain(n);
      expect(noms).not.toContain('code');
    }
  });
  it('les deux pages entrent dans le plan du site et llms.txt, une fois', () => {
    const plan = entreesDuPlan([], [], true).map((e) => e.chemin);
    const llms = llmsTxt('https://ntanova.com', [], [], true);
    for (const page of PAGES_DES_FORMULAIRES) {
      expect(plan.filter((p) => p === page)).toHaveLength(1);
      expect(llms).toContain(`(https://ntanova.com${page})`);
    }
  });
});
