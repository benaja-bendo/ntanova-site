/**
 * « Les écoles » dans le navigateur (lot 4 bis, version 46, 16/11/2026) : la recherche, les filtres pilotés par les
 * données et leurs compteurs, le tri, l'adresse partageable, « Afficher plus », le résultat vide et ses sorties ; la vue
 * Carte se charge à part (`liste-carte.ts`), au premier toucher de « Carte ».
 *
 * La page construite montre déjà les 20 premières écoles : ce script ne sert qu'à filtrer. Il lit `/recherche.json` (construit
 * avec le site) et ne parle à aucun autre serveur. La position n'est demandée qu'à l'appui d'« Autour de moi » ou de « Près de
 * moi » ; elle sert à compter et à classer, dans le téléphone, et n'est envoyée à personne.
 */
import { echapper, htmlCarteEcole, htmlIcone } from '../../modele/carte-ecole';

const ICONE_CIBLE = htmlIcone('cible');
import { htmlFiltres } from '../../modele/filtres-html';
import type { Point } from '../../modele/geo';
import {
  compterLesEcoles,
  ecolesAffichees,
  ecrireEtat,
  filtrer,
  groupesAffiches,
  lireEtat,
  nombreDeFiltres,
  rayonsComptes,
  sortiesDuVide,
  titreDeLaListe,
  LIBELLES_DES_CYCLES,
  type EtatListe,
  type Groupe,
  type Trouvee,
} from '../../modele/liste-ecoles';
import type { LigneRecherche } from '../../modele/recherche';

function webgl2(): boolean {
  try {
    return !!document.createElement('canvas').getContext('webgl2');
  } catch {
    return false;
  }
}

/** 20 cartes, puis « Afficher plus » (décision du fondateur du 16/11). */
export const PAR_PAGE = 20;

type Carte = Awaited<ReturnType<typeof import('./liste-carte').ouvrirLaCarte>>;

