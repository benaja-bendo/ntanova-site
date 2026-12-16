import {
  adresseAutorisee,
  analyserFiche,
  cheminDeFicheValide,
  estEcoleDeTest,
  jouerLaRecette,
  MARQUE_TEST,
} from '../../outils/recette/recette-en-ligne.mjs';
import {
  jouerSurNavigateur,
  NAVIGATEURS,
  verifierApresAnnulation,
} from '../../outils/recette/navigateurs-recette.mjs';
import { describe, expect, it } from 'vitest';

/**
 * Lot 3c (ticket 316) : la recette en ligne ne rejoue que sur l'école de test, refuse toute adresse inconnue, et sait être rouge.
 * Ici contre un FAUX site en mémoire (rapide, sans réseau) ; la même recette est jouée contre Wrangler par
 * `outils/recette/repetition-recette-en-ligne.mjs` (journaux du lot).
 */

describe('les adresses où la recette peut jouer', () => {
  const permise = (a: string, production = false) => adresseAutorisee(a, { production }).ok;
  it('accepte le local avec son port et le Worker d’essai ciblé', () => {
    expect(permise('http://127.0.0.1:4491')).toBe(true);
    expect(permise('http://localhost:8787')).toBe(true);
    expect(permise('https://publication-essai.ntanova.com')).toBe(true);
  });
  it('refuse tout le reste, dont les sites réels sans accord explicite', () => {
    for (const a of [
      'https://ntanova.com',
      'https://essai.ntanova.com',
      'https://www.ntanova.com',
      'http://127.0.0.1',
      'https://127.0.0.1:4491',
      'http://publication-essai.ntanova.com',
      'https://publication-essai.ntanova.com:8443',
      'https://publication-essai.ntanova.com.exemple.invalid',
      'https://publication-essai.ntanova.com@exemple.invalid',
      'https://exemple.invalid',
      'ftp://publication-essai.ntanova.com',
      'https://publication-essai.ntanova.com/ecoles/',
      'https://publication-essai.ntanova.com/?x=1',
      '',
      'pas une adresse',
    ])
      expect(permise(a), a).toBe(false);
  });
  it('n’ouvre ntanova.com qu’avec l’accord explicite', () => {
    expect(permise('https://ntanova.com', true)).toBe(true);
    expect(permise('https://essai.ntanova.com', true)).toBe(false);
  });
  it('ne reconnaît que des adresses de fiche', () => {
    expect(cheminDeFicheValide('/ecoles/ecole-test-12/')).toBe(true);
    for (const c of [
      '/ecoles/',
      '/admin/',
      '/ecoles/x/',
      '/ecoles/a-12',
      '/ecoles/../a-12/',
      'https://x.invalid/ecoles/a-12/',
      '/ecoles/a b-12/',
    ])
      expect(cheminDeFicheValide(c), c).toBe(false);
  });
});

