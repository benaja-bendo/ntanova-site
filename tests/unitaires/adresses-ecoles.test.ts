import { afterEach, expect, it, vi } from 'vitest';
import { catalogueFaux } from '../../src/infra/faux/catalogue';
import { resoudreAdresse } from '../../src/infra/supabase/fiche-ciblee';
import { adressesDesEcoles, estPrefixeAncienneAdresse } from '../../src/modele/adresses-ecoles';
import { construireArbre, lienEcole } from '../../src/modele/geo-divisions';

afterEach(() => vi.unstubAllGlobals());

const chemin = ['congo', 'pointe-noire', 'tie-tie'];
const de = { chemin, slug: 'ancienne', numero: '400013' };
const site = { ...de, slug: 'ancienne-site-2' };

async function exemple() {
  const [modele] = await catalogueFaux.ecoles();
  const cible = { ...modele!, adresse: chemin, slug: 'gardee', numero: '400014' };
  const arbre = construireArbre(await catalogueFaux.divisions(), [cible]);
  return { arbre, ecoles: [cible], cible };
}

it('ne construit aucun renvoi disputé, même si le nom actuel est rencontré avant le nom historique', async () => {
  const o = await exemple();
  const routes = adressesDesEcoles({
    ...o,
    redirections: [],
    anciennesAdresses: [{ ...de, slug: o.cible.slug }],
  });
  for (const prefixe of ['tie-tie', chemin.join('/')])
    expect(routes.has(prefixe + '/gardee')).toBe(false);
  expect(routes.get('400014')).toMatchObject({ vers: lienEcole(o.cible) });
});

it('une fusion directe conserve les deux formes du dernier nom et les anciens noms attestés, en un saut', async () => {
  const o = await exemple();
  const routes = adressesDesEcoles({
    ...o,
    redirections: [{ de, versNumero: o.cible.numero }],
    anciennesAdresses: [site],
  });
  for (const slug of [de.slug, site.slug])
    for (const adresse of [slug + '-400013', 'tie-tie/' + slug, chemin.join('/') + '/' + slug])
      expect(routes.get(adresse)).toEqual({ genre: 'renvoi', vers: lienEcole(o.cible) });
  expect(routes.has('inconnu-400013')).toBe(false);
});

it('ne suit ni une chaîne ni une fusion vers une école retirée', async () => {
  const o = await exemple();
  const routes = adressesDesEcoles({
    ...o,
    redirections: [
      { de, versNumero: '400015' },
      { de: { ...de, numero: '400015', slug: 'autre' }, versNumero: o.cible.numero },
    ],
    anciennesAdresses: [site],
  });
  for (const c of ['400013', 'ancienne-400013', 'ancienne-site-2-400013', 'tie-tie/ancienne'])
    expect(routes.has(c)).toBe(false);
});

it('avec la résolution SQL V2, n’émet que les renvois prouvés vers une cible publiée, sans réattribution', async () => {
  const o = await exemple();
  const routes = adressesDesEcoles({
    ...o,
    redirections: [{ de, versNumero: o.cible.numero }],
    anciennesAdresses: [],
    resolutions: [
      {
        chemin: 'tie-tie/ancienne-site-2',
        genre: 'geographique',
        versNumero: o.cible.numero,
        versSlug: o.cible.slug,
      },
      {
        chemin: 'congo/pointe-noire/tie-tie/ancienne-site-2',
        genre: 'geographique',
        versNumero: o.cible.numero,
        versSlug: o.cible.slug,
      },
      {
        chemin: 'ancienne-site-2-400013',
        genre: 'numerotee',
        versNumero: o.cible.numero,
        versSlug: o.cible.slug,
      },
      // Cible non publiée dans cet instantané : jamais émise.
      {
        chemin: 'tie-tie/cible-absente',
        genre: 'geographique',
        versNumero: '400099',
        versSlug: 'absente',
      },
    ],
  });
  // Une adresse absente des résolutions SQL (ex. collision avec une école retirée) n'est jamais émise.
  expect(routes.has('tie-tie/gardee')).toBe(false);
  expect(routes.has('congo/pointe-noire/tie-tie/gardee')).toBe(false);
  expect(routes.has('tie-tie/cible-absente')).toBe(false);
  // Les anciens noms résolus du doublon fusionné mènent à la cible publiée.
  for (const nom of [
    'tie-tie/ancienne-site-2',
    'congo/pointe-noire/tie-tie/ancienne-site-2',
    'ancienne-site-2-400013',
  ])
    expect(routes.get(nom)).toEqual({ genre: 'renvoi', vers: lienEcole(o.cible) });
  // Le lien court du doublon fusionné mène à la cible avec aperçu.
  expect(routes.get('400013')).toMatchObject({ genre: 'renvoi', vers: lienEcole(o.cible) });
});

