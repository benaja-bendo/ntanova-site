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

async function fond(tuiles) {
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

export async function dessiner(el, numero, resume, initiaux = []) {
    const cible = el('fond');
    const tuiles = cible.dataset.tuiles || (cible.dataset.rues === '1' ? '/carte/congo.pmtiles' : '');
    const rues = Boolean(tuiles);
    const plafondZoom = (lon, lat) => (rues ? zoomMaxEn(lon, lat) : ZOOM_MAX_DE_LA_CARTE);
    const marges = { top: 55, right: 76, bottom: 70, left: 76 };
    setWorkerUrl(travailleur);
    const style = await fond(tuiles);
    cible.hidden = false;
    const boite = boiteQuiTient(cible.clientWidth, cible.clientHeight, BOITE_DU_PAYS);
    const choisiInitial = initiaux.find(p => String(p.id) === numero || (numero && numero.endsWith('-' + p.id)));
    const [zHash, latHash, lonHash] = location.hash.slice(1).split('/').map(Number);
    const hashValide = zHash >= ZOOM_MIN_DE_LA_CARTE && zHash <= ZOOM_MAX_DE_LA_CARTE && latHash >= -6 && latHash <= 5 && lonHash >= 10 && lonHash <= 20;
    let vueInitiale = { center: [15, -1], zoom: ZOOM_MIN_DE_LA_CARTE, maxZoom: ZOOM_MAX_DE_LA_CARTE };
    if (choisiInitial) {
        const [lon, lat] = choisiInitial.geometry.coordinates;
        const max = plafondZoom(lon, lat);
        vueInitiale = { center: [lon, lat], zoom: Math.min(15, max), maxZoom: max };
    } else if (hashValide) {
        const max = plafondZoom(lonHash, latHash);
        vueInitiale = { center: [lonHash, latHash], zoom: Math.max(ZOOM_MIN_DE_LA_CARTE, Math.min(zHash, max)), maxZoom: max };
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
        carte.once('load',()=>{clearTimeout(limite);ok();});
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
    carte.addSource('sites',{type:'geojson',data:collection([]),cluster:true,clusterRadius:40,clusterMaxZoom:15});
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
    let points = [];
    let prive = false;
    const zone=el('zone');
    const apercu=el('apercu');
    const choisir = (...sites) => {
        apercu.replaceChildren(...sites.map(resume));
        if (sites.length && !prive) {
            const url = new URL(location.href);
            url.searchParams.set('ecole',sites[0].id);
            history.replaceState(null,'',url);
        }
    };
    const bornerZoom = () => {
        if (!rues) return;
        const { lng, lat } = carte.getCenter();
        const max = zoomMaxEn(lng, lat);
        if (carte.getZoom() > max + 0.01) {
            carte.easeTo({
                zoom: max,
                duration: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 0 : 250,
            });
        } else {
            carte.setMaxZoom(max);
        }
    };
    const recentrer = () => {
        if (!points.length) return;
        const cadre = points.reduce((b,p)=>b.extend(p.geometry.coordinates),new LngLatBounds());
        const centre = cadre.getCenter();
        const max = plafondZoom(centre.lng, centre.lat);
        carte.setMaxZoom(max);
        carte.fitBounds(cadre,{padding:{top:55,right:76,bottom:70,left:76},maxZoom:Math.min(ZOOM_MAX_DU_CADRE_PAR_DEFAUT, max),duration:0});
    };
    el('recentrer').hidden=false;
    el('recentrer').onclick=recentrer;
    carte.on('mouseenter','cercles',()=>{carte.getCanvas().style.cursor='pointer';});
    carte.on('mouseleave','cercles',()=>{carte.getCanvas().style.cursor='';});
    carte.on('click','cercles',async ({features})=>{
        const point=features[0];
        if (point.properties.cluster) {
            const zoom=await carte.getSource('sites').getClusterExpansionZoom(point.properties.cluster_id);
            const [lon, lat] = point.geometry.coordinates;
            const max = plafondZoom(lon, lat);
            carte.setMaxZoom(max);
            carte.easeTo({center:point.geometry.coordinates,zoom:Math.min(zoom, max)});
        } else {
            const ids = new Set(features.map(p=>String(p.properties.id)));
            choisir(...points.filter(p=>ids.has(String(p.id))));
        }
    });
    carte.on('moveend',()=>{
        bornerZoom();
        if (prive) return;
        const url=new URL(zone.href);
        url.searchParams.set('cadre',carte.getBounds().toArray().flat().map((n,i)=>Math.min(i%2?90:180,Math.max(i%2?-90:-180,n)).toFixed(5)).join(','));
        zone.href=url;
        zone.hidden=false;
    });
    return {actualiser(sites, personnel) {
        prive=personnel;
        zone.hidden=true;
        points=sites;
        carte.getSource('sites').setData(collection(points));
        apercu.replaceChildren();
        const choisi = !prive && points.find(p=>String(p.id)===numero || numero.endsWith('-'+p.id));
        const [zoom,lat,lon]=location.hash.slice(1).split('/').map(Number);
        if (choisi) {
            const [lonChoisi, latChoisi] = choisi.geometry.coordinates;
            const max = plafondZoom(lonChoisi, latChoisi);
            carte.setMaxZoom(max);
            carte.jumpTo({center:choisi.geometry.coordinates,zoom:Math.min(15, max)});
            choisir(choisi);
        } else if (!prive && zoom>=ZOOM_MIN_DE_LA_CARTE && zoom<=ZOOM_MAX_DE_LA_CARTE && lat>=-6 && lat<=5 && lon>=10 && lon<=20) {
            const max = plafondZoom(lon, lat);
            carte.setMaxZoom(max);
            carte.jumpTo({center:[lon,lat],zoom:Math.min(zoom, max)});
        } else {
            recentrer();
            if (numero && !prive) apercu.textContent='Ce site n’est pas situé sur cette carte.';
        }
    }};
}
