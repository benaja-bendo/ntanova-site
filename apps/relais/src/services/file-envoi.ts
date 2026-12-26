/**
 * La file d'envoi. Une fiche part en trois temps : le relevé, puis le contact, puis ses photos (l'enseigne
 * d'abord, puis les autres, une à une). Le contact ne dépend pas des photos : il part avant elles, pour qu'une
 * photo qui ne part pas ne l'arrête plus (ticket #94 : le contact d'ESTAM s'était perdu ainsi). Chaque envoi
 * peut être rejoué : la base répond « déjà reçu ». Chaque photo et le contact sont effacés du téléphone dès que
 * la base a répondu.
 *
 * Trois règles (ticket #74) :
 *   - **une fiche qui échoue ne bloque pas les suivantes.** Une erreur de connexion alors que le téléphone se dit en ligne
 *     compte un essai sur cette fiche, garde l'étape et la raison, et la file passe à la suivante. Seul un téléphone
 *     qui se dit hors ligne arrête la file (rien ne partirait). Avant, la première erreur de ce genre arrêtait tout sans
 *     un mot : « Envoyer maintenant » ne montrait rien, les fiches suivantes n'étaient jamais essayées ;
 *   - **un envoi ne reste jamais suspendu** : une limite de temps pour l'ensemble (et une par appel, dans l'adaptateur) ;
 *   - **les photos partent de la mémoire** : leurs octets sont lus avant tout envoi, puis envoyés tels quels. Une photo
 *     qui ne se relit plus est dite.
 */
import {
  surLeTelephone,
  toutEnvoye,
  versAutresPersonnes,
  versContact,
  versPhotos,
  versReleve,
  type FicheLocale,
} from '@/domain/fiche';
import { appartientAuCompte } from '@/domain/compte';
import { limiterLeTemps } from '@/domain/delai';
import {
  apresEchecInattendu,
  apresEchecReseau,
  apresRejet,
  doitJournaliserLEchec,
  enseigneExigeeManquante,
  etapeEnCours,
  gestesDEnvoi,
  rejetEnseigneAbsente,
  rejetPhotoIllisible,
  type BilanEnvoi,
} from '@/domain/envoi';
import { lireLesOctets } from '@/domain/octets-photo';
import { type PhotoPrete } from '@/domain/types';
import { ErreurRejet, ErreurReseau, ErreurSession } from '@/domain/erreurs';
import { type EtatSession } from '@/api/contrats';
import type { Api } from '@/api';
import { base, garder, lireMemoire } from '@/db/base-locale';
import { journaliser } from '@/db/journal';

export type ResultatEnvoi = EtatSession | 'erreur';

/** Au-delà, l'envoi en cours est abandonné et le suivant peut partir : il ne reste jamais suspendu. */
const DELAI_TOTAL_MS = 150_000;

let enCours: Promise<ResultatEnvoi> | null = null;
let dernierBilan: BilanEnvoi | null = null;

/** Ce que le dernier essai a fait (fiches parties, fiches en échec), pour le dire au relais. */
export const bilanDuDernierEnvoi = (): BilanEnvoi | null => dernierBilan;

/** Les fiches dont l'envoi est en route : le relais ne peut pas les modifier ni les retirer à ce moment-là. */
const enVol = new Set<string>();
export const estEnVol = (id: string): boolean => enVol.has(id);

/** Le navigateur dit lui-même qu'il n'a pas de réseau : rien ne partirait, inutile d'essayer les autres fiches. */
const horsLigne = (): boolean => typeof navigator !== 'undefined' && navigator.onLine === false;

/**
 * Envoie tout ce qui attend. Un seul envoi à la fois : un second appel attend le premier. Si le premier ne finit pas
 * dans le délai (une connexion qui ne répond plus), il est abandonné : sans cela, le second l'attendrait pour toujours.
 */
export function envoyerTout(api: Api): Promise<ResultatEnvoi> {
  enCours ??= limiterLeTemps<ResultatEnvoi, ResultatEnvoi>(
    envoyer(api),
    DELAI_TOTAL_MS,
    'erreur',
    () => {
      enVol.clear();
      void journaliser('envoi', 'delai_depasse', 'envoi abandonné après 150 s');
    },
  ).finally(() => (enCours = null));
  return enCours;
}

