/**
 * Ce que le relais peut faire d'une fiche qui est encore dans son téléphone : la réessayer, la modifier, la retirer.
 * Chaque geste relit la fiche au moment d'agir (elle a pu partir entre-temps) et refuse si son envoi est en route.
 */
import { peutEtreModifiee, pourModifier, pourReessayer } from '@/domain/envoi';
import {
  nouvelleContreVisite,
  nouvelleCorrection,
  nouvelleFiche,
  nouvelleVisiteLibre,
  type ContactSaisi,
} from '@/domain/fiche';
import type { EcoleAVoir } from '@/domain/pres-de-vous';
import type { EcoleACompleter, ReleveRecu } from '@/domain/types';
import { appartientAuCompte, duBrouillon } from '@/domain/compte';
import { base, compteConnecte, lireMemoire } from '@/db/base-locale';
import { aller } from '@/lib/navigation';
import { estEnVol } from '@/services/file-envoi';

/** `ok` : fait. Sinon la raison : l'envoi est en route, NTanova a déjà le relevé, ou une autre fiche est en cours. */
export type IssueDeLAction = 'ok' | 'en_cours' | 'partie' | 'brouillon_existant';

/** Remet une fiche refusée dans la file, telle quelle. */
export async function reessayer(id: string): Promise<IssueDeLAction> {
  return base.transaction('rw', base.fiches, base.memoire, async (): Promise<IssueDeLAction> => {
    const fiche = await base.fiches.get(id);
    if (!fiche || !appartientAuCompte(fiche, await compteConnecte())) return 'partie';
    if (fiche.etat !== 'refusee') return 'partie';
    await base.fiches.update(id, pourReessayer());
    return 'ok';
  });
}

/**
 * Rouvre une fiche pour la modifier : elle redevient le brouillon, avec ses trois étapes et ses photos. Elle
 * repartira quand le relais l'aura de nouveau rangée (« Enregistrer la fiche »). Seulement tant que NTanova n'a pas
 * reçu son relevé, et sans autre fiche en cours (le téléphone n'en garde qu'une à la fois).
 */
export async function modifierLaFiche(id: string): Promise<IssueDeLAction> {
  const autre = await brouillonDuCompte();
  if (autre && autre.id !== id) return 'brouillon_existant';
  const issue = await base.transaction(
    'rw',
    base.fiches,
    base.memoire,
    async (): Promise<IssueDeLAction> => {
      const fiche = await base.fiches.get(id);
      if (!fiche || !appartientAuCompte(fiche, await compteConnecte())) return 'partie';
      if (!peutEtreModifiee(fiche)) return 'partie';
      if (estEnVol(id)) return 'en_cours';
      await base.fiches.update(id, pourModifier());
      return 'ok';
    },
  );
  if (issue !== 'ok') return issue;
  aller('ajouter/1');
  return 'ok';
}

/**
 * Efface une fiche du téléphone : une fiche refusée, ou une fiche enregistrée que NTanova n'a pas encore reçue.
 * Si NTanova a déjà le relevé, seule la copie du téléphone (photos et contact qui attendaient) disparaît.
 */
export async function retirerDuTelephone(id: string): Promise<IssueDeLAction> {
  return base.transaction('rw', base.fiches, base.memoire, async (): Promise<IssueDeLAction> => {
    const fiche = await base.fiches.get(id);
    if (!fiche || !appartientAuCompte(fiche, await compteConnecte())) return 'partie';
    if (estEnVol(id)) return 'en_cours';
    // Une fiche en file dont le relevé est parti est en cours d'envoi : on la laisse finir.
    if (fiche.etat === 'a_envoyer' && fiche.envoyes.releve) return 'partie';
    if (fiche.etat !== 'a_envoyer' && fiche.etat !== 'refusee') return 'partie';
    await base.fiches.delete(id);
    return 'ok';
  });
}

