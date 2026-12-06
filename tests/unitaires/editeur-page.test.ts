import { describe, expect, it } from 'vitest';
import {
  dansLeCongo,
  deplacerElement,
  distanceMetres,
  erreurEnseignement,
  erreurIdentiteEtablissement,
  erreurPlacesEffectifs,
  versSqlEnseignement,
  versSqlIdentiteEtablissement,
  versSqlIdentiteSite,
  versSqlLocalisationProposee,
  versSqlLogoPropose,
  versSqlPlacesEffectifs,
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

  it('valide et sérialise enseignement (cycles, langues, séries)', () => {
    const base = {
      cycles: ['college' as const],
      programme: null,
      langues: ['francais' as const],
      series: [],
    };
    const propose = {
      cycles: ['lycee' as const, 'college' as const],
      programme: '  Programme congolais  ',
      langues: ['anglais' as const, 'francais' as const],
      series: [
        {
          cycle: 'lycee' as const,
          titre: '  Série C  ',
          serieBac: 'c' as const,
          diplome: 'bac' as const,
          rythmes: ['jour' as const],
        },
      ],
    };
    expect(erreurEnseignement(propose, base)).toBeNull();
    expect(erreurEnseignement({ ...base }, base)).toBeTruthy();
    expect(erreurEnseignement({ ...base, cycles: [] }, base)).toBeTruthy();
    expect(versSqlEnseignement(propose)).toEqual({
      cycles: ['college', 'lycee'],
      curriculum_note: 'Programme congolais',
      teaching_languages: ['anglais', 'francais'],
      series: [
        {
          cycle: 'lycee',
          title: 'Série C',
          bac_track: 'c',
          diploma: 'bac',
          rhythms: ['jour'],
        },
      ],
    });
  });

  it('valide et sérialise places_effectifs (opt-in, précision autre)', () => {
    const base = {
      afficherPlacesPublic: false,
      afficherEffectifsPublic: false,
      places: [],
      effectifs: [],
    };
    const propose = {
      afficherPlacesPublic: true,
      afficherEffectifsPublic: true,
      places: [
        {
          cycle: 'lycee' as const,
          classe: ' Seconde C ',
          etat: 'disponibles' as const,
          precision: 'Rentrée octobre',
        },
      ],
      effectifs: [
        {
          cycle: 'college' as const,
          classe: '6e',
          tranche: '20_a_34' as const,
          precision: null,
        },
      ],
    };
    expect(erreurPlacesEffectifs(propose, base, ['college', 'lycee'])).toBeNull();
    expect(
      erreurPlacesEffectifs(
        {
          ...propose,
          places: [{ cycle: 'lycee', classe: '1re', etat: 'autre', precision: null }],
        },
        base,
        ['college', 'lycee'],
      ),
    ).toBeTruthy();
    expect(versSqlPlacesEffectifs(propose)).toEqual({
      show_openings_public: true,
      show_class_sizes_public: true,
      openings: [
        {
          cycle: 'lycee',
          level_label: 'Seconde C',
          state: 'disponibles',
          detail: 'Rentrée octobre',
        },
      ],
      class_sizes: [
        {
          cycle: 'college',
          level_label: '6e',
          band: '20_a_34',
          detail: null,
        },
      ],
    });
  });
});
