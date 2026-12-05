// Lot 1 SaaS (ticket 254), session école : ce que l'écran décide avant d'appeler la base. Les droits eux-mêmes sont
// prouvés dans la base (pgTAP) et par la vraie API (`outils/recette/exercice-mandats.mjs`, `exercice-session-ecole.mjs`).
import { describe, expect, it } from 'vitest';
import {
  changementsDesMandats,
  cyclesDuSite,
  erreursInvitation,
  erreurNom,
  ecolesDesMandats,
  initiales,
  nettoyerNom,
  etapeDeLInvitation,
  lienInvitation,
  peutRelancer,
  lireJetonDuFragment,
  momentDeVerification,
  perimetreDuMandat,
  refusSelonCode,
  saisieInvitationVide,
  siteEnMots,
  siteOuvertParLInvitation,
  type MandatEcole,
} from '../../src/modele/espace-ecole';

const JETON = '0123456789abcdef'.repeat(4);

describe('le jeton d’invitation', () => {
  it('voyage dans le fragment, jamais dans le chemin ni la requête', () => {
    const lien = lienInvitation('https://ntanova.com', JETON);
    const url = new URL(lien);
    expect(url.pathname).toBe('/mon-ecole/');
    expect(url.search).toBe('');
    expect(url.hash).toBe(`#invitation=${JETON}`);
    expect(lienInvitation('https://essai.ntanova.com/admin/', JETON)).toBe(
      `https://essai.ntanova.com/mon-ecole/#invitation=${JETON}`,
    );
  });

  it('refuse de fabriquer un lien avec un jeton mal formé', () => {
    expect(() => lienInvitation('https://ntanova.com', 'abc')).toThrow();
  });

  it('se lit du fragment, en tolérant la casse et les espaces d’une messagerie', () => {
    expect(lireJetonDuFragment(`#invitation=${JETON}`)).toBe(JETON);
    expect(lireJetonDuFragment(`invitation=${JETON.toUpperCase()}`)).toBe(JETON);
    expect(lireJetonDuFragment(`#invitation=%20${JETON}%20`)).toBe(JETON);
  });

  it('dit « invalide » pour un lien coupé, rien sans invitation', () => {
    expect(lireJetonDuFragment(`#invitation=${JETON.slice(0, 40)}`)).toBe('invalide');
    expect(lireJetonDuFragment('#invitation=')).toBe('invalide');
    expect(lireJetonDuFragment('')).toBeNull();
    expect(lireJetonDuFragment('#')).toBeNull();
    expect(lireJetonDuFragment('#autre=1')).toBeNull();
  });
});

describe('les refus de la base, dans les termes de l’écran', () => {
  it('traduit chaque code sans en dire plus', () => {
    expect(refusSelonCode('PT404')).toBe('inconnue');
    expect(refusSelonCode('PT410')).toBe('close');
    expect(refusSelonCode('42501')).toBe('autre_compte');
    expect(refusSelonCode('PT409')).toBe('suspendu');
    // Lot B des retours du 03/12 : refuser une invitation déjà acceptée renvoie vers « Quitter cette école ».
    expect(refusSelonCode('PT409', 'refuser')).toBe('acceptee');
    expect(refusSelonCode('PT410', 'refuser')).toBe('close');
  });

  it('ne prend pas une panne pour un refus', () => {
    expect(refusSelonCode(undefined)).toBeNull();
    expect(refusSelonCode('PGRST301')).toBeNull();
    expect(refusSelonCode('500')).toBeNull();
  });
});

const mandat = (id: string, statut: 'actif' | 'suspendu' = 'actif'): MandatEcole => ({
  id,
  etablissementId: 'e',
  etablissement: '[Exemple] Lycée',
  siteId: 's',
  site: 'Centre',
  role: 'responsable',
  statut,
  accordeLe: '2026-12-01T10:00:00Z',
});

describe('ce qui a changé au retour sur l’écran', () => {
  it('dit les accès retirés, suspendus et rétablis', () => {
    const avant = [mandat('a'), mandat('b'), mandat('c', 'suspendu')];
    const apres = [mandat('b', 'suspendu'), mandat('c')];
    const c = changementsDesMandats(avant, apres);
    expect(c.finis.map((m) => m.id)).toEqual(['a']);
    expect(c.suspendus.map((m) => m.id)).toEqual(['b']);
    expect(c.retablis.map((m) => m.id)).toEqual(['c']);
  });

  it('ne dit rien quand rien n’a changé, ni pour un accès nouveau', () => {
    const c = changementsDesMandats([mandat('a')], [mandat('a'), mandat('n')]);
    expect(c).toEqual({ finis: [], suspendus: [], retablis: [] });
  });
});

