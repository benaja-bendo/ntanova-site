import type { PortRelais } from '@/api/contrats';
import type { Reponse } from '@/domain/types';
import { appeler } from '@/api/laravel/client';

const DELAI_PHOTO_MS = 60_000;

/** Un envoi rejoué : 409 (ou « deja_recu » dans le corps) veut dire que NTanova l'a déjà. */
function reponseDEnvoi(statut: number, donnees: unknown): Reponse {
  const dit = (donnees as { reponse?: string } | null)?.reponse;
  return statut === 409 || dit === 'deja_recu' ? 'deja_recu' : 'recu';
}

/**
 * Le port Relais parlé à l'API Laravel (`/api/v1`). Chaque route est celle que le contrat annonce ; les réponses de lecture
 * ont la forme des types de `src/domain/types.ts` (camelCase), de façon que le serveur les rende telles quelles.
 */
export const relaisLaravel: PortRelais = {
  async monProfil() {
    return (await appeler<Awaited<ReturnType<PortRelais['monProfil']>>>('moi')).donnees;
  },

  async devenirRelais() {
    const { donnees } = await appeler<{ statut: Awaited<ReturnType<PortRelais['devenirRelais']>> }>(
      'moi/candidature-relais',
      { methode: 'POST' },
    );
    return donnees.statut;
  },

  async monLot() {
    return (await appeler<Awaited<ReturnType<PortRelais['monLot']>>>('moi/lot')).donnees;
  },

  async lieuxConnus() {
    return (await appeler<Awaited<ReturnType<PortRelais['lieuxConnus']>>>('moi/lieux-connus'))
      .donnees;
  },

  async ecolesDuPays() {
    return (await appeler<Awaited<ReturnType<PortRelais['ecolesDuPays']>>>('moi/ecoles-du-pays'))
      .donnees;
  },

  async zonesOuvertes() {
    return (await appeler<string[]>('zones-ouvertes')).donnees;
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

  async adresseDeVignette(chemin) {
    const { donnees } = await appeler<{ adresse: string | null }>(
      `vignettes/${chemin.split('/').map(encodeURIComponent).join('/')}`,
    );
    return donnees.adresse;
  },

  async mesMissions() {
    return (await appeler<Awaited<ReturnType<PortRelais['mesMissions']>>>('moi/missions')).donnees;
  },

  async missionPasPu(missionId, motif, note) {
    await appeler(`moi/missions/${encodeURIComponent(missionId)}/pas-pu`, {
      json: { motif, note },
    });
  },

  async maPaie() {
    return (await appeler<Awaited<ReturnType<PortRelais['maPaie']>>>('moi/paie')).donnees;
  },

  async monNumeroDePaie() {
    return (await appeler<Awaited<ReturnType<PortRelais['monNumeroDePaie']>>>('moi/numero-de-paie'))
      .donnees;
  },

  async enregistrerMonNumeroDePaie(operateur, numero, titulaire) {
    await appeler('moi/numero-de-paie', {
      methode: 'PUT',
      json: { operateur, numero, titulaire },
    });
  },

  async envoyerReleve(releve) {
    const { statut, donnees } = await appeler('releves', { json: releve });
    return reponseDEnvoi(statut, donnees);
  },

  /**
   * Les octets déjà lus en mémoire partent en corps brut (jamais le fichier de la base du téléphone : ticket 74, iPhone) ;
   * ce qui les décrit voyage en en-têtes.
   */
  async envoyerPhoto(releveId, photo) {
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
        methode: 'PUT',
        octets: { contenu: photo.contenu, type: photo.mime },
        entetes,
        delaiMs: DELAI_PHOTO_MS,
      },
    );
    return reponseDEnvoi(statut, donnees);
  },

  async envoyerContact(contact) {
    const { statut, donnees } = await appeler('contacts', { json: contact });
    return reponseDEnvoi(statut, donnees);
  },

  async signalerErreur(erreur) {
    const { statut, donnees } = await appeler('erreurs', { json: erreur });
    return reponseDEnvoi(statut, donnees);
  },
};
