// Lot C des retours du 03/12 : ce que l'écran « Utilisateurs » dit d'une ligne, et la traduction de la réponse de la base.
// Les droits (administration en aal2), la recherche, les filtres et l'unicité des lignes sont prouvés dans la base
// (`supabase/tests/utilisateurs_admin.supabase.test.sql`) et par la vraie API (`outils/recette/exercice-utilisateurs.mjs`).
import { describe, expect, it } from 'vitest';
import { nomAffiche, pastillesAcces, texteCherche } from '../../src/modele/utilisateurs';
import { versFiche, versLigne } from '../../src/infra/supabase/utilisateurs';

const textes = (u: Parameters<typeof pastillesAcces>[0]) => pastillesAcces(u).map((p) => p.texte);

describe('pastillesAcces', () => {
  it('dit « Sans accès » pour un profil simple, et seulement pour lui', () => {
    expect(textes({ admin: false, relais: null, origine: null, ecoles: 0 })).toEqual([
      'Sans accès',
    ]);
    expect(textes({ admin: true, relais: null, origine: null, ecoles: 0 })).toEqual([
      'Administration',
    ]);
  });

  it('cumule les accès d’une même personne : relais actif et deux écoles', () => {
    expect(textes({ admin: false, relais: 'actif', origine: 'candidature', ecoles: 2 })).toEqual([
      'Relais actif',
      '2 écoles',
    ]);
  });

  it('signale « Origine à vérifier » pour une candidature sans geste volontaire daté', () => {
    expect(
      textes({ admin: false, relais: 'en_attente', origine: 'a_verifier', ecoles: 0 }),
    ).toEqual(['Candidature relais', 'Origine à vérifier']);
    expect(
      textes({ admin: false, relais: 'en_attente', origine: 'candidature', ecoles: 0 }),
    ).toEqual(['Candidature relais']);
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
    };
    expect(versLigne({ ...base, relay_status: 'en_attente', relay_applied: false }).origine).toBe(
      'a_verifier',
    );
    expect(versLigne({ ...base, relay_status: 'en_attente', relay_applied: true }).origine).toBe(
      'candidature',
    );
    expect(versLigne({ ...base, relay_status: null, relay_applied: null }).origine).toBeNull();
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
