/**
 * « Utilisateurs » (lot C des retours du 03/12/2026) : retrouver une personne par son nom ou son adresse, puis lire sur
 * une seule fiche son compte, sa candidature relais et ses accès aux écoles. `#utilisateurs` : la liste ;
 * `#utilisateurs/<compte>` : la fiche. L'adresse ne porte que l'identifiant du compte : la recherche, le filtre et la page
 * restent dans la mémoire de l'onglet (jamais dans l'adresse, un stockage ou un journal), le temps d'aller à une fiche
 * et d'en revenir.
 *
 * La base décide (`admin_accounts`, `admin_account`) : l'administration ET une session en `aal2`, même quand elle n'exige
 * pas encore `aal2` ailleurs. Sans second facteur, l'écran le dit et mène à la vérification.
 *
 * Les gestes restent ceux d'avant, chacun à son périmètre : activer, suspendre ou réactiver le relais (`activer_relais`,
 * comme « Relais ») ; suspendre, rétablir ou retirer un accès d'école (`change_school_membership`, comme « Accès de
 * l'école »). Inviter ou annuler une invitation se fait depuis l'école, que la fiche ouvre. La qualité d'administrateur se
 * lit seulement.
 */
import { useCallback, useEffect, useRef, useState } from 'react';
import { cn } from '@/lib/utils';
import { v2 } from '@/ui/v2/classes';
import { Bouton } from '@/ui/v2/admin';
import { Bandeau } from '@/ui/v2/formulaire';
import {
  ErreurIntrouvable,
  ErreurSecondFacteur,
  type PortAdministration,
} from '../../modele/ports';
import {
  FILTRES_UTILISATEURS,
  TAILLE_PAGE_UTILISATEURS,
  gesteAttendu,
  libelleFiltre,
  messageDuGeste,
  nomAffiche,
  pageApresReponse,
  origineDuRelais,
  pastillesAcces,
  type FicheUtilisateur,
  type FiltreUtilisateurs,
  type MandatDeLUtilisateur,
  type PageUtilisateurs,
  type PastilleAcces,
} from '../../modele/utilisateurs';
import { libelleRoleEcole } from '../../modele/espace-ecole';
import { dateLongue } from '../../modele/pointe-noire';
import { TitreEcran } from './Cadre';
import { GesteAvecMotif, type Geste } from './AccesEcole';

// La recherche en cours, pour l'onglet seulement : elle survit au passage par une fiche, pas au rechargement.
const memoire: {
  texte: string;
  filtre: FiltreUtilisateurs | null;
  page: number;
  derniere: string | null;
} = { texte: '', filtre: null, page: 0, derniere: null };

const classePastille: Record<PastilleAcces['ton'], string> = {
  succes: v2.pastilleSucces,
  attention: v2.pastilleAttention,
  danger: v2.pastilleDanger,
  neutre: v2.pastilleNeutre,
};

function Pastilles({ p }: { p: PastilleAcces[] }) {
  return (
    <span className="flex flex-wrap gap-1.5">
      {p.map((x) => (
        <span key={x.texte} className={classePastille[x.ton]}>
          {x.texte}
        </span>
      ))}
    </span>
  );
}

function SecondFacteurExige({ verifier }: { verifier: () => void }) {
  return (
    <Bandeau ton="attente" icone="cadenas">
      <p>
        Les comptes des personnes se lisent avec la double vérification. Ta session n’a pas encore
        de second facteur vérifié : rien n’a été chargé.
      </p>
      <p>
        <button type="button" className={cn(v2.lien, 'min-h-0')} onClick={verifier}>
          Saisir le code de mon application
        </button>
      </p>
    </Bandeau>
  );
}

const regles = (
  <>
    <p>
      Une ligne par compte NTanova, même sans aucun accès. Une personne relais et responsable de
      deux écoles n’a qu’une ligne : ses accès se lisent sur sa fiche. Les filtres se recoupent.
    </p>
    <p>
      « Origine à vérifier » : un relais inscrit à sa première connexion, avant que la candidature
      soit exigée (2 décembre 2026, 23 h 38 à Brazzaville). Sa date d’inscription ne dit pas qu’il a
      demandé le rôle : vérifie avec la personne avant de l’activer.
    </p>
    <p>
      La recherche porte sur le nom et l’adresse de connexion ; elle n’est gardée que dans cet
      onglet. Ces données demandent la double vérification.
    </p>
  </>
);