describe('l’invitation saisie par l’administration', () => {
  const aujourdhui = '2026-12-01';
  const valide = {
    ...saisieInvitationVide('etab'),
    email: ' Directrice@Exemple.test ',
    role: 'responsable' as const,
    portee: 'etablissement' as const,
    canal: 'appel' as const,
    verifieeLe: aujourdhui,
    fonction: 'Directrice',
  };

  it('accepte une saisie complète', () => {
    expect(erreursInvitation(valide, aujourdhui)).toEqual({});
  });

  it('ne choisit rien d’avance : rôle, portée, canal et jour sont demandés', () => {
    const e = erreursInvitation(saisieInvitationVide('etab'), aujourdhui);
    expect(Object.keys(e).sort()).toEqual(
      ['canal', 'email', 'fonction', 'portee', 'role', 'verifieeLe'].sort(),
    );
  });

  it('refuse « tient la page » à l’échelle de l’établissement, et un site oublié', () => {
    expect(
      erreursInvitation({ ...valide, role: 'tient_la_page' }, aujourdhui)['portee'],
    ).toBeTruthy();
    expect(erreursInvitation({ ...valide, portee: 'site' }, aujourdhui)['portee']).toBeTruthy();
    expect(erreursInvitation({ ...valide, portee: 'site', siteId: 's' }, aujourdhui)).toEqual({});
  });

  it('veut une note pour un canal « autre », un jour passé et une durée de 1 à 30 jours', () => {
    expect(erreursInvitation({ ...valide, canal: 'autre' }, aujourdhui)['note']).toBeTruthy();
    expect(
      erreursInvitation({ ...valide, canal: 'autre', note: 'Courriel vérifié' }, aujourdhui),
    ).toEqual({});
    expect(
      erreursInvitation({ ...valide, verifieeLe: '2026-12-02' }, aujourdhui)['verifieeLe'],
    ).toBeTruthy();
    expect(erreursInvitation({ ...valide, jours: '0' }, aujourdhui)['jours']).toBeTruthy();
    expect(erreursInvitation({ ...valide, jours: '31' }, aujourdhui)['jours']).toBeTruthy();
    expect(
      erreursInvitation({ ...valide, email: 'pas-une-adresse' }, aujourdhui)['email'],
    ).toBeTruthy();
  });

  it('date la vérification à midi au Congo, jamais dans le futur', () => {
    expect(momentDeVerification('2026-11-30', new Date('2026-12-01T08:00:00Z'))).toBe(
      '2026-11-30T11:00:00.000Z',
    );
    // Vérifiée ce matin : midi n'est pas encore passé, on garde maintenant (la base refuse le futur).
    expect(momentDeVerification('2026-12-01', new Date('2026-12-01T08:00:00Z'))).toBe(
      '2026-12-01T08:00:00.000Z',
    );
  });
});

describe('l’état d’une invitation pour l’administration (retours d’essai, session 3)', () => {
  const courrier = (etat: 'a_envoyer' | 'en_cours' | 'envoyee' | 'echec' | 'sans_objet') => ({
    etat,
    demandeLe: '2026-12-02T10:00:00Z',
    partiLe: etat === 'envoyee' ? '2026-12-02T10:05:00Z' : null,
    erreur: etat === 'echec' ? ('refus_definitif' as const) : null,
    essais: 1,
    origine: 'https://essai.ntanova.com',
  });
  const attente = { statut: 'en_attente' as const, echue: false };

  it('distingue créée, envoi pris en charge, parti, échec et acceptée ; l’état de l’invitation passe d’abord', () => {
    expect(etapeDeLInvitation({ ...attente, courrier: null })).toBe('creee');
    expect(etapeDeLInvitation({ ...attente, courrier: courrier('a_envoyer') })).toBe(
      'pris_en_charge',
    );
    expect(etapeDeLInvitation({ ...attente, courrier: courrier('en_cours') })).toBe(
      'pris_en_charge',
    );
    expect(etapeDeLInvitation({ ...attente, courrier: courrier('envoyee') })).toBe('parti');
    expect(etapeDeLInvitation({ ...attente, courrier: courrier('echec') })).toBe('echec');
    expect(
      etapeDeLInvitation({ statut: 'acceptee', echue: false, courrier: courrier('sans_objet') }),
    ).toBe('acceptee');
    expect(
      etapeDeLInvitation({ statut: 'en_attente', echue: true, courrier: courrier('echec') }),
    ).toBe('expiree');
    // Lot B : un refus passe avant l'échéance et avant l'état du courrier.
    expect(
      etapeDeLInvitation({ statut: 'refusee', echue: true, courrier: courrier('sans_objet') }),
    ).toBe('refusee');
  });

  it('se relance seulement en attente, et quand rien n’est en route', () => {
    expect(peutRelancer({ ...attente, courrier: courrier('echec') })).toBe(true);
    expect(peutRelancer({ ...attente, courrier: courrier('envoyee') })).toBe(true);
    expect(peutRelancer({ ...attente, courrier: null })).toBe(true);
    expect(peutRelancer({ ...attente, courrier: courrier('a_envoyer') })).toBe(false);
    expect(peutRelancer({ statut: 'acceptee', echue: false, courrier: courrier('echec') })).toBe(
      false,
    );
    expect(peutRelancer({ statut: 'en_attente', echue: true, courrier: courrier('echec') })).toBe(
      false,
    );
  });
});