/**
 * La fiche en cours de saisie de ce compte, s'il y en a une (le téléphone en garde une par compte). On la retrouve
 * d'après la fiche elle-même (« brouillon », et son compte) : jamais celle d'un autre relais.
 */
export async function brouillonDuCompte() {
  const compte = await compteConnecte();
  return duBrouillon(await base.fiches.where('etat').equals('brouillon').toArray(), compte);
}

/**
 * Ajoute le contact de la direction à une fiche que NTanova a déjà reçue, après « À repasser » : le relais a revu la
 * direction. Le contact part par la file d'envoi comme celui d'une fiche neuve (hors ligne aussi), sur la fiche
 * existante : rien d'autre n'est renvoyé. Si la copie du téléphone n'y est plus, une fiche vide en tient la place.
 */
export async function ajouterLeContact(recu: ReleveRecu, contact: ContactSaisi): Promise<void> {
  const compte = await compteConnecte();
  await base.transaction('rw', base.fiches, base.memoire, async () => {
    const locale =
      (await base.fiches.get(recu.id)) ??
      ({
        ...nouvelleFiche(recu.id, new Date().toISOString(), null),
        compteId: compte,
        nomEnseigne: recu.nomEnseigne,
        envoyes: { releve: true, photo: true, contact: true },
        etat: 'envoyee',
      } as const);
    if (!appartientAuCompte(locale, compte) || (await compteConnecte()) !== compte) return;
    await base.fiches.put({
      ...locale,
      direction: 'vue',
      contact,
      etat: 'a_envoyer',
      // Le relevé et les photos sont chez NTanova : seul le contact reste à envoyer.
      envoyes: { ...locale.envoyes, releve: true, contact: false },
      rejet: null,
      essais: 0,
    });
  });
}

/**
 * Depuis « Mon secteur » : on complète une école que NTanova connaît. Le téléphone ne garde qu'une fiche en cours : si
 * une autre l'est déjà, on ne l'écrase pas.
 */
export async function commencerContreVisite(
  ecole: EcoleACompleter,
): Promise<'ok' | 'brouillon_existant'> {
  if (await brouillonDuCompte()) return 'brouillon_existant';
  const profil = await lireMemoire('profil');
  const fiche = {
    ...nouvelleContreVisite(
      crypto.randomUUID(),
      new Date().toISOString(),
      profil?.lotId ?? null,
      ecole,
    ),
    compteId: profil?.id ?? null,
  };
  await base.fiches.put(fiche);
  aller('ajouter/1');
  return 'ok';
}

/** Depuis « Près de vous » : la fiche s'ouvre sur l'école déjà reconnue. Rien ne lui est réservé. */
export async function commencerVisiteLibre(
  ecole: EcoleAVoir,
): Promise<'ok' | 'brouillon_existant'> {
  if (await brouillonDuCompte()) return 'brouillon_existant';
  await base.fiches.put({
    ...nouvelleVisiteLibre(crypto.randomUUID(), new Date().toISOString(), ecole),
    compteId: await compteConnecte(),
  });
  aller('ajouter/1');
  return 'ok';
}

/**
 * Depuis « Mes fiches » : une correction, qui part comme une nouvelle fiche liée à l'ancienne, avec tout ce que le
 * relais avait saisi. Comme ci-dessus, jamais en écrasant une fiche en cours.
 */
export async function commencerCorrection(
  recu: ReleveRecu,
  autres: readonly ReleveRecu[] = [],
): Promise<'ok' | 'brouillon_existant'> {
  if (await brouillonDuCompte()) return 'brouillon_existant';
  const profil = await lireMemoire('profil');
  const fiche = {
    ...nouvelleCorrection(
      crypto.randomUUID(),
      new Date().toISOString(),
      profil?.lotId ?? null,
      recu,
      autres,
    ),
    compteId: profil?.id ?? null,
  };
  await base.fiches.put(fiche);
  aller('ajouter/1');
  return 'ok';
}
