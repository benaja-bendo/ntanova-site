// Le QR de chaque page publiée (kit du rendez-vous, ticket 252) : il mène au lien court `/ecoles/<numéro>/`, qui survit à un
// changement de nom. Construit avec le site ; aucune page publique ne le charge, l'administration le montre dans le kit.
// Encre et fond des jetons : le fichier téléchargé reste lisible sur un écran sombre.
import { readFileSync } from 'node:fs';
import type { APIRoute, GetStaticPaths } from 'astro';
import { obtenirSite } from '../../../infra/index';
import { lienDeLaPage } from '../../../modele/kit-rendez-vous';
import { lireJeton } from '../../../modele/carte/jetons';
import { svgDuQr } from '../../../modele/qr';

export const getStaticPaths = (async () => {
  const { ecoles } = await obtenirSite();
  return ecoles.map((e) => ({ params: { numero: e.numero }, props: { nom: e.nom } }));
}) satisfies GetStaticPaths;

const jetons = readFileSync('src/ui/jetons.css', 'utf8');

export const GET: APIRoute = ({ params, props, site }) => {
  const lien = lienDeLaPage(params.numero!, site?.origin);
  const svg = svgDuQr(lien, {
    encre: lireJeton(jetons, 'encre'),
    fond: lireJeton(jetons, 'blanc'),
    titre: `QR de la page de ${(props as { nom: string }).nom} : ${lien}`,
  });
  return new Response(svg, { headers: { 'Content-Type': 'image/svg+xml; charset=utf-8' } });
};
