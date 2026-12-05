/**
 * « Mon profil » dans Mon école (03/12) : la page de la personne à l'intérieur de l'espace école, sans la renvoyer vers
 * « Mon compte » de NTanova.
 * - L'identité (nom affiché, adresse de connexion) reste celle du compte NTanova : une seule identité, une seule
 *   adresse, aucune donnée en double. Le nom se modifie ici, avec les mêmes garde-fous que « Mon compte ».
 * - Le rôle dans l'école ouverte est lu dans les mandats (par identifiant d'établissement) : un rôle par site ou pour
 *   tout l'établissement, et la pastille « Suspendu par NTanova ».
 * - Un seul lien discret vers les réglages généraux du compte NTanova (relais, invitations d'autres écoles).
 * Rien de neuf côté base : un profil par école (nom ou photo propres à l'école) est une recommandation, pas un choix pris.
 */
import { useCallback, useEffect, useRef, useState } from 'react';
import {
  libelleRoleEcole,
  siteEnMots,
  type MandatEcole,
  type PortEspaceEcole,
  type ResumeCompte,
} from '../../modele/espace-ecole';
import type { Utilisateur } from '../../modele/ports';
import { v2 } from '@/ui/v2/classes';
import { cn } from '@/lib/utils';
import {
  EditeurNom,
  FeuilleNom,
  ResumeProfil,
  Rond,
  useEnvoiNom,
  useLarge,
  type ControleNom,
} from './Profil';

/** Dit avant toute modification que le nom n'est pas propre à l'école. */
const AIDE_NOM = 'Ce nom s’applique aussi à votre compte NTanova.';

/**
 * Le profil tenu au-dessus de l'écran du site (`App`) : changer de site remonte cet écran (`key`), mais le nom lu, la
 * saisie en cours et l'envoi en vol restent. Lu une fois par compte ; une lecture partie avant un enregistrement est
 * ignorée à son retour, pour qu'un ancien nom ne revienne jamais.
 */
export interface ProfilPartage {
  resume: ResumeCompte | null;
  lecture: 'attente' | 'ok' | 'erreur';
  edition: boolean;
  enregistre: boolean;
  controle: ControleNom;
  lire: () => Promise<void>;
  ouvrir: () => void;
}

export function useProfilPartage(
  port: PortEspaceEcole | null,
  compteId: string | null,
): ProfilPartage {
  const [resume, setResume] = useState<ResumeCompte | null>(null);
  const [lecture, setLecture] = useState<'attente' | 'ok' | 'erreur'>('attente');
  const [edition, setEdition] = useState(false);
  const [enregistre, setEnregistre] = useState(false);
  const [texte, setTexte] = useState('');
  const [focusChamp, setFocusChamp] = useState(false);
  const generation = useRef(0);

  const lire = useCallback(async () => {
    if (!port) return;
    const g = ++generation.current;
    setLecture('attente');
    try {
      const r = await port.monCompte();
      if (g !== generation.current) return;
      setResume(r);
      setLecture('ok');
    } catch {
      if (g !== generation.current) return;
      setLecture('erreur');
    }
  }, [port]);

  // Un autre compte (ou la déconnexion) repart de zéro.
  useEffect(() => {
    generation.current += 1;
    /* eslint-disable react-hooks/set-state-in-effect -- remise à zéro par compte, puis lecture */
    setResume(null);
    setLecture('attente');
    setEdition(false);
    setEnregistre(false);
    setTexte('');
    /* eslint-enable react-hooks/set-state-in-effect */
    if (compteId) void lire();
  }, [compteId, lire]);

  // Le champ prend le focus à son ouverture seulement, pas quand il revient après un changement de site.
  useEffect(() => {
    if (!edition || !focusChamp) return;
    const t = requestAnimationFrame(() => setFocusChamp(false));
    return () => cancelAnimationFrame(t);
  }, [edition, focusChamp]);

  const nom = resume?.nom ?? '';
  const envoi = useEnvoiNom({
    port,
    nom,
    texte,
    setTexte,
    surEnregistre: (ecrit) => {
      generation.current += 1; // une lecture encore en vol ne ramènera pas l'ancien nom
      setResume((r) => (r ? { ...r, nom: ecrit } : r));
      setLecture('ok');
      setEdition(false);
      setEnregistre(true);
    },
    fermer: () => setEdition(false),
    compteId,
  });

  return {
    resume,
    lecture,
    edition,
    enregistre,
    controle: { ...envoi, focusAuMontage: focusChamp },
    lire,
    ouvrir: () => {
      setTexte(nom);
      setEnregistre(false);
      setFocusChamp(true);
      setEdition(true);
    },
  };
}

