// Lot C des retours du 03/12 : ce que l'écran « Utilisateurs » dit d'une ligne, et la traduction de la réponse de la base.
// Les droits (administration en aal2), la recherche, les filtres et l'unicité des lignes sont prouvés dans la base
// (`supabase/tests/utilisateurs_admin.supabase.test.sql`) et par la vraie API (`outils/recette/exercice-utilisateurs.mjs`).
import { describe, expect, it } from 'vitest';
import {
  gesteAttendu,
  messageDuGeste,
  nomAffiche,
  pageApresReponse,
  pastillesAcces,
  texteCherche,
} from '../../src/modele/utilisateurs';
import {
  ErreurAcces,
  ErreurDecision,
  ErreurIntrouvable,
  ErreurSecondFacteur,
} from '../../src/modele/ports';
import {
  creerUtilisateursAdmin,
  versFiche,
  versLigne,
} from '../../src/infra/supabase/utilisateurs';

const textes = (u: Parameters<typeof pastillesAcces>[0]) => pastillesAcces(u).map((p) => p.texte);

describe('pastillesAcces', () => {
  it('dit « Sans accès » pour un profil simple, et seulement pour lui', () => {
    expect(
      textes({ admin: false, relais: null, origine: null, ecoles: 0, ecolesSuspendues: 0 }),
    ).toEqual(['Sans accès']);
    expect(
      textes({ admin: true, relais: null, origine: null, ecoles: 0, ecolesSuspendues: 0 }),
    ).toEqual(['Administration']);
  });

  it('cumule les accès d’une même personne : relais actif et deux écoles', () => {
    expect(
      textes({
        admin: false,
        relais: 'actif',
        origine: 'candidature',
        ecoles: 2,
        ecolesSuspendues: 0,
      }),
    ).toEqual(['Relais actif', '2 écoles']);
  });

  it('signale « Origine à vérifier » pour un relais en attente sans geste volontaire daté, sans le dire candidat', () => {
    expect(
      textes({
        admin: false,
        relais: 'en_attente',
        origine: 'a_verifier',
        ecoles: 0,
        ecolesSuspendues: 0,
      }),
    ).toEqual(['Relais en attente', 'Origine à vérifier']);
    expect(
      textes({
        admin: false,
        relais: 'en_attente',
        origine: 'candidature',
        ecoles: 0,
        ecolesSuspendues: 0,
      }),
    ).toEqual(['Candidature relais']);
  });

  it('dit le geste attendu de chaque relais en attente, et seulement d’eux', () => {
    expect(gesteAttendu({ relais: 'en_attente', origine: 'candidature' })).toBe(
      'À faire : activer',
    );
    expect(gesteAttendu({ relais: 'en_attente', origine: 'a_verifier' })).toBe(
      'À faire : vérifier l’origine',
    );
    expect(gesteAttendu({ relais: 'actif', origine: 'a_verifier' })).toBeNull();
    expect(gesteAttendu({ relais: null, origine: null })).toBeNull();
  });
});

describe('écoles suspendues', () => {
  it('ne montre pas en vert une école dont l’accès est seulement suspendu', () => {
    expect(
      pastillesAcces({ admin: false, relais: null, origine: null, ecoles: 1, ecolesSuspendues: 1 }),
    ).toEqual([{ texte: '1 école (suspendue)', ton: 'attention' }]);
    expect(
      pastillesAcces({ admin: false, relais: null, origine: null, ecoles: 3, ecolesSuspendues: 2 }),
    ).toEqual([
      { texte: '1 école', ton: 'succes' },
      { texte: '2 écoles (suspendues)', ton: 'attention' },
    ]);
  });
});

describe('page après une réponse', () => {
  it('revient à la dernière page qui a des lignes quand le total a baissé', () => {
    // De retour d'une fiche : 31 personnes devenues 30, la page 2 est vide.
    expect(pageApresReponse(1, 30, 0)).toBe(0);
    expect(pageApresReponse(3, 61, 0)).toBe(2);
    expect(pageApresReponse(2, 0, 0)).toBe(0);
  });

  it('ne bouge pas une page qui a des lignes, ni la première', () => {
    expect(pageApresReponse(1, 31, 1)).toBe(1);
    expect(pageApresReponse(0, 0, 0)).toBe(0);
  });
});

