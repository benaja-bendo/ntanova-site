// Lot 3c (ticket 316) : la RECETTE EN LIGNE de la publication ciblée, écrite une fois, jouée deux fois :
//   - en local, contre Wrangler et la pile éphémère, pilotée par des gestes SQL (la répétition : `repetition-recette-en-ligne.mjs`) ;
//   - en ligne, sur le Worker d'essai, avec un pilote GUIDÉ : le script dit le geste à faire (un bouton de l'administration), attend
//     « fait », puis mesure ce que le site en montre (`outils/recette-en-ligne.mjs`).
//
// Le script ne rejoue QUE sur l'école de test : il refuse toute adresse hors de sa liste, toute page qui ne porte pas la marque
// `[Test NTanova]`, et l'école témoin ne reçoit jamais de geste : elle ne sert qu'à prouver qu'une autre fiche n'a pas bougé.
import { createHash } from 'node:crypto';

/** Les seuls hôtes où la recette peut jouer. `ntanova.com` demande en plus un accord explicite (--production-oui). */
const HOTES_LOCAUX = new Set(['127.0.0.1', 'localhost']);
const HOTE_ESSAI = 'publication-essai.ntanova.com';
const HOTE_PRODUCTION = 'ntanova.com';
export const MARQUE_TEST = '[Test NTanova]';
/** Les délais d'attente maximaux (ms) : au-delà, le constat est un échec. Posés avant toute mesure (B-SEANCE.md). */
export const DELAIS = {
  publication: 90_000,
  retrait: 20_000,
  retablissement: 90_000,
  nom: 90_000,
  photo: 30_000,
};

/**
 * @param {string} adresse
 * @param {{ production?: boolean }} [options]
 * @returns {{ ok: boolean, raison?: string, origine?: string }}
 */
export function adresseAutorisee(adresse, { production = false } = {}) {
  let url;
  try {
    url = new URL(adresse);
  } catch {
    return { ok: false, raison: `Adresse illisible : ${adresse}` };
  }
  if (url.pathname !== '/' || url.search || url.hash || url.username || url.password)
    return {
      ok: false,
      raison: 'L’adresse est celle d’un site (https://hôte), sans chemin, sans accès ni paramètre.',
    };
  if (HOTES_LOCAUX.has(url.hostname)) {
    return url.protocol === 'http:' && url.port
      ? { ok: true, origine: url.origin }
      : { ok: false, raison: 'En local : http://127.0.0.1:<port> seulement.' };
  }
  if (url.protocol !== 'https:' || url.port)
    return { ok: false, raison: 'Hors local, https sur le port par défaut seulement.' };
  if (url.hostname === HOTE_ESSAI) return { ok: true, origine: url.origin };
  if (url.hostname === HOTE_PRODUCTION)
    return production
      ? { ok: true, origine: url.origin }
      : {
          ok: false,
          raison:
            'ntanova.com : seulement avec --production-oui (la recette ne rejoue que sur l’école de test).',
        };
  return {
    ok: false,
    raison: `Adresse inconnue : ${url.hostname}. Permises : 127.0.0.1, localhost, ${HOTE_ESSAI}.`,
  };
}

export const cheminDeFicheValide = (chemin) =>
  /^\/ecoles\/[a-z0-9]+(?:-[a-z0-9]+)*-\d+\/$/.test(chemin);

/** Une page d'école de test porte la marque dans son titre. */
export const estEcoleDeTest = (html) =>
  (/<title>([^<]*)<\/title>/.exec(html)?.[1] ?? '').includes(MARQUE_TEST);

const decoder = (t) =>
  t
    .replaceAll('&amp;', '&')
    .replaceAll('&quot;', '"')
    .replaceAll('&#39;', "'")
    .replaceAll('&#x27;', "'")
    .replaceAll('&lt;', '<')
    .replaceAll('&gt;', '>');

