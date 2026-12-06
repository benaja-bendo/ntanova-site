// Lot C2-b de « Mon école » : règles pures de Contact et inscriptions, partagées entre la prévisualisation de « Ma page »
// et la page publique famille. Les droits côté serveur et la persistance sont vérifiés sur la pile locale (pgTAP et
// exercice-contact.mjs).
import { describe, expect, it } from 'vitest';
import {
  actionsContactFamille,
  anneeScolaireParDefaut,
  anneesScolairesSuggerees,
  changementsContactDeLaProposition,
  contactApres,
  contactDeLaBase,
  contactEncoreServi,
  erreurContact,
  erreurDateLimiteProposee,
  lireTelephonePropose,
  memeBaseContact,
  memeEnvoiContact,
  sourceTelephoneFamille,
  texteDuContact,
} from '../../src/modele/contact-propose';

const AUJOURDHUI = '2026-12-06';
const A = '242066001111';
const B = '242066002222';
const ENSEIGNE = '242055009999';

describe('règles famille partagées (Appeler, WhatsApp et source du numéro)', () => {
  it('contact public sur page confirmée : Appeler et WhatsApp utilisent le numéro public', () => {
    const r = actionsContactFamille({
      nomEcole: '[Exemple] École',
      contactPublic: { numero: A },
      numeroEnseigne: ENSEIGNE,
      confirmee: true,
    });
    expect(r.numeroAppel).toBe(A);
    expect(r.sourceAppel).toBe('public');
    expect(r.whatsapp).toMatch(/^https:\/\/wa\.me\/242066001111\?/);
    expect(r.noteWhatsapp).toBeNull();
  });

  it('contact public sur page non confirmée : Appeler oui, WhatsApp masqué avec explication', () => {
    const r = actionsContactFamille({
      nomEcole: '[Exemple] École',
      contactPublic: { numero: A },
      numeroEnseigne: null,
      confirmee: false,
    });
    expect(r.numeroAppel).toBe(A);
    expect(r.sourceAppel).toBe('public');
    expect(r.whatsapp).toBeNull();
    expect(r.noteWhatsapp).toMatch(/confirmée/);
  });

  it('sans contact public mais avec enseigne : Appeler se replie sur l’enseigne, jamais WhatsApp', () => {
    const r = actionsContactFamille({
      nomEcole: '[Exemple] École',
      contactPublic: null,
      numeroEnseigne: ENSEIGNE,
      confirmee: true,
    });
    expect(r.numeroAppel).toBe(ENSEIGNE);
    expect(r.sourceAppel).toBe('enseigne');
    expect(r.whatsapp).toBeNull();
    expect(r.noteWhatsapp).toMatch(/enseigne/);
  });

  it('sans contact public ni enseigne : ni Appeler ni WhatsApp', () => {
    const r = actionsContactFamille({
      nomEcole: '[Exemple] École',
      contactPublic: null,
      numeroEnseigne: null,
      confirmee: true,
    });
    expect(r.numeroAppel).toBeNull();
    expect(r.sourceAppel).toBeNull();
    expect(r.whatsapp).toBeNull();
    expect(r.noteWhatsapp).toMatch(/aucun bouton/i);
  });

  it('sourceTelephoneFamille distingue accord daté, accord à l’envoi, identique à l’enseigne et repli', () => {
    expect(
      sourceTelephoneFamille({
        contactPublic: { numero: A, accordLe: '2026-11-10' },
        numeroEnseigne: null,
      }),
    ).toBe('Numéro communiqué par l’école, publication autorisée le 10 novembre 2026.');
    expect(
      sourceTelephoneFamille({
        contactPublic: { numero: A, accordLe: null },
        numeroEnseigne: A,
      }),
    ).toBe('Numéro communiqué par l’école (accord daté à l’envoi). Également lu sur l’enseigne.');
    expect(sourceTelephoneFamille({ contactPublic: null, numeroEnseigne: ENSEIGNE })).toBe(
      'Numéro relevé sur l’enseigne.',
    );
    expect(sourceTelephoneFamille({ contactPublic: null, numeroEnseigne: null })).toBeNull();
  });
});

