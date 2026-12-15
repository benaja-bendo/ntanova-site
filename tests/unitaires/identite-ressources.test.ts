// Ticket 316 : ce que Contact prérempli, la donnée de Contribution et le QR écrivent d'une école, et la preuve qu'ils disent encore vrai
// quand `updated_at` a avancé pour une autre raison (horaires, numéro public de contact, équipements, logo). Ce qui est protégé ici :
// l'identité ne bouge que pour ce que ces trois ressources écrivent, jamais pour le reste ; la preuve n'assouplit rien (une date absente
// ou invalide, une empreinte absente, vide ou différente : aucune preuve) ; la lecture de la visite se borne à ces colonnes.
import { afterEach, describe, expect, it, vi } from 'vitest';
import { lireIdentitesPubliees } from '../../src/infra/supabase/fiche-ciblee';
import {
  empreinteDIdentite,
  preuveDeFiche,
  identiteDeLigne,
  type LigneDIdentite,
} from '../../src/modele/identite-ressources';
import {
  contactPrerempliServi,
  RESSOURCES_D_IDENTITE,
  ressourceDIdentiteFraiche,
  ressourceFraiche,
} from '../../src/modele/publication';

const U0 = '2026-12-13T10:00:00.123456+00:00';
const U1 = '2026-12-13T10:05:00.654321+00:00';
const LIGNE: LigneDIdentite = {
  id: 'campus-a',
  public_number: 482913,
  institution_name: 'École A',
  label: null,
  slug: 'ecole-a',
  neighbourhood: 'Quartier exemple',
  division_id: 'division-a',
  division_names: ['Congo', 'Pointe-Noire', 'Tié-Tié'],
  verification_state: 'verifiee',
};

describe('l’identité d’une école, telle que Contact, Contribution et le QR l’écrivent', () => {
  it('ne bouge pas pour ce que ces trois ressources n’écrivent pas', () => {
    const reference = identiteDeLigne(LIGNE);
    const ailleurs = {
      ...LIGNE,
      updated_at: U1,
      shifts: ['matin', 'soir'],
      shifts_revision: U1,
      public_phone: '242060000000',
      contact_revision: U1,
      facts: [{ code: 'cantine' }],
      logo: 'medias/autre-logo',
    } as LigneDIdentite;
    expect(identiteDeLigne(ailleurs)).toBe(reference);
    // Hors « vérifiée », l'état ne dit rien de plus que le motif « compléter ».
    const a = identiteDeLigne({ ...LIGNE, verification_state: 'relevee' });
    expect(identiteDeLigne({ ...LIGNE, verification_state: 'declaree' })).toBe(a);
    expect(a).not.toBe(reference);
    // Les valeurs vides s'écrivent d'une seule façon.
    expect(identiteDeLigne({ ...LIGNE, label: undefined as unknown as null })).toBe(reference);
    expect(identiteDeLigne({ ...LIGNE, neighbourhood: undefined as unknown as null })).toBe(
      identiteDeLigne({ ...LIGNE, neighbourhood: null }),
    );
    expect(identiteDeLigne({ ...LIGNE, division_names: null })).toBe(
      identiteDeLigne({ ...LIGNE, division_names: [] }),
    );
  });

  it.each<[string, Partial<LigneDIdentite>]>([
    ['le numéro public', { public_number: 482914 }],
    ['l’identifiant du campus', { id: 'campus-b' }],
    ['le nom', { institution_name: 'École B' }],
    ['l’étiquette', { label: 'Annexe' }],
    ['le quartier', { neighbourhood: 'Autre quartier' }],
    ['l’adresse de la fiche', { slug: 'ecole-b' }],
    ['la division', { division_id: 'division-b' }],
    ['un nom de division', { division_names: ['Congo', 'Pointe-Noire', 'Ngoyo'] }],
    ['l’ordre des divisions', { division_names: ['Congo', 'Tié-Tié', 'Pointe-Noire'] }],
    ['une division en moins', { division_names: ['Congo', 'Pointe-Noire'] }],
    ['« vérifiée » (le motif de Contact)', { verification_state: 'relevee' }],
  ])('bouge pour %s', (_, changement) => {
    expect(identiteDeLigne({ ...LIGNE, ...changement })).not.toBe(identiteDeLigne(LIGNE));
  });

  it('distingue les découpages : une étiquette n’est pas un quartier, deux noms ne sont pas un seul', () => {
    const a = identiteDeLigne({ ...LIGNE, label: 'Annexe', neighbourhood: null });
    const b = identiteDeLigne({ ...LIGNE, label: null, neighbourhood: 'Annexe' });
    expect(a).not.toBe(b);
    const c = identiteDeLigne({ ...LIGNE, division_names: ['Pointe-Noire', 'Tié-Tié'] });
    const d = identiteDeLigne({ ...LIGNE, division_names: ['Pointe-NoireTié-Tié'] });
    expect(c).not.toBe(d);
  });

  it('s’empreint en 32 signes hexadécimaux, stables et distincts', async () => {
    const e = await empreinteDIdentite(identiteDeLigne(LIGNE));
    expect(e).toMatch(/^[0-9a-f]{32}$/);
    expect(await empreinteDIdentite(identiteDeLigne(LIGNE))).toBe(e);
    expect(await empreinteDIdentite(identiteDeLigne({ ...LIGNE, slug: 'ecole-b' }))).not.toBe(e);
    // SHA-256, tronqué à ses seize premiers octets.
    expect(await empreinteDIdentite('abc')).toBe('ba7816bf8f01cfea414140de5dae2223');
  });
});

