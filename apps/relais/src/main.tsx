import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { RouterProvider } from 'react-router';
import { routeur } from '@/app/router';
import { demarrerLaMiseAJour } from '@/pwa/mise-a-jour';
import '@/styles/jetons.css';
import '@/styles/base.css';
import '@/styles/theme.css';
import '@/styles/relais.css';

const racine = document.getElementById('racine');
if (!racine) throw new Error('#racine manque dans index.html');

createRoot(racine).render(
  <StrictMode>
    <RouterProvider router={routeur} />
  </StrictMode>,
);

demarrerLaMiseAJour();