describe('les écoles de « Quitter cette école » (lot B des retours du 03/12)', () => {
  it('regroupe tous les accès d’un établissement, un accès suspendu compris, dans l’ordre d’arrivée', () => {
    const autre: MandatEcole = {
      ...mandat('m3'),
      etablissementId: 'f',
      etablissement: '[Exemple] Collège',
    };
    const ecoles = ecolesDesMandats([mandat('m1'), autre, mandat('m2', 'suspendu')]);
    expect(ecoles.map((e) => [e.etablissementId, e.mandats.map((m) => m.id)])).toEqual([
      ['e', ['m1', 'm2']],
      ['f', ['m3']],
    ]);
    expect(ecolesDesMandats([])).toEqual([]);
  });
});

describe('le nom affiché et son rond (lot E, proposition « Mon profil », option A)', () => {
  it('prend la première lettre des deux premiers mots, sinon de l’adresse, en capitales', () => {
    expect(initiales('Awa Mabiala', 'a@exemple.test')).toBe('AM');
    expect(initiales('  élodie   n’goma ', null)).toBe('ÉN');
    expect(initiales('Jean-Pierre Okemba Ngolo', null)).toBe('JP');
    expect(initiales('Rose', null)).toBe('R');
    expect(initiales('', 'direction.bicala@exemple.test')).toBe('DB');
    expect(initiales('« ! »', null)).toBe('?');
  });

  it('se nettoie comme la base l’écrit, et refuse un nom vide ou de plus de 80 caractères', () => {
    expect(nettoyerNom('  Awa\t\n  Mabiala  ')).toBe('Awa Mabiala');
    expect(erreurNom('   ')).toBe('Écrivez le nom à afficher.');
    expect(erreurNom('é'.repeat(80))).toBeNull();
    expect(erreurNom(`${'é'.repeat(80)}x`)).toMatch(/80 caractères au plus/);
    // Les espaces en trop ne comptent pas : la base les retire avant sa contrainte.
    expect(erreurNom(`  ${'a'.repeat(80)}  `)).toBeNull();
  });
});

describe('le focus après « Accepter » (revue du fondateur, 03/12)', () => {
  const plateau = { siteId: 'plateau', etablissementId: 'bicala' };
  const moungali = { siteId: 'moungali', etablissementId: 'bicala' };
  const autre = { siteId: 'autre', etablissementId: 'autre-ecole' };

  it('va au site de l’invitation qui vient d’apparaître, pas au site déjà géré de la même école', () => {
    expect(
      siteOuvertParLInvitation([plateau, moungali], new Set(['plateau']), {
        etablissementId: 'bicala',
        siteId: 'moungali',
      }),
    ).toBe('moungali');
  });

  it('une invitation pour toute l’école : le premier site nouveau de cette école', () => {
    expect(
      siteOuvertParLInvitation([autre, plateau, moungali], new Set(['autre']), {
        etablissementId: 'bicala',
        siteId: null,
      }),
    ).toBe('plateau');
  });

  it('rien de nouveau (déjà géré, lecture en panne) : le titre de la section', () => {
    const invitation = { etablissementId: 'bicala', siteId: 'plateau' };
    expect(siteOuvertParLInvitation([plateau], new Set(['plateau']), invitation)).toBeNull();
    expect(siteOuvertParLInvitation([], new Set(), invitation)).toBeNull();
    expect(siteOuvertParLInvitation([autre], new Set(), invitation)).toBeNull();
  });
});

describe('le nom d’un site, lisible (ticket 291)', () => {
  it('« Site » une seule fois ; un site sans libellé (vide) se lit « Site sans nom », un nom en minuscules reste un nom', () => {
    expect(siteEnMots('Plateau')).toBe('Site Plateau');
    expect(siteEnMots('Site Lycée')).toBe('Site Lycée');
    expect(siteEnMots('site annexe')).toBe('site annexe');
    expect(siteEnMots('Sites réunis')).toBe('Site Sites réunis');
    expect(siteEnMots('annexe')).toBe('Site annexe');
    expect(siteEnMots('')).toBe('Site sans nom');
    expect(siteEnMots('  ')).toBe('Site sans nom');
    expect(perimetreDuMandat({ etablissement: 'École A', siteId: 's1', site: '' })).toBe(
      'École A · Site sans nom',
    );
    expect(perimetreDuMandat({ etablissement: 'École A', siteId: null, site: null })).toBe(
      'École A · tout l’établissement',
    );
  });

  it('les cycles ne s’écrivent que s’ils ne contredisent pas le nom du site', () => {
    expect(cyclesDuSite('Plateau', ['primaire', 'maternelle'])).toBe('Maternelle et primaire');
    expect(cyclesDuSite('', ['college'])).toBe('Collège');
    expect(cyclesDuSite('Site Lycée', ['maternelle', 'primaire', 'college', 'lycee'])).toBeNull();
    expect(cyclesDuSite('Annexe du collège', ['college'])).toBeNull();
    expect(cyclesDuSite('Plateau', [])).toBeNull();
    expect(cyclesDuSite('Plateau', null)).toBeNull();
  });
});