export function Utilisateurs({
  admin,
  candidatures = false,
  compteId,
  surRelais,
  verifierSecondFacteur,
}: {
  admin: PortAdministration;
  /** Après un geste sur le relais de la fiche : le compteur « Candidatures » se relit. */
  surRelais?: () => void;
  /** `#candidatures` : la liste s'ouvre sur le filtre « Candidatures relais » (planche K2), sans toucher à la mémoire de l'onglet. */
  candidatures?: boolean;
  /** La fiche ouverte (`#utilisateurs/<id>`), sinon la liste. */
  compteId: string | null;
  verifierSecondFacteur: () => void;
}) {
  return compteId ? (
    // Une fiche par compte : passer d'une fiche à une autre repart de zéro (bandeau, geste ouvert, état).
    <FichePersonne
      key={compteId}
      admin={admin}
      compteId={compteId}
      verifier={verifierSecondFacteur}
      surRelais={surRelais}
    />
  ) : (
    <ListePersonnes
      key={candidatures ? 'candidatures' : 'liste'}
      admin={admin}
      candidatures={candidatures}
      verifier={verifierSecondFacteur}
    />
  );
}

function ListePersonnes({
  admin,
  candidatures,
  verifier,
}: {
  admin: PortAdministration;
  candidatures: boolean;
  verifier: () => void;
}) {
  // Entrée « Candidatures » : on part du filtre des candidatures, sans la recherche gardée ; rien n'est mémorisé pour « Utilisateurs ».
  const depart = candidatures
    ? { texte: '', filtre: 'candidatures' as FiltreUtilisateurs | null, page: 0 }
    : memoire;
  const [saisie, setSaisie] = useState(depart.texte);
  const [texte, setTexte] = useState(depart.texte);
  const [filtre, setFiltre] = useState<FiltreUtilisateurs | null>(depart.filtre);
  const [page, setPage] = useState(depart.page);
  // Un nouvel essai après une erreur, ou « Chercher » sur la même recherche : la même lecture, relancée.
  const [essai, setEssai] = useState(0);
  const cle = JSON.stringify([texte, filtre, page, essai]);
  const [reponse, setReponse] = useState<{
    cle: string;
    page: PageUtilisateurs | null;
    erreur: 'second_facteur' | 'erreur' | null;
  } | null>(null);
  // La dernière page lue reste affichée pendant la lecture suivante (elle est marquée occupée).
  const [resultat, setResultat] = useState<PageUtilisateurs | null>(null);
  const etat = !reponse || reponse.cle !== cle ? 'lecture' : (reponse.erreur ?? ('pret' as const));
  const liste = useRef<HTMLUListElement>(null);

  useEffect(() => {
    if (candidatures) return;
    memoire.texte = texte;
    memoire.filtre = filtre;
    memoire.page = page;
  }, [candidatures, texte, filtre, page]);

  // Chaque réponse porte la clé de sa recherche : une réponse lente d'une recherche d'avant ne remplace pas la suivante.
  useEffect(() => {
    let actuelle = true;
    admin
      .utilisateurs({ texte, filtre, page })
      .then((r) => {
        if (!actuelle) return;
        // De retour d'une fiche, le total a pu baisser : la page gardée est vide, on revient à la dernière qui a des lignes.
        const juste = pageApresReponse(page, r.total, r.lignes.length);
        if (juste !== page) {
          setPage(juste);
          return;
        }
        setResultat(r);
        setReponse({ cle, page: r, erreur: null });
      })
      .catch((e: unknown) => {
        if (!actuelle) return;
        setReponse({
          cle,
          page: null,
          erreur: e instanceof ErreurSecondFacteur ? 'second_facteur' : 'erreur',
        });
      });
    return () => {
      actuelle = false;
    };
  }, [admin, cle, texte, filtre, page]);
  const lire = () => setEssai((n) => n + 1);

  // De retour d'une fiche : la ligne qu'on avait ouverte reprend le focus.
  useEffect(() => {
    if (etat !== 'pret' || !memoire.derniere) return;
    const lien = liste.current?.querySelector<HTMLAnchorElement>(
      `a[data-compte="${memoire.derniere}"]`,
    );
    memoire.derniere = null;
    lien?.focus();
    lien?.scrollIntoView({ block: 'center' });
  }, [etat]);

  // Taper cherche aussi, après une courte pause : la base filtre, l'écran n'attend pas « Chercher ».
  useEffect(() => {
    if (saisie === texte) return;
    const minuteur = setTimeout(() => {
      setTexte(saisie);
      setPage(0);
    }, 400);
    return () => clearTimeout(minuteur);
  }, [saisie, texte]);

  const choisir = (f: FiltreUtilisateurs | null) => {
    setFiltre(f);
    setPage(0);
  };
  const total = resultat?.total ?? 0;
  const debut = page * TAILLE_PAGE_UTILISATEURS;

  return (
    <div className={v2.pile}>
      <TitreEcran titre={candidatures ? 'Candidatures' : 'Utilisateurs'} regles={regles} />
      {candidatures && (
        <p className="m-0 text-[15px]">
          Les relais en attente d’activation, comptés au menu et sur Aujourd’hui : les candidatures
          envoyées depuis Mon compte, <b>à activer</b>, et les anciens comptes inscrits avant que la
          candidature soit exigée, <b>origine à vérifier</b> avec la personne avant d’activer ou
          d’écarter.
        </p>
      )}
      {etat === 'second_facteur' ? (
        <SecondFacteurExige verifier={verifier} />
      ) : (
        <>
          <form
            role="search"
            aria-label="Chercher une personne"
            className="flex flex-wrap items-end gap-2.5"
            onSubmit={(ev) => {
              ev.preventDefault();
              setTexte(saisie);
              setPage(0);
              if (saisie === texte) lire();
            }}
          >
            <label className={cn(v2.groupe, 'min-w-0 flex-1 basis-64')}>
              <span>Nom ou adresse</span>
              <input
                type="search"
                className={v2.champ}
                value={saisie}
                maxLength={120}
                autoComplete="off"
                spellCheck={false}
                onChange={(ev) => setSaisie(ev.target.value)}
              />
            </label>
            <Bouton type="submit" variante="secondaire">
              Chercher
            </Bouton>
          </form>

          <div className={v2.ligneChoix} role="group" aria-label="Filtrer">
            {([null, ...FILTRES_UTILISATEURS] as const).map((f) => {
              const n = resultat?.compteurs[f ?? 'tous'];
              return (
                <button
                  key={f ?? 'tous'}
                  type="button"
                  className={v2.puce}
                  aria-pressed={filtre === f}
                  onClick={() => choisir(f)}
                >
                  {libelleFiltre[f ?? 'tous']}
                  {n !== undefined && <span className="font-normal">{n}</span>}
                </button>
              );
            })}
          </div>

          {etat === 'erreur' && (
            <Bandeau ton="erreur" icone="alerte">
              <p>
                La liste ne s’est pas chargée. Vérifie le réseau, puis{' '}
                <button type="button" className={cn(v2.lien, 'min-h-0')} onClick={lire}>
                  réessaie
                </button>
                .
              </p>
            </Bandeau>
          )}

          <p className={v2.mention} role="status" aria-live="polite">
            {etat === 'lecture'
              ? 'Recherche…'
              : etat === 'pret'
                ? total === 0
                  ? texte.trim()
                    ? 'Personne ne correspond à cette recherche.'
                    : 'Aucune personne dans ce filtre.'
                  : total <= TAILLE_PAGE_UTILISATEURS
                    ? `${total} personne${total > 1 ? 's' : ''}`
                    : `${debut + 1} à ${Math.min(debut + TAILLE_PAGE_UTILISATEURS, total)} sur ${total} personnes`
                : ''}
          </p>

          {resultat && resultat.lignes.length > 0 && (
            <ul
              ref={liste}
              aria-label="Personnes"
              aria-busy={etat === 'lecture'}
              className="m-0 flex list-none flex-col overflow-hidden rounded-xl border border-border bg-card p-0"
            >
              {resultat.lignes.map((u) => (
                <li key={u.id} className="border-t border-border first:border-t-0">
                  <a
                    href={`#utilisateurs/${u.id}`}
                    data-compte={u.id}
                    onClick={() => (memoire.derniere = u.id)}
                    className="grid min-h-12 items-center gap-x-4 gap-y-1.5 px-4 py-3 text-foreground no-underline outline-none hover:bg-muted focus-visible:bg-muted focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:ring-inset lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]"
                  >
                    <span className="flex min-w-0 flex-col">
                      <b className="text-[17px] text-primary-strong underline underline-offset-4">
                        {nomAffiche(u)}
                      </b>
                      <span className={v2.mentionEmail}>{u.email ?? 'Adresse inconnue'}</span>
                    </span>
                    <span className="flex min-w-0 flex-col gap-1">
                      <Pastilles p={pastillesAcces(u)} />
                      {gesteAttendu(u) && (
                        <span className="text-[15px] font-bold text-primary-strong">
                          {gesteAttendu(u)}
                        </span>
                      )}
                    </span>
                  </a>
                </li>
              ))}
            </ul>
          )}

          {(total > TAILLE_PAGE_UTILISATEURS || page > 0) && (
            <nav aria-label="Pages" className={v2.actions}>
              <Bouton
                variante="secondaire"
                disabled={page === 0 || etat === 'lecture'}
                onClick={() => setPage((p) => Math.max(0, p - 1))}
              >
                Précédentes
              </Bouton>
              <Bouton
                variante="secondaire"
                disabled={debut + TAILLE_PAGE_UTILISATEURS >= total || etat === 'lecture'}
                onClick={() => setPage((p) => p + 1)}
              >
                Suivantes
              </Bouton>
            </nav>
          )}
        </>
      )}
    </div>
  );
}

