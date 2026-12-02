import { PUBLIC_ESPACE_ECOLE } from 'astro:env/client';
import { adresseDArrivee } from '../modele/liens-demandes';

/**
 * L'entrée de l'espace école (SaaS, étape 8, 02/12/2026), lue à la construction et fermée par défaut. Ouverte, « Pour les écoles »
 * montre « Accéder à mon espace école » ; fermée, rien n'y mène. Elle n'ouvre aucun accès : le mandat et l'invitation décident.
 */
export const espaceEcoleOuvert = PUBLIC_ESPACE_ECOLE === 'ouvert';
export const PAGE_ESPACE_ECOLE = '/mon-ecole/';
export const PAGE_MON_COMPTE = '/mon-compte/';

/**
 * L'aide de l'espace école : Contact, toujours (fondateur, 02/12/2026), formulaires ouverts ou non ; la page y propose aussi les
 * canaux configurés, dont WhatsApp. Aucun jeton, courriel ni nom dans l'adresse : un sujet seulement. L'origine reste « direct »
 * tant que la base ne connaît pas l'espace école comme origine (une migration à part).
 */
export const AIDE_ESPACE_ECOLE = adresseDArrivee({
  vers: 'contact',
  depuis: 'direct',
  sujet: 'ecole',
});
