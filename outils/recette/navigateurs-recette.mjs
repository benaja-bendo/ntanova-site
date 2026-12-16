// Lot 3c (ticket 316) : la recette sur de VRAIS NAVIGATEURS, jouée en local contre le Worker de publication ciblée (la même histoire que
// `recette-en-ligne.mjs`, vue par un navigateur : ses caches, ses redirections, sa revalidation, JavaScript coupé, un écran de
// téléphone). Elle ne pose de geste que par le `pilote` qu'on lui donne, donc que sur l'école de test.
//
// Navigateurs prêts à l'emploi sur ce Mac, sans rien télécharger :
//   - `chromium` : celui que Playwright livre avec le dépôt ;
//   - `chrome`   : Google Chrome tel qu'il est installé (profil neuf et jetable : aucun compte, aucune session de l'utilisateur).
// Les deux sont de la famille Blink. Safari et Firefox ne se pilotent pas sans télécharger un navigateur de plus : ils restent à
// voir à la main, en ligne (B-SEANCE.md, partie 7), avec un vrai téléphone.
import { chromium, devices } from '@playwright/test';
import { analyserFiche, cheminDeFicheValide, DELAIS, estEcoleDeTest } from './recette-en-ligne.mjs';
import { createHash } from 'node:crypto';

export const NAVIGATEURS = {
  chromium: { nom: 'Chromium (livré avec Playwright)', lancer: () => chromium.launch() },
  chrome: {
    nom: 'Google Chrome (installé sur ce Mac)',
    lancer: () => chromium.launch({ channel: 'chrome' }),
  },
};

