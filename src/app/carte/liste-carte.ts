/**
 * La vue Carte de « Les écoles » (lot 4 bis, version 46, 16/11/2026) : la même liste, sur la carte. Chargée au premier
 * toucher de « Carte » ; MapLibre et les tuiles viennent avec elle (îlot ≤ 500 Ko, décision du 04/11).
 *
 * - les épingles sont celles de la liste filtrée (seules les écoles vues sur place ont une position publique, 03/11) ;
 * - survoler une école de la liste l'allume (halo, nom) et, hors de la carte, la carte glisse jusqu'à elle ;
 * - toucher une épingle, ou une école de la liste (ordinateur, option A du fondateur, 17/11), fait voler la carte vers elle
 *   et ouvre l'aperçu en bas : Voir la fiche, Y aller ; l'épingle touchée montre aussi l'école dans la liste ;
 * - un changement de recherche ou de filtre fait voler la carte vers les écoles retenues ; sans choix, le pays entier, qui
 *   tient toujours en entier dans la carte (17/11) ;
 * - après un déplacement, « Chercher dans cette zone » ; le toucher ajoute la puce « Zone de la carte × » à l'adresse ;
 * - la position, quand elle est donnée par « Autour de moi », se pose en point bleu, sans jamais partir du téléphone.
 */
import { Marker, type GeoJSONSource, type MapLibreMap } from 'maplibre-gl';
import { htmlCarteEcole } from '../../modele/carte-ecole';
import type { FeatureEcole } from '../../modele/carte/donnees';
import { SOURCE_ECOLES } from '../../modele/carte/couches';
import { ZOOM_MAX_DE_LA_CARTE, zoomMaxEn, type Fenetre } from '../../modele/carte/fond';
import {
  boiteQuiTient,
  cadrageDeLaSelection,
  cleDeLaSelection,
  margesDuCadrage,
  selectionVide,
} from '../../modele/carte/vue-carte';
import type { Point } from '../../modele/geo';
import type { Cadre, EtatListe, Trouvee } from '../../modele/liste-ecoles';
import { montrerLEcoleChoisie } from './choisie';
import { demarrerLaCarte } from './ilot';

export interface OuvertureDeLaCarte {
  zone: HTMLElement;
  /** Une épingle touchée : l'identifiant du campus. */
  surChoix: (id: string) => void;
  /** L'aperçu fermé : plus aucune école choisie. */
  surFermeture: () => void;
  position: () => Point | null;
  /** Un geste sur la carte (toucher, molette, clavier) : la page lit alors ses écoles, si ce n'est fait (ticket 242). */
  surGeste?: () => void;
}

/** Les vols de la carte : 0,7 s, ou rien quand le téléphone demande moins d'animations. */
const sansAnimation = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;
const DUREE_DU_VOL = 700;

