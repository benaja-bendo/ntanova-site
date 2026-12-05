// Lot 2 SaaS (ticket 258) : les règles que l'écran « Ma page » applique avant d'appeler la base (qui décide). Les droits,
// l'envoi rejoué et la version de départ : `supabase/tests/lot_2_propositions*.test.sql` et la vraie API.
import { describe, expect, it } from 'vitest';
import { listes } from '../../src/modele/listes';
import {
  erreurMot,
  LONGUEUR_MAX_MOT,
  memeEnvoiMot,
  motDeLaBase,
  ouLeMotParait,
  signes,
  texteDeLaProposition,
} from '../../src/modele/mot-propose';
import {
  basculerHoraire,
  erreurHoraires,
  etapesDuSuivi,
  horairesDansLOrdre,
  choixApresRelecture,
  correctionOuverte,
  gestePrincipal,
  lienFichePublique,
  lienPagePublique,
  memeEnvoi,
  peutRetirer,
  phraseDuRefus,
  propositionSuivie,
  publicationDesHoraires,
  refusPropositionSelonCode,
  suiviDeLaCorrection,
  type PageHoraires,
  type PropositionHoraires,
  type StatutProposition,
} from '../../src/modele/vitrine-ecole';

const PAGE: PageHoraires = {
  siteId: 's',
  etablissement: 'É',
  site: 'Centre',
  numeroPublic: null,
  publie: true,
  horaires: ['matin'],
  source: 'ecole',
  ditLe: '2026-11-20',
  base: {},
  entreesOuvertes: true,
};

describe('la correction des horaires', () => {
  it('garde l’ordre de la journée et tait une valeur inconnue', () => {
    expect(horairesDansLOrdre(['soir', 'matin', 'nuit'])).toEqual(['matin', 'soir']);
    expect(basculerHoraire(['soir'], 'matin')).toEqual(['matin', 'soir']);
    expect(basculerHoraire(['matin', 'soir'], 'matin')).toEqual(['soir']);
  });

  it('ne laisse partir ni une liste vide ni des horaires identiques à ceux du catalogue', () => {
    expect(erreurHoraires(PAGE, [])).toBe('Choisissez au moins un horaire.');
    expect(erreurHoraires(PAGE, ['matin'])).toMatch(/Rien ne change/);
    expect(erreurHoraires(PAGE, ['matin', 'apres_midi'])).toBeNull();
  });

  it('rejoue le même identifiant pour le même contenu seulement', () => {
    const a = { siteId: 's', horaires: ['matin', 'soir'] as const };
    expect(
      memeEnvoi({ ...a, horaires: [...a.horaires] }, { siteId: 's', horaires: ['soir', 'matin'] }),
    ).toBe(true);
    expect(
      memeEnvoi({ ...a, horaires: [...a.horaires] }, { siteId: 's', horaires: ['matin'] }),
    ).toBe(false);
    expect(
      memeEnvoi({ ...a, horaires: [...a.horaires] }, { siteId: 't', horaires: ['matin', 'soir'] }),
    ).toBe(false);
  });
});

