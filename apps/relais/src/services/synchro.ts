/**
 * Relire le serveur et envoyer ce qui attend. Lancé à l'ouverture, quand le
 * réseau revient, toutes les trois minutes tant que l'application est ouverte,
 * après chaque fiche enregistrée et par le bouton « Envoyer maintenant ».
 */
import { ErreurReseau, ErreurSession } from '@/domain/erreurs';
import type { Api } from '@/api';
import { garder } from '@/db/base-locale';
import { envoyerTout, type ResultatEnvoi } from '@/services/file-envoi';
import { journaliser } from '@/db/journal';

/**
 * Relit le profil, et pour un relais actif son secteur, les écoles connues des zones ouvertes (campus et relevés
 * pas encore acceptés : de quoi prévenir d'un doublon sans réseau), ses relevés et les écoles qu'on lui confie.
 */
export async function actualiser(api: Api): Promise<ResultatEnvoi> {
  const etat = await api.session.etat();
  if (etat !== 'pret') return etat;
  const { relais } = api;
  try {
    const profil = await relais.monProfil();
    if ((await api.session.utilisateur())?.id !== profil.id) return 'reconnecter';
    await garder('profil', profil);
    if (profil.statut === 'actif') {
      const [lot, ecoles, releves, aCompleter, zones, pays, paie, aVoir] = await Promise.all([
        relais.monLot(),
        relais.lieuxConnus(),
        relais.mesReleves(),
        relais.mesMissions(),
        // Les zones ouvertes ne servent qu'à être affichées : une panne ici n'arrête rien d'autre.
        relais.zonesOuvertes().catch((erreur: unknown) => {
          if (erreur instanceof ErreurReseau || erreur instanceof ErreurSession) throw erreur;
          void journaliser('synchro', 'zones_illisibles', erreur);
          return null;
        }),
        // La liste nationale ne sert qu'à proposer : une panne ici n'arrête rien d'autre.
        relais.ecolesDuPays().catch((erreur: unknown) => {
          if (erreur instanceof ErreurReseau || erreur instanceof ErreurSession) throw erreur;
          void journaliser('synchro', 'ecoles_du_pays_illisibles', erreur);
          return null;
        }),
        // La paie ne se lit que pour être affichée : une panne ici n'arrête ni l'envoi ni le reste de la lecture.
        api.nom === 'laravel'
          ? Promise.resolve(null)
          : relais.maPaie().catch((erreur: unknown) => {
              if (erreur instanceof ErreurReseau || erreur instanceof ErreurSession) throw erreur;
              void journaliser('synchro', 'paie_illisible', erreur);
              return null;
            }),
        // Une proposition, rien de plus : une panne ici laisse la dernière liste.
        relais.ecolesAVoir?.().catch((erreur: unknown) => {
          if (erreur instanceof ErreurReseau || erreur instanceof ErreurSession) throw erreur;
          void journaliser('synchro', 'ecoles_a_voir_illisibles', erreur);
          return null;
        }),
      ]);
      if ((await api.session.utilisateur())?.id !== profil.id) return 'reconnecter';
      await Promise.all([
        garder('lot', lot),
        garder('ecoles', ecoles),
        garder('releves', releves),
        garder('aCompleter', aCompleter),
        ...(zones ? [garder('zones', zones)] : []),
        ...(pays ? [garder('ecolesDuPays', pays)] : []),
        ...(aVoir ? [garder('ecolesAVoir', aVoir)] : []),
        ...(paie ? [garder('paie', paie)] : []),
      ]);
    }
    return 'pret';
  } catch (erreur) {
    if (erreur instanceof ErreurReseau) return 'hors_ligne';
    if (erreur instanceof ErreurSession) return 'reconnecter';
    await journaliser('synchro', 'lecture_refusee', erreur);
    return 'erreur';
  }
}

/** Envoyer d'abord (les fiches du jour), puis relire (leurs états). */
export async function synchroniser(api: Api): Promise<ResultatEnvoi> {
  const envoi = await envoyerTout(api);
  if (envoi === 'hors_ligne' || envoi === 'reconnecter') return envoi;
  const lecture = await actualiser(api);
  return lecture === 'reconnecter' || envoi !== 'erreur' ? lecture : 'erreur';
}