it('n’émet ni lien court ni renvoi pour un brouillon fusionné absent de public_campus_redirects et des résolutions SQL (B2)', async () => {
  const o = await exemple();
  const routes = adressesDesEcoles({
    ...o,
    redirections: [],
    anciennesAdresses: [],
    resolutions: [
      {
        chemin: 'tie-tie/gardee',
        genre: 'geographique',
        versNumero: o.cible.numero,
        versSlug: o.cible.slug,
      },
    ],
  });
  expect(routes.get('tie-tie/gardee')).toEqual({ genre: 'renvoi', vers: lienEcole(o.cible) });
  for (const absent of [
    '400090',
    'brouillon-400090',
    'tie-tie/brouillon',
    'congo/pointe-noire/tie-tie/brouillon',
  ])
    expect(routes.has(absent)).toBe(false);
});

it('reconnaît les préfixes d’anciennes adresses géographiques sans toucher aux autres chemins', () => {
  expect(estPrefixeAncienneAdresse('tie-tie/ancien-nom-libre')).toBe(true);
  expect(estPrefixeAncienneAdresse('ngoyo/ecole-a')).toBe(true);
  expect(estPrefixeAncienneAdresse('congo/pointe-noire/tie-tie/ancien-nom-libre')).toBe(true);
  expect(estPrefixeAncienneAdresse('congo/brazzaville/poto-poto/ecole-b')).toBe(true);
  expect(estPrefixeAncienneAdresse('inconnu')).toBe(false);
  expect(estPrefixeAncienneAdresse('pointe-noire/tie-tie')).toBe(false);
  expect(estPrefixeAncienneAdresse('tie-tie')).toBe(false);
});

it('resoudreAdresse interroge la vue SQL indexée et ferme en cas d’entrée invalide ou contradictoire', async () => {
  const appels: string[] = [];
  let reponse: unknown[] = [{ target_number: 400014, target_slug: 'nouveau' }];
  vi.stubGlobal('fetch', async (url: string) => {
    appels.push(url);
    return Response.json(reponse);
  });
  const base = { url: 'http://127.0.0.1:56421', cle: 'cle-essai' };
  expect(await resoudreAdresse(base, 'tie-tie/rang-site-2', 'geographique', 'rang-site-2')).toEqual(
    { numero: 400014, slug: 'nouveau' },
  );
  expect(appels[0]).toContain(
    'public_campus_address_resolutions?select=target_number,target_slug&kind=eq.geographique&lookup_slug=eq.rang-site-2&address_path=eq.tie-tie/rang-site-2',
  );
  // Entrée invalide : aucune requête réseau.
  expect(await resoudreAdresse(base, '../etc/passwd', 'geographique', 'passwd')).toBeNull();
  expect(appels).toHaveLength(1);
  // Deux cibles différentes dans la réponse : refus fermé.
  reponse = [
    { target_number: 400014, target_slug: 'nouveau' },
    { target_number: 400007, target_slug: 'autre' },
  ];
  expect(await resoudreAdresse(base, 'tie-tie/ambigu', 'geographique', 'ambigu')).toBeNull();
});
