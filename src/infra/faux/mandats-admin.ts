/**
 * Les gestes de l'administration sur les mandats, au faux serveur (lot 1 SaaS, ticket 254). Mêmes refus que la base :
 * une invitation ouverte par adresse, périmètre et rôle ; « tient la page » sur un site ; un motif pour tout retrait.
 * L'état est celui de l'espace école (`ntanova-faux-ecole`) : une invitation créée ici s'accepte sur `/mon-ecole/`.
 */
import {
  erreursInvitation,
  type InvitationAdmin,
  type MandatAdmin,
  type PortMandatsAdmin,
} from '../../modele/espace-ecole';
import { ErreurDecision, ErreurIntrouvable, ErreurReseau } from '../../modele/ports';
import { eprouverLeGeste } from './epreuves';
import {
  ecrireEtatEcole,
  lireEtatEcole,
  noter,
  reprendreSiResponsable,
  type SiteFaux,
} from './espace-ecole';

async function reseau(): Promise<void> {
  const latence = Number(localStorage.getItem('ntanova-faux-latence') ?? 50);
  await new Promise((fin) => setTimeout(fin, latence));
  if (!navigator.onLine) throw new ErreurReseau('hors ligne');
}

const motifValide = (motif: string) => {
  const m = motif.trim();
  if (m.length < 3 || m.length > 500)
    throw new ErreurDecision('Dire pourquoi (3 à 500 caractères).');
  return m;
};

function jetonAuHasard(): string {
  const octets = new Uint8Array(32);
  crypto.getRandomValues(octets);
  return [...octets].map((o) => o.toString(16).padStart(2, '0')).join('');
}

