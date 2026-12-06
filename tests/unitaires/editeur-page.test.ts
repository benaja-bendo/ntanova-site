import { describe, expect, it } from 'vitest';
import {
  dansLeCongo,
  deplacerElement,
  distanceMetres,
  erreurIdentiteEtablissement,
  versSqlIdentiteEtablissement,
  versSqlIdentiteSite,
  versSqlLocalisationProposee,
  versSqlLogoPropose,
} from '../../src/modele/editeur-page';

const BASE_ETAB = {
  nom: 'Complexe Bicala',
  sigle: null,
  typeEcole: 'privee' as const,
  fondeeEn: null,
  siteWeb: null,
  facebookUrl: null,
  facebookPublic: false,
};

describe('editeur-page', () => {
  it('valide les bornes géographiques du Congo', () => {
    expect(dansLeCongo(-4.2715, 15.2725)).toBe(true); // Brazzaville
    expect(dansLeCongo(-4.7761, 11.8635)).toBe(true); // Pointe-Noire
    expect(dansLeCongo(48.8566, 2.3522)).toBe(false); // Paris
    expect(dansLeCongo(-6.0, 15)).toBe(false);
  });

  it('calcule une distance Haversine cohérente en mètres', () => {
    const d = distanceMetres(
      { latitude: -4.27, longitude: 15.27 },
      { latitude: -4.2715, longitude: 15.2725 },
    );
    expect(d).toBeGreaterThan(250);
    expect(d).toBeLessThan(400);
    expect(
      distanceMetres({ latitude: -4.27, longitude: 15.27 }, { latitude: -4.27, longitude: 15.27 }),
    ).toBe(0);
  });

  it('réordonne un tableau sans glisser-déposer (WCAG 2.2)', () => {
    expect(deplacerElement(['a', 'b', 'c'], 1, -1)).toEqual(['b', 'a', 'c']);
    expect(deplacerElement(['a', 'b', 'c'], 1, 1)).toEqual(['a', 'c', 'b']);
    expect(deplacerElement(['a', 'b', 'c'], 0, -1)).toEqual(['a', 'b', 'c']);
    expect(deplacerElement(['a', 'b', 'c'], 2, 1)).toEqual(['a', 'b', 'c']);
  });

  it('valide identite_etablissement (nom, site web, facebook, changement effectif)', () => {
    expect(
      erreurIdentiteEtablissement(
        {
          nom: 'Groupe Scolaire Bicala',
          sigle: 'GSB',
          typeEcole: 'privee',
          fondeeEn: 2004,
          siteWeb: 'https://bicala.cg',
          facebookUrl: 'https://facebook.com/bicala',
          facebookPublic: true,
        },
        BASE_ETAB,
      ),
    ).toBeNull();

    expect(erreurIdentiteEtablissement({ ...BASE_ETAB }, BASE_ETAB)).toBeTruthy();
    expect(erreurIdentiteEtablissement({ ...BASE_ETAB, nom: '   ' }, BASE_ETAB)).toBeTruthy();
    expect(
      erreurIdentiteEtablissement({ ...BASE_ETAB, siteWeb: 'javascript:alert(1)' }, BASE_ETAB),
    ).toBeTruthy();
    expect(
      erreurIdentiteEtablissement(
        { ...BASE_ETAB, facebookUrl: 'https://twitter.com/bicala', facebookPublic: true },
        BASE_ETAB,
      ),
    ).toBeTruthy();
  });

  it('sérialise proprement au format SQL attendu', () => {
    expect(
      versSqlIdentiteEtablissement({
        nom: '  Bicala  ',
        sigle: '  GSB ',
        typeEcole: 'privee',
        fondeeEn: 2004,
        siteWeb: ' https://bicala.cg ',
        facebookUrl: '  ',
        facebookPublic: true,
      }),
    ).toEqual({
      name: 'Bicala',
      acronym: 'GSB',
      kind: 'privee',
      founded_year: 2004,
      website_url: 'https://bicala.cg',
      facebook_url: null,
      facebook_public: false,
    });

    expect(versSqlIdentiteSite({ etiquette: '  Plateau  ' })).toEqual({ label: 'Plateau' });
    expect(versSqlIdentiteSite({ etiquette: '   ' })).toEqual({ label: null });
    expect(versSqlLogoPropose({ action: 'retirer' })).toEqual({ action: 'retirer' });
    expect(
      versSqlLocalisationProposee({
        mode: 'point',
        divisionId: null,
        quartier: 'Plateau',
        repere: null,
        indications: null,
        latitude: -4.2715,
        longitude: 15.2725,
        gpsUtilise: false,
      }),
    ).toEqual({
      mode: 'point',
      division_id: null,
      neighbourhood: 'Plateau',
      landmark: null,
      directions_note: null,
      latitude: -4.2715,
      longitude: 15.2725,
      gps_used: false,
    });
  });
});