export function demarrerListe(racine: HTMLElement): void {
  const $ = <T extends Element>(s: string) => racine.querySelector<T>(s);
  const titre = $<HTMLElement>('[data-titre]')!;
  const sousTitre = $<HTMLElement>('[data-sous-titre]')!;
  const champ = $<HTMLInputElement>('[data-recherche] input[name="q"]')!;
  const cartes = $<HTMLUListElement>('[data-cartes]')!;
  const plus = $<HTMLButtonElement>('[data-plus]')!;
  const affiche = $<HTMLElement>('[data-affiche]')!;
  const vide = $<HTMLElement>('[data-vide]')!;
  const panneau = $<HTMLElement>('[data-filtres]')!;
  const corps = $<HTMLElement>('[data-filtres-corps]')!;
  const voir = $<HTMLButtonElement>('[data-voir]')!;
  const puces = $<HTMLElement>('[data-puces]')!;
  const nombreFiltres = racine.querySelectorAll<HTMLElement>('[data-nombre-filtres]');
  const tri = $<HTMLSelectElement>('[data-tri]')!;
  const message = $<HTMLElement>('[data-message]')!;
  const zoneCarte = $<HTMLElement>('[data-zone-carte]')!;
  // Lot 1 de la refonte : le lieu écrit dans « Où ? », qu'on corrige quand il ne trouve rien.
  const modifierLieu = $<HTMLFormElement>('[data-modifier-lieu]');
  // Publication ciblée (ticket 316) : la page vient de la base, elle aussi. Un échec ne laisse pas ses cartes passer pour la réponse à
  // un choix, et une école partie entre l'ouverture et le premier geste quitte la liste. Sans ce repère, rien ne change.
  const aLaVisite = 'aLaVisite' in racine.dataset;
  const reessayer = $<HTMLButtonElement>('[data-reessayer]');
  const domaines = new Map<string, string>(JSON.parse(racine.dataset.domaines ?? '[]'));

  let etat: EtatListe = lireEtat(new URLSearchParams(location.search));
  let lignes: LigneRecherche[] | null = null;
  let pres: Point | null = null;
  let montrees = PAR_PAGE;
  let trouvees: Trouvee[] = [];
  let carte: Carte | null = null;
  let chargementCarte: Promise<Carte> | null = null;
  /** Publication ciblée : le doigt est posé ; une carte touchée ne change pas avant que son lien s'ouvre. */
  let appui = false;
  /** Les puces choisies au dernier dessin de la rangée (ticket 243). */
  let choixDeLaRangee = '';

  // Une seule lecture à la fois : au premier toucher, le geste et le clic qui le suit la demandaient chacun (trois
  // `recherche.json` vus le 29/11, ticket 242). Réussie, elle reste et rend les mêmes lignes ; un échec se rattrape au geste suivant.
  let lecture: Promise<LigneRecherche[]> | null = null;
  /** Le serveur a répondu, même pour refuser : les cartes de l'ouverture ne valent plus rien. */
  let reponse = false;
  const lire = (): Promise<LigneRecherche[]> => {
    lecture ??= fetch('/recherche.json')
      .then((r) => {
        reponse = true;
        if (!r.ok) throw new Error(`recherche.json : HTTP ${r.status}`);
        return r.json() as Promise<LigneRecherche[]>;
      })
      .then((l) => (lignes = l))
      .catch((e: unknown) => {
        lecture = null;
        throw e;
      });
    return lecture;
  };
  /** Rien ne choisit les écoles (ni recherche, ni lieu, ni filtre, ni zone) : la carte montre le pays sans elles. */
  const rienDeChoisi = () => !etat.q && !etat.ou && nombreDeFiltres(etat) === 0;

  const ecrireAdresse = () =>
    history.replaceState(null, '', `${location.pathname}${ecrireEtat(etat)}${location.hash}`);

  /** Ce que montre une liste de cartes, images comprises : une photo retirée seule la change aussi. Deux listes pareilles ne se
   *  redessinent pas. */
  const contenuDe = (liste: ParentNode) =>
    [...liste.querySelectorAll('[data-ecole]')]
      .map((c) => c.getAttribute('href') + c.innerHTML)
      .join('\n');

  function dessinerListe(siDifferente = false) {
    const tout = lignes!;
    const visibles = trouvees.slice(0, montrees);
    const html = visibles
      .map(
        (t, i) =>
          `<li>${htmlCarteEcole(t.ligne, { forme: 'ligne', distanceM: t.distance, prioritaire: i < 2 })}</li>`,
      )
      .join('');
    // Un `<template>` ne télécharge aucune image.
    const neuves = document.createElement('template');
    if (siDifferente) neuves.innerHTML = html;
    if (!siDifferente || contenuDe(neuves.content) !== contenuDe(cartes)) {
      const suivie =
        siDifferente && document.activeElement?.closest('[data-cartes] a')?.getAttribute('href');
      cartes.innerHTML = html;
      // Au clavier, le focus suit la même école ; si elle est partie, il revient au titre.
      if (suivie) prendreLeFocus(cartes.querySelector(`[href="${suivie}"]`));
    }
    const reste = trouvees.length - visibles.length;
    plus.hidden = reste <= 0;
    plus.textContent = `Afficher ${Math.min(reste, PAR_PAGE)} de plus`;
    affiche.hidden = trouvees.length === 0;
    affiche.textContent = ecolesAffichees(visibles.length, trouvees.length);
    titre.textContent = titreDeLaListe(etat, tout);
    const confirmees = trouvees.filter((t) => t.ligne.v).length;
    sousTitre.textContent = [
      compterLesEcoles(trouvees.length),
      confirmees > 0
        ? `${confirmees} confirmée${confirmees > 1 ? 's' : ''} par leur direction`
        : '',
      etat.tri === 'proches' && pres ? 'de la plus proche à la plus loin' : '',
    ]
      .filter(Boolean)
      .join(' · ');
    // Le résultat vide : chaque sortie dit combien d'écoles elle débloque, la plus utile d'abord. Sur téléphone, la vue
    // Carte le montre aussi, au-dessus de la carte (retour d'un relais, 26/11/2026 : elle ne le montrait pas).
    racine.dataset.resultat = trouvees.length === 0 ? 'vide' : 'trouve';
    if (trouvees.length === 0) {
      const sorties = sortiesDuVide(tout, etat, pres, domaines);
      vide.hidden = false;
      vide.querySelector('[data-sorties]')!.innerHTML = sorties
        .map(
          (s, i) =>
            `<li><button type="button" class="bouton${i === 0 ? '' : ' bouton-secondaire'}" data-sortie="${i}">${s.libelle.replace(/[<>&]/g, '')} · ${compterLesEcoles(s.nombre)}</button></li>`,
        )
        .join('');
      (vide as HTMLElement & { sorties?: typeof sorties }).sorties = sorties;
      if (modifierLieu) {
        modifierLieu.hidden = !etat.ou;
        modifierLieu.querySelector<HTMLInputElement>('input[name="ou"]')!.value = etat.ou;
      }
    } else vide.hidden = true;
  }

  function dessinerFiltres() {
    const tout = lignes!;
    const groupes = groupesAffiches(tout, etat, pres, domaines);
    corps.innerHTML = htmlFiltres(groupes, etat, pres ? rayonsComptes(tout, etat, pres) : null);
    const n = nombreDeFiltres(etat);
    nombreFiltres.forEach((x) => {
      x.textContent = String(n);
      x.hidden = n === 0;
    });
    voir.textContent =
      trouvees.length === 0 ? 'Aucune école' : `Voir ${compterLesEcoles(trouvees.length)}`;
    // Les puces de la barre : les choix faits, qu'une touche retire ; sans ville choisie, les villes pour aller vite.
    const choisies: string[] = [];
    // Le lieu de « Où ? » se relit en premier, et se retire sans toucher aux autres choix (lot 1 de la refonte).
    if (etat.ou)
      choisies.push(
        `<button type="button" class="pastille-choix puce-choisie" data-retirer-ou aria-pressed="true">Où : ${echapper(etat.ou)} <span class="filtre-croix" aria-hidden="true">×</span><span class="visuellement-cache"> (retirer le lieu)</span></button>`,
      );
    for (const g of groupes)
      for (const o of g.options.filter((x) => x.choisie))
        choisies.push(
          `<button type="button" class="pastille-choix puce-choisie" data-groupe="${g.groupe}" data-valeur="${o.valeur}" aria-pressed="true">${o.libelle} <span class="filtre-croix" aria-hidden="true">×</span><span class="visuellement-cache"> (retirer)</span></button>`,
        );
    if (etat.rayonM)
      choisies.push(
        `<button type="button" class="pastille-choix puce-choisie" data-rayon="${etat.rayonM}" aria-pressed="true">À ${etat.rayonM / 1000} km <span class="filtre-croix" aria-hidden="true">×</span></button>`,
      );
    if (etat.cadre)
      choisies.push(
        '<button type="button" class="pastille-choix puce-choisie" data-retirer-cadre aria-pressed="true">Zone de la carte <span class="filtre-croix" aria-hidden="true">×</span></button>',
      );
    const villes = groupes.find((g) => g.groupe === 'ville');
    const rapides =
      etat.choix.ville.length === 0 && villes
        ? villes.options.map(
            (o) =>
              `<button type="button" class="pastille-choix" data-groupe="ville" data-valeur="${o.valeur}" aria-pressed="false">${o.libelle} <span class="filtre-nombre">(${o.nombre})</span></button>`,
          )
        : [];
    const niveaux = groupes.find((g) => g.groupe === 'niveau');
    const rapidesNiveaux =
      etat.choix.niveau.length === 0 && niveaux
        ? niveaux.options.map(
            (o) =>
              `<button type="button" class="pastille-choix avec-disque" data-groupe="niveau" data-valeur="${o.valeur}" aria-pressed="false"><span class="disque disque-s c-${o.valeur}" aria-hidden="true">${o.valeur}</span>${LIBELLES_DES_CYCLES[o.valeur] ?? o.valeur}</button>`,
          )
        : [];
    const autour = etat.rayonM
      ? []
      : [
          `<button type="button" class="pastille-choix" data-rayon="3000" aria-pressed="false">${ICONE_CIBLE}Autour de moi</button>`,
        ];
    puces.innerHTML = [...choisies, ...autour, ...rapides, ...rapidesNiveaux].join('');
    // Au téléphone, la rangée défile au doigt ; les choix faits se posent en tête, contre « Filtres ». Restée poussée, elle
    // coupait « Filtres » à gauche après un choix au bout (ticket 243) : elle revient au début, seulement quand les choix
    // changent (pas au premier geste, quand le fichier arrive pendant que le doigt fait défiler la rangée).
    const cleDesChoix = choisies.join('');
    if (cleDesChoix !== choixDeLaRangee) {
      choixDeLaRangee = cleDesChoix;
      const barre = puces.closest<HTMLElement>('.liste-barre');
      if (barre && barre.scrollLeft > 0) barre.scrollLeft = 0;
    }
  }

  function calculer() {
    trouvees = filtrer(lignes!, etat, pres);
    if (etat.tri === 'proches' && !pres) tri.value = 'recentes';
    else tri.value = etat.tri;
  }

  function prendreLeFocus(ou?: HTMLElement | null) {
    titre.tabIndex = -1;
    (ou ?? titre).focus({ preventScroll: true });
  }
  /** Ce que « Réessayer » refera, une fois : le premier appui le prend, un nouvel échec le repose. Un second appui pendant l'attente
   *  annulerait le choix. `lecture` ne le dirait pas : elle peut venir d'un autre geste, et reste là une fois réussie. */
  let aRefaire: (() => Promise<void>) | null = null;
  /** Publication ciblée : le choix reste à refaire d'une touche ; aucune carte ni compte d'avant, sauf datés de l'ouverture. */
  function direLEchec(refaire: () => Promise<void>, dater = false) {
    aRefaire = refaire;
    reessayer!.hidden = false;
    message.textContent = `La liste ne se met pas à jour : vérifiez la connexion, puis touchez « Réessayer ».${
      dater ? ' Ces écoles sont celles de l’ouverture de la page.' : ''
    }`;
    if (dater) return;
    cartes.innerHTML = sousTitre.textContent = '';
    voir.textContent = 'Voir la liste';
    racine.dataset.resultat = 'echec';
  }
  reessayer?.addEventListener('click', () => {
    // WebKit enlève le focus au bouton qu'on touche, à chaque appui ; `appliquer` le rend au titre, s'il est encore là.
    reessayer.focus();
    const refaire = aRefaire;
    if (!refaire) return;
    aRefaire = null;
    message.textContent = 'Nouvel essai…';
    void refaire();
  });

  async function appliquer(
    changement?: (e: EtatListe) => EtatListe,
    garderLaPage = false,
  ): Promise<void> {
    try {
      await lire();
    } catch {
      if (aLaVisite) return direLEchec(() => appliquer(changement, garderLaPage));
      // Une coupure : la liste construite reste ; le prochain geste relit le fichier.
      message.textContent =
        'La liste ne se met pas à jour : vérifiez la connexion, puis touchez de nouveau votre choix.';
      return;
    }
    if (/^(La liste ne se met pas|Nouvel)/.test(message.textContent!)) message.textContent = '';
    if (changement) etat = changement(etat);
    if (!garderLaPage) montrees = PAR_PAGE;
    calculer();
    dessinerListe();
    dessinerFiltres();
    ecrireAdresse();
    if (reessayer) {
      // Le bouton part avec l'échec, même quand un autre geste a relu : le focus ne se perd pas avec lui.
      if (document.activeElement === reessayer) prendreLeFocus();
      reessayer.hidden = true;
    }
    void carte?.montrer(trouvees, etat);
  }

  /**
   * Le premier geste lit le fichier de la recherche, puis met les filtres et la carte à jour (la liste construite reste). En
   * vue Carte, les écoles attendent aussi ce geste (ticket 242, 29/11/2026). Rien de plus une fois le fichier lu.
   */
  function lireAuPremierGeste() {
    // Déjà lu, ou en cours de lecture (le geste sur la carte et celui sur la page arrivent ensemble).
    if (lecture) return;
    const geste = aLaVisite ? finDuGeste() : null;
    void lire()
      .then(() => {
        calculer();
        dessinerFiltres();
        void carte?.montrer(trouvees, etat);
        // Un choix resté sans réponse se refait ; sinon la liste ouverte se met à jour, si elle a changé.
        void geste?.then(() => (reessayer!.hidden ? dessinerListe(true) : aRefaire?.()));
      })
      .catch(async () => {
        if (!geste) return;
        await geste;
        // Un choix a répondu entre-temps, ou l'a déjà dit.
        if (lecture || racine.dataset.resultat === 'echec') return;
        // Sans aucune réponse, la liste reste, datée de l'ouverture. Une réponse refusée, ou coupée en route, la retire.
        direLEchec(() => appliquer(undefined, true), !reponse);
      });
  }
  /** Le doigt levé, et son clic passé : une carte touchée ne disparaît pas sous le doigt, son lien s'ouvre. */
  function finDuGeste(): Promise<void> {
    if (!appui) return Promise.resolve();
    return new Promise((fini) => {
      const lever = () => window.setTimeout(fini, 400);
      for (const fin of ['pointerup', 'pointercancel'])
        window.addEventListener(fin, lever, { once: true });
    });
  }

  const basculer = (g: Groupe, v: string) => {
    // Publication ciblée : le choix est celui qu'on voyait au toucher ; la même puce retouchée pendant une reprise ne l'annule pas.
    const vue = aLaVisite && etat;
    return appliquer((e) => {
      const deja = (vue || e).choix[g].includes(v);
      const choix = { ...e.choix, [g]: e.choix[g].filter((x) => x !== v) };
      if (!deja) choix[g].push(v);
      // Changer de ville efface les arrondissements de l'autre.
      if (g === 'ville') choix.arrondissement = [];
      return { ...e, choix };
    });
  };

  /** La position, demandée seulement sur ce geste ; un refus le dit et ne bloque rien (planche « position refusée »). */
  function demanderLaPosition(): Promise<Point | null> {
    if (pres) return Promise.resolve(pres);
    if (!('geolocation' in navigator)) {
      message.textContent =
        'Ce navigateur ne donne pas la position. Choisissez une ville ou un arrondissement.';
      return Promise.resolve(null);
    }
    message.textContent = 'Recherche de votre position…';
    return new Promise((resolve) =>
      navigator.geolocation.getCurrentPosition(
        (p) => {
          pres = { latitude: p.coords.latitude, longitude: p.coords.longitude };
          message.textContent = '';
          carte?.poserMaPosition(pres);
          resolve(pres);
        },
        () => {
          message.textContent =
            'Position refusée : la liste reste triée par écoles récemment vues. Choisissez une ville ou un arrondissement.';
          resolve(null);
        },
        { enableHighAccuracy: false, timeout: 10000, maximumAge: 300000 },
      ),
    );
  }

  // La feuille « Filtres » : un panneau à part sur téléphone, une colonne fixe sur ordinateur.
  const ouvrir = () => {
    panneau.dataset.ouvert = '';
    document.body.classList.add('filtres-ouverts');
    panneau.querySelector<HTMLElement>('[data-fermer-filtres]')?.focus();
  };
  const fermer = () => {
    delete panneau.dataset.ouvert;
    document.body.classList.remove('filtres-ouverts');
  };

  racine.addEventListener('click', async (ev) => {
    const cible = (ev.target as HTMLElement).closest<HTMLElement>(
      '[data-groupe][data-valeur], [data-rayon], [data-sortie], [data-plus], [data-ouvrir-filtres], [data-fermer-filtres], [data-voir], [data-effacer], [data-vue], [data-retirer-cadre], [data-retirer-ou], [data-chercher-zone], [data-fond-filtres]',
    );
    // `closest` remonte jusqu'à `<body>`, qui porte aussi `data-vue` : un clic hors des boutons de la page (une école de la
    // liste) passait pour « Liste » ou « Carte » et n'ouvrait plus rien après un aller-retour (vu le 17/11).
    if (!cible || !racine.contains(cible)) return;
    if (cible.dataset.groupe && cible.dataset.valeur !== undefined)
      return void basculer(cible.dataset.groupe as Groupe, cible.dataset.valeur);
    if (cible.dataset.rayon) {
      const r = Number(cible.dataset.rayon);
      if (etat.rayonM === r) return void appliquer((e) => ({ ...e, rayonM: null }));
      const p = await demanderLaPosition();
      if (!p) return void appliquer();
      return void appliquer((e) => ({ ...e, rayonM: r, tri: 'proches' }));
    }
    if (cible.dataset.sortie !== undefined) {
      const s = (vide as HTMLElement & { sorties?: { etat: EtatListe }[] }).sorties?.[
        Number(cible.dataset.sortie)
      ];
      if (s) return void appliquer(() => ({ ...s.etat }));
      return;
    }
    if ('plus' in cible.dataset) {
      montrees += PAR_PAGE;
      return void appliquer(undefined, true);
    }
    if ('ouvrirFiltres' in cible.dataset) {
      await appliquer();
      return ouvrir();
    }
    if (
      'fermerFiltres' in cible.dataset ||
      'voir' in cible.dataset ||
      'fondFiltres' in cible.dataset
    )
      return fermer();
    if ('effacer' in cible.dataset)
      return void appliquer((e) => ({
        ...lireEtat(new URLSearchParams()),
        tri: e.tri,
        vue: e.vue,
      }));
    if ('retirerCadre' in cible.dataset) return void appliquer((e) => ({ ...e, cadre: null }));
    if ('retirerOu' in cible.dataset) return void appliquer((e) => ({ ...e, ou: '' }));
    if ('chercherZone' in cible.dataset && carte) {
      const cadre = carte.cadre();
      carte.cacherChercher();
      return void appliquer((e) => ({ ...e, cadre }));
    }
    if (cible.dataset.vue) {
      ev.preventDefault();
      return void changerDeVue(cible.dataset.vue === 'carte' ? 'carte' : 'liste', true);
    }
  });

  panneau.addEventListener('keydown', (ev) => {
    if (ev.key === 'Escape') fermer();
  });

  let minuteur = 0;
  champ.addEventListener('input', () => {
    window.clearTimeout(minuteur);
    minuteur = window.setTimeout(
      () => void appliquer((e) => ({ ...e, q: champ.value.trim() })),
      150,
    );
  });
  champ.form?.addEventListener('submit', (ev) => {
    ev.preventDefault();
    champ.blur();
    void appliquer((e) => ({ ...e, q: champ.value.trim() }));
  });

  modifierLieu?.addEventListener('submit', (ev) => {
    ev.preventDefault();
    const ou = modifierLieu.querySelector<HTMLInputElement>('input[name="ou"]')!.value.trim();
    void appliquer((e) => ({ ...e, ou }));
  });

  tri.addEventListener('change', async () => {
    const valeur = tri.value as EtatListe['tri'];
    if (valeur === 'proches' && !(await demanderLaPosition()))
      return void appliquer((e) => ({ ...e, tri: 'recentes' }));
    void appliquer((e) => ({ ...e, tri: valeur }));
  });

  // La vue Carte : le moteur ne se charge qu'au premier toucher de « Carte ».
  async function changerDeVue(vue: EtatListe['vue'], glisser = false) {
    etat = { ...etat, vue };
    const basculer = () => {
      racine.dataset.vueActuelle = vue;
      document.body.dataset.vue = vue;
      racine.querySelectorAll<HTMLElement>('.liste-vue[data-vue]').forEach((b) => {
        b.setAttribute('aria-pressed', String(b.dataset.vue === vue));
      });
    };
    // Liste → Carte glisse vers la gauche, Carte → Liste vers la droite (View Transitions du navigateur : aucun script de
    // plus). Sans elles, ou quand le téléphone demande moins d'animations, la vue change d'un coup, comme avant.
    if (
      glisser &&
      'startViewTransition' in document &&
      !window.matchMedia('(prefers-reduced-motion: reduce)').matches
    ) {
      document.documentElement.dataset.sens = vue === 'carte' ? 'avant' : 'arriere';
      // Un onglet caché ou un second toucher l'interrompt : la vue change quand même, sans erreur dans la console.
      document.startViewTransition(basculer).ready.catch(() => undefined);
    } else basculer();
    ecrireAdresse();
    if (vue !== 'carte') return;
    // Ticket 242 : sans aucun choix, la carte s'ouvre sans attendre le fichier de la recherche ; il part au premier geste.
    if (lecture || !rienDeChoisi()) await lire().catch(() => undefined);
    if (lignes && !trouvees.length && rienDeChoisi()) calculer();
    // Sans WebGL2, rien de la carte n'est téléchargé : la liste reste, la carte le dit (planche des trois états).
    if (!webgl2()) {
      zoneCarte.dataset.etat = 'sans-carte';
      return;
    }
    chargementCarte ??= import('./liste-carte').then((m) =>
      m.ouvrirLaCarte({
        zone: zoneCarte,
        surChoix: (id) => montrerDansLaListe(id),
        surFermeture: () => activer(null),
        position: () => pres,
        surGeste: lireAuPremierGeste,
      }),
    );
    try {
      carte = await chargementCarte;
      void carte.montrer(trouvees, etat);
    } catch (e) {
      console.error('carte :', e);
      zoneCarte.dataset.etat = 'echec';
    }
  }

  /** Une école touchée sur la carte : la liste défile jusqu'à elle (ordinateur) ; l'aperçu s'ouvre (téléphone, `liste-carte`). */
  function montrerDansLaListe(id: string) {
    const i = trouvees.findIndex((t) => t.ligne.i === id);
    if (i < 0) return;
    if (i >= montrees) {
      montrees = Math.ceil((i + 1) / PAR_PAGE) * PAR_PAGE;
      dessinerListe();
    }
    activer(id)?.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
  }

  /** L'école choisie, encadrée dans la liste ; `null` n'en encadre aucune. */
  function activer(id: string | null): HTMLElement | null {
    cartes
      .querySelectorAll('.carte-ecole-active')
      .forEach((x) => x.classList.remove('carte-ecole-active'));
    if (!id) return null;
    const lien = cartes.querySelector<HTMLElement>(`[data-ecole="${CSS.escape(id)}"]`);
    lien?.classList.add('carte-ecole-active');
    return lien;
  }

  // Vue Carte sur ordinateur (option A du fondateur, 17/11) : le premier clic sur une école de la liste fait voler la carte
  // vers elle et ouvre l'aperçu (« Voir la fiche ») ; un second clic sur la même école ouvre sa fiche. Un clic avec Ctrl,
  // ⌘, Maj ou la molette garde son sens habituel, et une école sans position ouvre sa fiche.
  cartes.addEventListener('click', (ev) => {
    if (!carte || racine.dataset.vueActuelle !== 'carte') return;
    if (!window.matchMedia('(min-width: 64rem)').matches) return;
    if (ev.button !== 0 || ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey) return;
    const lien = (ev.target as HTMLElement).closest<HTMLElement>('[data-ecole]');
    const id = lien?.dataset.ecole;
    if (!lien || !id || lien.classList.contains('carte-ecole-active')) return;
    // Ticket 242 : au premier clic, les écoles de la carte peuvent encore arriver ; on les attend. Une école sans position
    // ouvre sa fiche, comme avant.
    ev.preventDefault();
    const ouverte = carte;
    void lire()
      .catch(() => undefined)
      .then(() => ouverte.choisir(id, true))
      .then((ok) => (ok ? activer(id) : location.assign((lien as HTMLAnchorElement).href)));
  });

  // Survoler une école de la liste allume son marqueur (ordinateur).
  cartes.addEventListener('pointerover', (ev) => {
    if (!carte || ev.pointerType !== 'mouse') return;
    const id =
      (ev.target as HTMLElement).closest<HTMLElement>('[data-ecole]')?.dataset.ecole ?? null;
    carte.allumer(id);
  });
  cartes.addEventListener('pointerleave', () => carte?.allumer(null));

  // Au départ : l'état de l'adresse s'applique s'il y en a un ; sinon la liste construite reste telle quelle, et le fichier ne
  // se lit qu'au premier geste.
  if (etat.rayonM && !pres)
    message.textContent =
      'Touchez « Autour de moi » pour donner votre position : elle reste dans votre téléphone.';
  if (aLaVisite) {
    racine.addEventListener('pointerdown', () => (appui = true), { capture: true, passive: true });
    for (const fin of ['pointerup', 'pointercancel'])
      window.addEventListener(fin, () => (appui = false), { capture: true });
  }
  racine.dataset.pret = '';
  champ.value = etat.q;
  const parametres = new URLSearchParams(location.search);
  const avecEtat = location.search.length > 1;
  // `?ecole=<identifiant>` (l'ancien `/carte/?ecole=…`, le lien « Voir sur la carte » d'une fiche) : la vue Carte, l'école choisie.
  const ecoleDemandee = parametres.get('ecole');
  // Ticket 242 (C1) : `?vue=carte` seul ouvre la carte du pays sans rien lire ; un choix dans l'adresse (école, zone,
  // recherche, filtre, tri) lit tout de suite ce qu'il lui faut.
  const carteSeule =
    avecEtat && etat.vue === 'carte' && [...parametres.keys()].every((k) => k === 'vue');
  if (avecEtat && !carteSeule) {
    void appliquer().then(async () => {
      const demandee = ecoleDemandee
        ? lignes?.find((l) => l.i === ecoleDemandee || l.u.endsWith(`-${ecoleDemandee}/`))
        : undefined;
      if (etat.vue === 'carte' || demandee) {
        await changerDeVue('carte');
        if (demandee) void carte?.choisir(demandee.i);
      }
    });
  } else {
    if (carteSeule) void changerDeVue('carte');
    // Le premier geste (toucher, focus) lit le fichier de la recherche. « Liste » et « Carte » n'en sont pas un : changer de
    // vue ne demande aucune donnée (ticket 242). Après un échec, le geste suivant réessaie ; « Réessayer », lui, attend d'être
    // activé : y arriver au clavier ne relit rien.
    const premierGeste = (ev: Event) => {
      const bascule = (ev.target as Element | null)?.closest('[data-vue], [data-reessayer]');
      if (bascule && racine.contains(bascule)) return;
      lireAuPremierGeste();
    };
    racine.addEventListener('pointerdown', premierGeste, { passive: true });
    racine.addEventListener('focusin', premierGeste);
  }
}
