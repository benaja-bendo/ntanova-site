/**
 * Ce que la page d'une fiche calcule à partir de l'école : son aperçu de partage et ses liens. Pur. La construction et le
 * calcul à la publication (ticket 311) s'en servent, pour que les deux chemins écrivent la même page à partir des mêmes
 * données.
 * L'aperçu sert aussi au lien court, qui reprend celui de la page où il mène.
 */
import { lieuEnPhrase, lienEcole, type PageDivision } from './geo-divisions';
import { lienContact, lienContactSansFiche, porte } from './liens-demandes';
import { cheminImagePartage, donneesEcole, preuveDePartage } from './partage';
import type { EcolePubliee } from './ports';
import { lienWhatsApp } from './whatsapp';

export function apercuDeLaFiche(e: EcolePubliee, zone: PageDivision) {
  const lieu = lieuEnPhrase(e.quartier, zone.noms) || (zone.noms[0] ?? '');
  return {
    titre: `${e.nom}${e.etiquette ? ` (${e.etiquette})` : ''} · ${zone.division.nom} · NTanova`,
    description: `${e.nom}, à ${lieu} : niveaux, formations, type, repère et itinéraire. ${preuveDePartage(e).texte}.`,
    image: { chemin: cheminImagePartage(e), alt: `${e.nom} : ${preuveDePartage(e).texte}` },
  };
}

export function pageDeLaFiche(
  e: EcolePubliee,
  zone: PageDivision,
  o: {
    numeroWhatsApp: string | undefined;
    formulairesOuverts: boolean;
    site: URL;
    /**
     * Faux : la page préremplie de l'école (`/contact/fiche/<numéro>/`) n'est pas servie, ou rien ne prouve qu'elle dit encore vrai
     * (école absente de la construction, nom changé…). Les deux liens mènent alors à Contact tout court (ticket 316). Par défaut,
     * vrai : la construction écrit la page et ses ressources ensemble.
     */
    contactPrerempli?: boolean;
  },
) {
  const versContact = o.contactPrerempli === false ? lienContactSansFiche : lienContact;
  return {
    apercu: apercuDeLaFiche(e, zone),
    donnees: donneesEcole(e, new URL(lienEcole(e), o.site).href),
    // Lot 3C : le formulaire reçoit le numéro public de la fiche, jamais son nom.
    erreur:
      porte(
        o.formulairesOuverts,
        { vers: 'erreur', depuis: 'fiche', ecole: e.numero },
        lienWhatsApp(o.numeroWhatsApp, `Bonjour NTanova, une erreur sur la fiche de ${e.nom} : `),
      )?.href ?? null,
    // « Compléter cette fiche » / « Mettre à jour cette fiche » (02/12/2026) : mène à Contact avec le numéro public de la
    // fiche et le motif. La personne reconnaît son école sur Contact puis choisit son canal (formulaire, WhatsApp ou e-mail).
    confirmer: versContact({
      depuis: 'fiche',
      sujet: 'ecole',
      motif: e.etat === 'verifiee' ? 'maj' : 'completer',
      ecole: e.numero,
    }),
    // Lot 4 (16/11) : « Vous avez son prospectus ? ».
    prospectus: versContact({
      depuis: 'fiche',
      sujet: 'ecole',
      motif: 'prospectus',
      ecole: e.numero,
    }),
  };
}
