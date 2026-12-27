import { avecLaravel, missionsEtPaie } from '@/config/env';
/**
 * Les écrans de l'espace relais et leurs adresses (après le dièse : `#/fiches/<id>`). Chaque écran est chargé à la demande
 * (« Ajouter une école » est le plus lourd) ; le tout reste disponible hors ligne, le service worker garde tous les fichiers.
 */
import { createHashRouter, Navigate, redirect, useParams } from 'react-router';
import { Garde } from '@/app/Garde';
import { AttenteDeLEcran, EcranNonOuvert } from '@/features/auth/Connexion';
import { enregistrerRouteur } from '@/lib/navigation';

/** « Ajouter une école » : une étape par adresse, et un écran neuf à chaque étape. */
function EtapeAjouter({ Ecran }: { Ecran: React.ComponentType<{ etape: 1 | 2 | 3 | 4 }> }) {
  const { etape } = useParams();
  const n = etape === '2' ? 2 : etape === '3' ? 3 : etape === 'bonus' ? 4 : 1;
  return <Ecran key={n} etape={n} />;
}

/** Un écran qui se refait à chaque identifiant (une fiche, une mission). */
function AvecIdentifiant<P extends string>({
  parametre,
  Ecran,
  propriete,
}: {
  parametre: string;
  Ecran: React.ComponentType<Record<P, string>>;
  propriete: P;
}) {
  const valeur = useParams()[parametre];
  if (!valeur) return <Navigate to="/missions" replace />;
  return <Ecran key={valeur} {...({ [propriete]: valeur } as Record<P, string>)} />;
}

/** Les écrans des missions et de la paie, et leurs adresses gardées dans un ancien lien : à l'accueil quand ils sont éteints. */
const versAccueil = { loader: () => redirect('/missions') };

export const routeur = createHashRouter([
  {
    element: <Garde />,
    // Le premier écran peut ne jamais arriver : l'attente et l'échec se disent, sans page blanche ni message technique.
    hydrateFallbackElement: <AttenteDeLEcran />,
    errorElement: <EcranNonOuvert />,
    children: [
      {
        index: true,
        element: (
          <>
            <Navigate to="/missions" replace />
            <AttenteDeLEcran />
          </>
        ),
      },
      {
        path: 'missions',
        lazy: async () => ({
          Component: missionsEtPaie
            ? (await import('@/features/missions/Accueil')).Accueil
            : (await import('@/features/accueil/Accueil')).Accueil,
        }),
      },
      // L'ancien « Mon secteur » mène à l'accueil.
      { path: 'lot', ...versAccueil },
      {
        path: 'mission/:ecoleId',
        ...(missionsEtPaie
          ? {
              lazy: async () => {
                const { Mission } = await import('@/features/missions/Mission');
                return {
                  element: (
                    <AvecIdentifiant parametre="ecoleId" propriete="ecoleId" Ecran={Mission} />
                  ),
                };
              },
            }
          : versAccueil),
      },
      {
        path: 'ajouter/:etape?',
        lazy: async () => {
          const { Ajouter } = await import('@/features/ajouter/Ajouter');
          return { element: <EtapeAjouter Ecran={Ajouter} /> };
        },
      },
      {
        path: 'fiches',
        lazy: async () => ({ Component: (await import('@/features/fiches/MesFiches')).MesFiches }),
      },
      {
        path: 'fiches/:releveId',
        lazy: async () => {
          const { UneFiche } = await import('@/features/fiches/UneFiche');
          return {
            element: <AvecIdentifiant parametre="releveId" propriete="releveId" Ecran={UneFiche} />,
          };
        },
      },
      {
        path: 'contact/:releveId',
        lazy: async () => {
          const { ContactSeul } = await import('@/features/fiches/ContactSeul');
          return {
            element: (
              <AvecIdentifiant parametre="releveId" propriete="releveId" Ecran={ContactSeul} />
            ),
          };
        },
      },
      {
        path: 'paie',
        ...(missionsEtPaie
          ? { lazy: async () => ({ Component: (await import('@/features/paie/MaPaie')).MaPaie }) }
          : versAccueil),
      },
      ...(missionsEtPaie ? [] : [{ path: 'aide/paie', ...versAccueil }]),
      {
        path: 'compte',
        lazy: async () => ({ Component: (await import('@/features/compte/Compte')).Compte }),
      },
      {
        path: 'premiers-pas',
        lazy: async () =>
          avecLaravel
            ? { element: <Navigate to="/aide" replace /> }
            : {
                Component: (await import('@/features/compte/PremiersPas')).PremiersPas,
              },
      },
      {
        path: 'aide/:sujet?',
        lazy: async () => {
          if (avecLaravel)
            return { Component: (await import('@/features/aide/Collecte')).AideCollecte };
          const { AideRoute } = await import('@/features/aide/AideRoute');
          return { Component: AideRoute };
        },
      },
      { path: '*', ...versAccueil },
    ],
  },
]);

enregistrerRouteur(routeur);