/** Ce que la recette lit d'une fiche : titre, adresse canonique, données structurées, liens, images, révision, horaires. */
export function analyserFiche(html) {
  const titre = decoder(/<title>([^<]*)<\/title>/.exec(html)?.[1] ?? '');
  const balise = /<link[^>]*rel="?canonical"?[^>]*>/.exec(html)?.[0] ?? '';
  const canonique = /href="?([^"\s>]+)"?/.exec(balise)?.[1] ?? null;
  const donnees = [...html.matchAll(/<script[^>]*ld\+json[^>]*>([\s\S]*?)<\/script>/g)].map((m) => {
    try {
      return JSON.parse(decoder(m[1]));
    } catch {
      return null;
    }
  });
  const liens = [
    ...new Set([...html.matchAll(/href="?(\/[^"\s>#]*)"?/g)].map((m) => decoder(m[1]))),
  ].filter(
    (l) =>
      !l.startsWith('//') &&
      !/\.(css|woff2?|png|ico|svg|webmanifest|js)(\?|$)/.test(l) &&
      !l.startsWith('/_astro/'),
  );
  const images = [...html.matchAll(/<img[^>]*\ssrc="?(\/[^"\s>]+)"?/g)].map((m) => decoder(m[1]));
  return {
    titre,
    canonique,
    donnees,
    liens,
    images,
    revision: /data-revision-horaires="([^"]*)"/.exec(html)?.[1] ?? null,
    // Les horaires servis, tels que la fiche les porte pour la machine (`data-horaires-servis`, `encoderHorairesServis`).
    horaires: (() => {
      const m = /data-horaires-servis(?:="([^"]*)")?/.exec(html);
      return m ? (m[1] ?? '') : null;
    })(),
  };
}