describe('validation avant envoi (téléphone, accord, dates limites par année scolaire)', () => {
  it('normalise un numéro congolais à 9 chiffres et exige la case d’accord', () => {
    expect(lireTelephonePropose('06 600 22 22', true)).toEqual({ numero: B, erreur: null });
    expect(lireTelephonePropose('+242 06 600 22 22', true)).toEqual({ numero: B, erreur: null });
    expect(lireTelephonePropose('06 600 22 22', false).erreur).toMatch(/Confirmez/);
    expect(lireTelephonePropose('+242 006 600 22 22', true).erreur).toMatch(/9 chiffres/);
    expect(lireTelephonePropose('abc', true).erreur).toMatch(/valide/);
  });

  it('calcule les années scolaires suggérées et rejette une date limite passée ou invalide', () => {
    expect(anneeScolaireParDefaut('2026-12-06')).toBe('2026-2027');
    expect(anneeScolaireParDefaut('2027-02-15')).toBe('2026-2027');
    expect(anneesScolairesSuggerees('2026-12-06')).toEqual(['2026-2027', '2027-2028']);
    expect(erreurDateLimiteProposee('2026-2027', '2026-12-06', AUJOURDHUI)).toBeNull();
    expect(erreurDateLimiteProposee('2026-2027', '2026-12-05', AUJOURDHUI)).toMatch(/passée/);
    expect(erreurDateLimiteProposee('2026-2027', '2026-02-30', AUJOURDHUI)).toMatch(/valide/);
    expect(erreurDateLimiteProposee('   ', '2027-01-10', AUJOURDHUI)).toMatch(/année scolaire/);
  });

  it('erreurContact vérifie le changement réel, le retrait sur rien, les doublons d’année et la date passée', () => {
    const page = {
      telephonePublic: A,
      inscriptions: [
        { anneeScolaire: '2026-2027', limite: '2026-12-20', declareeLe: '2026-11-01' },
      ],
    };
    expect(erreurContact(page, { telephone: null, inscriptions: [] }, AUJOURDHUI)).toMatch(
      /Modifiez/,
    );
    expect(
      erreurContact(
        page,
        { telephone: { telephone: A, accord: true }, inscriptions: [] },
        AUJOURDHUI,
      ),
    ).toMatch(/déjà le numéro public/);
    expect(
      erreurContact(
        { telephonePublic: null, inscriptions: [] },
        { telephone: { telephone: null, accord: false }, inscriptions: [] },
        AUJOURDHUI,
      ),
    ).toMatch(/Aucun numéro public/);
    expect(
      erreurContact(
        page,
        {
          telephone: null,
          inscriptions: [{ anneeScolaire: '2026-2027', limite: '2026-12-20' }],
        },
        AUJOURDHUI,
      ),
    ).toMatch(/déjà enregistrée/);
    expect(
      erreurContact(
        page,
        {
          telephone: null,
          inscriptions: [{ anneeScolaire: '2027-2028', limite: null }],
        },
        AUJOURDHUI,
      ),
    ).toMatch(/Aucune date limite/);
    expect(
      erreurContact(
        page,
        {
          telephone: { telephone: B, accord: true },
          inscriptions: [{ anneeScolaire: '2027-2028', limite: '2027-09-30' }],
        },
        AUJOURDHUI,
      ),
    ).toBeNull();
  });
});

describe('projection après application, idempotence et texte de comparaison', () => {
  it('contactApres et contactEncoreServi reflètent ajout, remplacement et retrait par année scolaire', () => {
    const depart = contactDeLaBase({
      public_phone: A,
      agreed_on: '2026-11-01',
      deadlines: [{ school_year: '2026-2027', deadline: '2026-12-20', declared_on: '2026-11-01' }],
    });
    const propose = changementsContactDeLaProposition({
      phone_change: { phone: B, consent: true },
      deadline_changes: [
        { school_year: '2026-2027', deadline: null },
        { school_year: '2027-2028', deadline: '2027-09-30' },
      ],
    });
    const apres = contactApres(depart, propose, AUJOURDHUI);
    expect(apres).toEqual({
      telephonePublic: B,
      accordLe: AUJOURDHUI,
      inscriptions: [{ anneeScolaire: '2027-2028', limite: '2027-09-30', declareeLe: AUJOURDHUI }],
    });
    expect(memeBaseContact(apres, depart)).toBe(false);
    expect(contactEncoreServi(apres, propose, AUJOURDHUI)).toBe(true);
    expect(contactEncoreServi({ ...apres, telephonePublic: A }, propose, AUJOURDHUI)).toBe(false);
  });

  it('memeEnvoiContact ignore l’ordre des années scolaires', () => {
    const a = {
      siteId: 's1',
      propose: {
        telephone: null,
        inscriptions: [
          { anneeScolaire: '2027-2028', limite: '2027-09-30' },
          { anneeScolaire: '2026-2027', limite: '2026-12-31' },
        ],
      },
    };
    const b = {
      siteId: 's1',
      propose: {
        telephone: null,
        inscriptions: [
          { anneeScolaire: '2026-2027', limite: '2026-12-31' },
          { anneeScolaire: '2027-2028', limite: '2027-09-30' },
        ],
      },
    };
    expect(memeEnvoiContact(a, b)).toBe(true);
  });

  it('texteDuContact filtre les dates limites passées et distingue public confirmé, non confirmé et enseigne', () => {
    expect(
      texteDuContact(
        {
          telephonePublic: A,
          numeroEnseigne: ENSEIGNE,
          confirme: true,
          inscriptions: [
            { anneeScolaire: '2025-2026', limite: '2025-09-01' },
            { anneeScolaire: '2026-2027', limite: '2026-12-31' },
          ],
        },
        AUJOURDHUI,
      ),
    ).toBe(
      '+242 06 600 11 11 (Appel et WhatsApp) · Inscriptions 2026-2027 : jusqu’au 31 décembre 2026',
    );
    expect(
      texteDuContact(
        { telephonePublic: A, numeroEnseigne: null, confirme: false, inscriptions: [] },
        AUJOURDHUI,
      ),
    ).toBe('+242 06 600 11 11 (Appel)');
    expect(
      texteDuContact(
        { telephonePublic: null, numeroEnseigne: ENSEIGNE, confirme: true, inscriptions: [] },
        AUJOURDHUI,
      ),
    ).toBe('+242 05 500 99 99 (lu sur l’enseigne)');
    expect(
      texteDuContact(
        { telephonePublic: null, numeroEnseigne: null, confirme: false, inscriptions: [] },
        AUJOURDHUI,
      ),
    ).toBeNull();
  });
});
