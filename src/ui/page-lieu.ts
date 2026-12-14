/**
 * Ce que dit la page d'un lieu (ville, arrondissement, quartier) autour de son contenu : son titre, sa description, sa place dans les
 * index et sa porte « Une école manque ? ». Écrit une seule fois : la construction (`pages/ecoles/[...chemin].astro`) et, dans la
 * publication ciblée, chaque visite (`publication/lieu.astro`, ticket 316) posent la même page.
 */
import { PUBLIC_WHATSAPP } from 'astro:env/client';
import {
  deLieu,
  ecolesSous,
  lieuAvecPreposition,
  type PageDivision,
} from '../modele/geo-divisions';
import { porte, type PorteVersNtanova } from '../modele/liens-demandes';
import { lienWhatsApp } from '../modele/whatsapp';
import { formulairesOuverts } from './formulaires/ouverture';

export function pageDuLieu(page: PageDivision): {
  page: PageDivision;
  entete: { titre: string; description: string; nonIndexee: boolean };
  manque: PorteVersNtanova | null;
} {
  const { nom, niveau } = page.division;
  // Ce qui contient le lieu, pour la description : « (Pointe-Noire) » sous Ngoyo ; ni le pays ni le lieu lui-même.
  const dansLieu = [...new Set(page.noms.slice(1, -1))].reverse().join(', ');
  const vide = ecolesSous(page).length === 0;
  const lieu = lieuAvecPreposition(nom, niveau);
  return {
    page,
    entete: {
      titre: `Les écoles ${deLieu(nom, niveau)}${niveau === 0 ? ', ville par ville' : ''} · NTanova`,
      description: `Les écoles ${deLieu(nom, niveau)}${dansLieu ? ` (${dansLieu})` : ''}, de la crèche au supérieur.`,
      nonIndexee: vide,
    },
    // Le message dit où, et, dans une zone sans école, que la personne la connaît ou la dirige.
    manque: porte(
      formulairesOuverts,
      { vers: 'manque', depuis: 'villes' },
      lienWhatsApp(
        PUBLIC_WHATSAPP,
        vide
          ? `Bonjour NTanova, je connais ou je dirige une école ${lieu} : `
          : `Bonjour NTanova, une école manque ${lieu} : `,
      ),
    ),
  };
}
