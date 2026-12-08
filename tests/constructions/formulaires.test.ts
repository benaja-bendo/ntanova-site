// Des constructions entières du site, sur le faux catalogue, à la main : `pnpm test:constructions` (trois minutes). Deux preuves que ni
// un unitaire ni un parcours ne donnent (refonte, lot 3C) :
//   - les deux positions du réglage `PUBLIC_FORMULAIRES` ;
//   - un retrait de bout en bout (cas 35 du contrat) : ce qui est retiré est cherché dans CHAQUE fichier construit, avant puis après.
// Les constructions vont dans un dossier temporaire : `dist/`, celle que sert le poste du fondateur, n'est jamais touchée.
import { execFileSync } from 'node:child_process';
import { existsSync, mkdtempSync, readdirSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, relative } from 'node:path';
import { afterAll, beforeAll, describe, expect, it } from 'vitest';
import { RETRAIT_FAUX } from '../../src/infra/faux/catalogue';

const dossier = mkdtempSync(join(tmpdir(), 'ntanova-constructions-'));
afterAll(() => rmSync(dossier, { recursive: true, force: true }));

function construire(nom: string, env: Record<string, string>): string {
  const sortie = join(dossier, nom);
  execFileSync('pnpm', ['exec', 'astro', 'build', '--outDir', sortie], {
    env: {
      ...process.env,
      PUBLIC_ADAPTATEUR: 'faux',
      PUBLIC_WHATSAPP: '242000000000',
      PUBLIC_SUPABASE_URL: '',
      PUBLIC_SUPABASE_PUBLISHABLE_KEY: '',
      ...env,
    },
    stdio: ['ignore', 'ignore', 'inherit'],
  });
  return sortie;
}
function* fichiers(racine: string): Generator<string> {
  for (const e of readdirSync(racine, { withFileTypes: true })) {
    const chemin = join(racine, e.name);
    if (e.isDirectory()) yield* fichiers(chemin);
    else yield chemin;
  }
}
/** Chaque fichier public, son chemin et son contenu : pages, données, plans, images, scripts. Le faux serveur n'est pas une sortie. */
const sorties = (racine: string) =>
  [...fichiers(racine)]
    .map((f) => ({ chemin: relative(racine, f), contenu: readFileSync(f, 'latin1') }))
    .filter((s) => !s.contenu.includes('ntanova-faux-') && !/^(admin|relais)\//.test(s.chemin));
/** Les fichiers qui portent ce texte, dans leur nom ou dans leur contenu, sous ses écritures possibles. */
function ou(racine: string, texte: string): string[] {
  const utf8 = Buffer.from(texte, 'utf8').toString('latin1');
  const formes = [texte, utf8, encodeURIComponent(texte), JSON.stringify(utf8).slice(1, -1)];
  return sorties(racine)
    .filter((s) => formes.some((f) => s.chemin.includes(f) || s.contenu.includes(f)))
    .map((s) => s.chemin);
}
/** Un numéro tel qu'une page peut l'écrire. */
const ecritures = (numero: string) => {
  const n = numero.slice(3);
  return [
    numero,
    `${n.slice(0, 2)} ${n.slice(2, 5)} ${n.slice(5, 7)} ${n.slice(7)}`,
    n.replace(/(\d{2})(?=\d)/g, '$1 '),
    n,
  ];
};
const lire = (racine: string, chemin: string) => readFileSync(join(racine, chemin), 'utf8');

const LIENS = /href="\/(contact|contribuer)\/[^"]*"/g;
const LIENS_CONTRIBUER = /href="\/contribuer\/[^"]*"/g;
const PAGES = [
  'index.html',
  'ecoles/index.html',
  'ecoles/pointe-noire/index.html',
  'ecoles/complexe-scolaire-exemple-482913/index.html',
  'ecoles/groupe-scolaire-exemple-158427/index.html',
  'pour-les-ecoles/index.html',
  // Lot 5 (25/11) : la présentation des outils en préparation.
  'pour-les-ecoles/outils/index.html',
  'methode/index.html',
  'confidentialite/index.html',
  // Lot 4 (24/11) : les pages de confiance et « Toutes les villes ».
  'villes/index.html',
  'a-propos/index.html',
  'donnees/index.html',
];
const liens = (racine: string, page: string) =>
  [...new Set([...lire(racine, page).matchAll(LIENS)].map((m) => m[0].slice(6, -1)))].map((h) =>
    h.replaceAll('&amp;', '&').replaceAll('&#38;', '&'),
  );