const empreinte = (html) =>
  createHash('sha256')
    .update(html.replaceAll(/ data-construite-le="[^"]*"/g, ''))
    .digest('hex')
    .slice(0, 16);

/**
 * La recette. `pilote` pose les gestes ; chacun rend quand le geste est posé (le temps se compte à partir de là) :
 *   horaires() · retirer() · retablir() · renommer(nom) → { chemin } (la nouvelle adresse) · retirerPhoto() (facultatif).
 * @param {{
 *   adresse: string, ecole: string, temoin: string, pilote: any, journal?: (t: string) => void,
 *   lire?: typeof fetch, pasMs?: number, delais?: typeof DELAIS, nouveauNom?: string, production?: boolean
 * }} o
 */
export async function jouerLaRecette(o) {
  const { adresse, ecole, temoin, pilote } = o;
  const journal = o.journal ?? console.log;
  const lire = o.lire ?? fetch;
  const pasMs = o.pasMs ?? 500;
  const delais = o.delais ?? DELAIS;
  const nouveauNom = o.nouveauNom ?? `${MARQUE_TEST} École renommée`;
  const constats = [];
  const mesures = {};
  const noter = (etat, texte) => {
    constats.push({ etat, texte });
    journal(`${etat.padEnd(7)} ${texte}`);
  };
  const ok = (vrai, texte) => noter(vrai ? 'OK' : 'ÉCHEC', texte);
  const attente = (texte) => noter('ATTENTE', texte);
  const pause = (ms) => new Promise((r) => setTimeout(r, ms));

  const autorisee = adresseAutorisee(adresse, { production: o.production });
  if (!autorisee.ok) throw new Error(`Refusé : ${autorisee.raison}`);
  const origine = autorisee.origine;
  for (const [nom, chemin] of [
    ['école de test', ecole],
    ['école témoin', temoin],
  ])
    if (!cheminDeFicheValide(chemin))
      throw new Error(
        `Refusé : ${nom} ${chemin} n'est pas une adresse de fiche (/ecoles/<nom>-<numéro>/).`,
      );
  if (ecole === temoin) throw new Error('Refusé : l’école de test et l’école témoin sont la même.');

  const get = async (chemin, entetes = {}) => {
    const debut = performance.now();
    const r = await lire(`${origine}${chemin}`, {
      redirect: 'manual',
      headers: entetes,
      cache: 'no-store',
    });
    const html = r.status === 200 ? await r.text() : (await r.text(), '');
    return {
      statut: r.status,
      html,
      ms: Math.round(performance.now() - debut),
      etag: r.headers.get('etag'),
      origine: r.headers.get('x-ntanova-fiche'),
      lieu: r.headers.get('location'),
      cache: r.headers.get('cf-cache-status') ?? r.headers.get('age'),
      ...(r.status === 200 ? analyserFiche(html) : {}),
    };
  };
  /** Relit jusqu'à ce que `ok` soit vrai ; rend la dernière lecture et le délai (ms), ou null si le délai est dépassé. */
  const jusqua = async (chemin, condition, delaiMs, entetes) => {
    const t0 = performance.now();
    for (;;) {
      const l = await get(chemin, entetes);
      if (condition(l)) return { lecture: l, ms: Math.round(performance.now() - t0) };
      if (performance.now() - t0 > delaiMs) return { lecture: l, ms: null };
      await pause(pasMs);
    }
  };

  // 0. Avant tout : seule l'école de test reçoit des gestes ---------------------------------------------------------------------
  journal('— Avant les gestes : l’école de test, l’école témoin');
  const cible = await get(ecole);
  if (cible.statut !== 200)
    throw new Error(`Refusé : l'école de test répond ${cible.statut}, pas 200.`);
  if (!estEcoleDeTest(cible.html))
    throw new Error(
      `Refusé : ${ecole} ne porte pas la marque « ${MARQUE_TEST} » dans son titre : ce n'est pas l'école de test.`,
    );
  const t0Temoin = await get(temoin);
  if (t0Temoin.statut !== 200)
    throw new Error(`Refusé : l'école témoin répond ${t0Temoin.statut}.`);
  if (estEcoleDeTest(t0Temoin.html))
    throw new Error(
      'Refusé : l’école témoin porte la marque de test ; elle doit être une autre école, que la recette ne touchera jamais.',
    );
  // Un témoin qui cite l'école de test (« écoles proches ») changerait à bon droit avec elle : il ne prouverait rien.
  if (t0Temoin.liens.includes(ecole))
    throw new Error(
      `Refusé : l'école témoin ${temoin} cite l'école de test (école proche) : elle changerait à bon droit. Choisir un témoin éloigné de plus de 5 km, ou d'un autre niveau.`,
    );
  const empreinteTemoin = empreinte(t0Temoin.html);
  ok(
    true,
    `École de test lue : « ${cible.titre} » ; école témoin lue, elle ne cite pas l'école de test (empreinte ${empreinteTemoin})`,
  );
  // L'école voisine : une école dont la fiche cite l'école de test. Quand l'école de test sort ou change de nom, sa fiche doit suivre.
  let voisine = null;
  for (const lien of cible.liens.filter(
    (l) => cheminDeFicheValide(l) && l !== ecole && l !== temoin,
  )) {
    const v = await get(lien);
    if (v.statut === 200 && v.liens.includes(ecole)) {
      voisine = lien;
      break;
    }
  }
  if (voisine) ok(true, `École voisine trouvée : ${voisine} cite l'école de test`);
  else
    attente(
      'Voisine : aucune école ne cite l’école de test ; ajouter, dans la même ville, une école proche (moins de 5 km, même niveau), puis relancer.',
    );
  /** `true`/`false` si la fiche voisine répond 200 ; `null` quand elle ne répond pas (503, 404 : on relit). */
  const citeEncore = (chemin) => async () => {
    const l = await get(voisine);
    return l.statut === 200 ? l.liens.includes(chemin) : null;
  };
  const suivreLaVoisine = async (nom, chemin, attendu, delaiMs) => {
    if (!voisine) return;
    const t0 = performance.now();
    for (;;) {
      const cite = await citeEncore(chemin)();
      if (cite === attendu) {
        mesures[`voisine${nom}`] = { delaiMs: Math.round(performance.now() - t0) };
        ok(
          true,
          `Voisine : sa fiche ${attendu ? 'cite' : 'ne cite plus'} ${chemin} (${nom}) après ${Math.round((performance.now() - t0) / 100) / 10} s`,
        );
        return;
      }
      if (performance.now() - t0 > delaiMs) {
        ok(
          false,
          `Voisine : sa fiche ${attendu ? 'ne cite toujours pas' : 'cite encore'} ${chemin} (${nom}) après ${delaiMs / 1000} s`,
        );
        return;
      }
      await pause(pasMs);
    }
  };

  // 1. Ce que la fiche montre ---------------------------------------------------------------------------------------------------
  journal('— La fiche : titre, adresse canonique, données structurées, liens');
  const controlerLaFiche = (l, chemin, nom) => {
    ok(l.titre.length > 3 && l.titre.includes(MARQUE_TEST), `${nom} : titre « ${l.titre} »`);
    ok(
      l.canonique !== null && l.canonique.endsWith(chemin),
      `${nom} : adresse canonique ${l.canonique} (se termine par ${chemin})`,
    );
    const ecoleLd = l.donnees.find((d) => d && JSON.stringify(d).includes('"name"'));
    ok(Boolean(ecoleLd), `${nom} : données structurées lisibles (${l.donnees.length} bloc(s))`);
    if (ecoleLd) {
      const nomLd =
        (Array.isArray(ecoleLd['@graph']) ? ecoleLd['@graph'] : [ecoleLd]).find((x) => x?.name)
          ?.name ?? '';
      ok(
        l.titre.includes(nomLd) && nomLd.length > 0,
        `${nom} : le nom des données structurées (« ${nomLd} ») est celui du titre`,
      );
    }
  };
  controlerLaFiche(cible, ecole, 'Fiche');
  const verifierLesLiens = async (l, nom) => {
    const mauvais = [];
    for (const lien of l.liens.slice(0, 60)) {
      const r = await get(lien);
      if (r.statut >= 400) mauvais.push(`${lien} → ${r.statut}`);
    }
    ok(
      mauvais.length === 0,
      `${nom} : ${Math.min(l.liens.length, 60)} liens internes lus, aucun cassé${mauvais.length ? ` (${mauvais.join(' ; ')})` : ''}`,
    );
  };
  await verifierLesLiens(cible, 'Fiche');

  // 2. Cache froid, cache chaud -------------------------------------------------------------------------------------------------
  journal('— Cache froid, cache chaud');
  const froid = await get(ecole, { 'Cache-Control': 'no-cache' });
  const chaud = [];
  for (let i = 0; i < 5; i += 1) chaud.push((await get(ecole)).ms);
  mesures.cache = {
    froidMs: froid.ms,
    chaudMs: [...chaud].sort((a, b) => a - b)[2],
    origine: froid.origine,
    etag: froid.etag,
  };
  ok(
    froid.statut === 200 && chaud.length === 5,
    `Lecture à froid ${froid.ms} ms, à chaud (médiane de 5) ${mesures.cache.chaudMs} ms ; origine ${froid.origine ?? 'fichier construit'}`,
  );

  // 3. Les horaires --------------------------------------------------------------------------------------------------------------
  journal('— Horaires : le geste, puis ce que le site montre');
  const avantHoraires = await get(ecole);
  await pilote.horaires();
  const h = await jusqua(
    ecole,
    (l) => l.statut === 200 && l.horaires !== avantHoraires.horaires,
    delais.publication,
  );
  mesures.horaires = { delaiMs: h.ms };
  ok(
    h.ms !== null,
    `Horaires : le site montre « ${h.lecture.horaires} » (avant : « ${avantHoraires.horaires} »)${h.ms === null ? ` — rien après ${delais.publication / 1000} s` : ` après ${Math.round(h.ms / 100) / 10} s`}`,
  );
  if (h.ms !== null) {
    const encore = await get(ecole);
    ok(
      encore.horaires === h.lecture.horaires && encore.etag !== avantHoraires.etag,
      `Horaires : une seconde lecture montre la même chose, avec une autre étiquette (ETag ${avantHoraires.etag} → ${encore.etag})`,
    );
    ok(
      h.lecture.origine === 'calculee',
      `Horaires : la page vient du calcul à la publication (origine « ${h.lecture.origine} »)`,
    );
    ok(
      h.lecture.revision !== null && h.lecture.revision !== avantHoraires.revision,
      'Horaires : la révision servie a changé',
    );
  }
  const temoinApresHoraires = await get(temoin);
  ok(
    empreinte(temoinApresHoraires.html) === empreinteTemoin,
    'Horaires : l’école témoin n’a pas bougé',
  );

  // 4. Le retrait, avec l'ancienne étiquette ------------------------------------------------------------------------------------
  journal('— Retrait : une page déjà lue ne se ressert jamais (ancienne étiquette)');
  const avantRetrait = await get(ecole);
  const ancienne = avantRetrait.etag;
  await pilote.retirer();
  let troisCentQuatre = 0;
  const r = await jusqua(
    ecole,
    (l) => {
      if (l.statut === 304) troisCentQuatre += 1;
      return l.statut === 404 || l.statut === 410;
    },
    delais.retrait,
    ancienne ? { 'If-None-Match': ancienne } : {},
  );
  mesures.retrait = { delaiMs: r.ms, reponses304: troisCentQuatre };
  ok(
    r.ms !== null,
    `Retrait : la page répond ${r.lecture.statut}${r.ms === null ? ` — toujours ${r.lecture.statut} après ${delais.retrait / 1000} s` : ` après ${Math.round(r.ms / 100) / 10} s`}`,
  );
  ok(Boolean(ancienne), `Retrait : la page avait une étiquette (${ancienne}) à présenter`);
  const apres = await get(ecole, ancienne ? { 'If-None-Match': ancienne } : {});
  ok(
    apres.statut !== 304 && apres.statut !== 200,
    `Retrait : l'ancienne étiquette ne rend ni 304 ni la page (${apres.statut})`,
  );
  await suivreLaVoisine('retrait', ecole, false, delais.publication);
  const temoinApresRetrait = await get(temoin);
  ok(
    empreinte(temoinApresRetrait.html) === empreinteTemoin,
    'Retrait : l’école témoin n’a pas bougé',
  );

  // 5. Le rétablissement ---------------------------------------------------------------------------------------------------------
  journal('— Rétablissement : la page revient, avec ses liens');
  await pilote.retablir();
  const b = await jusqua(ecole, (l) => l.statut === 200, delais.retablissement);
  mesures.retablissement = { delaiMs: b.ms };
  ok(
    b.ms !== null,
    `Rétablissement : la page répond ${b.lecture.statut}${b.ms === null ? '' : ` après ${Math.round(b.ms / 100) / 10} s`}`,
  );
  if (b.ms !== null) {
    controlerLaFiche(b.lecture, ecole, 'Fiche rétablie');
    await verifierLesLiens(b.lecture, 'Fiche rétablie');
  }
  await suivreLaVoisine('rétablissement', ecole, true, delais.publication);

  // L'adresse de la fiche à la fin : celle d'origine, ou la nouvelle après le changement de nom.
  let ecoleFinale = ecole;
  // 6. Le changement de nom ------------------------------------------------------------------------------------------------------
  journal(
    '— Nom changé : nouvelle adresse, ancienne adresse, titre, adresse canonique, données structurées',
  );
  const n = await pilote.renommer(nouveauNom);
  if (!n?.chemin || !cheminDeFicheValide(n.chemin)) {
    noter(
      'ÉCHEC',
      `Nom changé : le pilote n'a pas donné la nouvelle adresse de la fiche (${n?.chemin})`,
    );
  } else {
    const nom = await jusqua(
      n.chemin,
      (l) => l.statut === 200 && l.titre.includes(nouveauNom),
      delais.nom,
    );
    mesures.nom = { delaiMs: nom.ms };
    ok(
      nom.ms !== null,
      `Nom changé : la nouvelle adresse ${n.chemin} répond ${nom.lecture.statut} avec « ${nom.lecture.titre ?? ''} »${nom.ms === null ? '' : ` après ${Math.round(nom.ms / 100) / 10} s`}`,
    );
    if (nom.ms !== null) controlerLaFiche(nom.lecture, n.chemin, 'Fiche renommée');
    if (n.chemin !== ecole) {
      const ancienneAdresse = await get(ecole);
      // Le Worker renvoie en 307 sans mémoire (`Cache-Control: no-store`) : une ancienne adresse ne se fige dans aucun cache.
      ok(
        [301, 302, 307, 308].includes(ancienneAdresse.statut) &&
          (ancienneAdresse.lieu ?? '').endsWith(n.chemin),
        `Nom changé : l'ancienne adresse ${ecole} renvoie vers la nouvelle (${ancienneAdresse.statut} ${ancienneAdresse.lieu ?? ''})`,
      );
      // Le périmètre `fiches` ne recalcule, au changement de nom, que la fiche et ses anciennes adresses : une fiche voisine garde
      // l'ancien nom et l'ancien lien jusqu'à la construction suivante, et ce lien renvoie vers la nouvelle adresse (limite héritée).
      if (voisine) {
        const v = await get(voisine);
        const citeNouvelle = v.statut === 200 && v.liens.includes(n.chemin);
        const citeAncienne = v.statut === 200 && v.liens.includes(ecole);
        const renvoie =
          [301, 302, 307, 308].includes(ancienneAdresse.statut) &&
          (ancienneAdresse.lieu ?? '').endsWith(n.chemin);
        mesures.voisineNom = { citeNouvelle, citeAncienne, ancienLienRenvoie: renvoie };
        if (citeNouvelle)
          ok(true, `Nom changé : la fiche voisine cite déjà la nouvelle adresse ${n.chemin}`);
        else
          ok(
            citeAncienne && renvoie,
            `Nom changé : la fiche voisine garde l'ancien lien ${ecole}, qui renvoie vers ${n.chemin} (limite héritée du périmètre « fiches » : mise à jour à la construction suivante)`,
          );
      }
    }
    ecoleFinale = n.chemin;
  }

  // 7. La photo retirée ----------------------------------------------------------------------------------------------------------
  journal('— Photo retirée');
  const fiche7 = await get(ecoleFinale);
  const photo = (fiche7.images ?? []).find((s) => s.includes('/medias/') || s.includes('/photos/'));
  if (!pilote.retirerPhoto)
    attente(
      'Photo retirée : ce pilote ne sait pas retirer une photo. En ligne : retirer la photo de l’école de test dans l’administration, puis relancer la recette sur cette étape.',
    );
  else if (!photo)
    attente(
      'Photo retirée : la fiche de test ne montre aucune photo publique ; en ajouter une avant la recette.',
    );
  else {
    const avantPhoto = await get(photo);
    ok(avantPhoto.statut === 200, `Photo : ${photo} est servie (${avantPhoto.statut})`);
    await pilote.retirerPhoto();
    const p = await jusqua(photo, (l) => l.statut === 404 || l.statut === 410, delais.photo);
    mesures.photo = { delaiMs: p.ms };
    ok(
      p.ms !== null,
      `Photo retirée : ${photo} répond ${p.lecture.statut}${p.ms === null ? '' : ` après ${Math.round(p.ms / 100) / 10} s`}`,
    );
    const f = await get(ecoleFinale);
    ok(!(f.images ?? []).includes(photo), 'Photo retirée : la fiche ne la montre plus');
  }

  // 8. Le témoin, à la fin -------------------------------------------------------------------------------------------------------
  const temoinFin = await get(temoin);
  ok(
    temoinFin.statut === 200 && empreinte(temoinFin.html) === empreinteTemoin,
    `École témoin : identique du début à la fin (empreinte ${empreinteTemoin})`,
  );

  const echecs = constats.filter((c) => c.etat === 'ÉCHEC').length;
  const attentes = constats.filter((c) => c.etat === 'ATTENTE').length;
  journal(
    `\n${echecs === 0 ? 'RECETTE VERTE' : `RECETTE ROUGE (${echecs} échec(s))`} — ${constats.filter((c) => c.etat === 'OK').length} OK, ${attentes} ATTENTE`,
  );
  return { vert: echecs === 0, echecs, attentes, constats, mesures };
}