/** Un faux site : une école de test, un témoin, une voisine qui la cite, une photo, et des gestes qui changent ce que le site montre. */
function fauxSite({
  gestesIgnores = false,
  vieillesEtiquettes = false,
  voisineFigee = false,
  voisineGardeLAncienLien = false,
  photoToujoursServie = false,
  temoinCiteLEcole = false,
} = {}) {
  const etat = {
    horaires: 'matin',
    retiree: false,
    nom: `${MARQUE_TEST} École de recette`,
    slug: 'ecole-de-recette',
    anciens: [] as string[],
    revision: 1,
    photo: true,
  };
  const numero = 7;
  const chemin = () => `/ecoles/${etat.slug}-${numero}/`;
  const etag = () => `W/"${etat.revision}-${etat.nom}-${etat.horaires}"`;
  const page = () =>
    `<html><head><title>${etat.nom} · NTanova</title><link rel="canonical" href="https://exemple.invalid${chemin()}">` +
    `<script type="application/ld+json">${JSON.stringify({ '@type': 'School', name: etat.nom })}</script></head>` +
    `<body data-revision-horaires="r${etat.revision}" data-horaires-servis="${etat.horaires}">` +
    `${etat.photo ? '<img src="/medias/photo-test.webp">' : ''}` +
    `<a href="/">Accueil</a><a href="/ecoles/">Les écoles</a><a href="/ecoles/voisine-5/">Voisine</a></body></html>`;
  const voisine = () =>
    `<html><head><title>Voisine · NTanova</title></head><body><a href="/">Accueil</a>${
      etat.retiree && !voisineFigee
        ? ''
        : `<a href="${voisineFigee || voisineGardeLAncienLien ? '/ecoles/ecole-de-recette-7/' : chemin()}">École proche</a>`
    }</body></html>`;
  const temoin = `<html><head><title>École témoin · NTanova</title></head><body><a href="/">Accueil</a>${
    temoinCiteLEcole ? `<a href="${chemin()}">Proche</a>` : ''
  }</body></html>`;
  const lire = (async (url: string, init?: RequestInit) => {
    const { pathname } = new URL(url);
    const entetes = new Headers(init?.headers);
    if (pathname === '/' || pathname === '/ecoles/')
      return new Response('<html></html>', { status: 200 });
    if (pathname === '/medias/photo-test.webp')
      return etat.photo || photoToujoursServie
        ? new Response('x', { status: 200 })
        : new Response('', { status: 404 });
    if (pathname === '/ecoles/temoin-3/')
      return new Response(temoin, { status: 200, headers: { etag: 'W/"t"' } });
    if (pathname === '/ecoles/voisine-5/')
      return new Response(voisine(), { status: 200, headers: { etag: 'W/"v"' } });
    if (pathname === chemin()) {
      if (etat.retiree) {
        if (vieillesEtiquettes && entetes.get('if-none-match'))
          return new Response(null, { status: 304 });
        return new Response('', { status: 404 });
      }
      if (entetes.get('if-none-match') === etag()) return new Response(null, { status: 304 });
      return new Response(page(), {
        status: 200,
        headers: { etag: etag(), 'x-ntanova-fiche': 'calculee' },
      });
    }
    if (etat.anciens.includes(pathname))
      return new Response(null, {
        status: 307,
        headers: { location: chemin(), 'cache-control': 'no-store' },
      });
    return new Response('', { status: 404 });
  }) as unknown as typeof fetch;
  const bouger = (f: () => void) => (gestesIgnores ? undefined : f());
  const pilote = {
    horaires: async () =>
      bouger(() => {
        etat.horaires = etat.horaires === 'matin' ? 'matin,soir' : 'matin';
        etat.revision += 1;
      }),
    retirer: async () =>
      bouger(() => {
        etat.retiree = true;
        etat.revision += 1;
      }),
    retablir: async () =>
      bouger(() => {
        etat.retiree = false;
        etat.revision += 1;
      }),
    renommer: async (nom: string) => {
      bouger(() => {
        etat.anciens.push(chemin());
        etat.nom = nom;
        etat.slug = 'ecole-renommee';
        etat.revision += 1;
      });
      return { chemin: chemin() };
    },
    retirerPhoto: async () => bouger(() => (etat.photo = false)),
  };
  return { lire, pilote, etat };
}
const rapide = { publication: 400, retrait: 400, retablissement: 400, nom: 400, photo: 400 };
const jouer = (site: ReturnType<typeof fauxSite>, options: Record<string, unknown> = {}) =>
  jouerLaRecette({
    adresse: 'http://127.0.0.1:4491',
    ecole: '/ecoles/ecole-de-recette-7/',
    temoin: '/ecoles/temoin-3/',
    pilote: site.pilote,
    lire: site.lire,
    journal: () => undefined,
    pasMs: 5,
    delais: rapide,
    ...options,
  });

type Constat = { etat: string; texte: string };
const echecsDe = (r: { constats: Constat[] }, debut: string) =>
  r.constats.filter((c) => c.etat === 'ÉCHEC' && c.texte.startsWith(debut));

