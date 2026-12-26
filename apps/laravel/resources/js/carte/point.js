// Un point relevé, le cercle de sa précision et l'école connue la plus proche. Le même fond que la carte publique.
import { Map, NavigationControl, ScaleControl, LngLatBounds } from 'maplibre-gl';
import { ZOOM_MAX_DE_LA_CARTE, ZOOM_MIN_DE_LA_CARTE, zoomMaxEn } from '../../../../../src/modele/carte/fond';
import { fond, poserTravailleur } from './fond.js';
import { cercle, cadre, cercleVisible } from './cercle.js';

export async function situer(cible, point, voisine) {
    const { tuiles } = cible.dataset;
    poserTravailleur();
    const style = await fond(tuiles);
    cible.hidden = false;
    const centre = [point.longitude, point.latitude];
    const max = tuiles ? zoomMaxEn(...centre) : ZOOM_MAX_DE_LA_CARTE;
    const carte = new Map({
        container: cible, style, bounds: new LngLatBounds(...cadre(point, voisine)), fitBoundsOptions: { padding: 48, maxZoom: Math.min(16.5, max) },
        minZoom: ZOOM_MIN_DE_LA_CARTE, maxZoom: max, dragRotate: false, touchPitch: false, attributionControl: false,
        // Au téléphone, un doigt fait défiler la page ; il en faut deux pour déplacer la carte.
        cooperativeGestures: true,
        locale: {
            'NavigationControl.ZoomIn': 'Zoom avant', 'NavigationControl.ZoomOut': 'Zoom arrière', 'Map.Title': 'Carte du point relevé',
            'CooperativeGesturesHandler.WindowsHelpText': 'Ctrl et la molette pour zoomer', 'CooperativeGesturesHandler.MacHelpText': '⌘ et la molette pour zoomer',
            'CooperativeGesturesHandler.MobileHelpText': 'Deux doigts pour déplacer la carte',
        },
    });
    carte.addControl(new NavigationControl({ showCompass: false }));
    carte.addControl(new ScaleControl());
    try {
        await new Promise((ok, erreur) => {
            const limite = setTimeout(() => erreur(new Error('Délai dépassé')), 15000);
            // Un fond illisible se dit tout de suite : une carte vide ferait croire à un lieu vide.
            carte.once('error', () => { clearTimeout(limite); erreur(new Error('Fond indisponible')); });
            carte.once('load', () => { clearTimeout(limite); ok(); });
        });
    } catch (erreur) {
        carte.remove();
        throw erreur;
    }
    const collection = (...features) => ({ type: 'geojson', data: { type: 'FeatureCollection', features } });
    const marque = (longitude, latitude, properties) => ({ type: 'Feature', properties, geometry: { type: 'Point', coordinates: [longitude, latitude] } });
    if (point.precision) {
        carte.addSource('precision', collection({ type: 'Feature', properties: {}, geometry: { type: 'Polygon', coordinates: [cercle(point, point.precision)] } }));
        carte.addLayer({ id: 'precision', type: 'fill', source: 'precision', paint: { 'fill-color': '#145744', 'fill-opacity': 0.18 } });
        carte.addLayer({ id: 'precision-bord', type: 'line', source: 'precision', paint: { 'line-color': '#145744', 'line-width': 1.5 } });
    }
    carte.addSource('ecoles', collection(...(voisine ? [marque(voisine.longitude, voisine.latitude, { nom: voisine.nom, couleur: '#ffcc42' })] : []), marque(...centre, { nom: '', couleur: '#145744' })));
    carte.addLayer({ id: 'ecoles', type: 'circle', source: 'ecoles', paint: { 'circle-radius': 8, 'circle-color': ['get', 'couleur'], 'circle-stroke-width': 3, 'circle-stroke-color': '#ffffff' } });
    carte.addLayer({ id: 'noms', type: 'symbol', source: 'ecoles', layout: { 'text-field': ['get', 'nom'], 'text-size': 13, 'text-font': ['NotoSans-Regular'], 'text-anchor': 'top', 'text-offset': [0, 1], 'text-max-width': 14 },
        paint: { 'text-color': '#1c5944', 'text-halo-color': '#ffffff', 'text-halo-width': 2 } });

    return cercleVisible(point, carte.getZoom());
}
