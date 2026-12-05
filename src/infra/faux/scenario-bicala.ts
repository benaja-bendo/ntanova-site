/**
 * Le scénario « Bicala School » du faux serveur (lot E, 03/12) : une école fictive à deux sites et une invitation reçue,
 * pour dessiner puis éprouver le parcours « Mon compte → Mon école » sur téléphone et ordinateur. Rien de réel : les noms
 * portent « [Exemple] » et l'adresse finit en `exemple.test`.
 *
 * `?scenario=bicala` sur `/mon-compte/` ou `/mon-ecole/` repart de cet état : il efface l'état de l'école imitée, choisit
 * le compte Google de la directrice fictive pour le prochain « Continuer » et lui donne un nom, puis retire le paramètre
 * de l'adresse (une actualisation ne remet rien à zéro). Le même état sert si `ntanova-faux-scenario` vaut `bicala`.
 *
 * `?scenario=bicala-second-site` (revue du fondateur, 03/12) : la directrice gère déjà Plateau et reçoit une invitation
 * pour Moungali, le second site de la même école.
 *
 * `?scenario=bicala-deux-ecoles` (lot B de « Mon école », 05/12) : la directrice a déjà trois accès actifs, sur deux
 * écoles : Plateau (responsable) et Moungali (tient la page) chez Bicala School, Loandjili (tient la page) chez le
 * Complexe fictif Les Flamboyants. Aucune invitation en attente : de quoi éprouver « Quelle école, quel site ? ».
 */
import { etatInitial, idDuCompte, type EtatEcoleFaux, type InvitationFausse } from './espace-ecole';

export const EMAIL_BICALA = 'direction.bicala@exemple.test';
export const NOM_BICALA = 'Awa Mabiala';
export const BICALA = '30000000-0000-4000-8000-0000000000b0';
export const BICALA_PLATEAU = '40000000-0000-4000-8000-0000000000b1';
export const BICALA_MOUNGALI = '40000000-0000-4000-8000-0000000000b2';
export const JETON_BICALA = 'f'.repeat(64);
const ETABLISSEMENT = '[Exemple] Bicala School';

const jour = (decalage: number) => new Date(Date.now() + decalage * 86_400_000).toISOString();

export const FLAMBOYANTS = '30000000-0000-4000-8000-0000000000c0';
export const FLAMBOYANTS_LOANDJILI = '40000000-0000-4000-8000-0000000000c1';
const FLAMBOYANTS_NOM = '[Exemple] Complexe scolaire Les Flamboyants';

export type ScenarioBicala = 'bicala' | 'bicala-second-site' | 'bicala-deux-ecoles';
const SCENARIOS: readonly string[] = ['bicala', 'bicala-second-site', 'bicala-deux-ecoles'];
export const estScenarioBicala = (x: string | null): x is ScenarioBicala =>
  x !== null && SCENARIOS.includes(x);

