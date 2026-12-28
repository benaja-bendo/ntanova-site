import { defineConfig } from 'vite';
import { styleDuFond } from '../../src/modele/carte/style.ts';
import { cpSync, readFileSync, writeFileSync, readdirSync } from 'node:fs';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
    plugins: [
        laravel({
            input: [
                ...readdirSync('resources/css').filter((name) => name.endsWith('.css') && !['espaces.css','niveau.css','polices.css','cadre.css'].includes(name)).map((name) => 'resources/css/' + name),
                ...readdirSync('resources/js').filter((name) => name.endsWith('.js')).map((name) => 'resources/js/' + name),
            ],
            refresh: true,
        }),
        tailwindcss(),
        {
            name: 'ressources-communes',
            apply: 'build',
            closeBundle() {
                cpSync('resources/accueil', 'public/build/assets', { recursive: true });
                cpSync('resources/orientation', 'public/build/assets/orientation', { recursive: true });
                cpSync('../../src/partage/polices', 'resources/polices', { recursive: true });
                const lire = (nom) => readFileSync('../../src/' + nom, 'utf8');
                const style = styleDuFond(lire('ui/jetons.css'), { adresseDesTuiles: '/carte/congo.pmtiles' });
                // Au-delà des tuiles du pays, la couleur des terres voisines : aucune bande au bord d'un grand écran.
                const couleur = (id, propriete) => style.layers.find((couche) => couche.id === id).paint[propriete];
                style.layers.find(({ id }) => id === 'background').paint['background-color'] = couleur('landcover', 'fill-color').at(-1);
                writeFileSync('public/build/style.json', JSON.stringify(style));
                const { arrondissements } = JSON.parse(lire('modele/carte/pointe-noire.json'));
                const features = arrondissements.map(({ nom, contour }) => ({
                    type: 'Feature', properties: { nom }, geometry: { type: 'MultiPolygon', coordinates: contour },
                }));
                writeFileSync('public/build/zones.geojson', JSON.stringify({ type: 'FeatureCollection', features }));
                for (const nom of ['dessins', 'polices', 'guide-relais', 'favicon.svg', 'favicon-48.png', 'apple-touch-icon.png', 'icone.svg']) {
                    cpSync('../../public/' + nom, 'public/' + nom, { recursive: true });
                }
            },
        },
    ],
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