describe('la preuve qu’une ressource d’identité dit encore vrai', () => {
  it('ne vaut que pour contact, contribution et QR', () => {
    expect([...RESSOURCES_D_IDENTITE].sort()).toEqual(['contact', 'contribution', 'qr']);
  });

  type Preuve = {
    majConstruite?: string | null | undefined;
    majBase?: string | null | undefined;
    identiteConstruite?: string | null | undefined;
    identiteBase?: string | null | undefined;
  };
  const I = 'a'.repeat(32);
  const J = 'b'.repeat(32);
  const MICRO = '2026-12-13T10:00:00.123457+00:00';
  it.each<[string, Preuve, boolean]>([
    [
      'dates identiques, sans identité : la date suffit, comme avant',
      { majConstruite: U0, majBase: U0 },
      true,
    ],
    [
      'dates identiques, identités différentes : la date suffit, comme avant',
      { majConstruite: U0, majBase: U0, identiteConstruite: I, identiteBase: J },
      true,
    ],
    [
      'date avancée, identité inchangée',
      { majConstruite: U0, majBase: U1, identiteConstruite: I, identiteBase: I },
      true,
    ],
    [
      'une microseconde d’écart, identité inchangée',
      { majConstruite: U0, majBase: MICRO, identiteConstruite: I, identiteBase: I },
      true,
    ],
    [
      'date avancée, identité changée',
      { majConstruite: U0, majBase: U1, identiteConstruite: I, identiteBase: J },
      false,
    ],
    [
      'date avancée, aucune identité construite',
      { majConstruite: U0, majBase: U1, identiteBase: I },
      false,
    ],
    [
      'date avancée, identité construite vide',
      { majConstruite: U0, majBase: U1, identiteConstruite: '', identiteBase: '' },
      false,
    ],
    [
      'date avancée, identité de la base non lue',
      { majConstruite: U0, majBase: U1, identiteConstruite: I, identiteBase: null },
      false,
    ],
    [
      'date de la base absente',
      { majConstruite: U0, majBase: null, identiteConstruite: I, identiteBase: I },
      false,
    ],
    [
      'date de la base invalide',
      { majConstruite: U0, majBase: 'invalide', identiteConstruite: I, identiteBase: I },
      false,
    ],
    [
      'date construite absente',
      { majConstruite: undefined, majBase: U1, identiteConstruite: I, identiteBase: I },
      false,
    ],
    [
      'date construite invalide',
      { majConstruite: 'invalide', majBase: U1, identiteConstruite: I, identiteBase: I },
      false,
    ],
    [
      'deux dates invalides et identiques',
      { majConstruite: 'invalide', majBase: 'invalide', identiteConstruite: I, identiteBase: I },
      false,
    ],
  ])('%s', (_, o, attendu) => {
    const entree = {
      majConstruite: undefined,
      majBase: undefined,
      identiteConstruite: undefined,
      identiteBase: undefined,
      ...o,
    };
    expect(ressourceDIdentiteFraiche(entree)).toBe(attendu);
    // Jamais plus souple que la date quand l'identité n'a pas bougé de façon prouvée, jamais plus stricte que la date seule.
    if (ressourceFraiche(entree)) expect(ressourceDIdentiteFraiche(entree)).toBe(true);
  });

  const ressources = new Set(['/contact/fiche/482913/', '/contribuer/fiche/482913.json']);
  const sain = {
    numero: '482913',
    ressources,
    majConstruite: U0,
    majBase: U0,
    identiteConstruite: I,
    identiteBase: I,
  };
  it.each<[string, Partial<Parameters<typeof contactPrerempliServi>[0]>, boolean]>([
    ['rien n’a bougé', {}, true],
    ['des horaires changés : la date avance, l’identité reste', { majBase: U1 }, true],
    ['le nom changé', { majBase: U1, identiteBase: J }, false],
    [
      'école rétablie ou nouvelle : sa page n’est pas construite',
      { ressources: new Set(['/contact/fiche/731590/']) },
      false,
    ],
    ['aucun recensement des ressources (manifeste d’avant)', { ressources: undefined }, false],
    [
      'aucune identité construite, date avancée',
      { majBase: U1, identiteConstruite: undefined },
      false,
    ],
    ['base illisible : identité non lue, date avancée', { majBase: U1, identiteBase: null }, false],
  ])('le lien vers la page préremplie : %s', (_, changement, attendu) => {
    expect(contactPrerempliServi({ ...sain, ...changement })).toBe(attendu);
  });
});