export function etatBicala(scenario: ScenarioBicala = 'bicala'): EtatEcoleFaux {
  const e = etatInitial();
  e.sites.push(
    {
      id: BICALA_PLATEAU,
      etablissementId: BICALA,
      etablissement: ETABLISSEMENT,
      site: 'Plateau',
      actif: true,
      numeroPublic: '731406',
    },
    {
      id: BICALA_MOUNGALI,
      etablissementId: BICALA,
      etablissement: ETABLISSEMENT,
      site: 'Moungali',
      actif: true,
    },
  );
  const invitation: InvitationFausse = {
    id: 'i-bicala',
    jeton: JETON_BICALA,
    email: EMAIL_BICALA,
    etablissementId: BICALA,
    etablissement: ETABLISSEMENT,
    siteId: null,
    site: null,
    role: 'responsable',
    statut: 'en_attente',
    creeeLe: jour(-1),
    expireLe: jour(13),
    canal: 'appel',
    verifieeLe: jour(-1),
    fonction: 'Directrice',
    accepteePar: null,
    accepteeLe: null,
    mandatId: null,
    fermeeLe: null,
    motif: null,
    courrier: {
      etat: 'envoyee',
      demandeLe: jour(-1),
      partiLe: jour(-1),
      erreur: null,
      essais: 1,
      origine: 'https://essai.ntanova.com',
    },
  };
  if (scenario === 'bicala-second-site') {
    e.mandats.push({
      id: 'm-bicala-plateau',
      compteId: idDuCompte(EMAIL_BICALA),
      email: EMAIL_BICALA,
      etablissementId: BICALA,
      etablissement: ETABLISSEMENT,
      siteId: BICALA_PLATEAU,
      site: 'Plateau',
      role: 'responsable',
      statut: 'actif',
      accordeLe: jour(-30),
    });
    Object.assign(invitation, { siteId: BICALA_MOUNGALI, site: 'Moungali' });
  }
  if (scenario === 'bicala-deux-ecoles') {
    e.sites.push({
      id: FLAMBOYANTS_LOANDJILI,
      etablissementId: FLAMBOYANTS,
      etablissement: FLAMBOYANTS_NOM,
      site: 'Loandjili',
      actif: true,
      numeroPublic: '731422',
    });
    const mandat = (
      id: string,
      etablissementId: string,
      etablissement: string,
      siteId: string,
      site: string,
      role: 'responsable' | 'tient_la_page',
    ) => ({
      id,
      compteId: idDuCompte(EMAIL_BICALA),
      email: EMAIL_BICALA,
      etablissementId,
      etablissement,
      siteId,
      site,
      role,
      statut: 'actif' as const,
      accordeLe: jour(-30),
    });
    e.mandats.push(
      mandat('m-bicala-plateau', BICALA, ETABLISSEMENT, BICALA_PLATEAU, 'Plateau', 'responsable'),
      mandat(
        'm-bicala-moungali',
        BICALA,
        ETABLISSEMENT,
        BICALA_MOUNGALI,
        'Moungali',
        'tient_la_page',
      ),
      mandat(
        'm-flamboyants',
        FLAMBOYANTS,
        FLAMBOYANTS_NOM,
        FLAMBOYANTS_LOANDJILI,
        'Loandjili',
        'tient_la_page',
      ),
    );
  } else e.invitations.push(invitation);
  e.pages = {
    ...e.pages,
    [BICALA_PLATEAU]: {
      horaires: ['matin'],
      source: 'administration',
      ditLe: jour(-20).slice(0, 10),
    },
    [BICALA_MOUNGALI]: { horaires: ['journee'], source: 'ecole', ditLe: jour(-45).slice(0, 10) },
    [FLAMBOYANTS_LOANDJILI]: {
      horaires: ['matin', 'soir'],
      source: 'ecole',
      ditLe: jour(-12).slice(0, 10),
    },
  };
  return e;
}

/** `?scenario=bicala` (ou `bicala-second-site`) : repartir de cet état, avec la directrice fictive comme prochain compte Google. */
export function poserScenarioBicala(): void {
  if (typeof location === 'undefined') return;
  const params = new URLSearchParams(location.search);
  const scenario = params.get('scenario');
  if (!estScenarioBicala(scenario)) return;
  localStorage.setItem('ntanova-faux-scenario', scenario);
  localStorage.removeItem('ntanova-faux-ecole');
  localStorage.setItem('ntanova-faux-ecole-compte', EMAIL_BICALA);
  const profils = JSON.parse(localStorage.getItem('ntanova-faux-ecole-profils') ?? '{}') as Record<
    string,
    unknown
  >;
  profils[EMAIL_BICALA] = { nom: NOM_BICALA, creeLe: jour(0) };
  localStorage.setItem('ntanova-faux-ecole-profils', JSON.stringify(profils));
  try {
    sessionStorage.clear();
  } catch {
    // Rien.
  }
  params.delete('scenario');
  const reste = params.toString();
  history.replaceState(
    history.state,
    '',
    location.pathname + (reste ? `?${reste}` : '') + location.hash,
  );
}