describe('le suivi', () => {
  it('distingue l’attente de relecture, l’acceptation en attente de mise en ligne et la page à jour', () => {
    const etats = (statut: Parameters<typeof etapesDuSuivi>[0]['statut']) =>
      etapesDuSuivi({ statut }).map((e) => e.etat);
    expect(etats('envoyee')).toEqual(['fait', 'encours', 'avenir']);
    expect(etats('acceptee')).toEqual(['fait', 'fait', 'encours']);
    expect(etats('en_ligne')).toEqual(['fait', 'fait', 'fait']);
    expect(etats('refusee')).toEqual(['fait', 'fait', 'avenir']);
    expect(etapesDuSuivi({ statut: 'precision_demandee' })[1]!.titre).toBe(
      'NTanova attend votre réponse',
    );
  });

  // Lot D des retours du 03/12 : qui doit agir. Avant, l'acceptation promettait la page « à la prochaine mise en ligne »
  // (faux après une construction échouée) et une correction constatée ne menait à aucune page.
  it('dit qui doit agir, sans promettre la mise en ligne avant le constat', () => {
    const s = (statut: StatutProposition, dialogue: PropositionHoraires['dialogue'] = []) =>
      suiviDeLaCorrection({ statut, dialogue });
    expect(s('envoyee')).toMatchObject({
      qui: 'ntanova',
      phrase: 'Envoyée à NTanova pour relecture.',
    });
    expect(s('a_reverifier')).toMatchObject({
      qui: 'ntanova',
      phrase: 'Envoyée à NTanova pour relecture.',
    });
    const reponse = {
      id: 'r',
      le: '2026-12-02T10:00:00Z',
      auteur: 'ecole' as const,
      genre: 'reponse' as const,
      texte: 'Oui.',
    };
    expect(s('envoyee', [reponse]).phrase).toBe(
      'Votre réponse est partie. NTanova relit votre correction.',
    );
    expect(s('precision_demandee')).toMatchObject({ qui: 'ecole', titre: 'À vous de répondre' });
    expect(s('acceptee')).toMatchObject({
      qui: 'ntanova',
      phrase: 'Horaires acceptés. NTanova doit encore confirmer leur mise en ligne.',
    });
    expect(s('en_ligne')).toMatchObject({
      qui: 'personne',
      phrase: 'Vos horaires sont sur votre page.',
    });
    expect(s('remplacee')).toMatchObject({ qui: 'personne', titre: 'Remplacée' });
    expect(s('refusee')).toMatchObject({ qui: 'personne', titre: 'Non retenue' });
    expect(etapesDuSuivi({ statut: 'acceptee' })[2]!.titre).toBe(
      'Mise en ligne à confirmer par NTanova',
    );
    for (const statut of listes.statut_proposition)
      for (const e of etapesDuSuivi({ statut })) expect(e.titre).not.toMatch(/prochaine/);
  });

  it('la dernière correction tranchée reste suivie en haut ; une correction retirée rend le formulaire', () => {
    const p = (id: string, statut: StatutProposition) => ({ id, statut });
    expect(propositionSuivie([p('a', 'en_ligne'), p('b', 'acceptee')])?.id).toBe('b');
    expect(propositionSuivie([p('a', 'en_ligne'), p('b', 'refusee')])?.id).toBe('a');
    expect(propositionSuivie([p('a', 'remplacee')])?.id).toBe('a');
    expect(propositionSuivie([p('a', 'retiree'), p('b', 'en_ligne')])).toBeNull();
    expect(propositionSuivie([])).toBeNull();
  });

  // Retours du fondateur sur la PR 269 : le lien mène à la fiche que les familles consultent (la production), même depuis
  // l'espace école d'essai ; l'origine vient de `site` (astro.config.mjs).
  it('« Voir ma page » (Suivi) seulement après le constat, sur la fiche de production encore publiée', () => {
    const page = { publie: true, numeroPublic: '482913' };
    const prod = 'https://ntanova.com';
    expect(lienPagePublique({ statut: 'en_ligne' }, page, prod)).toBe(
      'https://ntanova.com/ecoles/482913/',
    );
    expect(lienPagePublique({ statut: 'acceptee' }, page, prod)).toBeNull();
    expect(lienPagePublique({ statut: 'remplacee' }, page, prod)).toBeNull();
    expect(lienPagePublique({ statut: 'en_ligne' }, { ...page, publie: false }, prod)).toBeNull();
    expect(
      lienPagePublique({ statut: 'en_ligne' }, { ...page, numeroPublic: null }, prod),
    ).toBeNull();
    expect(
      lienPagePublique({ statut: 'en_ligne' }, { ...page, numeroPublic: '../x' }, prod),
    ).toBeNull();
    expect(lienPagePublique({ statut: 'en_ligne' }, page, 'javascript:alert(1)')).toBeNull();
  });

  it('lot E : « Voir ma page » de Ma page mène à la fiche de production publiée, quelle que soit la correction', () => {
    const page = { publie: true, numeroPublic: '731406' };
    expect(lienFichePublique(page, 'https://ntanova.com')).toBe(
      'https://ntanova.com/ecoles/731406/',
    );
    expect(lienFichePublique({ ...page, publie: false }, 'https://ntanova.com')).toBeNull();
    expect(lienFichePublique({ ...page, numeroPublic: null }, 'https://ntanova.com')).toBeNull();
    expect(
      lienFichePublique({ ...page, numeroPublic: '7/../x' }, 'https://ntanova.com'),
    ).toBeNull();
    expect(lienFichePublique(page, 'javascript:alert(1)')).toBeNull();
  });

  it('lot E : l’Accueil propose un seul geste, celui qui attend l’école', () => {
    expect(gestePrincipal([])).toBe('gerer');
    expect(gestePrincipal([{ statut: 'precision_demandee' }])).toBe('repondre');
    expect(gestePrincipal([{ statut: 'envoyee' }])).toBe('suivre');
    expect(gestePrincipal([{ statut: 'acceptee' }])).toBe('suivre');
    // Renvoyée à revérifier après un rattachement : NTanova reprend la main, l'école suit.
    expect(gestePrincipal([{ statut: 'a_reverifier' }])).toBe('suivre');
    // Tranchée ou retirée : plus rien n'attend, l'école gère sa page.
    for (const statut of ['en_ligne', 'remplacee', 'refusee', 'retiree'] as const)
      expect(gestePrincipal([{ statut }])).toBe('gerer');
    // La plus récente en cours l'emporte sur une ancienne tranchée.
    expect(gestePrincipal([{ statut: 'precision_demandee' }, { statut: 'en_ligne' }])).toBe(
      'repondre',
    );
  });

  it('revue du fondateur : une correction à revérifier ferme le formulaire, comme toute correction ouverte', () => {
    for (const statut of ['envoyee', 'precision_demandee', 'a_reverifier', 'acceptee'] as const)
      expect(correctionOuverte({ statut })).toBe(true);
    for (const statut of ['en_ligne', 'remplacee', 'refusee', 'retiree'] as const)
      expect(correctionOuverte({ statut })).toBe(false);
    expect(correctionOuverte(null)).toBe(false);
  });

  it('revue du fondateur : enregistrés au catalogue n’est pas publiés sur la fiche', () => {
    const page = { publie: true, horaires: ['soir', 'matin'] as const };
    const p = {
      propose: ['matin', 'soir'] as ('matin' | 'soir')[],
      dialogue: [],
      enLigneLe: '2026-12-04T09:00:00Z',
    };
    // Constatée en ligne, mêmes horaires : publiés sur la fiche, avec la date du constat.
    expect(
      publicationDesHoraires(
        { ...page, horaires: [...page.horaires] },
        { ...p, statut: 'en_ligne' },
      ),
    ).toMatchObject({ etat: 'publies' });
    // Acceptée sans constat : au catalogue, pas encore sur la fiche.
    expect(
      publicationDesHoraires(
        { ...page, horaires: [...page.horaires] },
        { ...p, statut: 'acceptee' },
      ).etat,
    ).toBe('a_confirmer');
    // Le catalogue a changé depuis le constat (une saisie de NTanova) : plus rien de constaté sur ces horaires-là.
    expect(
      publicationDesHoraires({ publie: true, horaires: ['journee'] }, { ...p, statut: 'en_ligne' })
        .etat,
    ).toBe('fiche_visible');
    for (const statut of ['envoyee', 'a_reverifier', 'refusee', 'remplacee'] as const)
      expect(
        publicationDesHoraires({ publie: true, horaires: ['matin'] }, { ...p, statut }).etat,
      ).toBe('fiche_visible');
  });

  // Consigne du fondateur (03/12) : « Les familles voient ces horaires sur la fiche » seulement après un constat ; sans
  // constat, la personne ouvre la fiche pour vérifier. Une phrase exacte par état.
  const constat = {
    propose: ['matin'] as 'matin'[],
    dialogue: [],
    enLigneLe: '2026-12-04T09:00:00Z',
  };
  it.each([
    [
      'publiés, constat daté',
      { publie: true, horaires: ['matin'] as 'matin'[] },
      { ...constat, statut: 'en_ligne' as const },
      'publies',
      'Les familles voient ces horaires sur votre page : NTanova a constaté leur mise en ligne le 4 décembre 2026.',
    ],
    [
      'publiés, constat sans date',
      { publie: true, horaires: ['matin'] as 'matin'[] },
      { propose: ['matin'] as 'matin'[], dialogue: [], statut: 'en_ligne' as const },
      'publies',
      'Les familles voient ces horaires sur votre page : NTanova a constaté leur mise en ligne.',
    ],
    [
      'acceptés, mise en ligne à confirmer',
      { publie: true, horaires: ['matin'] as 'matin'[] },
      { ...constat, statut: 'acceptee' as const },
      'a_confirmer',
      'Horaires acceptés. NTanova doit encore confirmer leur mise en ligne : votre page peut montrer les anciens.',
    ],
    [
      'fiche visible sans constat',
      { publie: true, horaires: ['matin'] as 'matin'[] },
      null,
      'fiche_visible',
      'Ouvrez votre page pour vérifier les horaires affichés.',
    ],
    [
      'fiche visible, constat d’autres horaires',
      { publie: true, horaires: ['journee'] as 'journee'[] },
      { ...constat, statut: 'en_ligne' as const },
      'fiche_visible',
      'Ouvrez votre page pour vérifier les horaires affichés.',
    ],
    [
      'fiche retirée après le constat',
      { publie: false, horaires: ['matin'] as 'matin'[] },
      { ...constat, statut: 'en_ligne' as const },
      'fiche_retiree',
      'Votre page n’est pas visible des familles. NTanova a confirmé la mise en ligne des horaires le 4 décembre 2026. Votre page est actuellement retirée.',
    ],
    [
      'aucune fiche',
      { publie: false, horaires: ['matin'] as 'matin'[] },
      null,
      'aucune_fiche',
      'Votre page n’est pas visible des familles : ces horaires restent dans le catalogue.',
    ],
  ])('fiche publique, %s : une phrase exacte', (_cas, page, suivie, etat, phrase) => {
    const r = publicationDesHoraires(page, suivie);
    expect(r).toEqual({ etat, phrase });
    // La phrase « les familles voient » n'appartient qu'au constat.
    expect(r.phrase.startsWith('Les familles voient')).toBe(etat === 'publies');
  });

  it('revue du fondateur : une fiche retirée garde ses horaires au catalogue, aucune fiche n’est visible', () => {
    const p = {
      statut: 'en_ligne' as const,
      propose: ['matin'] as 'matin'[],
      dialogue: [],
      enLigneLe: '2026-12-04T09:00:00Z',
    };
    expect(publicationDesHoraires({ publie: false, horaires: ['matin'] }, p)).toEqual({
      etat: 'fiche_retiree',
      phrase:
        'Votre page n’est pas visible des familles. NTanova a confirmé la mise en ligne des horaires le 4 décembre 2026. Votre page est actuellement retirée.',
    });
    expect(publicationDesHoraires({ publie: false, horaires: ['matin'] }, null)).toEqual({
      etat: 'aucune_fiche',
      phrase: 'Votre page n’est pas visible des familles : ces horaires restent dans le catalogue.',
    });
    expect(
      publicationDesHoraires({ publie: false, horaires: ['matin'] }, { ...p, statut: 'acceptee' })
        .etat,
    ).toBe('aucune_fiche');
  });

  it('une fiche retirée après le constat : les horaires ont été publiés, la fiche ne l’est plus', () => {
    const p = { statut: 'en_ligne' as const, dialogue: [], enLigneLe: '2026-12-04T09:00:00Z' };
    expect(suiviDeLaCorrection(p, { publie: true }).phrase).toBe(
      'Vos horaires sont sur votre page.',
    );
    expect(suiviDeLaCorrection(p, { publie: false })).toMatchObject({
      qui: 'personne',
      phrase:
        'NTanova a confirmé la mise en ligne des horaires le 4 décembre 2026. Votre page est actuellement retirée.',
    });
  });

  it('les cases reprennent la fiche relue, sauf une saisie en cours, qui reste et le dit', () => {
    // Personne n'a touché aux cases : elles suivent la fiche (une acceptation, une saisie de NTanova).
    expect(choixApresRelecture(['matin'], ['matin'], ['matin', 'soir'])).toEqual({
      choix: ['matin', 'soir'],
      ficheChangee: false,
    });
    // Une saisie en cours reste ; si la fiche a changé sous elle, l'écran le dit.
    expect(choixApresRelecture(['soir'], ['matin'], ['soir'])).toEqual({
      choix: ['soir'],
      ficheChangee: false,
    });
    expect(choixApresRelecture(['matin', 'apres_midi'], ['matin'], ['journee'])).toEqual({
      choix: ['matin', 'apres_midi'],
      ficheChangee: true,
    });
    expect(choixApresRelecture(['matin', 'apres_midi'], ['matin'], ['matin'])).toEqual({
      choix: ['matin', 'apres_midi'],
      ficheChangee: false,
    });
  });

  it('seul l’auteur retire, et seulement avant la décision de NTanova', () => {
    expect(peutRetirer({ statut: 'envoyee', mienne: true })).toBe(true);
    expect(peutRetirer({ statut: 'precision_demandee', mienne: true })).toBe(true);
    expect(peutRetirer({ statut: 'envoyee', mienne: false })).toBe(false);
    expect(peutRetirer({ statut: 'acceptee', mienne: true })).toBe(false);
  });

  it('lit la phrase du refus, jamais la question d’avant ni un motif interne', () => {
    const m = (genre: 'precision' | 'reponse' | 'refus', texte: string) => ({
      id: texte,
      le: '2026-12-02T10:00:00Z',
      auteur: genre === 'reponse' ? ('ecole' as const) : ('ntanova' as const),
      genre,
      texte,
    });
    const echange = [m('precision', 'Question ?'), m('reponse', 'Réponse.'), m('refus', 'Non.')];
    expect(phraseDuRefus({ statut: 'refusee', message: 'Non.', dialogue: echange })).toBe('Non.');
    // Un refus d'avant le dialogue : la phrase servie seule.
    expect(phraseDuRefus({ statut: 'refusee', message: 'Hors agrément.', dialogue: [] })).toBe(
      'Hors agrément.',
    );
    // La question seule n'est pas un refus ; une autre décision ne montre rien.
    expect(
      phraseDuRefus({ statut: 'refusee', message: null, dialogue: [m('precision', 'Q ?')] }),
    ).toBeNull();
    expect(phraseDuRefus({ statut: 'remplacee', message: 'interne', dialogue: [] })).toBeNull();
  });

  it('traduit chaque refus de la base, et ne prend pas une panne pour un refus', () => {
    expect(
      ['42501', 'PT409', '23505', 'PT423', '22023', 'PT404'].map(refusPropositionSelonCode),
    ).toEqual(['sans_mandat', 'a_relire', 'deja_en_attente', 'suspendu', 'saisie', 'introuvable']);
    expect(refusPropositionSelonCode('PGRST301')).toBeNull();
    expect(refusPropositionSelonCode(undefined)).toBeNull();
  });
});