const quand = (iso: string | null) => (iso ? dateLongue(iso) : null);

const etatDeLErreur = (e: unknown): 'second_facteur' | 'introuvable' | 'erreur' =>
  e instanceof ErreurSecondFacteur
    ? 'second_facteur'
    : e instanceof ErreurIntrouvable
      ? 'introuvable'
      : 'erreur';

function Ligne({ terme, children }: { terme: string; children: React.ReactNode }) {
  return (
    <div>
      <dt>{terme}</dt>
      <dd className="[overflow-wrap:anywhere]">{children}</dd>
    </div>
  );
}

function FichePersonne({
  admin,
  compteId,
  verifier,
  surRelais,
}: {
  admin: PortAdministration;
  compteId: string;
  verifier: () => void;
  surRelais?: (() => void) | undefined;
}) {
  const [fiche, setFiche] = useState<FicheUtilisateur | null>(null);
  const [etat, setEtat] = useState<
    'lecture' | 'pret' | 'second_facteur' | 'introuvable' | 'erreur'
  >('lecture');
  const [annonce, setAnnonce] = useState<string | null>(null);
  const [erreurGeste, setErreurGeste] = useState<string | null>(null);
  const [enCours, setEnCours] = useState(false);
  const [geste, setGeste] = useState<Geste | null>(null);
  // Un nouvel essai de la première lecture, après une erreur.
  const [essai, setEssai] = useState(0);
  // La relecture qui suit un geste réussi a échoué sur le réseau : la fiche reste, datée d'avant le geste.
  const [nonRelue, setNonRelue] = useState(false);

  useEffect(() => {
    let actuelle = true;
    admin
      .utilisateur(compteId)
      .then((f) => {
        if (!actuelle) return;
        setFiche(f);
        setEtat('pret');
      })
      .catch((e: unknown) => {
        if (actuelle) setEtat(etatDeLErreur(e));
      });
    return () => {
      actuelle = false;
    };
  }, [admin, compteId, essai]);

  // Après un geste : relire. Un refus (second facteur, compte disparu) remplace la fiche ; une panne la laisse et le dit.
  const relire = useCallback(async () => {
    try {
      const f = await admin.utilisateur(compteId);
      setFiche(f);
      setNonRelue(false);
    } catch (e) {
      const suite = etatDeLErreur(e);
      if (suite === 'erreur') setNonRelue(true);
      else setEtat(suite);
    }
  }, [admin, compteId]);

  const relais = async (action: () => Promise<void>, texte: string) => {
    setEnCours(true);
    setErreurGeste(null);
    try {
      await action();
    } catch (e) {
      setErreurGeste(messageDuGeste(e));
      setEnCours(false);
      return;
    }
    setAnnonce(texte);
    surRelais?.();
    await relire();
    setEnCours(false);
  };

  const titre = fiche
    ? nomAffiche({ nom: fiche.nom, prenomRelais: fiche.relais?.prenom ?? null })
    : 'Une personne';
  const entete = (
    <>
      <TitreEcran
        titre={titre}
        retour={{ libelle: 'Utilisateurs', chemin: 'utilisateurs' }}
        regles={regles}
      />
      <a className={cn(v2.lien, 'max-lg:hidden')} href="#utilisateurs">
        ← Retour aux utilisateurs
      </a>
    </>
  );

  if (etat !== 'pret' || !fiche)
    return (
      <div className={v2.pile}>
        {entete}
        {etat === 'lecture' && (
          <p className={v2.doux} aria-busy="true">
            Lecture…
          </p>
        )}
        {etat === 'second_facteur' && <SecondFacteurExige verifier={verifier} />}
        {etat === 'introuvable' && (
          <p>
            Ce compte est introuvable. <a href="#utilisateurs">Retour aux utilisateurs</a>
          </p>
        )}
        {etat === 'erreur' && (
          <Bandeau ton="erreur" icone="alerte">
            <p>
              La fiche ne s’est pas chargée. Vérifie le réseau, puis{' '}
              <button
                type="button"
                className={cn(v2.lien, 'min-h-0')}
                onClick={() => {
                  setEtat('lecture');
                  setEssai((n) => n + 1);
                }}
              >
                réessaie
              </button>
              .
            </p>
          </Bandeau>
        )}
      </div>
    );

  const r = fiche.relais;
  const ouverts = fiche.mandats.filter((m) => m.statut !== 'retire');
  const anciens = fiche.mandats.filter((m) => m.statut === 'retire');
  const nom = titre;
  const versMandatAdmin = (m: MandatDeLUtilisateur) => ({
    id: m.id,
    compteId: fiche.id,
    nom,
    email: fiche.email,
    siteId: m.siteId,
    site: m.site,
    role: m.role,
    statut: m.statut,
    accordeLe: m.accordeLe,
  });
  const ecoles = new Set(ouverts.map((m) => m.etablissementId)).size;
  const ecolesSuspendues = [...new Set(ouverts.map((m) => m.etablissementId))].filter((e) =>
    ouverts.every((m) => m.etablissementId !== e || m.statut === 'suspendu'),
  ).length;

  return (
    <div className={v2.pile}>
      {entete}
      {annonce && (
        <p className={v2.bandeSucces} role="status">
          {annonce}
        </p>
      )}
      {nonRelue && (
        <Bandeau ton="attente" icone="alerte">
          <p>
            La fiche n’a pas pu être relue : le geste est fait, mais ce qui s’affiche date d’avant
            lui. Vérifie le réseau, puis{' '}
            <button type="button" className={cn(v2.lien, 'min-h-0')} onClick={() => void relire()}>
              relis la fiche
            </button>
            .
          </p>
        </Bandeau>
      )}

      <section aria-label="Compte" className={v2.carte}>
        <h2 className={v2.titreSection}>Compte</h2>
        <Pastilles
          p={pastillesAcces({
            admin: fiche.admin,
            relais: r?.statut ?? null,
            origine: r ? origineDuRelais(r) : null,
            ecoles,
            ecolesSuspendues,
          })}
        />
        <dl className={v2.champs}>
          <Ligne terme="Nom">{fiche.nom || 'Aucun nom donné'}</Ligne>
          <Ligne terme="Adresse de connexion">{fiche.email ?? 'Inconnue'}</Ligne>
          {fiche.compteCreeLe && <Ligne terme="Compte créé le">{quand(fiche.compteCreeLe)}</Ligne>}
          <Ligne terme="Dernière connexion">{quand(fiche.derniereConnexion) ?? 'Inconnue'}</Ligne>
        </dl>
        {fiche.admin && (
          <p className="m-0 text-[15px]">
            <b>Administration NTanova.</b> Lecture seule : cette qualité se donne et se retire par
            la maintenance SQL (<code>supabase/schema.md</code>), jamais depuis cet écran.
          </p>
        )}
      </section>

      <section aria-label="Relais" className={v2.carte}>
        <h2 className={v2.titreSection}>Relais</h2>
        {!r ? (
          <p className="m-0 text-[15px]">
            Pas relais. La personne peut le demander dans Mon compte (« Devenir relais NTanova ») ;
            sa candidature apparaîtra alors ici, datée.
          </p>
        ) : (
          <>
            <Pastilles
              p={[
                r.statut === 'actif'
                  ? { texte: 'Relais actif', ton: 'succes' }
                  : r.statut === 'suspendu'
                    ? { texte: 'Relais suspendu', ton: 'danger' }
                    : r.candidatureLe
                      ? { texte: 'Candidature relais', ton: 'attention' }
                      : { texte: 'Relais en attente', ton: 'attention' },
              ]}
            />
            <dl className={v2.champs}>
              <Ligne terme="Origine">
                {r.candidatureLe ? (
                  `Candidature envoyée le ${quand(r.candidatureLe)}`
                ) : r.statut === 'en_attente' ? (
                  <span className={v2.pastilleAttention}>Origine à vérifier</span>
                ) : (
                  'Inscrit avant la candidature exigée'
                )}
              </Ligne>
              <Ligne terme="Inscrit relais le">{quand(r.inscritLe)}</Ligne>
              {r.activeLe && <Ligne terme="Activé le">{quand(r.activeLe)}</Ligne>}
              <Ligne terme="Lot">{r.lot ?? (r.lotId ? 'Un lot' : 'Sans lot')}</Ligne>
              <Ligne terme="Fiches envoyées">{r.fiches}</Ligne>
            </dl>
            {!r.candidatureLe && r.statut === 'en_attente' && (
              <p className="m-0 text-sm text-muted-foreground">
                Inscrit à sa première connexion avant que la candidature soit exigée : cette date ne
                dit pas que la personne a demandé à être relais. Vérifie avec elle.
              </p>
            )}
            {r.statut === 'en_attente' && (
              <div className={cn(v2.motifPile, 'gap-3')}>
                <p className="m-0 text-[15px] font-bold text-primary-strong">
                  {r.candidatureLe
                    ? 'À faire : activer'
                    : 'À faire : vérifier l’origine avec la personne, puis activer ou écarter'}
                </p>
                <p className="m-0 text-[15px]">
                  Après sa formation, <b>Activer comme relais</b> lui ouvre l’espace relais :
                  relever les écoles et envoyer des fiches, que NTanova relit. Son compte, ses
                  écoles et son lot ne changent pas.
                </p>
                <div className={v2.actions}>
                  <Bouton
                    enCours={enCours}
                    texteEnCours="Activation…"
                    onClick={() =>
                      void relais(
                        () => admin.activerRelais(fiche.id, r.lotId),
                        `${nom} est relais actif.`,
                      )
                    }
                  >
                    Activer comme relais
                  </Bouton>
                  <Bouton
                    variante="secondaire"
                    disabled={enCours}
                    onClick={() =>
                      void relais(
                        () => admin.suspendreRelais(fiche.id),
                        `${nom} est écarté : son relais est suspendu.`,
                      )
                    }
                  >
                    Écarter
                  </Bouton>
                </div>
                <p className="m-0 text-sm text-muted-foreground">
                  « Écarter » suspend ce relais : il reste dans l’historique et peut être réactivé.
                </p>
              </div>
            )}
            {r.statut !== 'en_attente' && (
              <div className={v2.actions}>
                {r.statut === 'actif' ? (
                  <Bouton
                    variante="secondaire"
                    enCours={enCours}
                    texteEnCours="Suspension…"
                    onClick={() =>
                      void relais(() => admin.suspendreRelais(fiche.id), `${nom} est suspendu.`)
                    }
                  >
                    Suspendre le relais
                  </Bouton>
                ) : (
                  <Bouton
                    variante="secondaire"
                    enCours={enCours}
                    texteEnCours="Activation…"
                    onClick={() =>
                      void relais(
                        () => admin.activerRelais(fiche.id, r.lotId),
                        `${nom} est relais actif.`,
                      )
                    }
                  >
                    Réactiver le relais
                  </Bouton>
                )}
              </div>
            )}
            {erreurGeste && <p className={v2.erreur}>{erreurGeste}</p>}
            <a className={v2.lien} href="#relais">
              Ouvrir le suivi terrain (Relais)
            </a>
          </>
        )}
      </section>

      <section aria-label="Écoles" className={v2.carte}>
        <h2 className={v2.titreSection}>Écoles</h2>
        {ouverts.length === 0 && fiche.invitations.length === 0 && (
          <p className="m-0 text-[15px]">
            Aucun accès à une école. Inviter se fait depuis l’école : Écoles, sa fiche, « ⋯ », Accès
            de l’école.
          </p>
        )}
        {ouverts.length > 0 && (
          <ul className="m-0 flex list-none flex-col gap-2 p-0">
            {ouverts.map((m) => (
              <li key={m.id} className={v2.motifBlanc}>
                <p className="m-0 font-bold [overflow-wrap:anywhere]">{m.etablissement}</p>
                <p className="m-0 text-sm">
                  {libelleRoleEcole[m.role]} · {m.site ?? 'Tout l’établissement'} · depuis le{' '}
                  {quand(m.accordeLe)}
                </p>
                {m.statut === 'suspendu' && (
                  <span className={v2.pastilleAttention}>Suspendu le {quand(m.changeLe)}</span>
                )}
                <div className={v2.actions}>
                  <Bouton
                    variante="secondaire"
                    className={v2.petit}
                    onClick={() =>
                      setGeste({
                        quoi: m.statut === 'actif' ? 'suspendre' : 'retablir',
                        mandat: versMandatAdmin(m),
                      })
                    }
                  >
                    {m.statut === 'actif' ? 'Suspendre' : 'Rétablir'}
                  </Bouton>
                  <Bouton
                    variante="danger"
                    className={v2.petit}
                    onClick={() => setGeste({ quoi: 'retirer', mandat: versMandatAdmin(m) })}
                  >
                    Retirer
                  </Bouton>
                  {m.siteAOuvrir && (
                    <a
                      className={cn(v2.lien, 'text-sm')}
                      href={`#ecoles/fiche/${m.siteAOuvrir}/acces`}
                    >
                      Accès de l’école
                    </a>
                  )}
                </div>
              </li>
            ))}
          </ul>
        )}
        {geste &&
          (geste.quoi === 'suspendre' || geste.quoi === 'retablir' || geste.quoi === 'retirer') && (
            <GesteAvecMotif
              key={`${geste.quoi}-${geste.mandat.id}`}
              geste={geste}
              annuler={() => setGeste(null)}
              valider={async (motif) => {
                if (
                  geste.quoi !== 'suspendre' &&
                  geste.quoi !== 'retablir' &&
                  geste.quoi !== 'retirer'
                )
                  return;
                await admin.changerMandat(geste.mandat.id, geste.quoi, motif);
                setAnnonce(
                  geste.quoi === 'suspendre'
                    ? 'L’accès est suspendu.'
                    : geste.quoi === 'retablir'
                      ? 'L’accès est rétabli.'
                      : 'L’accès est retiré.',
                );
                setGeste(null);
                await relire();
              }}
            />
          )}

        {fiche.invitations.length > 0 && (
          <>
            <h3 className="m-0 font-serif text-lg font-bold">Invitations en attente</h3>
            <ul className="m-0 flex list-none flex-col gap-2 p-0">
              {fiche.invitations.map((i) => (
                <li key={i.id} className={v2.motifBlanc}>
                  <p className="m-0 font-bold [overflow-wrap:anywhere]">{i.etablissement}</p>
                  <p className="m-0 text-sm">
                    {libelleRoleEcole[i.role]} · {i.site ?? 'Tout l’établissement'} · envoyée le{' '}
                    {quand(i.creeeLe)}
                  </p>
                  {i.echue ? (
                    <span className={v2.pastilleAttention}>Échue le {quand(i.expireLe)}</span>
                  ) : (
                    <span className={v2.mention}>Valable jusqu’au {quand(i.expireLe)}</span>
                  )}
                  {i.siteAOuvrir && (
                    <a
                      className={cn(v2.lien, 'text-sm')}
                      href={`#ecoles/fiche/${i.siteAOuvrir}/acces`}
                    >
                      Relancer ou annuler dans Accès de l’école
                    </a>
                  )}
                </li>
              ))}
            </ul>
          </>
        )}

        {anciens.length > 0 && (
          <details className={v2.plie}>
            <summary>
              {anciens.length} ancien{anciens.length > 1 ? 's' : ''} accès
            </summary>
            <ul className="m-0 flex list-none flex-col gap-1.5 p-0 text-sm">
              {anciens.map((m) => (
                <li key={m.id}>
                  {m.etablissement} · {libelleRoleEcole[m.role]} ·{' '}
                  {m.site ?? 'Tout l’établissement'} · clos le {quand(m.retireLe ?? m.changeLe)}
                </li>
              ))}
            </ul>
          </details>
        )}
      </section>
    </div>
  );
}
