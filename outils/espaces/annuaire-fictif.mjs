// Complément facultatif pour une instance de développement déjà initialisée.
import { mkdirSync } from 'node:fs';
import { join } from 'node:path';
import sharp from 'sharp';
import { artisan, baseActive, fichier, instance, lire, outils, version } from './environnement.mjs';

if (version || !['atelier', 'recette'].includes(instance) || !baseActive()) {
  throw new Error('Démarrez un atelier ou une recette de développement sur données fictives.');
}
const secret = lire('acces');
const cible = fichier('stockage', 'app', 'private', 'public-fictif');
mkdirSync(cible, { recursive: true });
const photo = await sharp(join(outils, 'langues.svg')).webp().toBuffer();
const { writeFileSync } = await import('node:fs');
writeFileSync(join(cible, 'langues.webp'), photo, { flag: 'wx' });
artisan(['db:seed', '--class=AnnuaireFictifSeeder', '-n']);
artisan(['db:seed', '--class=CentreFictifSeeder', '-n'], { NTANOVA_SECRET_FICTIF: secret });
console.log('Sept sites fictifs ajoutés. Centre linguistique Les Palmiers · 700001.');
