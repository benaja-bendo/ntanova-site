// @ts-check
import { defineConfig, envField } from 'astro/config';
import react from '@astrojs/react';
import tailwindcss from '@tailwindcss/vite';
import integrationRelais from './outils/integration-relais.mjs';
import gardeDev from './outils/garde-dev.mjs';
import integrationCsp from './outils/csp.mjs';
import integrationPublication from './outils/publication.mjs';
import controleVariantes from './outils/controle-variantes.mjs';

// Ticket 311 : les fiches recalculées à la publication, sans reconstruire le site. Essai fermé par défaut, jamais mis en
// ligne ; sans ce réglage, le site est construit exactement comme avant.
const fichesGenerees = process.env.FICHES_GENEREES === 'oui';
const adaptateur = fichesGenerees
  ? (await import('@astrojs/cloudflare')).default({
      // Lot 3c : les essais et la mise en ligne de la publication ciblée ont leur propre fichier (`wrangler.publication-essai.jsonc`,
      // `wrangler.publication-production.jsonc`), choisi par la mise en ligne. Sans `PUBLICATION_WRANGLER`, le fichier d'essai local.
      configPath: process.env.PUBLICATION_WRANGLER ?? './wrangler.publication.jsonc',
      // Les images se préparent à la construction avec Sharp, sous Node ; aucune n'est transformée au calcul d'une fiche.
      prerenderEnvironment: 'node',
      imageService: 'passthrough',
    })
  : null;

// La version de l'application, envoyée avec le journal des erreurs.
const versionApp = (process.env.GITHUB_SHA ?? 'local').slice(0, 7);

// `src/infra/index.ts` ne fait rien à sa lecture. Le dire au regroupement : la page d'un formulaire public qui n'en importe que le
// port des demandes n'emporte alors ni l'espace relais, ni l'administration (10 Ko gzip au plus, `pnpm poids`).
const infraSansEffet = {
  name: 'ntanova-infra-sans-effet',
  /** @param {string} code @param {string} id */
  transform(code, id) {
    return id.endsWith('/src/infra/index.ts') ? { code, moduleSideEffects: false } : null;
  },
};

export default defineConfig({
  site: 'https://ntanova.com',
  // Tout le site est construit en fichiers statiques, servis par un Worker Cloudflare.
  output: 'static',
  integrations: [
    gardeDev(),
    react(),
    integrationRelais(),
    integrationCsp(),
    // Lot 3a (ticket 314) : une image retirée ou remplacée pendant la construction la fait échouer.
    controleVariantes(),
    ...(fichesGenerees ? [integrationPublication()] : []),
  ],
  // Sans session : l'adaptateur n'ajoute alors aucun stockage (KV) au Worker.
  ...(adaptateur ? { adapter: adaptateur, session: false } : {}),
  vite: {
    // Tailwind sert seulement /admin et /relais (src/ui/shadcn/theme.css) : aucune page publique ne l'importe.
    plugins: [tailwindcss(), infraSansEffet],
    define: { __VERSION_APP__: JSON.stringify(versionApp) },
  },
  // Variables publiques seulement : elles finissent dans le navigateur.
  // Aucune clé secrète ici (voir CLAUDE.md, « Secrets »).
  env: {
    schema: {
      PUBLIC_WHATSAPP: envField.string({ context: 'client', access: 'public', optional: true }),
      PUBLIC_SUPABASE_URL: envField.string({ context: 'client', access: 'public', optional: true }),
      PUBLIC_SUPABASE_PUBLISHABLE_KEY: envField.string({
        context: 'client',
        access: 'public',
        optional: true,
      }),
      PUBLIC_GOOGLE_CLIENT_ID: envField.string({
        context: 'client',
        access: 'public',
        optional: true,
      }),
      // « À propos » : le responsable et l'adresse de contact, jamais écrits dans le code.
      PUBLIC_RESPONSABLE: envField.string({ context: 'client', access: 'public', optional: true }),
      PUBLIC_CONTACT_EMAIL: envField.string({
        context: 'client',
        access: 'public',
        optional: true,
      }),
      // Les formulaires Contact et annuaire (refonte, lot 3C) : fermés par défaut, les portes du site restent sur WhatsApp. Les
      // ouvrir est un geste de la recette ; les envois, eux, attendent un secret dans la base.
      PUBLIC_FORMULAIRES: envField.enum({
        context: 'client',
        access: 'public',
        values: ['fermes', 'ouverts'],
        default: 'fermes',
      }),
      // L'entrée « Accéder à mon espace école » sur « Pour les écoles » (SaaS, étape 8, 02/12/2026) : fermée par défaut, ouverte en
      // recette fictive. Elle ne règle que la visibilité du lien : le mandat et l'invitation restent les seuls contrôles d'accès.
      PUBLIC_ESPACE_ECOLE: envField.enum({
        context: 'client',
        access: 'public',
        values: ['ferme', 'ouvert'],
        default: 'ferme',
      }),
      // « faux » : un faux serveur dans le navigateur, pour les parcours Playwright.
      PUBLIC_ADAPTATEUR: envField.enum({
        context: 'client',
        access: 'public',
        values: ['supabase', 'faux'],
        default: 'supabase',
      }),
    },
  },
});