describe('le réglage des formulaires', () => {
  let ferme = '';
  let ouvert = '';
  beforeAll(() => {
    ferme = construire('ferme', { PUBLIC_ESPACE_ECOLE: 'ferme' });
    // L'entrée de l'espace école (étape 8, 02/12) s'ouvre avec la même construction : deux réglages indépendants.
    ouvert = construire('ouvert', { PUBLIC_FORMULAIRES: 'ouverts', PUBLIC_ESPACE_ECOLE: 'ouvert' });
  });

  it('fermé, par défaut : les pages existent en « noindex » ; aucun lien vers /contribuer/, Contact reste la porte vers NTanova', () => {
    for (const p of ['contact', 'contribuer', 'contact/liaison', 'contact/fiche/482913']) {
      expect(lire(ferme, `${p}/index.html`)).toContain('<meta name="robots" content="noindex"');
    }
    for (const s of sorties(ferme)) {
      if (/^(contact|contribuer)\//.test(s.chemin)) continue;
      expect(s.contenu.match(LIENS_CONTRIBUER) ?? [], s.chemin).toEqual([]);
      for (const lien of s.contenu.match(LIENS) ?? []) {
        const url = new URL(
          lien.slice(6, -1).replaceAll('&amp;', '&').replaceAll('&#38;', '&'),
          'https://x.test',
        );
        expect(url.pathname, s.chemin).toMatch(/^\/contact\/(fiche\/\d+\/|liaison\/)?$/);
        for (const [nom, valeur] of url.searchParams) {
          expect(['sujet', 'ecole', 'motif', 'depuis'], s.chemin).toContain(nom);
          expect(valeur, s.chemin).toMatch(/^[a-z-]+$|^\d+$/);
        }
      }
    }
    expect(lire(ferme, 'sitemap.xml')).not.toMatch(/\/contact\/|\/contribuer\//);
    expect(lire(ferme, 'llms.txt')).not.toMatch(/\/contact\/|\/contribuer\//);
    expect(lire(ferme, 'index.html')).toContain('href="/contact/?depuis=pied"');
    expect(lire(ferme, 'confidentialite/index.html')).not.toContain('formulaire du site');
    // Sans JavaScript, la page Contact d'une fiche contient déjà l'école dans le lien WhatsApp statique.
    const waStatique = lire(ferme, 'contact/fiche/482913/index.html').match(
      /href="(https:\/\/wa\.me\/242000000000\?text=[^"]+)"/,
    )?.[1];
    expect(waStatique).toBeTruthy();
    expect(decodeURIComponent(waStatique!)).toContain('[Complexe scolaire Exemple]');
    expect(decodeURIComponent(waStatique!)).toContain('482913');
  });

  it('ouvert : chaque arrivée prévue mène à sa page, avec son origine et son motif', () => {
    const attendu: Record<string, string[]> = {
      'index.html': ['/contribuer/?type=manque&depuis=accueil'],
      'ecoles/index.html': ['/contribuer/?type=manque&depuis=ecoles'],
      'ecoles/pointe-noire/index.html': ['/contribuer/?type=manque&depuis=villes'],
      'ecoles/complexe-scolaire-exemple-482913/index.html': [
        '/contact/fiche/482913/?sujet=ecole&motif=completer&depuis=fiche',
        '/contribuer/?type=erreur&ecole=482913&depuis=fiche',
      ],
      'ecoles/groupe-scolaire-exemple-158427/index.html': [
        '/contact/fiche/158427/?sujet=ecole&motif=maj&depuis=fiche',
        '/contribuer/?type=erreur&ecole=158427&depuis=fiche',
      ],
      'pour-les-ecoles/index.html': [
        '/contact/?sujet=ecole&motif=confirmer&depuis=pour-les-ecoles',
        '/contact/?sujet=ecole&motif=frais&depuis=pour-les-ecoles',
        '/contact/?sujet=ecole&motif=photos&depuis=pour-les-ecoles',
        '/contact/?sujet=ecole&motif=mot&depuis=pour-les-ecoles',
        '/contact/liaison/?sujet=ecole&motif=liaison&depuis=pour-les-ecoles',
        '/contribuer/?type=erreur&depuis=pour-les-ecoles',
        '/contribuer/?type=retrait&depuis=pour-les-ecoles',
        '/contribuer/?type=manque&depuis=pour-les-ecoles',
        '/contact/?sujet=ecole&depuis=pour-les-ecoles',
        '/contact/?sujet=outils&motif=raconter&depuis=pour-les-ecoles',
      ],
      'pour-les-ecoles/outils/index.html': ['/contact/?sujet=outils&motif=raconter&depuis=outils'],
      'methode/index.html': ['/contribuer/?type=erreur&depuis=fiabilite'],
      'villes/index.html': ['/contribuer/?type=manque&depuis=villes'],
      'a-propos/index.html': ['/contact/?depuis=direct'],
      'donnees/index.html': ['/contact/?sujet=donnees&depuis=direct'],
      'confidentialite/index.html': [
        '/contact/?sujet=donnees&depuis=confidentialite',
        '/contribuer/?type=retrait&depuis=confidentialite',
      ],
    };
    const pied = [
      '/contribuer/?type=manque&depuis=pied',
      '/contribuer/?type=erreur&depuis=pied',
      '/contact/?depuis=pied',
    ];
    for (const page of PAGES) {
      expect(liens(ouvert, page).sort(), page).toEqual([...(attendu[page] ?? []), ...pied].sort());
    }
    for (const p of ['contact', 'contribuer']) {
      expect(lire(ouvert, `${p}/index.html`)).not.toContain('noindex');
      expect(lire(ouvert, 'sitemap.xml')).toContain(`https://ntanova.com/${p}/`);
      expect(lire(ouvert, 'llms.txt')).toContain(`https://ntanova.com/${p}/`);
    }
    for (const p of ['contact/liaison', 'contact/fiche/482913']) {
      expect(lire(ouvert, `${p}/index.html`)).toContain('<meta name="robots" content="noindex"');
      expect(lire(ouvert, 'sitemap.xml')).not.toContain(`/${p}/`);
      expect(lire(ouvert, 'llms.txt')).not.toContain(`/${p}/`);
    }
  });

  it('ouvert : chaque adresse d’arrivée ne porte que des codes et le numéro public d’une fiche', () => {
    for (const s of sorties(ouvert)) {
      for (const lien of s.contenu.match(LIENS) ?? []) {
        const url = new URL(
          lien.slice(6, -1).replaceAll('&amp;', '&').replaceAll('&#38;', '&'),
          'https://x.test',
        );
        for (const [nom, valeur] of url.searchParams) {
          expect(['type', 'sujet', 'ecole', 'motif', 'depuis'], s.chemin).toContain(nom);
          expect(valeur, s.chemin).toMatch(/^[a-z-]+$|^\d+$/);
        }
      }
    }
  });

  it('ouvert : la confidentialité dit ce que deviennent les messages, sans annoncer d’adresse IP pour eux', () => {
    const page = lire(ouvert, 'confidentialite/index.html');
    for (const dit of [
      'formulaire du site',
      '12 mois après la clôture',
      '30 jours pour un message indésirable',
      'l’effacement automatique du site ne les atteint pas',
      'pièce d’identité',
    ]) {
      expect(page, dit).toContain(dit);
    }
    expect(page).not.toContain('Vos messages partent sur WhatsApp.');
    expect(page.match(/adresse IP/g)).toHaveLength(2);
    // Les durées sont écrites dans les deux réglages, sans crochet (fondateur, 25/11/2026).
    for (const [etat, texte] of [
      ['ouvert', page],
      ['fermé', lire(ferme, 'confidentialite/index.html')],
    ] as const) {
      expect(texte, etat).toContain('12 mois après le dernier échange');
      expect(texte, etat).not.toMatch(/fixer\.\]|à renseigner/);
    }
  });

  it('l’entrée de l’espace école et de Mon compte : fermée, aucun lien n’y mène ; ouverte, liens HTML, jamais au plan', () => {
    const ENTREE = /href="\/mon-ecole\/"/g;
    const COMPTE = /href="\/mon-compte\/"/g;
    for (const s of sorties(ferme)) {
      expect(s.contenu.match(ENTREE) ?? [], s.chemin).toEqual([]);
      expect(s.contenu, s.chemin).not.toContain('data-etat-compte');
      if (s.chemin !== 'mon-ecole/index.html')
        expect(s.contenu.match(COMPTE) ?? [], s.chemin).toEqual([]);
    }
    const avec = sorties(ouvert)
      .filter((s) => ENTREE.test(s.contenu))
      .map((s) => s.chemin);
    expect(avec).toEqual(['pour-les-ecoles/index.html']);
    expect(lire(ouvert, 'pour-les-ecoles/index.html')).toContain('Accéder à mon espace école');
    expect(lire(ouvert, 'index.html')).toContain('href="/mon-compte/"');
    expect(lire(ouvert, 'index.html')).toContain('Mon compte');
    expect(lire(ouvert, 'index.html')).toContain('data-etat-compte');
    for (const r of [ferme, ouvert]) {
      expect(lire(r, 'sitemap.xml')).not.toContain('/mon-ecole/');
      expect(lire(r, 'llms.txt')).not.toContain('/mon-ecole/');
      expect(lire(r, 'sitemap.xml')).not.toContain('/mon-compte/');
      expect(lire(r, 'llms.txt')).not.toContain('/mon-compte/');
      expect(lire(r, 'mon-compte/index.html')).toContain('noindex, nofollow');
      expect(lire(r, 'mon-compte/index.html')).toContain('no-referrer');
      // L'aide de l'espace école mène à Contact, réglages ouverts ou fermés (fondateur, 02/12).
      expect(lire(r, 'mon-ecole/index.html')).toContain(
        'href="/contact/?sujet=ecole&amp;depuis=direct"',
      );
      expect(lire(r, 'contact/index.html')).toMatch(
        /data-canaux[\s\S]*https:\/\/wa\.me\/242000000000/,
      );
    }
  });

  it('un fichier par fiche publiée, qui ne dit que ce que la fiche publique dit déjà', () => {
    const noms = readdirSync(join(ferme, 'contribuer/fiche'));
    expect(noms.length).toBeGreaterThan(3);
    for (const n of noms) {
      const f = JSON.parse(lire(ferme, `contribuer/fiche/${n}`)) as Record<string, string>;
      expect(Object.keys(f).sort()).toEqual(['id', 'lien', 'lieu', 'nom', 'numero']);
      expect(n).toBe(`${f.numero}.json`);
      expect(existsSync(join(ferme, f.lien!, 'index.html'))).toBe(true);
      expect(Object.values(f).join(' ')).not.toMatch(/\b242\d{9}\b/);
    }
  });
});

