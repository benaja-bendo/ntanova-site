import { demonstration } from '@/config/env';
import { BarreDuBas, EnTete } from '@/components/relais/cadre';

export function AideCollecte() {
  return (
    <div className="ecran">
      <EnTete titre="Aide" />
      <main className="flex flex-1 flex-col gap-3 p-4 [&_h2]:mt-3 [&_h2]:font-serif [&_h2]:text-xl [&_h2]:font-bold">
        <h2>Avant de commencer</h2>
        <p>
          {demonstration
            ? 'Cette démonstration utilise des écoles fictives. Utilisez les coordonnées d’essai, une photo sans personne et un numéro fictif.'
            : 'Devant l’entrée, relevez le nom affiché, le quartier et un repère connu.'}
        </p>
        <h2>À l’école</h2>
        <p>
          Présentez-vous. Demandez l’accord de la direction avant de noter un contact. Photographiez
          l’enseigne seule, sans visage ni document nominatif.
        </p>
        <h2>Sans réseau</h2>
        <p>
          Après ouverture, la saisie fonctionne hors ligne. Au retour du réseau, rouvrez « Mes
          fiches » et vérifiez la réception de chaque fiche et de sa photo.
        </p>
        <h2>Après l’envoi</h2>
        <p>
          NTanova examine le relevé avant toute publication. Seul l’administrateur peut lire le
          contact reçu.
        </p>
        <h2>Sur un téléphone partagé</h2>
        <p>
          Avant de prêter le téléphone, déconnectez-vous dans « Compte ». Hors ligne, seul ce
          verrouillage est immédiat. Rouvrez en ligne pour fermer les autres espaces du navigateur.
        </p>
      </main>
      <BarreDuBas />
    </div>
  );
}