/** Rend `true` quand la fiche est complètement partie. */
async function envoyerUneFiche(api: Api, fiche: FicheLocale): Promise<boolean> {
  const { relais } = api;
  const envoyes = { ...fiche.envoyes };
  const confirmerAuteur = async () => {
    if (api.nom === 'laravel') {
      const etat = await api.session.etat();
      if (etat === 'reconnecter') throw new ErreurSession('Le compte a changé.');
      if (etat === 'hors_ligne') throw new ErreurReseau('Le réseau est indisponible.');
    }
    const actuel = (await api.session.utilisateur())?.id ?? null;
    if (!appartientAuCompte(fiche, actuel)) throw new ErreurSession('Le compte a changé.');
  };

  // Ce qui empêche les photos de partir : une enseigne exigée qui n'est plus nulle part (ni partie, ni dans le
  // téléphone), ou qui ne se relit plus. La fiche ne se termine pas « Envoyée » en silence : elle sort de la file avec
  // une raison que le relais lit, et le journal la garde (ticket #72).
  // Les octets des photos qui attendent sont réunis AVANT tout envoi : ce sont eux qui partent, jamais un fichier de la base
  // du téléphone (sur iPhone, l'envoyer en multipart échoue sans qu'une requête parte). Une autre photo qui ne se relit
  // plus est laissée de côté.
  let blocage: ErreurRejet | null = null;
  const pretes: PhotoPrete[] = [];
  const illisibles: ReturnType<typeof versPhotos> = [];
  if (!envoyes.photo) {
    if (enseigneExigeeManquante(fiche)) {
      const { code, message } = rejetEnseigneAbsente(envoyes.releve);
      blocage = new ErreurRejet(code, message);
    } else {
      for (const photo of versPhotos(fiche)) {
        const garde = photo.contenu?.byteLength ? photo.contenu : null;
        const contenu = garde ?? (photo.blob ? await lireLesOctets(photo.blob) : null);
        if (contenu) pretes.push({ ...photo, contenu, octets: contenu.byteLength });
        else illisibles.push(photo);
      }
      if (illisibles.some((p) => p.role === 'signboard') && (fiche.taches?.photo ?? true)) {
        const { code, message } = rejetPhotoIllisible(envoyes.releve);
        blocage = new ErreurRejet(code, message);
      }
    }
  }

  // Le relevé, le contact, les photos, dans cet ordre (`gestesDEnvoi`). Rien n'est encore parti et la photo est bloquée :
  // la fiche est refusée avant de partir, pour ne pas envoyer une fiche qui ne peut pas être complète. Le relevé est déjà
  // chez NTanova : le contact part quand même, puis la fiche est refusée (ticket #94).
  for (const geste of gestesDEnvoi(envoyes, blocage !== null)) {
    if (geste === 'refus') {
      if (blocage) throw blocage;
    } else if (geste === 'releve') {
      await confirmerAuteur();
      await relais.envoyerReleve(versReleve(fiche), fiche.compteId ?? undefined);
      envoyes.releve = true;
      await base.fiches.update(fiche.id, { envoyes: { ...envoyes } });
    } else if (geste === 'contact') {
      const contact = versContact(fiche);
      if (contact) {
        await confirmerAuteur();
        await relais.envoyerContact(contact, fiche.compteId ?? undefined);
      }
      // Les personnes en plus, une à une : chacune s'efface du téléphone dès que la base l'a reçue, et celle qui n'est pas
      // arrivée repart seule au prochain essai (sans doublon : son identifiant est le sien).
      for (const autre of versAutresPersonnes(fiche)) {
        await confirmerAuteur();
        await relais.envoyerContact(autre, fiche.compteId ?? undefined);
        await base.fiches.update(fiche.id, (f) => {
          f.autresPersonnes = (f.autresPersonnes ?? []).filter((p) => p.id !== autre.contactId);
        });
      }
      envoyes.contact = true;
      await base.fiches.update(fiche.id, { envoyes: { ...envoyes }, contact: null });
    } else {
      for (const photo of pretes) {
        await confirmerAuteur();
        await relais.envoyerPhoto(fiche.id, photo, fiche.compteId ?? undefined);
        // Reçue : le fichier s'efface du téléphone, la ligne reste (une photo ne repart jamais deux fois).
        await base.fiches.update(fiche.id, (f) => {
          f.photos = f.photos.map((p) =>
            p.id === photo.id ? { ...p, envoyee: true, contenu: null, blob: null } : p,
          );
        });
      }
      if (illisibles.length > 0) {
        // Pas l'enseigne exigée : la fiche part sans ces photos, et le journal le dit. Elles restent sur le téléphone.
        for (const photo of illisibles) {
          await journaliser('envoi', 'photo_illisible', `${photo.role} · ${photo.octets} octets`);
        }
      }
      envoyes.photo = true;
      await base.fiches.update(fiche.id, { envoyes: { ...envoyes } });
    }
  }

  const apres = await base.fiches.get(fiche.id);
  if (apres && toutEnvoye({ ...apres, envoyes })) {
    await base.fiches.update(fiche.id, { etat: 'envoyee', dernierEchec: null });
    return true;
  }
  return false;
}

