import { demonstration } from '@/config/env';
import { BarreDuBas, EnTete } from '@/components/relais/cadre';

export function AideCollecte() {
  return (
    <div className="ecran">
      <EnTete titre="Aide à la collecte" />
      <main className="flex flex-1 flex-col gap-3 p-4 [&_h2]:mt-3 [&_h2]:font-serif [&_h2]:text-xl [&_h2]:font-bold">
        <h2>Avant de commencer</h2>
        <p>
          {demonstration
            ? 'Cette démonstration utilise des écoles fictives. Utilisez les coordonnées d’essai, une photo sans personne et un numéro fictif.'
            : 'Placez-vous devant l’entrée. Notez ce que vous voyez : le nom écrit, le quartier, un repère que tout le monde connaît. N’inventez rien.'}
        </p>
        <h2>À l’école</h2>
        <p>
          Présentez-vous et demandez l’accord de la direction avant de noter un contact. Cadrez
          l’enseigne seule. Évitez les visages et les documents nominatifs.
        </p>
        <h2>Sans réseau</h2>
        <p>
          Une fois l’application chargée, vous pouvez saisir plusieurs fiches. Retrouvez-les dans «
          Mes fiches ». Rouvrez la collecte quand le réseau revient et vérifiez que chaque fiche et
          sa photo sont reçues.
        </p>
        <h2>Après l’envoi</h2>
        <p>
          NTanova examine le relevé avant toute publication. Seul l’administrateur peut lire le
          contact reçu.
        </p>
        <h2>Sur un téléphone partagé</h2>
        <p>
          Déconnectez-vous dans « Compte » avant de prêter le téléphone. Hors ligne, la collecte se
          verrouille tout de suite. Rouvrez-la en ligne pour fermer les autres espaces dans ce
          navigateur.
        </p>
      </main>
      <BarreDuBas />
    </div>
  );
}
