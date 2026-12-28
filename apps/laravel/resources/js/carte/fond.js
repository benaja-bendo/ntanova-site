import { CONTOUR_DU_CONGO } from '../../../../../src/modele/carte-accueil';
import {
    BOITE_DU_PAYS,
    ZOOM_MAX_DE_LA_CARTE,
    ZOOM_MAX_DU_CADRE_PAR_DEFAUT,
    ZOOM_MIN_DE_LA_CARTE,
    zoomMaxEn,
} from '../../../../../src/modele/carte/fond';
import { boiteQuiTient } from '../../../../../src/modele/carte/vue-carte';
import travailleur from 'maplibre-gl/dist/maplibre-gl-worker.mjs?url';
import { setWorkerUrl, Map, NavigationControl, ScaleControl, LngLatBounds, addProtocol } from 'maplibre-gl';
import 'maplibre-gl/dist/maplibre-gl.css';

// Au-delà de ce zoom, chaque école a son point.
const DERNIER_GROUPE = 15;

/** Servi par le site : le navigateur refuse un travailleur venu d'ailleurs. */
export const poserTravailleur = () => setWorkerUrl(travailleur);

export async function fond(tuiles) {
    if (!tuiles) return {
        version: 8, sources: {}, glyphs: location.origin + '/polices/carte/{fontstack}/{range}.pbf',
        layers: [{id:'papier', type:'background', paint:{'background-color':'#f1efe3'}}],
    };
    const [{ Protocol }, style] = await Promise.all([
        import('pmtiles'), fetch('/carte/style.json').then(r=>r.json()),
    ]);
    addProtocol('pmtiles', new Protocol().tile);
    const cibleTuiles = /^https:\/\//.test(tuiles) ? tuiles : location.origin + tuiles;
    style.sources.fond.url = 'pmtiles://' + cibleTuiles;
    style.glyphs = location.origin + style.glyphs;
    return style;
}

function lireHash(hash = location.hash) {
    const m = /^#([\d.]+)\/(-?[\d.]+)\/(-?[\d.]+)$/.exec(hash);
    if (!m) return null;
    const [zoom, lat, lon] = m.slice(1).map(Number);
    if (![zoom, lat, lon].every(Number.isFinite)) return null;
    if (zoom < ZOOM_MIN_DE_LA_CARTE || zoom > ZOOM_MAX_DE_LA_CARTE || lat < -6 || lat > 5 || lon < 10 || lon > 20) return null;
    return { zoom, lat, lon };
}

function formaterHash(zoom, lat, lon) {
    return '#' + Number(zoom.toFixed(2)) + '/' + Number(lat.toFixed(5)) + '/' + Number(lon.toFixed(5));
}

function dansPays(lon, lat) {
    const [ouest, sud, est, nord] = BOITE_DU_PAYS;
    return lon >= ouest && lon <= est && lat >= sud && lat <= nord;
}

/**
 * « vues » : l’aperçu (montrer, dire, vider) et la liste (survoler, choisir), que la carte tient à jour.
 * « sansPoint » : l’école demandée répond à la recherche, mais n’a pas de point.
 */