async function envoyer(api: Api): Promise<ResultatEnvoi> {
  const etat = await api.session.etat();
  if (etat !== 'pret') {
    dernierBilan = {
      le: new Date().toISOString(),
      envoyees: 0,
      echecs: [],
      refusees: 0,
      horsLigne: etat === 'hors_ligne',
    };
    return etat;
  }

  // Le profil en mémoire permet de travailler hors ligne. Relire le rôle avant de reprendre les envois.
  const compte = (await api.session.utilisateur())?.id ?? null;
  if (!compte) return 'reconnecter';
  if (
    (await base.fiches.where('etat').equals('a_envoyer').count()) ||
    (await lireMemoire('missionsPasPu'))?.length
  ) {
    try {
      const profil = await api.relais.monProfil();
      if (profil.id !== compte || (await api.session.utilisateur())?.id !== compte)
        return 'reconnecter';
      if (profil.statut !== 'actif') {
        await garder('profil', profil);
        return 'pret';
      }
    } catch (erreur) {
      if (erreur instanceof ErreurSession) return 'reconnecter';
      if (erreur instanceof ErreurReseau) return 'hors_ligne';
      return 'erreur';
    }
  }
  // Traiter les missions du compte courant avant les fiches.
  const pasPu = await envoyerLesPasPu(api, compte);
  if (pasPu !== 'pret') {
    dernierBilan = {
      le: new Date().toISOString(),
      envoyees: 0,
      echecs: [],
      refusees: 0,
      horsLigne: pasPu === 'hors_ligne',
    };
    return pasPu;
  }

  // Seulement les fiches de ce compte : celles d'un autre relais, qui s'est servi du téléphone, attendent son retour.
  const fiches = (await base.fiches.where('etat').equals('a_envoyer').sortBy('creeeLe')).filter(
    (f) => appartientAuCompte(f, compte),
  );
  let resultat: ResultatEnvoi = 'pret';
  let envoyees = 0;
  let refusees = 0;
  const echecs: BilanEnvoi['echecs'] = [];
  for (const attendue of fiches) {
    enVol.add(attendue.id);
    try {
      // La fiche est relue au moment de partir : le relais a pu la modifier ou la retirer pendant que les
      // précédentes partaient (la liste ci-dessus date d'avant). Le contenu qui part est toujours le dernier.
      const fiche = await base.fiches.get(attendue.id);
      if (fiche?.etat !== 'a_envoyer' || !appartientAuCompte(fiche, compte)) continue;
      await base.fiches.update(fiche.id, { dernierEssai: new Date().toISOString() });
      if (await envoyerUneFiche(api, fiche)) envoyees += 1;
    } catch (erreur) {
      // La session manque : le relais se reconnecte, les fiches restent sur le téléphone.
      if (erreur instanceof ErreurSession) {
        dernierBilan = {
          le: new Date().toISOString(),
          envoyees,
          echecs,
          refusees,
          horsLigne: false,
        };
        return 'reconnecter';
      }
      const courante = await base.fiches.get(attendue.id);
      if (erreur instanceof ErreurReseau) {
        // Le téléphone se dit hors ligne : rien ne partirait, inutile d'essayer les autres, tout repartira seul.
        if (horsLigne()) {
          dernierBilan = {
            le: new Date().toISOString(),
            envoyees,
            echecs,
            refusees,
            horsLigne: true,
          };
          return 'hors_ligne';
        }
        // Le téléphone se dit en ligne, mais cet envoi-là échoue (« Load failed » sur iPhone, un délai dépassé) : l'essai
        // est compté et dit, et la file passe à la fiche suivante. Un échec n'en retient plus un autre.
        resultat = 'erreur';
        if (courante) {
          const etape = etapeEnCours(courante);
          const maintenant = new Date().toISOString();
          const apres = apresEchecReseau(courante, etape, erreur.message, maintenant);
          await base.fiches.update(attendue.id, apres);
          echecs.push({ nom: courante.nomEnseigne || 'une fiche', etape });
          if (doitJournaliserLEchec(apres.essais ?? 0)) {
            const photo = courante.photos?.find((p) => !p.envoyee && surLeTelephone(p));
            await journaliser(
              'envoi',
              `reseau_${etape}`,
              `${erreur.message} | en ligne : oui | essai ${apres.essais}${
                etape === 'photo' && photo ? ` | photo ${photo.octets} octets ${photo.mime}` : ''
              }`,
            );
          }
        }
      } else if (erreur instanceof ErreurRejet) {
        // La base REFUSE : la rejouer ne sert à rien. Elle sort de la file avec la raison ; le relais décide
        // (réessayer, modifier, retirer). Elle ne bloque pas les suivantes.
        refusees += 1;
        if (courante) {
          await base.fiches.update(
            attendue.id,
            apresRejet(courante, erreur, new Date().toISOString()),
          );
        }
        await journaliser('envoi', `rejet_${erreur.code}`, erreur);
      } else {
        // Une panne dont on ne sait rien : la fiche reste en file, l'essai est compté, et le relais est prévenu
        // au bout de quelques-uns. Elle ne bloque pas les suivantes.
        resultat = 'erreur';
        if (courante) {
          await base.fiches.update(attendue.id, apresEchecInattendu(courante));
          echecs.push({ nom: courante.nomEnseigne || 'une fiche', etape: etapeEnCours(courante) });
        }
        await journaliser('envoi', 'envoi_echoue', erreur);
      }
    } finally {
      enVol.delete(attendue.id);
    }
  }

  // Le journal des erreurs, sans donnée personnelle. Il part à chaque essai, même après un échec : c'est lui qui dit à
  // NTanova pourquoi un envoi ne passe pas.
  for (const erreur of await base.erreurs.toArray()) {
    try {
      if (api.nom === 'laravel') {
        if (erreur.compteId !== compte) continue;
        const etat = await api.session.etat();
        if (etat !== 'pret') return etat;
      }
      await api.relais.signalerErreur(erreur, compte);
      await base.erreurs.delete(erreur.id);
    } catch {
      break;
    }
  }

  dernierBilan = { le: new Date().toISOString(), envoyees, echecs, refusees, horsLigne: false };
  if (resultat === 'pret') await garder('dernierEnvoi', new Date().toISOString());
  return resultat;
}