describe('un retrait, de bout en bout', () => {
  let avant = '';
  let apres = '';
  beforeAll(() => {
    avant = construire('avant', { NTANOVA_FAUX_RETRAIT: 'avant' });
    apres = construire('apres', { NTANOVA_FAUX_RETRAIT: 'apres' });
  });
  const R = RETRAIT_FAUX;

  it('avant : chaque information est bien dans les sorties (sinon l’absence ne prouverait rien)', () => {
    const fiche = 'ecoles/ecole-gardee-700001/index.html';
    expect(ecritures(R.contact).flatMap((n) => ou(avant, n))).toContain(fiche);
    expect(ou(avant, R.photo)).toEqual(
      expect.arrayContaining([fiche, 'recherche.json', `photos/${R.photo}.webp`]),
    );
    expect(ou(avant, R.photo).some((f) => f.startsWith('photos/vignettes/'))).toBe(true);
    expect(ou(avant, R.image).some((f) => f.startsWith('medias/'))).toBe(true);
    expect(ou(avant, R.personne)).toEqual(expect.arrayContaining([fiche, 'recherche.json']));
    const { id, nom, numero } = R.ficheEntiere;
    expect(ou(avant, nom)).toEqual(
      expect.arrayContaining([
        'recherche.json',
        'carte/ecoles.geojson',
        'llms.txt',
        `contribuer/fiche/${numero}.json`,
        'ecoles/pointe-noire/mvou-mvou/index.html',
      ]),
    );
    expect(ou(avant, numero)).toEqual(
      expect.arrayContaining(['sitemap.xml', 'llms.txt', 'ecoles/ecole-retiree-700002/index.html']),
    );
    expect(ou(avant, numero).some((f) => f.startsWith('partage/'))).toBe(true);
    expect(ou(avant, id).length).toBeGreaterThan(0);
  });

  it('avant : le numéro de l’enseigne est public tant que la fiche n’a pas de contact, sinon il n’y paraît pas', () => {
    // Sans contact publié : le numéro de l'enseigne est sur la fiche, en lien d'appel, en clair et avec sa source.
    const seule = `ecoles/ecole-retiree-${R.ficheEntiere.numero}/index.html`;
    const page = lire(avant, seule);
    const national = R.enseigneSeule.slice(3);
    expect(page).toContain(`href="tel:+${R.enseigneSeule}"`);
    expect(page).toContain(
      `+242 ${national.slice(0, 2)} ${national.slice(2, 5)} ${national.slice(5, 7)} ${national.slice(7)}`,
    );
    expect(page).toContain('Numéro relevé sur l’enseigne.');
    expect(ecritures(R.enseigneSeule).flatMap((n) => ou(avant, n))).toContain(seule);
    // Avec un contact publié avec l'accord de la direction : le contact passe devant, et le numéro de l'enseigne n'est dans
    // AUCUNE sortie (fiche, recherche, carte, partage, plans), sous aucune de ses écritures.
    const gardee = lire(avant, 'ecoles/ecole-gardee-700001/index.html');
    expect(gardee).toContain(`href="tel:+${R.contact}"`);
    expect(gardee).toContain('Numéro communiqué par l’école');
    expect(ecritures(R.enseigne).flatMap((n) => ou(avant, n))).toEqual([]);
  });

  it('après : plus aucune trace, dans aucun fichier, nom ou contenu', () => {
    const cherches = [
      ...ecritures(R.contact),
      ...ecritures(R.enseigne),
      ...ecritures(R.enseigneSeule),
      R.photo,
      R.image,
      R.personne,
      R.ficheEntiere.id,
      R.ficheEntiere.nom,
      'ecole-retiree',
    ];
    for (const texte of cherches) expect(ou(apres, texte), texte).toEqual([]);
    // Le numéro public d'une fiche est six chiffres : on le cherche dans ses adresses, pas au milieu d'un autre nombre.
    for (const forme of [`-${R.ficheEntiere.numero}`, `/${R.ficheEntiere.numero}`]) {
      expect(ou(apres, forme), forme).toEqual([]);
    }
  });

  it('après : la fiche gardée reste, son lieu aussi ; le lieu vidé n’est plus un lien ni une entrée du plan', () => {
    expect(ou(apres, '[École Gardée]')).toEqual(
      expect.arrayContaining([
        'ecoles/ecole-gardee-700001/index.html',
        'recherche.json',
        'llms.txt',
      ]),
    );
    expect(lire(avant, 'sitemap.xml')).toContain('/ecoles/pointe-noire/mvou-mvou/');
    expect(lire(apres, 'sitemap.xml')).not.toContain('/ecoles/pointe-noire/mvou-mvou/');
    expect(lire(apres, 'llms.txt')).not.toContain('mvou-mvou');
    expect(lire(apres, 'ecoles/pointe-noire/mvou-mvou/index.html')).toContain('noindex');
    // Lot 4 : « Toutes les villes », Données et À propos se recalculent ; le lieu vidé n'y est plus un lien, et chaque compteur
    // perd la fiche retirée.
    expect(lire(avant, 'villes/index.html')).toContain('href="/ecoles/pointe-noire/mvou-mvou/"');
    expect(lire(apres, 'villes/index.html')).not.toContain('mvou-mvou');
    const fiches = (racine: string) =>
      Number(
        /<strong[^>]*>(\d+)<\/strong>\s*fiches? publiées? au total/.exec(
          lire(racine, 'donnees/index.html'),
        )?.[1],
      );
    expect(fiches(avant) - fiches(apres)).toBe(1);
    const pn = (racine: string) =>
      Number(
        /Pointe-Noire<\/b>\s*<span[^>]*>\s*(\d+) écoles?/.exec(
          lire(racine, 'villes/index.html'),
        )?.[1],
      );
    expect(pn(avant) - pn(apres)).toBe(1);
    expect(existsSync(join(apres, `contribuer/fiche/${R.ficheEntiere.numero}.json`))).toBe(false);
    expect(existsSync(join(apres, `contact/fiche/${R.ficheEntiere.numero}/index.html`))).toBe(
      false,
    );
  });
});