describe('message d’un geste refusé', () => {
  it('distingue le second facteur, l’accès, la décision de la base et le réseau', () => {
    expect(messageDuGeste(new ErreurSecondFacteur('x'))).toMatch(/double vérification/);
    expect(messageDuGeste(new ErreurAcces('x'))).toMatch(/n’a pas le droit/);
    expect(messageDuGeste(new ErreurDecision('Ce relais est introuvable.'))).toBe(
      'Ce relais est introuvable.',
    );
    expect(messageDuGeste(new TypeError('Failed to fetch'))).toMatch(/réseau/);
  });
});

describe('recherche et nom', () => {
  it('réduit les espaces et coupe à 120 caractères, comme la base l’exige', () => {
    expect(texteCherche('  Jean   Exemple ')).toBe('Jean Exemple');
    expect(texteCherche('x'.repeat(200))).toHaveLength(120);
  });

  it('montre le prénom du relais quand le profil n’a pas de nom', () => {
    expect(nomAffiche({ nom: '', prenomRelais: 'Bruno' })).toBe('Bruno');
    expect(nomAffiche({ nom: ' ', prenomRelais: null })).toBe('Sans nom');
  });
});

describe('adaptateur Supabase', () => {
  it('lit l’origine d’un relais dans la ligne', () => {
    const base = {
      account_id: 'c',
      display_name: 'Bruno',
      email: 'bruno@exemple.test',
      is_admin: false,
      relay_first_name: 'Bruno',
      schools: 0,
      suspended_schools: 0,
    };
    expect(versLigne({ ...base, relay_status: 'en_attente', relay_applied: false }).origine).toBe(
      'a_verifier',
    );
    expect(versLigne({ ...base, relay_status: 'en_attente', relay_applied: true }).origine).toBe(
      'candidature',
    );
    expect(versLigne({ ...base, relay_status: null, relay_applied: null }).origine).toBeNull();
    expect(
      versLigne({ ...base, relay_status: null, relay_applied: null, suspended_schools: 1 })
        .ecolesSuspendues,
    ).toBe(1);
  });

  it('un identifiant qui n’est pas un UUID : introuvable, sans appeler la base', async () => {
    let appels = 0;
    const client = {
      rpc: () => {
        appels += 1;
        return Promise.resolve({ data: null, error: { code: '22P02', message: 'invalid input' } });
      },
    };
    const port = creerUtilisateursAdmin(() => client as never);
    await expect(port.utilisateur('pas-un-compte')).rejects.toBeInstanceOf(ErreurIntrouvable);
    expect(appels).toBe(0);
  });

  it('lit la fiche : relais daté, mandats et site à ouvrir', () => {
    const f = versFiche({
      account_id: 'c',
      display_name: 'Rémi',
      email: 'remi@exemple.test',
      account_created_at: '2026-11-05T09:00:00Z',
      last_sign_in_at: null,
      is_admin: false,
      relay: {
        status: 'actif',
        first_name: 'Rémi',
        lot_id: null,
        lot_name: null,
        created_at: '2026-11-05T09:00:00Z',
        applied_at: null,
        activated_at: '2026-11-06T09:00:00Z',
        submissions: 3,
      },
      memberships: [
        {
          membership_id: 'm',
          institution_id: 'i',
          institution_name: 'École',
          campus_id: null,
          campus_name: null,
          role: 'responsable',
          status: 'actif',
          granted_at: '2026-12-02T12:00:00Z',
          status_changed_at: '2026-12-02T12:00:00Z',
          revoked_at: null,
          open_campus_id: 's',
        },
      ],
      invitations: [],
    });
    expect(f.relais?.candidatureLe).toBeNull();
    expect(f.mandats[0]).toMatchObject({ siteId: null, siteAOuvrir: 's', statut: 'actif' });
  });
});