export function ProfilEcole({
  port,
  compte,
  etablissementId,
  etablissement,
  mandats,
  deconnecter,
  profil,
}: {
  port: PortEspaceEcole;
  compte: Utilisateur;
  etablissementId: string;
  etablissement: string;
  mandats: readonly MandatEcole[];
  deconnecter: () => void;
  profil: ProfilPartage;
}) {
  const { resume, lecture, edition, enregistre, controle } = profil;
  const large = useLarge();
  const boutonModifier = useRef<HTMLButtonElement>(null);

  // Le champ se ferme (enregistré, annulé, Échap) : sur ordinateur, le focus revient au bouton.
  const avant = useRef(edition);
  useEffect(() => {
    if (avant.current && !edition && large)
      requestAnimationFrame(() => boutonModifier.current?.focus());
    avant.current = edition;
  }, [edition, large]);

  const nom = resume?.nom ?? '';
  const ceciEcole = mandats.filter((m) => m.etablissementId === etablissementId);
  return (
    <div className="flex flex-col gap-4" data-profil-ecole>
      <div className="flex items-center gap-4">
        <Rond nom={nom} email={compte.email} />
        <div className="flex min-w-0 flex-col gap-0.5">
          <b className="text-xl [overflow-wrap:anywhere]" data-nom-affiche>
            {nom || compte.email || 'Compte connecté'}
          </b>
          {nom && (
            <span className="text-sm text-muted-foreground [overflow-wrap:anywhere]">
              {compte.email ?? 'sans adresse'}
            </span>
          )}
        </div>
      </div>

      {lecture === 'erreur' && (
        <div className={cn(v2.bandeAttention, 'flex-col items-start gap-1')} role="status">
          <p>Votre profil n’a pas pu être lu.</p>
          <button type="button" className={v2.lien} onClick={() => void profil.lire()}>
            Réessayer
          </button>
        </div>
      )}
      {enregistre && (
        <p className={v2.bandeSucces} role="status">
          Nom enregistré.
        </p>
      )}

      <ResumeProfil
        lu={lecture === 'ok'}
        nom={nom}
        email={compte.email}
        creeLe={resume?.creeLe ?? null}
        surModifier={profil.ouvrir}
        editeur={
          large && edition ? (
            <EditeurNom
              port={port}
              nom={nom}
              surEnregistre={() => undefined}
              fermer={controle.fermer}
              aideCompte={AIDE_NOM}
              controle={controle}
            />
          ) : null
        }
        boutonModifier={boutonModifier}
        aideNom={AIDE_NOM}
        titre="Mon nom et mon adresse"
      />

      <section className={v2.carte} aria-labelledby="profil-ecole-roles">
        <h2 id="profil-ecole-roles" className={v2.titreSection}>
          Dans {etablissement}
        </h2>
        <ul className="m-0 flex list-none flex-col gap-2 p-0" data-roles-ecole>
          {ceciEcole.map((m) => (
            <li key={m.id} className="flex flex-wrap items-center gap-2">
              <span className="[overflow-wrap:anywhere]">
                {m.siteId ? siteEnMots(m.site) : 'Tout l’établissement'}
              </span>
              <span className={v2.pastilleNeutre}>{libelleRoleEcole[m.role]}</span>
              {m.statut === 'suspendu' && (
                <span className={v2.pastilleAttention}>Suspendu par NTanova</span>
              )}
            </li>
          ))}
        </ul>
      </section>

      <div className="flex flex-wrap items-center gap-x-4 gap-y-1">
        <button type="button" className={v2.boutonSecondairePetit} onClick={deconnecter}>
          Se déconnecter<span className="sr-only"> de Mon compte et de Mon école</span>
        </button>
        <a className={cn(v2.lien, 'min-h-11 py-2 text-sm')} href="/mon-compte/">
          Réglages du compte NTanova
        </a>
      </div>

      {!large && (
        <FeuilleNom
          ouverte={edition}
          fermer={controle.fermer}
          retour={boutonModifier}
          port={port}
          nom={nom}
          surEnregistre={() => undefined}
          aideCompte={AIDE_NOM}
          controle={controle}
        />
      )}
    </div>
  );
}