/**
 * v2 (13/11) : envoie les « Je n'ai pas pu » gardés sur le téléphone. Une mission déjà fermée ou plus à ce relais (la base
 * répond P0002) sort de la file, comme une mission bien reçue ; un refus d'un autre genre aussi, après avoir été écrit dans
 * le journal (il ne passerait jamais). Hors ligne, rien n'est perdu : la file attend.
 */
async function envoyerLesPasPu(api: Api, compte: string): Promise<ResultatEnvoi> {
  const file = (await lireMemoire('missionsPasPu')) ?? [];
  for (const m of file) {
    try {
      if (
        (await lireMemoire('profil'))?.id !== compte ||
        (await api.session.utilisateur())?.id !== compte
      )
        return 'reconnecter';
      await api.relais.missionPasPu(m.missionId, m.motif, m.note);
    } catch (erreur) {
      if (erreur instanceof ErreurSession) return 'reconnecter';
      if (erreur instanceof ErreurReseau) {
        if (horsLigne()) return 'hors_ligne';
        await journaliser('envoi', 'reseau_mission', erreur);
        continue;
      }
      if (!(erreur instanceof ErreurRejet && erreur.code === 'P0002'))
        await journaliser('envoi', 'mission_refusee', erreur);
    }
    const reste = ((await lireMemoire('missionsPasPu')) ?? []).filter(
      (x) => x.missionId !== m.missionId,
    );
    await garder('missionsPasPu', reste);
  }
  return 'pret';
}