const empreinte = (html) =>
  createHash('sha256')
    .update(html.replaceAll(/ data-construite-le="[^"]*"/g, ''))
    .digest('hex')
    .slice(0, 16);
const REDIRECTIONS = [301, 302, 307, 308];

/**
 * @param {{
 *   cle: keyof typeof NAVIGATEURS, adresse: string, ecole: string, temoin: string, pilote: any,
 *   nouveauNom: string, anciens?: string[], delais?: typeof DELAIS, pasMs?: number, journal?: (t: string) => void
 * }} o
 */
export async function jouerSurNavigateur(o) {
  const { cle, adresse, ecole, temoin, pilote, nouveauNom } = o;
  // Les adresses que cette école a eues : une fiche voisine garde l'ancien lien jusqu'à son prochain recalcul (limite du périmètre « fiches »).
  const anciens = o.anciens ?? [];
  const cite = (l) => (l.liens ?? []).some((x) => x === ecole || anciens.includes(x));
  const journal = o.journal ?? console.log;
  const delais = o.delais ?? DELAIS;
  const pasMs = o.pasMs ?? 400;
  const pause = (ms) => new Promise((r) => setTimeout(r, ms));
  const constats = [];
  const mesures = {};
  const noter = (etat, texte) => {
    constats.push({ etat, texte });
    journal(`${etat.padEnd(7)} ${texte}`);
  };
  const ok = (vrai, texte) => noter(vrai ? 'OK' : 'ÉCHEC', texte);
  if (!NAVIGATEURS[cle]) throw new Error(`Navigateur inconnu : ${cle}`);
  if (!/^http:\/\/(127\.0\.0\.1|localhost):\d+$/.test(adresse))
    throw new Error(
      'Refusé : la recette des navigateurs ne joue qu’en local (http://127.0.0.1:<port>).',
    );

  const navigateur = await NAVIGATEURS[cle].lancer();
  const nom = `${NAVIGATEURS[cle].nom} ${navigateur.version()}`;
  journal(`— ${nom}`);
  try {
    const contexte = await navigateur.newContext({ viewport: { width: 1280, height: 800 } });
    const page = await contexte.newPage();
    const erreursDePage = [];
    page.on('pageerror', (e) => erreursDePage.push(String(e.message ?? e)));

    /** Une visite comme celle d'un lien suivi depuis une autre page : le cache du navigateur s'applique, rien n'est forcé. */
    const visiter = async (chemin) => {
      await page.goto('about:blank');
      const t0 = performance.now();
      const r = await page.goto(`${adresse}${chemin}`, { waitUntil: 'domcontentloaded' });
      const chaine = [];
      for (let q = r.request().redirectedFrom(); q; q = q.redirectedFrom()) {
        const rr = await q.response();
        chaine.unshift({
          statut: rr?.status() ?? 0,
          cache: (await rr?.allHeaders())?.['cache-control'] ?? '',
        });
      }
      const html = r.status() === 200 ? await page.content() : '';
      return {
        statut: r.status(),
        ms: Math.round(performance.now() - t0),
        url: new URL(page.url()).pathname,
        chaine,
        entetes: await r.allHeaders(),
        html,
        ...(r.status() === 200 ? analyserFiche(html) : {}),
        horairesPage:
          r.status() === 200
            ? await page.evaluate(
                () =>
                  document
                    .querySelector('[data-horaires-servis]')
                    ?.getAttribute('data-horaires-servis') ?? null,
              )
            : null,
      };
    };
    const jusqua = async (chemin, condition, delaiMs) => {
      const t0 = performance.now();
      for (;;) {
        const l = await visiter(chemin);
        if (condition(l)) return { lecture: l, ms: Math.round(performance.now() - t0) };
        if (performance.now() - t0 > delaiMs) return { lecture: l, ms: null };
        await pause(pasMs);
      }
    };
    const secondes = (ms) => `${Math.round(ms / 100) / 10} s`;

    // 1. La fiche, vue par ce navigateur -----------------------------------------------------------------------------------------
    const f0 = await visiter(ecole);
    ok(
      f0.statut === 200 && estEcoleDeTest(f0.html),
      `Fiche : ${f0.statut}, titre « ${f0.titre} » (${f0.ms} ms)`,
    );
    ok(
      f0.canonique !== null && f0.canonique.endsWith(ecole),
      `Fiche : adresse canonique ${f0.canonique}`,
    );
    const ld = f0.donnees.find((d) => d && JSON.stringify(d).includes('"name"'));
    ok(
      Boolean(ld),
      `Fiche : données structurées lues par le navigateur (${f0.donnees.length} bloc(s))`,
    );
    ok(
      f0.horairesPage !== null,
      `Fiche : horaires servis lus dans la page (« ${f0.horairesPage} »)`,
    );
    mesures.entetes = {
      cacheControl: f0.entetes['cache-control'] ?? null,
      etag: f0.entetes.etag ?? null,
      origine: f0.entetes['x-ntanova-fiche'] ?? null,
    };
    journal(
      `        en-têtes de la fiche : Cache-Control « ${mesures.entetes.cacheControl} », ETag ${mesures.entetes.etag}`,
    );

    // Sans JavaScript, et sur un écran de téléphone : le contenu est dans le HTML, rien ne déborde.
    const sansJs = await navigateur.newContext({ javaScriptEnabled: false });
    const pSansJs = await sansJs.newPage();
    const rSansJs = await pSansJs.goto(`${adresse}${ecole}`);
    const htmlSansJs = await pSansJs.content();
    const aSansJs = analyserFiche(htmlSansJs);
    ok(
      rSansJs.status() === 200 && aSansJs.titre === f0.titre && /<h1[\s>]/.test(htmlSansJs),
      'Sans JavaScript : la fiche s’affiche avec son titre et son nom (HTML servi, rien à construire dans le navigateur)',
    );
    await sansJs.close();
    const mobile = await navigateur.newContext({ ...devices['Moto G4'] });
    const pMobile = await mobile.newPage();
    await pMobile.goto(`${adresse}${ecole}`);
    const debord = await pMobile.evaluate(
      () => document.documentElement.scrollWidth - window.innerWidth,
    );
    ok(debord <= 1, `Écran de téléphone (Moto G4) : rien ne déborde à droite (${debord} px)`);
    await mobile.close();

    // 2. Cache froid, cache chaud, rechargement ------------------------------------------------------------------------------------
    const chaud = await visiter(ecole);
    const rechargee = await page.reload({ waitUntil: 'domcontentloaded' });
    ok(
      chaud.statut === 200 && [200, 304].includes(rechargee.status()),
      `Cache chaud : seconde visite ${chaud.statut} (${chaud.ms} ms), rechargement ${rechargee.status()}`,
    );

    // La voisine : une fiche qui cite l'école de test.
    let voisine = null;
    for (const lien of f0.liens.filter(
      (l) => cheminDeFicheValide(l) && l !== ecole && l !== temoin,
    )) {
      const v = await visiter(lien);
      if (v.statut === 200 && cite(v)) {
        voisine = lien;
        break;
      }
    }
    ok(voisine !== null, `Voisine : une fiche cite l'école de test (${voisine ?? 'aucune'})`);
    const empreinteTemoin = empreinte((await visiter(temoin)).html);

    // 3. Les horaires ----------------------------------------------------------------------------------------------------------------
    const avantH = (await visiter(ecole)).horairesPage;
    await pilote.horaires();
    const h = await jusqua(
      ecole,
      (l) => l.statut === 200 && l.horairesPage !== avantH,
      delais.publication,
    );
    mesures.horaires = { delaiMs: h.ms };
    ok(
      h.ms !== null,
      `Horaires : le navigateur voit « ${h.lecture.horairesPage} » (avant « ${avantH} »)${h.ms === null ? ` — rien après ${delais.publication / 1000} s` : ` après ${secondes(h.ms)}`}`,
    );

    // 4. Le retrait : une page déjà vue ne se ressert jamais ---------------------------------------------------------------------
    await pilote.retirer();
    const r = await jusqua(ecole, (l) => l.statut === 404 || l.statut === 410, delais.retrait);
    mesures.retrait = { delaiMs: r.ms };
    ok(
      r.ms !== null,
      `Retrait : la visite suivante répond ${r.lecture.statut}${r.ms === null ? ` — toujours ${r.lecture.statut} après ${delais.retrait / 1000} s` : ` après ${secondes(r.ms)}`} (le navigateur avait la page en cache)`,
    );
    const encore = await visiter(ecole);
    ok(
      encore.statut === 404 || encore.statut === 410,
      `Retrait : une visite neuve, puis un rechargement, répondent toujours ${encore.statut}`,
    );
    const recharge404 = await page.reload({ waitUntil: 'domcontentloaded' });
    ok(
      [404, 410].includes(recharge404.status()),
      `Retrait : le rechargement répond ${recharge404.status()}`,
    );
    if (voisine) {
      const v = await jusqua(voisine, (l) => l.statut === 200 && !cite(l), delais.publication);
      mesures.voisineRetrait = { delaiMs: v.ms };
      ok(
        v.ms !== null,
        `Retrait : la fiche voisine ne cite plus l'école de test${v.ms === null ? ` — toujours citée après ${delais.publication / 1000} s` : ` après ${secondes(v.ms)}`}`,
      );
    }

    // 5. Le rétablissement ---------------------------------------------------------------------------------------------------------
    await pilote.retablir();
    const b = await jusqua(ecole, (l) => l.statut === 200, delais.retablissement);
    mesures.retablissement = { delaiMs: b.ms };
    ok(
      b.ms !== null && b.lecture.canonique?.endsWith(ecole) && estEcoleDeTest(b.lecture.html),
      `Rétablissement : la visite suivante répond ${b.lecture.statut}, avec son titre et son adresse canonique${b.ms === null ? '' : ` après ${secondes(b.ms)}`}`,
    );
    if (voisine) {
      const v = await jusqua(
        voisine,
        (l) => l.statut === 200 && l.liens.includes(ecole),
        delais.publication,
      );
      ok(
        v.ms !== null,
        `Rétablissement : la fiche voisine cite de nouveau l'école de test${v.ms === null ? '' : ` après ${secondes(v.ms)}`}`,
      );
    }

    // 6. Le changement de nom -------------------------------------------------------------------------------------------------------
    const n = await pilote.renommer(nouveauNom);
    const nom6 = await jusqua(
      ecole,
      (l) => l.statut === 200 && l.url === n.chemin && l.titre.includes(nouveauNom),
      delais.nom,
    );
    mesures.nom = { delaiMs: nom6.ms };
    const saut = nom6.lecture.chaine[0];
    ok(
      nom6.ms !== null && saut && REDIRECTIONS.includes(saut.statut),
      `Nom changé : l'ancienne adresse mène le navigateur à ${nom6.lecture.url} (étape : ${saut?.statut ?? 'aucune'})${nom6.ms === null ? '' : ` après ${secondes(nom6.ms)}`}`,
    );
    ok(
      Boolean(saut) && /no-store/.test(saut.cache),
      `Nom changé : le renvoi ne se garde dans aucun cache (Cache-Control « ${saut?.cache ?? ''} »)`,
    );
    ok(
      nom6.lecture.canonique?.endsWith(n.chemin) === true,
      `Nom changé : l'adresse canonique de la fiche renommée est la nouvelle (${nom6.lecture.canonique})`,
    );
    const ldNom = nom6.lecture.donnees?.find((d) => d && JSON.stringify(d).includes('"name"'));
    ok(
      Boolean(ldNom) && JSON.stringify(ldNom).includes(nouveauNom),
      'Nom changé : les données structurées portent le nouveau nom',
    );

    // 7. Le témoin n'a pas bougé -------------------------------------------------------------------------------------------------------
    const t1 = await visiter(temoin);
    ok(
      t1.statut === 200 && empreinte(t1.html) === empreinteTemoin,
      `École témoin : identique du début à la fin pour ce navigateur (empreinte ${empreinteTemoin})`,
    );
    ok(
      erreursDePage.length === 0,
      `Aucune erreur JavaScript dans les pages vues${erreursDePage.length ? ` : ${erreursDePage.slice(0, 2).join(' ; ')}` : ''}`,
    );
    mesures.chemin = n.chemin;
    const echecs = constats.filter((c) => c.etat === 'ÉCHEC').length;
    journal(
      `${echecs === 0 ? 'VERT' : `ROUGE (${echecs} échec(s))`} pour ${nom} — ${constats.filter((c) => c.etat === 'OK').length} OK`,
    );
    return { cle, nom, vert: echecs === 0, echecs, constats, mesures, chemin: n.chemin };
  } finally {
    await navigateur.close();
  }
}

/**
 * Après l'annulation (`aucun`) ou au retour de la publication ciblée : ce que VOIT un navigateur des écoles retirées, des anciennes
 * adresses et des écoles ajoutées depuis la dernière construction. Lecture seule, JavaScript coupé (les renvois n'en ont pas besoin),
 * en local seulement.
 *   - `mode: 'aucun'`  : le site n'est plus que ses fichiers construits. Une ancienne adresse est la page « Cette page a une nouvelle
 *                        adresse » (200) qui renvoie sans JavaScript par la balise `refresh`, comme avant le lot ;
 *   - `mode: 'ciblee'` : le Worker renvoie lui-même (307, `Cache-Control: no-store`).
 * Dans les deux cas : toute école retirée répond 404, au chargement comme au rechargement ; chaque ancienne adresse (nom changé,
 * doublon fusionné) mène le navigateur à la nouvelle, avec son titre et son adresse canonique ; chaque école présente répond 200.
 *
 * @param {{
 *   cle: keyof typeof NAVIGATEURS, adresse: string, mode: 'aucun' | 'ciblee', retirees: string[],
 *   renvois: { ancienne: string, nouvelle: string, titre: string }[], presentes?: { chemin: string, titre: string }[],
 *   journal?: (t: string) => void
 * }} o
 */
export async function verifierApresAnnulation(o) {
  const { cle, adresse, mode, retirees, renvois, presentes = [] } = o;
  const journal = o.journal ?? console.log;
  const constats = [];
  const ok = (vrai, texte) => {
    const etat = vrai ? 'OK' : 'ÉCHEC';
    constats.push({ etat, texte });
    journal(`${etat.padEnd(7)} ${texte}`);
  };
  if (!NAVIGATEURS[cle]) throw new Error(`Navigateur inconnu : ${cle}`);
  if (!/^http:\/\/(127\.0\.0\.1|localhost):\d+$/.test(adresse))
    throw new Error(
      'Refusé : la recette des navigateurs ne joue qu’en local (http://127.0.0.1:<port>).',
    );
  if (mode !== 'aucun' && mode !== 'ciblee') throw new Error(`Mode inconnu : ${mode}`);
  const navigateur = await NAVIGATEURS[cle].lancer();
  const nom = `${NAVIGATEURS[cle].nom} ${navigateur.version()}`;
  journal(`— ${nom}, ${mode === 'aucun' ? 'après l’annulation (aucun)' : 'ciblée de nouveau'}`);
  try {
    const contexte = await navigateur.newContext({ javaScriptEnabled: false });
    const page = await contexte.newPage();
    const erreurs = [];
    page.on('pageerror', (e) => erreurs.push(String(e)));
    // 1. Les écoles retirées : 404, au chargement comme au rechargement.
    for (const chemin of retirees) {
      await page.goto('about:blank');
      const r1 = await page.goto(`${adresse}${chemin}`, { waitUntil: 'domcontentloaded' });
      const r2 = await page.reload({ waitUntil: 'domcontentloaded' });
      ok(
        r1?.status() === 404 && r2?.status() === 404,
        `École retirée ${chemin} : le navigateur reçoit ${r1?.status()} puis, au rechargement, ${r2?.status()}`,
      );
    }
    // 2. Les anciennes adresses : chacune mène à la nouvelle.
    for (const { ancienne, nouvelle, titre: titreNouveau } of renvois) {
      await page.goto('about:blank');
      if (mode === 'aucun') {
        // Le premier envoi, lu à part (la balise `refresh` emporte le navigateur avant qu'on lise son corps).
        const premier = await contexte.request.get(`${adresse}${ancienne}`, { maxRedirects: 0 });
        const html = await premier.text();
        const refresh = /<meta http-equiv="refresh" content="0; url=([^"]+)"/.exec(html)?.[1] ?? '';
        ok(
          premier.status() === 200 && refresh.endsWith(nouvelle),
          `Ancienne adresse ${ancienne} : page de renvoi (${premier.status()}) qui mène sans JavaScript à ${refresh || '(rien)'}`,
        );
        await page.goto(`${adresse}${ancienne}`, { waitUntil: 'domcontentloaded' });
        await page
          .waitForURL((u) => u.pathname === nouvelle, { timeout: 10_000 })
          .catch(() => undefined);
      } else {
        const r = await page.goto(`${adresse}${ancienne}`, { waitUntil: 'domcontentloaded' });
        const precedente = r?.request().redirectedFrom();
        const renvoi = precedente ? await precedente.response() : null;
        ok(
          Boolean(renvoi) && REDIRECTIONS.includes(renvoi.status()),
          `Ancienne adresse ${ancienne} : le Worker renvoie lui-même (${renvoi?.status() ?? 'aucun renvoi'})`,
        );
        ok(
          (renvoi?.headers()['cache-control'] ?? '').includes('no-store'),
          `Le renvoi ne se garde dans aucun cache (Cache-Control « ${renvoi?.headers()['cache-control'] ?? ''} »)`,
        );
      }
      const arrivee = new URL(page.url()).pathname;
      ok(arrivee === nouvelle, `Le navigateur arrive à ${arrivee}`);
      const titre = await page.title();
      ok(titre.includes(titreNouveau), `Il y lit le titre « ${titre} »`);
      const canonique =
        (await page.locator('link[rel="canonical"]').first().getAttribute('href')) ?? '';
      ok(canonique.endsWith(nouvelle), `Adresse canonique : ${canonique}`);
    }
    // 3. Les écoles présentes (ajoutées depuis la dernière construction, gardées d'une fusion) : 200 et leur titre.
    for (const { chemin, titre: titreAttendu } of presentes) {
      await page.goto('about:blank');
      const r = await page.goto(`${adresse}${chemin}`, { waitUntil: 'domcontentloaded' });
      const titre = await page.title();
      ok(
        r?.status() === 200 && titre.includes(titreAttendu),
        `École présente ${chemin} : ${r?.status()}, titre « ${titre} »`,
      );
    }
    ok(
      erreurs.length === 0,
      `Aucune erreur dans les pages vues${erreurs.length ? ` : ${erreurs.slice(0, 2).join(' ; ')}` : ''}`,
    );
    const echecs = constats.filter((c) => c.etat === 'ÉCHEC').length;
    journal(
      `${echecs === 0 ? 'VERT' : `ROUGE (${echecs} échec(s))`} pour ${nom} — ${constats.filter((c) => c.etat === 'OK').length} OK`,
    );
    return { cle, nom, mode, vert: echecs === 0, echecs, constats };
  } finally {
    await navigateur.close();
  }
}