export async function dessiner(el, numero, vues, initiaux = [], sansPoint = false) {
    const cible = el('fond');
    const tuiles = cible.dataset.tuiles || (cible.dataset.rues === '1' ? '/carte/congo.pmtiles' : '');
    const rues = Boolean(tuiles);
    const plafondZoom = (lon, lat) => (rues ? zoomMaxEn(lon, lat) : ZOOM_MAX_DE_LA_CARTE);
    const marges = { top: 55, right: 76, bottom: 70, left: 76 };
    poserTravailleur();
    const style = await fond(tuiles);
    cible.hidden = false;
    // En bas, la place du nom de Pointe-Noire au-dessus de l'échelle.
    const boite = boiteQuiTient(cible.clientWidth, cible.clientHeight, BOITE_DU_PAYS, 0.04, 48);
    const choisiInitial = initiaux.find(p => String(p.id) === numero || (numero && numero.endsWith('-' + p.id)));
    const hashInitial = lireHash();
    let vueInitiale = { center: [15, -1], zoom: ZOOM_MIN_DE_LA_CARTE, maxZoom: ZOOM_MAX_DE_LA_CARTE };
    if (choisiInitial) {
        const [lon, lat] = choisiInitial.geometry.coordinates;
        const max = plafondZoom(lon, lat);
        vueInitiale = { center: [lon, lat], zoom: Math.min(15, max), maxZoom: max };
    } else if (hashInitial) {
        const max = plafondZoom(hashInitial.lon, hashInitial.lat);
        const z = Math.max(ZOOM_MIN_DE_LA_CARTE, Math.min(hashInitial.zoom, max));
        vueInitiale = { center: [hashInitial.lon, hashInitial.lat], zoom: z, maxZoom: max };
        if (Math.abs(z - hashInitial.zoom) > 0.01) {
            const url = new URL(location.href);
            url.hash = formaterHash(z, hashInitial.lat, hashInitial.lon);
            history.replaceState(history.state, '', url);
        }
    } else if (initiaux.length) {
        const cadre = initiaux.reduce((b, p) => b.extend(p.geometry.coordinates), new LngLatBounds());
        const centre = cadre.getCenter();
        const max = plafondZoom(centre.lng, centre.lat);
        vueInitiale = { bounds: cadre, fitBoundsOptions: { padding: marges, maxZoom: Math.min(ZOOM_MAX_DU_CADRE_PAR_DEFAUT, max) }, maxZoom: max };
    }
    const carte = new Map({
        container: cible, style, ...vueInitiale,
        minZoom: ZOOM_MIN_DE_LA_CARTE, maxBounds: [...boite],
        pixelRatio: Math.min(window.devicePixelRatio || 1, 2),
        dragRotate: false, touchPitch: false, scrollZoom: false, attributionControl: false,
        locale: {'NavigationControl.ZoomIn':'Zoom avant','NavigationControl.ZoomOut':'Zoom arrière','Map.Title':'Carte des établissements'},
    });
    carte.addControl(new NavigationControl({showCompass:false}));
    carte.addControl(new ScaleControl());
    const alerte = document.createElement('p');
    alerte.className='note';
    alerte.textContent = rues ? '' : 'Carte simplifiée sans rues. Les contours sont indicatifs.';
    cible.after(alerte);
    carte.on('error', () => { alerte.textContent='Une partie du fond de carte est indisponible. Les fiches restent accessibles dans la liste.'; });
    await new Promise((ok, erreur) => {
        const limite=setTimeout(()=>erreur(new Error('Délai dépassé')),15000);
        // Dès que le style est prêt : sur une petite connexion, les écoles se posent sans attendre les rues.
        carte.once('style.load',()=>{clearTimeout(limite);ok();});
    });
    // Simple repère à l’échelle du pays. Le cadrage et les distances utilisent uniquement les positions des sites.
    if (!rues) {
        carte.addSource('congo', {type:'geojson',data:{
            type:'Feature', properties:{}, geometry:{type:'Polygon',coordinates:[[...CONTOUR_DU_CONGO,CONTOUR_DU_CONGO[0]]]},
        }});
        carte.addLayer({id:'silhouette',type:'fill',source:'congo',maxzoom:9,
            paint:{'fill-color':'#bad7c8','fill-opacity':['interpolate',['linear'],['zoom'],6,0.8,9,0]}});
    }
    carte.addSource('zones',{type:'geojson',data:location.origin + '/carte/zones.geojson'});
    carte.addLayer({id:'contours',type:'line',source:'zones',paint:{'line-color':'#778972','line-width':1.4}});
    const etiquette = (texte, taille) => ({
        layout:{'text-field':texte,'text-size':taille,'text-font':['NotoSans-Regular']},
        paint:{'text-color':'#1c5944','text-halo-color':'#ffffff','text-halo-width':2},
    });
    carte.addLayer({id:'zones-nom',type:'symbol',source:'zones',minzoom:10,...etiquette(['get','nom'],13)});
    const collection = features => ({type:'FeatureCollection',features});
    // `chef` : dans un groupe, le plus grand l'emporte, et avec lui le nom de la ville la plus fournie.
    carte.addSource('sites',{type:'geojson',data:collection([]),cluster:true,clusterRadius:40,clusterMaxZoom:DERNIER_GROUPE,
        clusterProperties:{chef:['max',['get','chef']]},
    });
    const groupe = ['has','point_count'];
    carte.addLayer({id:'cercles',type:'circle',source:'sites',paint:{
        'circle-radius':['case',groupe,18,11],'circle-stroke-width':3,'circle-stroke-color':'white',
        'circle-color':['case',groupe,'#ffcc42',['get','approximatif'],'#967226','#145744'],
    }});
    const nombre = etiquette(['to-string',['get','point_count']],14);
    nombre.layout['text-allow-overlap']=true;
    carte.addLayer({id:'nombre',type:'symbol',source:'sites',filter:groupe,...nombre});
    const nom = etiquette(['step',['zoom'],['get','localite'],9,['get','nom']],13);
    Object.assign(nom.layout,{'text-anchor':'top','text-offset':[0,1.3],'text-max-width':16});
    carte.addLayer({id:'nom',type:'symbol',source:'sites',filter:['!',groupe],...nom});
    const nomGroupe = etiquette('',13);
    Object.assign(nomGroupe.layout,{'text-anchor':'top','text-offset':[0,1.8],'text-max-width':16});
    carte.addLayer({id:'nom-groupe',type:'symbol',source:'sites',filter:groupe,maxzoom:10.5,...nomGroupe});
    // Un rond ne prend pas part aux collisions de textes : une image vide de sa taille le fait à sa place. Posée en
    // dernier, elle est placée en premier : aucun nom ne passe sous un rond, il s'écrit à côté ou pas du tout.
    for (const [id, cote] of [['emprise-groupe', 42], ['emprise-site', 28]]) {
        carte.addImage(id, { width: cote, height: cote, data: new Uint8Array(cote * cote * 4) });
    }
    carte.addLayer({id:'emprise',type:'symbol',source:'sites',layout:{
        'icon-image':['case',groupe,'emprise-groupe','emprise-site'],'icon-allow-overlap':true,'icon-padding':0,
    }});

    // L’école choisie et celle que la liste survole : un anneau autour du point, sans bouger la carte.
    carte.addSource('reperes', { type: 'geojson', data: collection([]) });
    carte.addLayer({
        id: 'reperes', type: 'circle', source: 'reperes',
        paint: {
            'circle-radius': ['case', ['get', 'choisi'], 17, 15], 'circle-color': 'rgba(0,0,0,0)',
            'circle-stroke-width': ['case', ['get', 'choisi'], 5, 4], 'circle-stroke-color': ['case', ['get', 'choisi'], '#ca510e', '#e79c08'],
        },
    });

    // Repère local du lecteur (uniquement en mémoire après « Utiliser ma position », effacé sur demande).
    carte.addSource('position-lecteur', { type: 'geojson', data: collection([]) });
    carte.addLayer({
        id: 'position-lecteur-halo', type: 'circle', source: 'position-lecteur',
        paint: { 'circle-radius': 17, 'circle-color': '#1d6fd6', 'circle-opacity': 0.2 },
    });
    carte.addLayer({
        id: 'position-lecteur-point', type: 'circle', source: 'position-lecteur',
        paint: { 'circle-radius': 7, 'circle-color': '#1d6fd6', 'circle-stroke-width': 3, 'circle-stroke-color': '#ffffff' },
    });
    carte.addLayer({
        id: 'position-lecteur-nom', type: 'symbol', source: 'position-lecteur',
        layout: {
            'text-field': 'Vous êtes ici', 'text-size': 12, 'text-font': ['NotoSans-Regular'],
            'text-anchor': 'bottom', 'text-offset': [0, -1.1], 'text-allow-overlap': true,
        },
        paint: { 'text-color': '#144a96', 'text-halo-color': '#ffffff', 'text-halo-width': 2 },
    });

    // Le mot d'attente tient jusqu'à la première école posée : les ronds arrivent avec les lettres, bien après le fond.
    const attente = el('carte-attente');
    const poser = () => { if (carte.queryRenderedFeatures({layers:['cercles']}).length) attente?.remove(); else carte.once('render', poser); };
    carte.once('render', poser);
    for (const fin of ['idle', 'error']) carte.once(fin, () => attente?.remove());

    let points = [];
    let prive = false;
    let positionLecteur = null;
    const zone=el('zone');
    const apercu=el('apercu');
    const calme = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    let choisis = [];
    let survole = null;
    const marquer = () => {
        const liee = points.find((p) => String(p.id) === survole);
        carte.getSource('reperes').setData(collection([...(liee ? [{ ...liee, properties: { choisi: false } }] : []),
            ...choisis.map((p) => ({ ...p, properties: { choisi: true } }))]));
    };
    const choisir = (...sites) => {
        choisis = sites;
        if (sites.length) vues.montrer(sites, fermer);
        else vues.vider();
        marquer();
        vues.choisir(sites);
        if (prive) return;
        const url = new URL(location.href);
        if (sites.length) url.searchParams.set('ecole', sites[0].id);
        else url.searchParams.delete('ecole');
        // Sans sélection, l’adresse doit encore dire que c’est la carte.
        url.searchParams.set('vue', 'carte');
        // L’adresse visait la ligne d’une autre école, au retour de sa fiche.
        if (url.hash.startsWith('#site-')) url.hash = '';
        history.replaceState(history.state, '', url);
    };
    // Sur grand écran, l’aperçu est posé sur la carte : un point choisi dessous remonte au centre.
    const degager = () => {
        const [a, c] = [apercu, cible].map((bloc) => bloc.getBoundingClientRect());
        if (!choisis.length || a.top >= c.bottom) return;
        const { x, y } = carte.project(choisis[0].geometry.coordinates);
        if (c.top + y > a.top - 30 && c.left + x < a.right + 30) {
            carte.easeTo({ center: choisis[0].geometry.coordinates, offset: [0, (a.top - c.bottom) / 2], duration: calme() ? 0 : 250 });
        }
    };
    const fermer = () => {
        const id = choisis[0]?.id;
        choisir();
        (document.querySelector('#site-' + id + ' [data-situer]') ?? carte.getCanvas()).focus({ preventScroll: true });
    };
    cible.closest('[data-exploration]').addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && choisis.length) fermer();
    });
    // L'aperçu est sous la carte : il vient à l'écran quand on touche une école, sans cacher son point.
    const montrer = (sites) => {
        const ids = new Set(sites.map(p=>String(p.properties.id)));
        choisir(...points.filter(p=>ids.has(String(p.id))));
        apercu.scrollIntoView({ block: 'nearest', behavior: calme() ? 'auto' : 'smooth' });
        degager();
    };
    const synchroniserHash = () => {
        if (prive || !lireHash()) return;
        const { lng, lat } = carte.getCenter();
        const cibleHash = formaterHash(carte.getZoom(), lat, lng);
        if (location.hash !== cibleHash) {
            const url = new URL(location.href);
            url.hash = cibleHash;
            history.replaceState(history.state, '', url);
        }
    };
    const bornerZoom = () => {
        if (!rues) return;
        const { lng, lat } = carte.getCenter();
        const max = zoomMaxEn(lng, lat);
        if (carte.getZoom() > max + 0.01) {
            carte.easeTo({
                zoom: max,
                duration: calme() ? 0 : 250,
            });
        } else {
            carte.setMaxZoom(max);
        }
    };
    const appliquerHash = () => {
        if (prive) return false;
        const vue = lireHash();
        if (!vue) return false;
        const max = plafondZoom(vue.lon, vue.lat);
        const z = Math.max(ZOOM_MIN_DE_LA_CARTE, Math.min(vue.zoom, max));
        carte.setMaxZoom(max);
        carte.jumpTo({ center: [vue.lon, vue.lat], zoom: z });
        if (Math.abs(z - vue.zoom) > 0.01) {
            const url = new URL(location.href);
            url.hash = formaterHash(z, vue.lat, vue.lon);
            history.replaceState(history.state, '', url);
        }
        return true;
    };
    const recentrer = () => {
        if (prive && positionLecteur && dansPays(positionLecteur[0], positionLecteur[1])) {
            const cadre = new LngLatBounds().extend(positionLecteur);
            const proches = points.slice(0, 5);
            for (const p of proches) cadre.extend(p.geometry.coordinates);
            const centre = cadre.getCenter();
            const max = plafondZoom(centre.lng, centre.lat);
            carte.setMaxZoom(max);
            if (!proches.length) {
                carte.jumpTo({ center: positionLecteur, zoom: Math.min(14, max) });
            } else {
                carte.fitBounds(cadre, { padding: marges, maxZoom: Math.min(14, max), duration: 0 });
            }
            return;
        }
        if (!points.length) return;
        const cadre = points.reduce((b,p)=>b.extend(p.geometry.coordinates),new LngLatBounds());
        const centre = cadre.getCenter();
        const max = plafondZoom(centre.lng, centre.lat);
        carte.setMaxZoom(max);
        carte.fitBounds(cadre,{padding:marges,maxZoom:Math.min(ZOOM_MAX_DU_CADRE_PAR_DEFAUT, max),duration:0});
    };
    el('recentrer').hidden=false;
    el('recentrer').onclick=recentrer;
    window.addEventListener('hashchange', () => { appliquerHash(); });
    carte.on('mousemove', 'cercles', ({ features: [point] }) => {
        carte.getCanvas().style.cursor = 'pointer';
        vues.survoler(point.properties.cluster ? [] : [point.properties.id]);
    });
    carte.on('mouseleave', 'cercles', () => {
        carte.getCanvas().style.cursor = '';
        vues.survoler([]);
    });
    // Déplacer ou zoomer ne filtre rien. « Chercher ici » ne paraît qu’après un geste sur la carte.
    let bougee = false;
    carte.on('movestart', ({ originalEvent }) => { bougee ||= Boolean(originalEvent); });
    carte.on('click','cercles',async ({features})=>{
        const point=features[0];
        if (point.properties.cluster) {
            const source=carte.getSource('sites');
            const {cluster_id:id,point_count:nombre}=point.properties;
            const zoom=await source.getClusterExpansionZoom(id);
            const [lon, lat] = point.geometry.coordinates;
            const max = plafondZoom(lon, lat);
            carte.setMaxZoom(max);
            bougee = true;
            carte.easeTo({center:point.geometry.coordinates,zoom:Math.min(zoom, max),duration:calme()?0:300});
            // Au même endroit, aucun zoom ne les sépare : leurs cartes s'ouvrent toutes.
            if (zoom > Math.min(max, DERNIER_GROUPE)) montrer(await source.getClusterLeaves(id,nombre,0));
        } else {
            montrer(features);
        }
    });
    carte.on('moveend',()=>{
        bornerZoom();
        synchroniserHash();
        if (prive || !bougee) return;
        const url=new URL(zone.href);
        url.searchParams.set('cadre',carte.getBounds().toArray().flat().map((n,i)=>Math.min(i%2?90:180,Math.max(i%2?-90:-180,n)).toFixed(5)).join(','));
        zone.href=url;
        zone.hidden=false;
    });
    return {
    /** L’école que la liste survole : un anneau, la carte ne bouge pas. */
    survoler(id) {
        survole = id;
        marquer();
    },
    /** « Situer » : la carte va à cette école. Faux si elle n’y est pas. */
    choisir(id) {
        const site = points.find((p) => String(p.id) === id);
        if (!site) return false;
        const [lon, lat] = site.geometry.coordinates;
        const max = plafondZoom(lon, lat);
        carte.setMaxZoom(max);
        carte.jumpTo({ center: [lon, lat], zoom: Math.max(carte.getZoom(), Math.min(15, max)) });
        choisir(site);
        degager();
        cible.closest('.cadre-carte').scrollIntoView({ block: 'nearest', behavior: calme() ? 'auto' : 'smooth' });
        apercu.focus({ preventScroll: true });
        return true;
    },
    actualiser(sites, personnel, position = null) {
        prive=personnel;
        positionLecteur = personnel && Array.isArray(position) ? position : null;
        zone.hidden=true;
        points=sites;
        const comptes = {};
        for (const {properties: {localite}} of points) if (localite) comptes[localite] = (comptes[localite] ?? 0) + 1;
        const villes = Object.keys(comptes).sort((a, b) => comptes[b] - comptes[a] || a.localeCompare(b, 'fr'));
        const rang = (ville) => (ville && villes.includes(ville) ? villes.length - villes.indexOf(ville) : 0);
        carte.setLayoutProperty('nom-groupe', 'text-field', villes.length
            ? ['case', ['>', ['get', 'chef'], 0], ['to-string', ['at', ['-', villes.length, ['get', 'chef']], ['literal', villes]]], '']
            : '');
        carte.getSource('sites').setData(collection(points.map(p => ({...p, properties: {...p.properties, chef: rang(p.properties.localite)}}))));
        carte.getSource('position-lecteur').setData(collection(
            positionLecteur ? [{ type: 'Feature', properties: {}, geometry: { type: 'Point', coordinates: positionLecteur } }] : [],
        ));
        choisis = [];
        vues.vider();
        marquer();
        const choisi = !prive && points.find(p=>String(p.id)===numero || (numero && numero.endsWith('-'+p.id)));
        if (choisi) {
            const [lonChoisi, latChoisi] = choisi.geometry.coordinates;
            const max = plafondZoom(lonChoisi, latChoisi);
            carte.setMaxZoom(max);
            carte.jumpTo({center:choisi.geometry.coordinates,zoom:Math.min(15, max)});
            choisir(choisi);
            degager();
        } else if (appliquerHash()) {
            // Déjà recadré sur le hash valide (et resynchronisé si plafonné).
        } else {
            recentrer();
            if (numero && !prive) vues.dire(sansPoint ? 'Cette école n’a pas encore de point sur la carte. Retrouvez-la dans la liste.'
                : 'Ce site n’a pas de point sur cette carte. Sa fiche est dans la liste si elle répond à la recherche.');
        }
    }};
}
