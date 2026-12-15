// Les liens de la page d'une fiche vers Contact (ticket 316) : vers la page préremplie de l'école quand elle est servie et vraie,
// vers Contact tout court sinon. Les deux chemins qui écrivent la page (construction, calcul à la publication) s'en servent.
import { describe, expect, it } from 'vitest';
import { lireArrivee } from '../../src/modele/envoi-public';
import { estMotifContact } from '../../src/modele/contact-contexte';
import type { PageDivision } from '../../src/modele/geo-divisions';
import { pageDeLaFiche } from '../../src/modele/page-fiche';
import type { EcolePubliee } from '../../src/modele/ports';

const zone = {
  noms: ['Congo', 'Pointe-Noire', 'Tié-Tié'],
  division: { nom: 'Tié-Tié' },
} as unknown as PageDivision;
const ecole = (etat: EcolePubliee['etat']): EcolePubliee =>
  ({
    id: 'campus-a',
    slug: 'ecole-a',
    numero: '482913',
    nom: 'École A',
    etiquette: null,
    quartier: 'Quartier exemple',
    divisionNoms: zone.noms,
    niveaux: ['primaire'],
    etat,
    verifieeLe: etat === 'verifiee' ? '2026-12-01' : null,
    releveeLe: null,
    situeeLe: null,
    origine: 'field',
    declareeLe: null,
    latitude: null,
    longitude: null,
    repere: null,
    numeroEnseigne: null,
    contactPublic: null,
  }) as unknown as EcolePubliee;
const SITE = new URL('https://ntanova.com/');
const options = { numeroWhatsApp: undefined, formulairesOuverts: true, site: SITE };

describe('liens de la fiche vers Contact', () => {
  it('par défaut, comme à la construction : vers la page préremplie de l’école', () => {
    const f = pageDeLaFiche(ecole('verifiee'), zone, options);
    expect(f.confirmer).toBe('/contact/fiche/482913/?sujet=ecole&motif=maj&depuis=fiche');
    expect(f.prospectus).toBe('/contact/fiche/482913/?sujet=ecole&motif=prospectus&depuis=fiche');
    expect(pageDeLaFiche(ecole('relevee'), zone, options).confirmer).toBe(
      '/contact/fiche/482913/?sujet=ecole&motif=completer&depuis=fiche',
    );
    expect(pageDeLaFiche(ecole('verifiee'), zone, { ...options, contactPrerempli: true })).toEqual(
      f,
    );
  });

  it('quand la page préremplie n’est pas servie : vers Contact tout court, avec le motif et le numéro', () => {
    for (const [etat, motif] of [
      ['verifiee', 'maj'],
      ['relevee', 'completer'],
    ] as const) {
      const f = pageDeLaFiche(ecole(etat), zone, { ...options, contactPrerempli: false });
      expect(f.confirmer).toBe(`/contact/?sujet=ecole&motif=${motif}&ecole=482913&depuis=fiche`);
      expect(f.prospectus).toBe('/contact/?sujet=ecole&motif=prospectus&ecole=482913&depuis=fiche');
      for (const lien of [f.confirmer, f.prospectus]) {
        const url = new URL(lien, SITE);
        expect(url.pathname).toBe('/contact/');
        expect(lireArrivee(url.searchParams, estMotifContact).ecole).toBe('482913');
      }
    }
  });

  it('le reste de la page ne change pas : le signalement d’erreur, les données, l’aperçu', () => {
    const a = pageDeLaFiche(ecole('verifiee'), zone, options);
    const b = pageDeLaFiche(ecole('verifiee'), zone, { ...options, contactPrerempli: false });
    expect(b.erreur).toBe('/contribuer/?type=erreur&ecole=482913&depuis=fiche');
    expect({ ...b, confirmer: null, prospectus: null }).toEqual({
      ...a,
      confirmer: null,
      prospectus: null,
    });
  });
});
