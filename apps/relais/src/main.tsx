import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { RouterProvider } from 'react-router';
import { routeur } from '@/app/router';
import { obtenirApi } from '@/api';
import { demarrerLaMiseAJour } from '@/pwa/mise-a-jour';
import '@/styles/jetons.css';
import '@/styles/base.css';
import '@/styles/theme.css';
import '@/styles/relais.css';

const racine = document.getElementById('racine');
if (!racine) throw new Error('#racine manque dans index.html');

// La déconnexion du site ou de l'école repasse sur cette origine sans ouvrir les dossiers.
const avis = document.querySelector<HTMLMetaElement>('meta[name=fermer-collecte]');
if (avis?.dataset.accueil) {
  const accueil = avis.dataset.accueil;
  racine.textContent = 'Verrouillage de l’application…';
  void obtenirApi()
    .then(async ({ session }) => {
      if (!session.fermerSiOuverte) throw new Error('Service indisponible');
      await session.fermerSiOuverte(avis.content);
      location.replace(accueil);
    })
    .catch(() => {
      racine.textContent =
        'L’application n’a pas pu être verrouillée. Rechargez cette page avant de prêter cet appareil.';
    });
} else {
  createRoot(racine).render(
    <StrictMode>
      <RouterProvider router={routeur} />
    </StrictMode>,
  );
  demarrerLaMiseAJour();
}
