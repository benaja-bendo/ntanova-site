import { useState } from 'react';
import {
  erreurIdentiteEtablissement,
  versSqlIdentiteEtablissement,
  versSqlIdentiteSite,
  type EtatEditeurSite,
  type IdentiteEtablissement,
} from '../../modele/editeur-page';
import { libelleTypeEcole } from '../../modele/libelles';
import { listes } from '../../modele/listes';
import { IconeAlerte, IconeCadenas, IconeFait, IconeRetour } from '@/ui/shadcn/icones';
import { Bandeau, Champ } from '@/ui/v2/formulaire';
import { v2 } from '@/ui/v2/classes';
import { cn } from '@/lib/utils';

export interface BrouillonIdentiteEtab {
  valeur: IdentiteEtablissement;
}

export interface BrouillonIdentiteSite {
  etiquette: string | null;
}

export function RubriqueIdentite({
  etat,
  brouillonEtab,
  brouillonSite,
  surEnregistrerEtab,
  surEnregistrerSite,
  surEffacerEtab,
  surEffacerSite,
  surEnvoyerMaintenant,
  surRetour,
  bloqueeEtab,
  bloqueeSite,
}: {
  etat: EtatEditeurSite;
  brouillonEtab: IdentiteEtablissement | null;
  brouillonSite: { etiquette: string | null } | null;
  surEnregistrerEtab: (v: IdentiteEtablissement) => void;
  surEnregistrerSite: (etiquette: string | null) => void;
  surEffacerEtab: () => void;
  surEffacerSite: () => void;
  surEnvoyerMaintenant: () => void;
  surRetour: () => void;
  bloqueeEtab: string | null;
  bloqueeSite: string | null;
}) {
  const initialEtab = brouillonEtab ?? etat.identiteEtablissement;
  const [nom, setNom] = useState(initialEtab.nom);
  const [sigle, setSigle] = useState(initialEtab.sigle ?? '');
  const [typeEcole, setTypeEcole] = useState(initialEtab.typeEcole);
  const [fondeeEn, setFondeeEn] = useState(
    initialEtab.fondeeEn ? String(initialEtab.fondeeEn) : '',
  );
  const [siteWeb, setSiteWeb] = useState(initialEtab.siteWeb ?? '');
  const [facebookUrl, setFacebookUrl] = useState(initialEtab.facebookUrl ?? '');
  const [facebookPublic, setFacebookPublic] = useState(initialEtab.facebookPublic);
  const [etiquette, setEtiquette] = useState(
    brouillonSite !== null ? (brouillonSite.etiquette ?? '') : (etat.identiteSite.etiquette ?? ''),
  );
  const [erreurEtab, setErreurEtab] = useState<string | null>(null);
  const [erreurSite, setErreurSite] = useState<string | null>(null);
  const [sauveMsg, setSauveMsg] = useState<string | null>(null);

  const plusieursSites = etat.sites.length > 1;
  const valeurEtabCourante = (): IdentiteEtablissement => ({
    nom: nom.trim(),
    sigle: sigle.trim() || null,
    typeEcole,
    fondeeEn: fondeeEn.trim() ? Number(fondeeEn.trim()) : null,
    siteWeb: siteWeb.trim() || null,
    facebookUrl: facebookUrl.trim() || null,
    facebookPublic: Boolean(facebookUrl.trim()) && facebookPublic,
  });

  const etabModifie =
    JSON.stringify(versSqlIdentiteEtablissement(valeurEtabCourante())) !==
    JSON.stringify(versSqlIdentiteEtablissement(etat.identiteEtablissement));
  const etiquetteNormalisee = etiquette.trim() || null;
  const siteModifie =
    JSON.stringify(versSqlIdentiteSite({ etiquette: etiquetteNormalisee })) !==
    JSON.stringify(versSqlIdentiteSite(etat.identiteSite));

  const enregistrerBrouillon = (puisEnvoyer: boolean) => {
    setErreurEtab(null);
    setErreurSite(null);
    setSauveMsg(null);
    let ok = true;

    if (etat.peutProposerCommun && !bloqueeEtab) {
      if (etabModifie) {
        const v = valeurEtabCourante();
        const err = erreurIdentiteEtablissement(v, etat.identiteEtablissement);
        if (err) {
          setErreurEtab(err);
          ok = false;
        } else {
          surEnregistrerEtab(v);
        }
      } else if (brouillonEtab) {
        surEffacerEtab();
      }
    }

    if (!bloqueeSite) {
      if (siteModifie) {
        if (etiquetteNormalisee && etiquetteNormalisee.length > 80) {
          setErreurSite('Le nom du site tient en 80 caractères au plus.');
          ok = false;
        } else {
          surEnregistrerSite(etiquetteNormalisee);
        }
      } else if (brouillonSite !== null) {
        surEffacerSite();
      }
    }

    if (!ok) return;
    if (puisEnvoyer) {
      surEnvoyerMaintenant();
    } else {
      setSauveMsg(
        'Changements gardés dans votre brouillon. Vous pouvez continuer sur d’autres rubriques ou envoyer tout ensemble.',
      );
    }
  };

  return (
    <div className="flex flex-col gap-5" data-editeur-rubrique="identite">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <button type="button" onClick={surRetour} className={v2.boutonSecondaire}>
          <IconeRetour className="size-4" aria-hidden />
          Retour à Ma page
        </button>
        {plusieursSites && (
          <span className={v2.pastilleAttention}>
            Identité commune aux {etat.sites.length} sites
          </span>
        )}
      </div>

      <div>
        <h2 className="m-0 font-serif text-xl font-bold">Nom et identité</h2>
        <p className={v2.mention}>
          Renommer l’établissement garde le même numéro public, le lien court, le QR code et
          redirige automatiquement les anciennes adresses.
        </p>
      </div>

      {/* Bloc 1 : Identité de l'établissement (commune à tous les sites) */}
      <section className={v2.carte} aria-labelledby="titre-id-etab">
        <div className="flex flex-wrap items-center justify-between gap-2">
          <h3 id="titre-id-etab" className="m-0 font-serif text-lg font-bold">
            Établissement
          </h3>
          <span className={v2.pastilleNeutre}>
            {plusieursSites ? `Commun aux ${etat.sites.length} sites` : 'Établissement'}
          </span>
        </div>

        {plusieursSites && (
          <p className="m-0 text-sm text-muted-foreground">
            Un changement ici s’appliquera à :{' '}
            <strong>{etat.sites.map((s) => s.site).join(' · ')}</strong>.
          </p>
        )}

        {!etat.peutProposerCommun ? (
          <Bandeau ton="prive">
            <span className="inline-flex items-center gap-1.5 font-semibold">
              <IconeCadenas className="size-4" aria-hidden />
              Accès limité à ce site
            </span>
            <p className="m-0 mt-1 text-sm">
              Seul un compte habilité sur tout l’établissement peut modifier le nom, le sigle, le
              type ou le site web communs. Vous pouvez modifier le nom de ce site ci-dessous.
            </p>
          </Bandeau>
        ) : bloqueeEtab ? (
          <Bandeau ton="attente">{bloqueeEtab}</Bandeau>
        ) : (
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div className="sm:col-span-2">
              <Champ
                libelle="Nom officiel de l’établissement"
                aide="Tel qu’il doit paraître en haut de la fiche des familles."
              >
                {(a) => (
                  <input
                    {...a}
                    type="text"
                    maxLength={200}
                    className={v2.champ}
                    value={nom}
                    onChange={(e) => setNom(e.target.value)}
                    data-champ="identite-nom"
                  />
                )}
              </Champ>
            </div>

            <Champ libelle="Sigle" facultatif aide="Exemple : GSB, CSB (20 caractères max).">
              {(a) => (
                <input
                  {...a}
                  type="text"
                  maxLength={20}
                  className={v2.champ}
                  value={sigle}
                  onChange={(e) => setSigle(e.target.value)}
                  data-champ="identite-sigle"
                />
              )}
            </Champ>

            <Champ libelle="Type d’établissement">
              {(a) => (
                <select
                  {...a}
                  className={v2.champ}
                  value={typeEcole}
                  onChange={(e) =>
                    setTypeEcole(e.target.value as IdentiteEtablissement['typeEcole'])
                  }
                  data-champ="identite-type"
                >
                  {listes.type_ecole.map((t) => (
                    <option key={t} value={t}>
                      {libelleTypeEcole[t]}
                    </option>
                  ))}
                </select>
              )}
            </Champ>

            <Champ libelle="Année de fondation" facultatif aide="Exemple : 2004.">
              {(a) => (
                <input
                  {...a}
                  type="text"
                  inputMode="numeric"
                  maxLength={4}
                  className={v2.champ}
                  value={fondeeEn}
                  onChange={(e) => setFondeeEn(e.target.value.replace(/[^\d]/g, ''))}
                  data-champ="identite-fondee"
                />
              )}
            </Champ>

            <Champ
              libelle="Site web officiel"
              facultatif
              aide="Commence par https:// (laisser vide pour retirer)."
            >
              {(a) => (
                <input
                  {...a}
                  type="url"
                  inputMode="url"
                  className={v2.champ}
                  placeholder="https://mon-ecole.cg"
                  value={siteWeb}
                  onChange={(e) => setSiteWeb(e.target.value)}
                  data-champ="identite-site-web"
                />
              )}
            </Champ>

            <div className="sm:col-span-2">
              <Champ
                libelle="Page Facebook officielle"
                facultatif
                aide="Commence par https://facebook.com/. Elle ne s’affiche aux familles que si vous cochez la case ci-dessous."
              >
                {(a) => (
                  <input
                    {...a}
                    type="url"
                    inputMode="url"
                    className={v2.champ}
                    placeholder="https://facebook.com/mon-ecole"
                    value={facebookUrl}
                    onChange={(e) => setFacebookUrl(e.target.value)}
                    data-champ="identite-facebook"
                  />
                )}
              </Champ>
              {facebookUrl.trim() && (
                <label className="mt-2 flex min-h-11 cursor-pointer items-start gap-3 rounded-lg border border-border p-3 text-sm">
                  <input
                    type="checkbox"
                    className="mt-0.5 size-5 shrink-0"
                    checked={facebookPublic}
                    onChange={(e) => setFacebookPublic(e.target.checked)}
                    data-champ="identite-facebook-public"
                  />
                  <span>
                    Afficher ce lien Facebook officiel sur la fiche publique de l’établissement.
                  </span>
                </label>
              )}
            </div>
          </div>
        )}

        {erreurEtab && (
          <Bandeau ton="erreur">
            <IconeAlerte className="mr-1 inline size-4" aria-hidden />
            {erreurEtab}
          </Bandeau>
        )}
      </section>

      {/* Bloc 2 : Nom de ce site (propre à ce site seul) */}
      <section className={v2.carte} aria-labelledby="titre-id-site">
        <div className="flex flex-wrap items-center justify-between gap-2">
          <h3 id="titre-id-site" className="m-0 font-serif text-lg font-bold">
            Nom de ce site
          </h3>
          <span className={v2.pastilleNeutre}>Ce site uniquement</span>
        </div>

        {bloqueeSite ? (
          <Bandeau ton="attente">{bloqueeSite}</Bandeau>
        ) : (
          <Champ
            libelle="Nom du site, de l’annexe ou du campus"
            facultatif
            aide="Exemple : Site Plateau, Annexe Moungali, Campus Centre. Laissez vide pour retirer le nom de site."
          >
            {(a) => (
              <input
                {...a}
                type="text"
                maxLength={80}
                className={v2.champ}
                value={etiquette}
                onChange={(e) => setEtiquette(e.target.value)}
                data-champ="identite-site-label"
              />
            )}
          </Champ>
        )}
        {erreurSite && (
          <Bandeau ton="erreur">
            <IconeAlerte className="mr-1 inline size-4" aria-hidden />
            {erreurSite}
          </Bandeau>
        )}
      </section>

      {sauveMsg && (
        <Bandeau ton="envoye">
          <IconeFait className="mr-1 inline size-4" aria-hidden />
          {sauveMsg}
        </Bandeau>
      )}

      <div className="flex flex-wrap items-center justify-end gap-3">
        <button
          type="button"
          className={cn(v2.boutonSecondaire, 'min-h-11')}
          disabled={!etabModifie && !siteModifie && !brouillonEtab && !brouillonSite}
          onClick={() => enregistrerBrouillon(false)}
          data-action="garder-brouillon-identite"
        >
          Garder dans mes changements
        </button>
        <button
          type="button"
          className={cn(v2.bouton, 'min-h-11')}
          disabled={!etabModifie && !siteModifie && !brouillonEtab && !brouillonSite}
          onClick={() => enregistrerBrouillon(true)}
          data-action="verifier-envoyer-identite"
        >
          Prévisualiser et envoyer
        </button>
      </div>
    </div>
  );
}