describe('la lecture de l’identité à la visite', () => {
  afterEach(() => vi.unstubAllGlobals());
  const base = { url: 'https://base.exemple', cle: 'cle-publique' };

  it('lit une fois les seules colonnes de l’identité, pour ce numéro seul', async () => {
    const appels: string[] = [];
    vi.stubGlobal('fetch', async (url: string) => {
      appels.push(url);
      return new Response(JSON.stringify([LIGNE]), { status: 200 });
    });
    const lues = await lireIdentitesPubliees(base, [482913]);
    expect(appels).toHaveLength(1);
    const adresse = new URL(appels[0]!);
    expect(adresse.pathname).toBe('/rest/v1/public_campuses');
    // Exactement les colonnes de la ligne d'identité, ni plus ni moins.
    expect(adresse.searchParams.get('select')!.split(',').sort()).toEqual(
      Object.keys(LIGNE).sort(),
    );
    expect(adresse.searchParams.get('public_number')).toBe('in.(482913)');
    expect([...lues]).toEqual([[482913, identiteDeLigne(LIGNE)]]);
  });

  it('n’interroge rien sans numéro ; ne garde que les numéros demandés ; une école non publiée n’y est pas', async () => {
    const fetchSimule = vi.fn(async () => new Response(JSON.stringify([LIGNE]), { status: 200 }));
    vi.stubGlobal('fetch', fetchSimule);
    expect((await lireIdentitesPubliees(base, [])).size).toBe(0);
    expect(fetchSimule).not.toHaveBeenCalled();
    expect((await lireIdentitesPubliees(base, [731590])).size).toBe(0);
    vi.stubGlobal('fetch', async () => new Response('[]', { status: 200 }));
    expect((await lireIdentitesPubliees(base, [482913])).size).toBe(0);
  });

  it('toute réponse autre que 200 est une erreur, jamais une identité', async () => {
    vi.stubGlobal('fetch', async () => new Response('{}', { status: 503 }));
    await expect(lireIdentitesPubliees(base, [482913])).rejects.toThrow('503');
  });
});

describe('page calculée après une première publication des horaires', () => {
  const origine = identiteDeLigne(LIGNE);
  it.each([
    { institution_name: 'Nouveau nom' },
    { label: 'Site annexe' },
    { neighbourhood: 'Autre quartier' },
    { verification_state: 'relevee' },
  ])('invalide la copie à slug et date constants pour %o', async (changement) => {
    const nouvelle = identiteDeLigne({ ...LIGNE, ...changement });
    expect(await preuveDeFiche(nouvelle, U1, true)).not.toBe(
      await preuveDeFiche(origine, U1, true),
    );
  });
  it('distingue le retour du préremplissage et une nouvelle version des horaires', async () => {
    const preuve = await preuveDeFiche(origine, U1, true);
    expect(await preuveDeFiche(origine, U1, false)).not.toBe(preuve);
    expect(await preuveDeFiche(origine, U0, true)).not.toBe(preuve);
    expect(await preuveDeFiche(origine, U1, true)).toBe(preuve);
  });
});