/** `sitesDe` : les sites actifs de l'établissement au faux serveur principal (les noms d'aujourd'hui). */
export function creerMandatsAdminFaux(
  sitesDe: (etablissementId: string) => SiteFaux[],
): PortMandatsAdmin {
  /** Les sites connus de l'espace école, rafraîchis depuis le faux serveur principal. */
  const connaitre = (etablissementId: string) =>
    ecrireEtatEcole((e) => {
      for (const s of sitesDe(etablissementId)) {
        const i = e.sites.findIndex((x) => x.id === s.id);
        if (i >= 0) e.sites[i] = s;
        else e.sites.push(s);
      }
    });

  return {
    async invitationsDeLEtablissement(etablissementId) {
      await reseau();
      return lireEtatEcole()
        .invitations.filter((i) => i.etablissementId === etablissementId)
        .sort((a, b) => b.creeeLe.localeCompare(a.creeeLe))
        .map((i): InvitationAdmin => ({
          id: i.id,
          email: i.email,
          siteId: i.siteId,
          site: i.site,
          role: i.role,
          statut: i.statut,
          echue: i.statut === 'en_attente' && new Date(i.expireLe) <= new Date(),
          creeeLe: i.creeeLe,
          expireLe: i.expireLe,
          canal: i.canal,
          verifieeLe: i.verifieeLe,
          fonction: i.fonction,
          accepteeLe: i.accepteeLe,
          mandatId: i.mandatId,
          fermeeLe: i.fermeeLe,
          motifFermeture: i.motif,
          courrier: i.courrier ?? null,
          delegationContact: i.delegationContact === true,
        }));
    },

    async mandatsDeLEtablissement(etablissementId) {
      await reseau();
      return lireEtatEcole()
        .mandats.filter((m) => m.etablissementId === etablissementId)
        .map((m): MandatAdmin => ({
          id: m.id,
          compteId: m.compteId,
          nom: null,
          email: m.email,
          siteId: m.siteId,
          site: m.site,
          role: m.role,
          statut: m.statut,
          accordeLe: m.accordeLe,
          delegationContact: m.delegationContact === true,
          delegationFrais: m.delegationFrais === true,
        }));
    },

    async historiqueDesMandats(etablissementId) {
      await reseau();
      return lireEtatEcole()
        .journal.filter((j) => j.etablissementId === etablissementId)
        .map((j) => ({
          le: j.le,
          action: j.action,
          compte: j.compte,
          etablissement: j.etablissement,
          site: j.site,
          role: j.role,
          motif: j.motif,
        }));
    },

    async inviterUnePersonne(s, origine) {
      await reseau();
      const erreurs = erreursInvitation(s, new Date().toISOString().slice(0, 10));
      const premiere = Object.values(erreurs)[0];
      if (premiere) throw new ErreurDecision(premiere);
      connaitre(s.etablissementId);
      const jeton = jetonAuHasard();
      const id = `i-${crypto.randomUUID()}`;
      const expireLe = new Date(Date.now() + Number(s.jours) * 86_400_000).toISOString();
      ecrireEtatEcole((e) => {
        const etablissement = e.sites.find((x) => x.etablissementId === s.etablissementId);
        if (!etablissement) throw new ErreurIntrouvable('Établissement introuvable.');
        const site = s.portee === 'site' ? e.sites.find((x) => x.id === s.siteId) : null;
        if (
          s.portee === 'site' &&
          (!site || site.etablissementId !== s.etablissementId || !site.actif)
        )
          throw new ErreurIntrouvable('Site introuvable dans cet établissement.');
        const email = s.email.trim().toLowerCase();
        const siteId = site?.id ?? null;
        // Une invitation échue de la même personne, au même périmètre et au même rôle, expire.
        for (const i of e.invitations)
          if (
            i.statut === 'en_attente' &&
            new Date(i.expireLe) <= new Date() &&
            i.email === email &&
            i.etablissementId === s.etablissementId &&
            i.siteId === siteId &&
            i.role === s.role
          ) {
            Object.assign(i, {
              statut: 'expiree',
              fermeeLe: new Date().toISOString(),
              motif: 'échue',
            });
            noter(e, 'invitation_expiree', i);
          }
        if (
          e.invitations.some(
            (i) =>
              i.statut === 'en_attente' &&
              i.email === email &&
              i.etablissementId === s.etablissementId &&
              i.siteId === siteId &&
              i.role === s.role,
          )
        )
          throw new ErreurDecision(
            'Une invitation est déjà ouverte pour cette adresse, ce périmètre et ce rôle : l’annuler d’abord.',
          );
        const nouvelle = {
          id,
          jeton,
          email,
          etablissementId: s.etablissementId,
          etablissement: etablissement.etablissement,
          siteId,
          site: site?.site ?? null,
          role: s.role as 'responsable' | 'tient_la_page',
          delegationContact: s.role === 'tient_la_page' && s.delegationContact === true,
          statut: 'en_attente' as const,
          creeeLe: new Date().toISOString(),
          expireLe,
          canal: s.canal as 'appel',
          verifieeLe: `${s.verifieeLe}T11:00:00.000Z`,
          fonction: s.fonction.trim(),
          accepteePar: null,
          accepteeLe: null,
          mandatId: null,
          fermeeLe: null,
          motif: null,
          // Le faux serveur n'envoie rien : le courrier reste « pris en charge » (un parcours peut écrire son issue).
          courrier: {
            etat: 'a_envoyer' as const,
            demandeLe: new Date().toISOString(),
            partiLe: null,
            erreur: null,
            essais: 0,
            origine: origine ?? location.origin,
          },
        };
        e.invitations.push(nouvelle);
        noter(e, 'invitation_creee', nouvelle);
      });
      return { invitationId: id, jeton, expireLe };
    },

    async relancerCourrier(invitationId, origine) {
      await reseau();
      ecrireEtatEcole((e) => {
        const i = e.invitations.find((x) => x.id === invitationId);
        if (!i) throw new ErreurIntrouvable('Invitation introuvable.');
        if (i.statut !== 'en_attente')
          throw new ErreurDecision('Cette invitation n’est plus en attente : rien à renvoyer.');
        if (new Date(i.expireLe) <= new Date())
          throw new ErreurDecision('Cette invitation a expiré : en créer une nouvelle.');
        if (i.courrier?.etat === 'a_envoyer' || i.courrier?.etat === 'en_cours')
          throw new ErreurDecision('Ce courrier attend déjà son envoi.');
        i.courrier = {
          etat: 'a_envoyer',
          demandeLe: new Date().toISOString(),
          partiLe: null,
          erreur: null,
          essais: 0,
          origine: origine ?? i.courrier?.origine ?? location.origin,
        };
      });
    },

    async annulerInvitation(invitationId, motif) {
      await reseau();
      const m = motifValide(motif);
      ecrireEtatEcole((e) => {
        const i = e.invitations.find((x) => x.id === invitationId);
        if (!i) throw new ErreurIntrouvable('Invitation introuvable.');
        if (i.statut !== 'en_attente')
          throw new ErreurDecision('Cette invitation n’est plus en attente.');
        Object.assign(i, { statut: 'annulee', fermeeLe: new Date().toISOString(), motif: m });
        noter(e, 'invitation_annulee', i, m);
      });
    },

    async changerMandat(mandatId, geste, motif) {
      await reseau();
      const raison = motifValide(motif);
      ecrireEtatEcole((e) => {
        const mandat = e.mandats.find((x) => x.id === mandatId);
        if (!mandat) throw new ErreurIntrouvable('Mandat introuvable.');
        const permis =
          (geste === 'suspendre' && mandat.statut === 'actif') ||
          (geste === 'retablir' && mandat.statut === 'suspendu') ||
          (geste === 'retirer' && mandat.statut !== 'retire');
        if (!permis) throw new ErreurDecision('Ce mandat n’est pas dans un état qui le permet.');
        mandat.statut =
          geste === 'suspendre' ? 'suspendu' : geste === 'retablir' ? 'actif' : 'retire';
        noter(
          e,
          geste === 'suspendre'
            ? 'mandat_suspendu'
            : geste === 'retablir'
              ? 'mandat_retabli'
              : 'mandat_retire',
          mandat,
          raison,
        );
        reprendreSiResponsable(e, mandat);
      });
    },

    async changerDelegationContact(mandatId, autorise, motif) {
      await reseau();
      const raison = motifValide(motif);
      ecrireEtatEcole((e) => {
        const mandat = e.mandats.find((x) => x.id === mandatId);
        if (!mandat) throw new ErreurIntrouvable('Mandat introuvable.');
        if (mandat.statut === 'retire')
          throw new ErreurDecision(
            'Ce mandat est retiré : crée une nouvelle invitation si besoin.',
          );
        if (mandat.role !== 'tient_la_page')
          throw new ErreurDecision(
            'Un responsable est déjà autorisé sur le numéro public : la délégation ne concerne que le rôle « Tient la page ».',
          );
        if (Boolean(mandat.delegationContact) === autorise) return;
        mandat.delegationContact = autorise;
        noter(
          e,
          autorise ? 'delegation_contact_accordee' : 'delegation_contact_retiree',
          mandat,
          raison,
        );
      });
    },

    async changerDelegationFrais(mandatId, autorise, motif) {
      await reseau();
      const raison = motifValide(motif);
      ecrireEtatEcole((e) => {
        const mandat = e.mandats.find((x) => x.id === mandatId);
        if (!mandat) throw new ErreurIntrouvable('Mandat introuvable.');
        if (mandat.statut === 'retire')
          throw new ErreurDecision(
            'Ce mandat est retiré : crée une nouvelle invitation si besoin.',
          );
        if (mandat.role !== 'tient_la_page')
          throw new ErreurDecision(
            'Un responsable est déjà autorisé sur les frais : la délégation P10 ne concerne que le rôle « Tient la page ».',
          );
        if (Boolean(mandat.delegationFrais) === autorise) return;
        mandat.delegationFrais = autorise;
        noter(
          e,
          autorise ? 'delegation_frais_accordee' : 'delegation_frais_retiree',
          mandat,
          raison,
        );
      });
    },

    async ecolesAReprendre(etablissementId) {
      await reseau();
      await eprouverLeGeste('ecolesAReprendre');
      const e = lireEtatEcole();
      return (e.reprises ?? [])
        .filter((r) => !r.close && (!etablissementId || r.etablissementId === etablissementId))
        .map((r) => ({
          etablissementId: r.etablissementId,
          etablissement: r.etablissement,
          siteId:
            e.sites.find((x) => x.etablissementId === r.etablissementId && x.actif)?.id ?? null,
          signaleeLe: r.signaleeLe,
          partiPar: r.partiPar,
        }));
    },

    async noterReprise(etablissementId, note) {
      await reseau();
      const texte = note.trim();
      if (texte.length < 3 || texte.length > 500)
        throw new ErreurDecision('Dire comment l’école a été reprise (3 à 500 caractères).');
      ecrireEtatEcole((e) => {
        const r = (e.reprises ?? []).find((x) => x.etablissementId === etablissementId && !x.close);
        if (!r) return;
        r.close = true;
        noter(
          e,
          'ecole_reprise',
          { etablissementId, etablissement: r.etablissement, site: null, role: 'responsable' },
          texte,
        );
      });
    },
  };
}