// Lot C2-a (ticket 288) : le mot de la direction, commun à l'établissement. La base décide (droits, rejeu, version de
// départ, accord daté) : `supabase/tests/lot_c2a_mot_*.test.sql` et `outils/recette/exercice-mot.mjs`.
describe('le mot de la direction proposé', () => {
  const page = { texte: 'Le mot actuel.', peutProposer: true };

  it('part de 1 à 400 signes, change quelque chose, et seul un accès à tout l’établissement le propose', () => {
    expect(erreurMot(page, 'Un nouveau mot.')).toBeNull();
    expect(erreurMot(page, '   ')).toMatch(/Écrivez/);
    expect(erreurMot(page, '  Le mot actuel.  ')).toMatch(/Rien ne change/);
    expect(erreurMot(page, 'a'.repeat(LONGUEUR_MAX_MOT))).toBeNull();
    expect(erreurMot(page, 'a'.repeat(LONGUEUR_MAX_MOT + 1))).toMatch(/400 signes/);
    // Comme `char_length` : un emoji compte pour un signe (deux unités en JavaScript).
    expect(signes('😊'.repeat(LONGUEUR_MAX_MOT))).toBe(LONGUEUR_MAX_MOT);
    expect(erreurMot(page, '😊'.repeat(LONGUEUR_MAX_MOT))).toBeNull();
    expect(erreurMot({ ...page, peutProposer: false }, 'Un nouveau mot.')).toMatch(
      /tout l’établissement/,
    );
  });

  it('le retrait se propose seulement quand il y a un mot', () => {
    expect(erreurMot(page, null)).toBeNull();
    expect(erreurMot({ ...page, texte: null }, null)).toMatch(/pas de mot à retirer/);
  });

  it('un envoi ne se rejoue que pour le même texte, retrait compris', () => {
    expect(memeEnvoiMot({ siteId: 's', texte: ' Mot ' }, { siteId: 's', texte: 'Mot' })).toBe(true);
    expect(memeEnvoiMot({ siteId: 's', texte: null }, { siteId: 's', texte: null })).toBe(true);
    expect(memeEnvoiMot({ siteId: 's', texte: null }, { siteId: 's', texte: 'Mot' })).toBe(false);
    expect(memeEnvoiMot({ siteId: 's', texte: 'Mot' }, { siteId: 't', texte: 'Mot' })).toBe(false);
  });

  it('se lit dans la version de départ et la proposition telles que la base les rend', () => {
    expect(motDeLaBase({ body: 'Mot', stated_on: '2026-12-01' })).toEqual({
      texte: 'Mot',
      ditLe: '2026-12-01',
    });
    expect(motDeLaBase({ body: null, stated_on: null })).toEqual({ texte: null, ditLe: null });
    expect(texteDeLaProposition({ body: 'Nouveau' })).toBe('Nouveau');
    expect(texteDeLaProposition({ body: null })).toBeNull();
  });

  it('dit sur quelles pages il paraîtra : publiées et confirmées par la direction', () => {
    const site = (siteId: string, montreLeMot: boolean) => ({
      siteId,
      site: siteId,
      numeroPublic: null,
      publie: true,
      confirme: montreLeMot,
      montreLeMot,
    });
    const { parait, neParaitPas } = ouLeMotParait([site('a', true), site('b', false)]);
    expect(parait.map((s) => s.siteId)).toEqual(['a']);
    expect(neParaitPas.map((s) => s.siteId)).toEqual(['b']);
  });

  it('le suivi parle d’un mot, au singulier', () => {
    expect(suiviDeLaCorrection({ statut: 'acceptee', dialogue: [] }, undefined, 'mot').phrase).toBe(
      'Mot accepté. NTanova doit encore confirmer sa mise en ligne.',
    );
    expect(suiviDeLaCorrection({ statut: 'en_ligne', dialogue: [] }, undefined, 'mot').phrase).toBe(
      'Votre mot est sur votre page.',
    );
  });
});
