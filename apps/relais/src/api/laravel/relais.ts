import type { EcoleAVoir } from '@/domain/pres-de-vous';
import type { PortRelais } from '@/api/contrats';
import type { Reponse } from '@/domain/types';
import { appeler } from '@/api/laravel/client';

import { profilCourant } from './session';

const DELAI_PHOTO_MS = 60_000;

function reponseDEnvoi(statut: number, donnees: unknown): Reponse {
  const reponse = (donnees as { reponse?: string } | null)?.reponse;
  if (statut === 201 && reponse === 'recu') return 'recu';
  if (statut === 200 && reponse === 'deja_recu') return 'deja_recu';
  throw new Error('Accusé de réception manquant. La fiche reste sur le téléphone.');
}

/** Missions, paie et candidature : aucun écran ne les appelle avec Laravel (`missionsEtPaie`). Un appel serait une erreur du code. */
async function sansEcran(): Promise<never> {
  throw new Error('Appel sans écran avec Laravel.');
}

export const relaisLaravel: PortRelais = {
  async monProfil() {
    return profilCourant();
  },
  devenirRelais: sansEcran,
  async monLot() {
    return null;
  },
  async zonesOuvertes() {
    return [];
  },
  async adresseDeVignette() {
    return null;
  },
  async mesMissions() {
    return [];
  },
  missionPasPu: sansEcran,
  maPaie: sansEcran,
  monNumeroDePaie: sansEcran,
  enregistrerMonNumeroDePaie: sansEcran,

  async lieuxConnus() {
    return (await appeler<Awaited<ReturnType<PortRelais['lieuxConnus']>>>('moi/lieux-connus'))
      .donnees;
  },

  async ecolesAVoir() {
    return (await appeler<EcoleAVoir[]>('moi/ecoles-a-completer')).donnees;
  },

  async ecolesDuPays() {
    return (await appeler<Awaited<ReturnType<PortRelais['ecolesDuPays']>>>('moi/ecoles-du-pays'))
      .donnees;
  },

  async mesReleves() {
    return (await appeler<Awaited<ReturnType<PortRelais['mesReleves']>>>('moi/releves')).donnees;
  },

  async mesPhotos(releveId) {
    return (
      await appeler<Awaited<ReturnType<PortRelais['mesPhotos']>>>(
        `moi/releves/${encodeURIComponent(releveId)}/photos`,
      )
    ).donnees;
  },

  async envoyerReleve(releve, auteur) {
    const { statut, donnees } = await appeler('releves', { auteur, json: releve });
    return reponseDEnvoi(statut, donnees);
  },

  /**
   * Les octets déjà lus en mémoire partent en corps brut (jamais le fichier de la base du téléphone : ticket 74, iPhone) ;
   * ce qui les décrit voyage en en-têtes.
   */
  async envoyerPhoto(releveId, photo, auteur) {
    const entetes: Record<string, string> = {
      'X-Photo-Role': photo.role,
      'X-Photo-Pris-Le': photo.prisLe,
    };
    if (photo.largeur > 0) entetes['X-Photo-Largeur'] = String(photo.largeur);
    if (photo.hauteur > 0) entetes['X-Photo-Hauteur'] = String(photo.hauteur);
    if (photo.onYVoit?.length) entetes['X-Photo-On-Y-Voit'] = photo.onYVoit.join(',');
    const { statut, donnees } = await appeler(
      `photos/${encodeURIComponent(releveId)}/${encodeURIComponent(photo.id)}`,
      {
        auteur,
        methode: 'PUT',
        octets: { contenu: photo.contenu, type: photo.mime },
        entetes,
        delaiMs: DELAI_PHOTO_MS,
      },
    );
    return reponseDEnvoi(statut, donnees);
  },

  async envoyerContact(contact, auteur) {
    const { statut, donnees } = await appeler('contacts', { auteur, json: contact });
    return reponseDEnvoi(statut, donnees);
  },

  async signalerErreur({ id, code, versionApp }, auteur) {
    const { statut, donnees } = await appeler('erreurs', {
      auteur,
      json: { id, code, versionApp },
    });
    return reponseDEnvoi(statut, donnees);
  },
};
