// @vitest-environment jsdom
// Avec Laravel, l'application ne propose que ce qui sert : ni mission, ni paie, ni bouton qui ne mène à rien.
import { act, type ReactNode } from 'react';
import { createRoot } from 'react-dom/client';
import { MemoryRouter } from 'react-router';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { ReleveRecu } from '@/domain/types';

const releve = (r: Partial<ReleveRecu>): ReleveRecu =>
  ({
    id: 'r1',
    type: 'nouveau',
    nomEnseigne: 'École du Marché',
    prisLe: new Date().toISOString(),
    statut: 'a_valider',
    motif: null,
    messageAuRelais: null,
    photos: [],
    ...r,
  }) as ReleveRecu;

vi.mock('@/pwa/mise-a-jour', () => ({ useMiseAJour: () => false }));
(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

/** L'écran tel que le téléphone le dessine. */
function dessiner(ecran: ReactNode): string {
  const boite = document.createElement('div');
  const racine = createRoot(boite);
  act(() => racine.render(ecran));
  const html = boite.innerHTML;
  act(() => racine.unmount());
  return html;
}

const texte = (html: string) =>
  html
    .replace(/<[^>]+>/g, ' ')
    .replace(/&nbsp;|\u00a0/g, ' ')
    .replace(/\s+/g, ' ');

beforeEach(() => {
  vi.resetModules();
  vi.unstubAllEnvs();
  vi.stubEnv('VITE_API_DRIVER', 'laravel');
});

async function rendre(vue: Record<string, unknown> = {}) {
  const { VueAccueil } = await import('@/features/accueil/Accueil');
  return dessiner(
    <MemoryRouter>
      <VueAccueil
        prenom="Awa"
        releves={[]}
        locales={[]}
        brouillon={false}
        maintenant={Date.now()}
        peutAjouter
        surAjouter={() => {}}
        surCorriger={() => {}}
        {...vue}
      />
    </MemoryRouter>,
  );
}

describe('les réglages', () => {
  it('parler à Laravel éteint les missions et la paie, sans dire « démonstration »', async () => {
    const env = await import('@/config/env');
    expect([env.avecLaravel, env.missionsEtPaie, env.demonstration]).toEqual([true, false, false]);
    vi.resetModules();
    vi.stubEnv('VITE_DEMONSTRATION', '1');
    expect((await import('@/config/env')).demonstration).toBe(true);
    vi.resetModules();
    vi.stubEnv('VITE_API_DRIVER', 'supabase');
    const ancienne = await import('@/config/env');
    expect([ancienne.avecLaravel, ancienne.missionsEtPaie]).toEqual([false, true]);
  });
});

describe('le menu et les adresses', () => {
  it('le menu : Accueil, Mes fiches, Compte', async () => {
    const { BarreDuBas } = await import('@/components/relais/cadre');
    const html = dessiner(
      <MemoryRouter>
        <BarreDuBas />
      </MemoryRouter>,
    );
    expect(texte(html).trim()).toBe('Accueil Mes fiches Compte');
    expect(html).toContain('href="/missions"');
  });

  it.each(['/paie', '/mission/abc', '/aide/paie', '/lot', '/inconnue'])(
    '%s ramène à l’accueil',
    async (adresse) => {
      const { routeur } = await import('@/app/router');
      await routeur.navigate('/compte');
      await routeur.navigate(adresse);
      expect(routeur.state.location.pathname).toBe('/missions');
    },
  );
});

describe('l’accueil', () => {
  it('les fiches à corriger d’abord, puis la semaine, et le bouton toujours là', async () => {
    const html = texte(
      await rendre({
        releves: [
          releve({ id: 'r1' }),
          releve({
            id: 'r2',
            nomEnseigne: 'École Nord',
            statut: 'a_corriger',
            messageAuRelais: 'Reprenez l’enseigne.',
          }),
        ],
      }),
    );
    expect(html).toContain('NTanova : « Reprenez l’enseigne. »');
    expect(html).toContain('Ajouter une école');
    expect(html.indexOf('École Nord')).toBeLessThan(html.indexOf('Cette semaine'));
  });

  it('un relais tout neuf lit quoi faire, sans aucun zéro', async () => {
    const html = texte(await rendre());
    expect(html).toContain('Bienvenue');
    expect(html).toContain('Ajouter une école');
    expect(html).not.toContain('Cette semaine');
    expect(html).not.toMatch(/\b0\b/);
  });

  it('un relais qui a déjà envoyé, mais rien cette semaine, ne lit pas de zéro', async () => {
    const html = texte(
      await rendre({ releves: [releve({ prisLe: '2026-01-05T10:00:00Z', statut: 'accepte' })] }),
    );
    expect(html).not.toContain('Bienvenue');
    expect(html).not.toMatch(/\b0\b/);
  });

  it('ne parle ni de mission, ni de paie, ni d’essai', async () => {
    const html = texte(await rendre({ releves: [releve({})] }));
    expect(html).not.toMatch(/mission|paie|payé|FCFA|fictive|essai|indisponible/i);
  });

  it('« données fictives » ne se dit qu’en démonstration', async () => {
    expect(texte(await rendre())).not.toContain('fictives');
    vi.resetModules();
    vi.stubEnv('VITE_DEMONSTRATION', '1');
    expect(texte(await rendre())).toContain(
      'Démonstration : utilisez uniquement des données fictives.',
    );
  });
});

describe('« Mes fiches » d’un relais tout neuf', () => {
  it.each([
    [false, 'Ajouter une école'],
    [true, 'Reprendre la fiche en cours'],
  ])('sans filtre à zéro, avec le bouton pour commencer (%s)', async (brouillon, bouton) => {
    vi.doMock('@/hooks/useRequete', async () => {
      const lectures = [[], [], null, brouillon];
      let n = 0;
      return { useRequete: () => lectures[n++ % 4] };
    });
    vi.doMock('@/features/missions/Accueil', () => ({ EtatEnvoi: () => null }));
    const { MesFiches } = await import('@/features/fiches/MesFiches');
    const html = texte(
      dessiner(
        <MemoryRouter>
          <MesFiches />
        </MemoryRouter>,
      ),
    );
    vi.doUnmock('@/hooks/useRequete');
    vi.doUnmock('@/features/missions/Accueil');
    expect(html).toContain('Aucune fiche pour le moment.');
    expect(html).toContain(bouton);
    expect(html).not.toMatch(/\b0\b/);
  });
});

describe('une fiche dont la page est en ligne', () => {
  it('le dit, avec le lien public, sans promettre une relecture', async () => {
    const recu = releve({
      statut: 'accepte',
      pageEnLigne: 700123,
      niveaux: [],
      typeEcole: 'privee',
      position: null,
    });
    vi.doMock('@/hooks/useRequete', () => {
      const lectures = [[recu], null, []];
      let n = 0;
      return { useRequete: () => lectures[n++ % lectures.length] };
    });
    vi.doMock('@/stores/useRelais', () => ({
      useRelais: () => ({
        api: { session: { adresses: () => ({ site: 'https://site.test/', compte: '' }) } },
      }),
    }));
    vi.doMock('@/features/fiches/MesFiches', () => ({ GestesDeLaFiche: () => null }));
    const { UneFiche } = await import('@/features/fiches/UneFiche');
    const html = dessiner(
      <MemoryRouter>
        <UneFiche releveId="r1" />
      </MemoryRouter>,
    );
    vi.doUnmock('@/hooks/useRequete');
    vi.doUnmock('@/stores/useRelais');
    vi.doUnmock('@/features/fiches/MesFiches');
    expect(texte(html)).toContain('La page de l’école est en ligne.');
    expect(html).toContain('href="https://site.test/ecoles/700123/"');
    expect(texte(html)).not.toMatch(/relue|rapporte|paie/i);
  });
});

describe('la liste « Mes fiches »', () => {
  it('une page en ligne se dit avant « À repasser »', async () => {
    const absente = { direction: 'absente' as const, aContact: false };
    const recus = [
      releve({ ...absente, id: 'a', statut: 'accepte', pageEnLigne: 700123 }),
      releve({ ...absente, id: 'b' }),
    ];
    vi.doMock('@/hooks/useRequete', () => {
      const lectures = [[], recus, null, false];
      let n = 0;
      return { useRequete: () => lectures[n++ % lectures.length] };
    });
    vi.doMock('@/features/missions/Accueil', () => ({ EtatEnvoi: () => null }));
    const { MesFiches } = await import('@/features/fiches/MesFiches');
    const lu = texte(
      dessiner(
        <MemoryRouter>
          <MesFiches />
        </MemoryRouter>,
      ),
    );
    vi.doUnmock('@/hooks/useRequete');
    vi.doUnmock('@/features/missions/Accueil');
    expect(lu).toContain('La page de l’école est en ligne');
    expect(lu.match(/À repasser/g)).toHaveLength(1);
  });
});

describe('l’aide', () => {
  it('hors démonstration, elle ne parle pas d’écoles fictives', async () => {
    const lire = async () => {
      const { AideCollecte } = await import('@/features/aide/Collecte');
      return texte(
        dessiner(
          <MemoryRouter>
            <AideCollecte />
          </MemoryRouter>,
        ),
      );
    };
    expect(await lire()).not.toMatch(/fictif|fictive|démonstration|paie/i);
    vi.resetModules();
    vi.stubEnv('VITE_DEMONSTRATION', '1');
    expect(await lire()).toMatch(/écoles fictives/);
  });
});
