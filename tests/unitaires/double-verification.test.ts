// La double vérification côté adaptateur (lot 0, volet 3, ticket 248) : ce que l'écran reçoit de la base. Les droits eux-mêmes
// se prouvent dans la base (`supabase/tests/lot_0_mfa.supabase.test.sql`) et par la vraie API (`outils/recette/exercice-mfa.mjs`).
import type { SupabaseClient } from '@supabase/supabase-js';
import { describe, expect, it } from 'vitest';
import { creerPortDoubleVerification } from '../../src/infra/supabase/double-verification';

const client = (
  reponses: Record<string, { data: unknown; error: { code: string } | null }>,
  niveauDuJeton: 'aal1' | 'aal2' = 'aal1',
) =>
  (() => ({
    rpc: async (nom: string) => reponses[nom] ?? { data: null, error: { code: 'XX000' } },
    auth: {
      mfa: {
        getAuthenticatorAssuranceLevel: async () => ({
          data: {
            currentLevel: niveauDuJeton,
            nextLevel: niveauDuJeton,
            currentAuthenticationMethods: [],
          },
          error: null,
        }),
      },
    },
  })) as unknown as () => SupabaseClient;

describe('le statut lu dans la base', () => {
  it('traduit `mon_acces_admin`, et une réponse illisible ne fait jamais croire que rien n’est exigé', async () => {
    const port = creerPortDoubleVerification(
      client({
        mon_acces_admin: {
          data: { administrateur: true, niveau: 'aal1', acces: false },
          error: null,
        },
      }),
    );
    expect(await port.acces()).toEqual({
      administrateur: true,
      niveau: 'aal1',
      aal2Exige: true,
      acces: false,
    });
  });
  it('une base sans la migration du volet 3 : la règle d’avant (`est_admin`), sans exigence', async () => {
    const port = creerPortDoubleVerification(
      client({
        mon_acces_admin: { data: null, error: { code: 'PGRST202' } },
        est_admin: { data: true, error: null },
      }),
    );
    expect(await port.acces()).toEqual({
      administrateur: true,
      niveau: 'aal1',
      aal2Exige: false,
      acces: true,
    });
  });
  it('une base sans la migration : le niveau vient du jeton, et un code vérifié ouvre (pas de boucle sur la vérification)', async () => {
    const reponses = {
      mon_acces_admin: { data: null, error: { code: 'PGRST202' } },
      est_admin: { data: true, error: null },
    };
    expect(await creerPortDoubleVerification(client(reponses, 'aal2')).acces()).toEqual({
      administrateur: true,
      niveau: 'aal2',
      aal2Exige: false,
      acces: true,
    });
  });
  it('toute autre erreur reste une erreur (l’écran dit que la base ne répond pas)', async () => {
    const port = creerPortDoubleVerification(
      client({ mon_acces_admin: { data: null, error: { code: '42501' } } }),
    );
    await expect(port.acces()).rejects.toMatchObject({ code: '42501' });
  });
});
