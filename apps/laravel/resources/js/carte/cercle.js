// Des mètres vers des degrés, assez juste pour quelques kilomètres.
const METRES_PAR_DEGRE = 111320;

/** Le contour d'un cercle de « rayon » mètres autour d'un point, fermé. */
export const cercle = ({ longitude, latitude }, rayon, cotes = 48) => Array.from({ length: cotes + 1 }, (_, rang) => {
    const angle = 2 * Math.PI * (rang % cotes) / cotes;
    return [
        longitude + rayon * Math.cos(angle) / (METRES_PAR_DEGRE * Math.cos(latitude * Math.PI / 180)),
        latitude + rayon * Math.sin(angle) / METRES_PAR_DEGRE,
    ];
});

// Le rayon du point dessiné, bord compris, avec de quoi voir le cercle autour.
const POINT_EN_PIXELS = 16;

/** À ce zoom, le cercle dépasse-t-il du point ? Sinon, la légende n'en parle pas. */
export const cercleVisible = ({ latitude, precision }, zoom) =>
    (precision ?? 0) * 2 ** zoom * 512 / (360 * METRES_PAR_DEGRE * Math.cos(latitude * Math.PI / 180)) > POINT_EN_PIXELS;

/** Ce que la carte montre d'abord : le point et sa précision, et la voisine si elle est assez près pour comparer. */
export const cadre = (point, voisine) => {
    const bord = cercle(point, Math.max(point.precision ?? 0, 60), 4);
    const points = voisine && voisine.metres < 1500 ? [...bord, [voisine.longitude, voisine.latitude]] : bord;
    const [x, y] = [0, 1].map((axe) => points.map((p) => p[axe]));
    return [[Math.min(...x), Math.min(...y)], [Math.max(...x), Math.max(...y)]];
};