describe('la recette contre un faux site', () => {
  it('est verte quand le site publie, retire, rétablit, renomme et retire la photo comme il le doit', async () => {
    const r = await jouer(fauxSite());
    expect(r.constats.filter((c: Constat) => c.etat === 'ÉCHEC')).toEqual([]);
    expect(r.constats.filter((c: Constat) => c.etat === 'ATTENTE')).toEqual([]);
    expect(r.vert).toBe(true);
    // Les cinq gestes ont chacun leur constat : jamais verte sans avoir regardé.
    for (const debut of ['Horaires', 'Retrait', 'Rétablissement', 'Nom changé', 'Photo', 'Voisine'])
      expect(
        r.constats.some((c: Constat) => c.etat === 'OK' && c.texte.startsWith(debut)),
        debut,
      ).toBe(true);
  });

  it('reste en attente, sans rien affirmer, quand le pilote ne sait pas retirer la photo', async () => {
    const site = fauxSite();
    const sansPhoto = { ...site.pilote, retirerPhoto: undefined };
    const r = await jouer(site, { pilote: sansPhoto });
    expect(r.vert).toBe(true);
    expect(
      r.constats.some((c: Constat) => c.etat === 'ATTENTE' && c.texte.startsWith('Photo')),
    ).toBe(true);
    expect(r.constats.some((c: Constat) => c.etat === 'OK' && c.texte.startsWith('Photo'))).toBe(
      false,
    );
  });

  it('est rouge quand les horaires ne changent jamais à l’adresse de la fiche', async () => {
    const r = await jouer(fauxSite({ gestesIgnores: true }));
    expect(r.vert).toBe(false);
    expect(echecsDe(r, 'Horaires').length).toBeGreaterThan(0);
  });

  it('est rouge quand une page déjà lue se resserre après le retrait (ancienne étiquette : 304)', async () => {
    const r = await jouer(fauxSite({ vieillesEtiquettes: true }));
    expect(r.vert).toBe(false);
    expect(echecsDe(r, 'Retrait').length).toBeGreaterThan(0);
  });

  it('est rouge quand la fiche d’une école voisine cite encore l’école retirée', async () => {
    const r = await jouer(fauxSite({ voisineFigee: true }));
    expect(r.vert).toBe(false);
    expect(echecsDe(r, 'Voisine').length).toBeGreaterThan(0);
  });

  it('accepte une voisine qui garde l’ancien lien après un changement de nom, tant que ce lien renvoie à la nouvelle adresse', async () => {
    const r = await jouer(fauxSite({ voisineGardeLAncienLien: true }));
    expect(r.constats.filter((c: Constat) => c.etat === 'ÉCHEC')).toEqual([]);
    expect(r.vert).toBe(true);
    expect(r.mesures.voisineNom).toMatchObject({
      citeNouvelle: false,
      citeAncienne: true,
      ancienLienRenvoie: true,
    });
  });

  it('est rouge quand la photo retirée reste servie à son adresse', async () => {
    const r = await jouer(fauxSite({ photoToujoursServie: true }));
    expect(r.vert).toBe(false);
    expect(echecsDe(r, 'Photo').length).toBeGreaterThan(0);
  });

  it('refuse un témoin qui cite l’école de test : il changerait à bon droit', async () => {
    const site = fauxSite({ temoinCiteLEcole: true });
    await expect(jouer(site)).rejects.toThrow(/cite l'école de test/);
  });
});

describe('ce que la recette refuse avant tout geste', () => {
  const pilotePiege = () => {
    const appels: string[] = [];
    const piege = (nom: string) => async () => {
      appels.push(nom);
    };
    return {
      appels,
      pilote: {
        horaires: piege('horaires'),
        retirer: piege('retirer'),
        retablir: piege('retablir'),
        renommer: async () => (appels.push('renommer'), { chemin: '/ecoles/x-1/' }),
      },
    };
  };
  const pageSans = (titre: string) =>
    `<html><head><title>${titre}</title></head><body></body></html>`;
  const lireFixe = (pages: Record<string, string>) =>
    (async (url: string) => {
      const p = pages[new URL(url).pathname];
      return p === undefined
        ? new Response('', { status: 404 })
        : new Response(p, { status: 200, headers: { etag: 'W/"x"' } });
    }) as unknown as typeof fetch;
  const base = { adresse: 'http://127.0.0.1:4491', journal: () => undefined, pasMs: 1 };

  it('une école qui ne porte pas la marque de test : refusée, aucun geste posé', async () => {
    const { appels, pilote } = pilotePiege();
    const lire = lireFixe({
      '/ecoles/vraie-ecole-9/': pageSans('Vraie école · NTanova'),
      '/ecoles/temoin-3/': pageSans('Témoin'),
    });
    await expect(
      jouerLaRecette({
        ...base,
        ecole: '/ecoles/vraie-ecole-9/',
        temoin: '/ecoles/temoin-3/',
        pilote,
        lire,
      }),
    ).rejects.toThrow(/ne porte pas la marque/);
    expect(appels).toEqual([]);
  });
  it('un témoin qui est lui-même une école de test : refusé', async () => {
    const { appels, pilote } = pilotePiege();
    const lire = lireFixe({
      '/ecoles/a-1/': pageSans(`${MARQUE_TEST} A`),
      '/ecoles/b-2/': pageSans(`${MARQUE_TEST} B`),
    });
    await expect(
      jouerLaRecette({ ...base, ecole: '/ecoles/a-1/', temoin: '/ecoles/b-2/', pilote, lire }),
    ).rejects.toThrow(/témoin porte la marque/);
    expect(appels).toEqual([]);
  });
  it('la même école en test et en témoin, une adresse inconnue, un chemin qui n’est pas une fiche : refusés', async () => {
    const { appels, pilote } = pilotePiege();
    const lire = lireFixe({});
    await expect(
      jouerLaRecette({ ...base, ecole: '/ecoles/a-1/', temoin: '/ecoles/a-1/', pilote, lire }),
    ).rejects.toThrow(/la même/);
    await expect(
      jouerLaRecette({
        ...base,
        adresse: 'https://exemple.invalid',
        ecole: '/ecoles/a-1/',
        temoin: '/ecoles/b-2/',
        pilote,
        lire,
      }),
    ).rejects.toThrow(/Adresse inconnue/);
    await expect(
      jouerLaRecette({ ...base, ecole: '/admin/', temoin: '/ecoles/b-2/', pilote, lire }),
    ).rejects.toThrow(/adresse de fiche/);
    expect(appels).toEqual([]);
  });
  it('une école de test qui ne répond pas 200 : refusée', async () => {
    const { appels, pilote } = pilotePiege();
    await expect(
      jouerLaRecette({
        ...base,
        ecole: '/ecoles/a-1/',
        temoin: '/ecoles/b-2/',
        pilote,
        lire: lireFixe({}),
      }),
    ).rejects.toThrow(/répond 404/);
    expect(appels).toEqual([]);
  });
});

describe('la lecture d’une fiche', () => {
  it('lit titre, adresse canonique, données structurées, liens, images et horaires', () => {
    const a = analyserFiche(
      '<html><head><title>X &amp; Y · NTanova</title><link rel="canonical" href="https://e.invalid/ecoles/x-1/">' +
        '<script type="application/ld+json">{"@type":"School","name":"X &amp; Y"}</script></head>' +
        '<body data-revision-horaires="r9" data-horaires-servis="matin,soir"><img src="/medias/a.webp"><a href="/ecoles/">L</a><a href="/_astro/x.css">c</a></body></html>',
    );
    expect(a.titre).toBe('X & Y · NTanova');
    expect(a.canonique).toBe('https://e.invalid/ecoles/x-1/');
    expect(a.donnees[0].name).toBe('X & Y');
    expect(a.liens).toEqual(['/ecoles/']);
    expect(a.images).toEqual(['/medias/a.webp']);
    expect(a.revision).toBe('r9');
    expect(a.horaires).toBe('matin,soir');
    expect(estEcoleDeTest(`<title>${MARQUE_TEST} A</title>`)).toBe(true);
    expect(estEcoleDeTest('<title>A</title>')).toBe(false);
  });
});

describe('la recette des navigateurs', () => {
  const base = {
    ecole: '/ecoles/test-ntanova-ecole-1/',
    temoin: '/ecoles/ecole-2/',
    pilote: {},
    nouveauNom: '[Test NTanova] École renommée',
  };
  it('ne joue qu’en local : le Worker d’essai ciblé, les sites réels et toute adresse hors du poste sont refusés avant de lancer un navigateur', async () => {
    for (const adresse of [
      'https://publication-essai.ntanova.com',
      'https://ntanova.com',
      'https://essai.ntanova.com',
      'http://exemple.invalid:4491',
      'http://127.0.0.1',
      '',
    ])
      await expect(jouerSurNavigateur({ ...base, cle: 'chromium', adresse })).rejects.toThrow(
        /qu’en local/,
      );
  });
  it('refuse un navigateur inconnu', async () => {
    await expect(
      // @ts-expect-error : une clé qui n'existe pas
      jouerSurNavigateur({ ...base, cle: 'netscape', adresse: 'http://127.0.0.1:4491' }),
    ).rejects.toThrow(/inconnu/);
  });
  it('ne connaît que deux navigateurs prêts à l’emploi, sans rien télécharger', () => {
    expect(Object.keys(NAVIGATEURS)).toEqual(['chromium', 'chrome']);
  });
  it('l’examen après l’annulation ne joue lui aussi qu’en local, avec un navigateur et un mode connus', async () => {
    const o = {
      cle: 'chromium' as const,
      adresse: 'http://127.0.0.1:4491',
      mode: 'aucun' as const,
      retirees: ['/ecoles/a-1/'],
      ancienne: '/ecoles/b-2/',
      nouvelle: '/ecoles/c-2/',
      titreNouveau: 'C',
    };
    await expect(verifierApresAnnulation({ ...o, adresse: 'https://ntanova.com' })).rejects.toThrow(
      /qu’en local/,
    );
    await expect(
      verifierApresAnnulation({ ...o, adresse: 'https://publication-essai.ntanova.com' }),
    ).rejects.toThrow(/qu’en local/);
    // @ts-expect-error : un navigateur qui n'existe pas
    await expect(verifierApresAnnulation({ ...o, cle: 'netscape' })).rejects.toThrow(/inconnu/);
    // @ts-expect-error : un mode qui n'existe pas
    await expect(verifierApresAnnulation({ ...o, mode: 'peut-etre' })).rejects.toThrow(
      /Mode inconnu/,
    );
  });
});