export async function ouvrirLaCarte(o: OuvertureDeLaCarte) {
  const toile = o.zone.querySelector<HTMLElement>('[data-toile]')!;
  const chercher = o.zone.querySelector<HTMLElement>('[data-chercher-zone]')!;
  const apercu = o.zone.querySelector<HTMLElement>('[data-apercu]')!;
  o.zone.dataset.etat = 'chargement';
  // Après 10 s : « La connexion est lente », et la liste reste là, aux mêmes filtres (planche des trois états).
  const lente = window.setTimeout(() => (o.zone.dataset.lente = ''), 10000);

  /**
   * Ticket 242 (29/11/2026, option C du fondateur) : les écoles (`ecoles.geojson`) ne partent pas avec la carte. Le premier
   * affichage montre le pays et ses villes (`zones.geojson`) ; elles arrivent au premier geste, ou tout de suite quand la page
   * en a besoin (une école, une zone, une recherche, un filtre). Une attente qui se voit est dite en haut de la carte ; un
   * échec aussi, et le geste suivant réessaie.
   */
  const etatDesEcoles = o.zone.querySelector<HTMLElement>('[data-ecoles-etat]');
  const dire = (texte: string | null) => {
    if (etatDesEcoles) {
      etatDesEcoles.textContent = texte ?? '';
      etatDesEcoles.hidden = !texte;
    }
    o.zone.toggleAttribute('data-ecoles-attente', !!texte);
  };
  let parId = new Map<string, FeatureEcole>();
  let lecture: Promise<void> | null = null;
  let lues = false;
  function chargerLesEcoles(): Promise<void> {
    lecture ??= (async () => {
      const annonce = window.setTimeout(() => dire('Chargement des écoles…'), 300);
      try {
        const r = await fetch('/carte/ecoles.geojson');
        if (!r.ok) throw new Error(`ecoles.geojson : HTTP ${r.status}`);
        const geo = (await r.json()) as { features: FeatureEcole[] };
        parId = new Map(geo.features.map((f) => [f.properties.id, f]));
        lues = true;
        dire(null);
      } catch (e) {
        lecture = null;
        dire(
          'Les écoles ne se chargent pas : vérifiez la connexion, puis touchez de nouveau la carte.',
        );
        throw e;
      } finally {
        window.clearTimeout(annonce);
      }
    })();
    return lecture;
  }
  let dernieres: Trouvee[] = [];
  let pret = false;
  let deplaceParLaPage = false;
  let choisie: FeatureEcole | undefined;

  const boite = JSON.parse(o.zone.dataset.boite ?? 'null') as Fenetre;
  const carte: MapLibreMap = await demarrerLaCarte({
    toile,
    boite,
    integree: false,
    ecolesPlusTard: true,
    surPrete: () => {
      window.clearTimeout(lente);
      delete o.zone.dataset.lente;
      o.zone.dataset.etat = 'prete';
    },
    // Sans fond, les zones et les épingles se dessinent quand même : la carte est prête, le fond manque.
    surFondAbsent: () => {
      o.zone.dataset.fond = 'absent';
      window.clearTimeout(lente);
      delete o.zone.dataset.lente;
      o.zone.dataset.etat = 'prete';
    },
    // L'aperçu s'ouvre d'abord : le vol tient compte de sa hauteur (ticket 243).
    surSelection: (p) => {
      const f = parId.get(p.id);
      choisir(p.id);
      if (f) volerVers(f);
    },
  });

  await new Promise<void>((r) => (carte.loaded() ? r() : carte.once('load', () => r())));
  pret = true;

  /**
   * Au téléphone, le bouton « Liste » flotte en bas de la carte (ticket 243, 29/11/2026) : les pixels qu'il recouvre, lus sur
   * la page (sa place et sa taille viennent de la feuille de style), et 8 d'air. Sur ordinateur, il n'existe pas : 0.
   */
  const bouton = o.zone.querySelector<HTMLElement>('.liste-retour');
  const reserveDuBouton = () => {
    if (!bouton?.getClientRects().length) return 0;
    return Math.max(
      0,
      o.zone.getBoundingClientRect().bottom - bouton.getBoundingClientRect().top + 8,
    );
  };

  // Le pays entier tient dans la carte, quelle que soit sa forme, au-dessus du bouton « Liste » : la boîte où elle se
  // promène suit la taille de la toile.
  const ajusterLaBoite = () => {
    const c = carte.getContainer();
    const [o0, s0, e0, n0] = boiteQuiTient(
      c.clientWidth,
      c.clientHeight,
      undefined,
      undefined,
      reserveDuBouton(),
    );
    carte.setMaxBounds([o0, s0, e0, n0]);
  };
  ajusterLaBoite();
  carte.on('resize', ajusterLaBoite);

  /** L'aperçu ouvert cache le bouton « Liste », qu'il recouvre ; sa croix le ferme et le bouton revient (ticket 243). */
  function montrerLApercu(ouvert: boolean) {
    apercu.hidden = !ouvert;
    o.zone.toggleAttribute('data-apercu-ouvert', ouvert);
  }

  /** Une école choisie (épingle ou carte de la liste) : elle s'allume ; l'aperçu s'ouvre en bas de la carte. */
  function choisir(id: string, depuisLaListe = false) {
    const f = parId.get(id);
    choisie = f;
    montrerLEcoleChoisie(carte, f);
    if (!depuisLaListe) o.surChoix(id);
    const t = dernieres.find((x) => x.ligne.i === id);
    if (!t) return;
    const itineraire =
      t.ligne.la !== undefined && t.ligne.lo !== undefined
        ? `https://www.google.com/maps/dir/?api=1&destination=${t.ligne.la},${t.ligne.lo}`
        : null;
    apercu.innerHTML =
      htmlCarteEcole(t.ligne, { forme: 'ligne', distanceM: t.distance, prioritaire: true }) +
      `<div class="liste-apercu-actions"><a class="bouton" href="${t.ligne.u}">Voir la fiche</a>${
        itineraire ? `<a class="bouton bouton-secondaire" href="${itineraire}">Y aller</a>` : ''
      }<button type="button" class="bouton-rond liste-apercu-fermer" data-fermer-apercu aria-label="Fermer l’aperçu">×</button></div>`;
    montrerLApercu(true);
  }

  /** La carte vole vers une école : centrée, assez près pour voir sa rue (jamais plus loin que les tuiles du lieu). */
  function volerVers(f: FeatureEcole) {
    const [lng, lat] = f.geometry.coordinates;
    deplaceParLaPage = true;
    carte.setMaxZoom(ZOOM_MAX_DE_LA_CARTE);
    // L'aperçu s'ouvre en bas de la carte : l'école se pose plus haut, et ses voisines restent visibles (17/11). Un aperçu
    // haut (nom long, petit écran : ticket 243) la pose au milieu de ce qui reste de carte au-dessus de lui ; la pointe de
    // l'épingle est en bas, 20 px plus bas que ce milieu, pour que l'épingle entière y tienne.
    const hauteur = carte.getContainer().clientHeight;
    const sousLApercu = apercu.hidden ? 0 : apercu.offsetHeight + 12;
    carte.flyTo({
      center: [lng, lat],
      zoom: Math.min(Math.max(carte.getZoom(), 15), zoomMaxEn(lng, lat)),
      offset: [0, -Math.round(Math.max(hauteur * 0.2, sousLApercu / 2 - 20))],
      duration: sansAnimation() ? 0 : DUREE_DU_VOL,
    });
  }

  apercu.addEventListener('click', (ev) => {
    if ((ev.target as HTMLElement).closest('[data-fermer-apercu]')) {
      montrerLApercu(false);
      choisie = undefined;
      montrerLEcoleChoisie(carte);
      o.surFermeture();
    }
  });

  // « Chercher dans cette zone » : seulement après un déplacement fait par la personne.
  carte.on('movestart', (e) => {
    if ((e as { originalEvent?: unknown }).originalEvent && !deplaceParLaPage)
      chercher.hidden = false;
  });
  carte.on('moveend', () => (deplaceParLaPage = false));

  let glissement = 0;
  let moi: Marker | null = null;
  function poserMaPosition(p: Point) {
    if (!pret) return;
    const point = document.createElement('span');
    point.className = 'carte-moi';
    point.setAttribute('aria-label', 'Votre position');
    moi?.remove();
    moi = new Marker({ element: point }).setLngLat([p.longitude, p.latitude]).addTo(carte);
  }
  const p0 = o.position();
  if (p0) poserMaPosition(p0);

  let derniereCle: string | null = null;
  let dernierEtat: EtatListe | null = null;
  let tour = 0;

  // Le premier geste sur la carte (toucher, molette, clavier) charge ses écoles et demande à la page les siennes ; après un
  // échec, le geste suivant réessaie (ticket 242).
  const geste = (ev: Event) => {
    // « Liste » n'est pas un geste : changer de vue ne demande aucune donnée.
    const bascule = (ev.target as Element | null)?.closest('[data-vue]');
    if (bascule && o.zone.contains(bascule)) return;
    o.surGeste?.();
    if (lues) return;
    void chargerLesEcoles()
      .then(() => dernierEtat && montrer(dernieres, dernierEtat))
      .catch(() => undefined);
  };
  for (const t of ['pointerdown', 'wheel', 'keydown'] as const)
    o.zone.addEventListener(t, geste, { passive: true });
  /**
   * Les épingles de la sélection. Quand la recherche ou un filtre a changé (pas le tri, ni « Afficher plus », ni « Chercher
   * dans cette zone »), la carte vole vers les écoles retenues ; sans aucun choix, vers le pays entier.
   *
   * Ticket 242 : sans aucun choix ni école lue, le pays se montre sans attendre les écoles ; sinon, elles se chargent d'abord
   * (seul le dernier appel continue après l'attente).
   */
  async function montrer(trouvees: Trouvee[], etat: EtatListe) {
    dernieres = trouvees;
    dernierEtat = etat;
    const ce = ++tour;
    const sansChoix = selectionVide(etat) && !etat.cadre;
    if (lecture || trouvees.length > 0 || !sansChoix) {
      try {
        await chargerLesEcoles();
      } catch {
        return;
      }
      if (ce !== tour) return;
    }
    const features = trouvees.flatMap((t) => {
      const f = parId.get(t.ligne.i);
      return f ? [f] : [];
    });
    (carte.getSource(SOURCE_ECOLES) as GeoJSONSource | undefined)?.setData({
      type: 'FeatureCollection',
      features,
    });
    // « Aucune de ces écoles n'a de position » seulement quand des écoles répondent (retour d'un relais, 26/11/2026 : la carte
    // le disait aussi d'une recherche qui ne trouvait rien ; le résultat vide et ses sorties le disent alors, `liste-ecoles.ts`).
    o.zone.dataset.aucune = trouvees.length > 0 && features.length === 0 ? 'oui' : 'non';
    // Carte cachée (vue Liste) : elle n'a pas de taille ; le cadrage attend son retour à l'écran.
    if (o.zone.clientWidth === 0) return;
    carte.resize();
    const cle = cleDeLaSelection(etat);
    const premiere = derniereCle === null;
    if (cle === derniereCle) return;
    derniereCle = cle;
    // Une autre sélection : l'aperçu de l'école choisie se ferme.
    montrerLApercu(false);
    choisie = undefined;
    montrerLEcoleChoisie(carte);
    const cadrage = cadrageDeLaSelection(
      etat,
      features.map((f) => f.geometry.coordinates),
    );
    if (!cadrage) return;
    const [w, s, e, n] = cadrage.boite;
    deplaceParLaPage = true;
    // Le plafond posé hors des villes (zoom 10) ne doit pas retenir un vol vers Pointe-Noire ou Brazzaville.
    carte.setMaxZoom(ZOOM_MAX_DE_LA_CARTE);
    carte.fitBounds(
      [
        [w, s],
        [e, n],
      ],
      {
        // Au téléphone, aucune école ni ville sous le bouton « Liste » au cadrage proposé (ticket 243).
        padding: margesDuCadrage(reserveDuBouton()),
        maxZoom: cadrage.zoomMax,
        duration: premiere || sansAnimation() ? 0 : DUREE_DU_VOL,
      },
    );
  }

  return {
    montrer,
    chargerLesEcoles,
    /**
     * Choisir une école (lien d'une fiche, ou carte de la liste touchée) : la carte vole vers elle et l'allume. Faux quand elle
     * n'a pas de position (ou que les écoles ne se chargent pas).
     */
    async choisir(id: string, depuisLaListe = false): Promise<boolean> {
      try {
        await chargerLesEcoles();
      } catch {
        return false;
      }
      const f = parId.get(id);
      if (!f) return false;
      choisir(id, depuisLaListe);
      volerVers(f);
      return true;
    },
    poserMaPosition,
    /**
     * Survol d'une école de la liste : son épingle s'allume ; rien, elle s'éteint. Hors de la carte, la carte glisse jusqu'à
     * elle, sans changer de zoom, après un court arrêt de la souris (pas à chaque carte qui passe en faisant défiler).
     */
    allumer(id: string | null) {
      const f = id ? parId.get(id) : undefined;
      window.clearTimeout(glissement);
      // La souris quitte la liste : l'école choisie (aperçu ouvert) reste allumée.
      montrerLEcoleChoisie(carte, f ?? choisie);
      if (!f || carte.getBounds().contains(f.geometry.coordinates)) return;
      glissement = window.setTimeout(() => {
        deplaceParLaPage = true;
        carte.easeTo({ center: f.geometry.coordinates, duration: sansAnimation() ? 0 : 400 });
      }, 300);
    },
    cadre(): Cadre {
      const b = carte.getBounds();
      return [b.getWest(), b.getSouth(), b.getEast(), b.getNorth()];
    },
    cacherChercher() {
      chercher.hidden = true;
    },
  };
}
