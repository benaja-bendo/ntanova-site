/**
 * « Aujourd'hui » (lot 5 du cahier, planches « Aujourd'hui · téléphone » et « · ordinateur » ; découpage du 04/12) : la page
 * d'arrivée de l'administration. D'abord ce qui t'attend, par travail (À valider, Candidatures, Corrections, Messages
 * reçus : une carte par geste, avec son nombre et où aller), puis « À mettre en ligne » et « Va bien », qui n'apparaissent
 * que s'ils ont une donnée réelle ; ensuite les chiffres de la semaine. Le détail d'avant (relevés par jour, écoles par zone, délai de décision, photo de l'enseigne, contacts) reste
 * dans une section repliée : rien ne disparaît. Des nombres, jamais un objectif.
 *
 * « Relais actif » veut dire « a envoyé une fiche cette semaine » : la dernière ouverture de l'application n'est enregistrée
 * nulle part.
 */
import { useEffect, useState } from 'react';
import { ageDe } from '../../modele/age';
import { francs } from '../../modele/paie';
import {
  ErreurDecision,
  type DivisionVue,
  type PortAdministration,
  type VueEnsemble as Vue,
} from '../../modele/ports';
import { resumerLesRenvoyees } from '../../modele/renvoyees';
import { adresseDeFile } from '../../modele/file-validation';
import { ajouterJours, jourDuCongo } from '../../modele/date-declaration';
import { resumerDemandes, type DemandesResumees } from '../../modele/demandes-familles';
import { resumerPourAujourdhui } from '../../modele/messages-recus';
import { debutDePeriode, periodeParDefaut } from '../../modele/sante';
import { rangerLesFiles, zonesOuvertesRacines } from '../../modele/vue-ensemble';
import type { EcoleAReprendre } from '../../modele/espace-ecole';
import { cn } from '@/lib/utils';
import { Bandeau } from '@/ui/v2/formulaire';
import { cadreTableau, surtitre, tableau } from './ui';
import { aller } from '../commun/adresse';
import { IconeAdmin, TitreEcran } from './Cadre';

function jourLisible(jour: string): string {
  // Midi UTC : le jour ne bascule jamais d'un côté ou de l'autre selon le fuseau de l'écran.
  const d = new Date(`${jour}T12:00:00Z`);
  const semaine = d.toLocaleDateString('fr-FR', { weekday: 'short', timeZone: 'UTC' });
  return `${semaine} ${String(d.getUTCDate()).padStart(2, '0')}/${String(d.getUTCMonth() + 1).padStart(2, '0')}`;
}

/** Une carte de « Ce qui t'attend » : le nombre, ce qu'il compte, une ligne, et le geste (sur ordinateur, en mots). */
function Attente({
  titre,
  nombre,
  detail,
  geste,
  chemin,
  attention = false,
  ton = 'neutre',
}: {
  titre: string;
  /** Nul : le nombre ne se lit pas (jamais un zéro inventé). */
  nombre: number | null;
  detail: string;
  geste?: string;
  chemin?: string;
  attention?: boolean;
  /** « attente » : un geste attend (fond jaune pâle, filet jaune) ; « neutre » : une information. */
  ton?: 'attente' | 'neutre';
}) {
  const contenu = (
    <>
      <span
        className={cn(
          'w-12 shrink-0 text-center font-serif text-[30px] leading-none font-bold',
          nombre === 0 || nombre === null ? 'text-muted-foreground' : 'text-primary-strong',
        )}
      >
        {nombre ?? '–'}
      </span>
      <span className="flex min-w-0 flex-1 flex-col gap-0.5">
        <b className="text-[17px]">{titre}</b>
        <span
          className={cn(
            'text-sm',
            attention ? 'font-bold text-destructive' : 'text-muted-foreground',
          )}
        >
          {detail}
        </span>
      </span>
      {chemin && (
        <span className="flex items-center gap-1 text-[15px] font-bold text-primary-strong">
          {geste && <span className="max-lg:sr-only">{geste}</span>}
          <IconeAdmin nom="suivant" taille={20} />
        </span>
      )}
    </>
  );
  const carte = cn(
    'flex min-h-20 items-center gap-4 rounded-lg px-4 py-3.5 text-foreground no-underline lg:px-5',
    ton === 'attente' ? 'border-2 border-jaune bg-attention' : 'border border-border bg-card',
  );
  return (
    <li>
      {chemin ? (
        <a
          className={cn(
            carte,
            'outline-none focus-visible:ring-[3px] focus-visible:ring-ring [@media(hover:hover)]:hover:border-primary',
          )}
          href={`#${chemin}`}
          aria-label={`${nombre === null ? '' : `${nombre} `}${titre} : ${detail}`}
          onClick={(e) => {
            e.preventDefault();
            aller(chemin);
          }}
        >
          {contenu}
        </a>
      ) : (
        <div className={carte}>{contenu}</div>
      )}
    </li>
  );
}

/** Les demandes des familles se lisent sur cette durée, en jours. */
const JOURS_DES_DEMANDES = 30;

/**
 * « Les familles demandent » (lot 2 du site public, 15/11) : les fiches dont des familles ont demandé la vérification, et
 * ce qu'elles ont cherché au test d'orientation sans trouver. Comptées sans nom ni numéro, une par téléphone, sujet et
 * jour : de quoi dire à une direction que des familles cherchent ses frais, et orienter les missions.
 */
function DemandesDesFamilles({ demandes }: { demandes: DemandesResumees }) {
  const ligne = 'flex min-h-12 items-center gap-3 px-4 py-2.5 text-[15px]';
  const separee = 'border-t border-border first:border-t-0';
  const nombre =
    'w-9 shrink-0 text-center font-serif text-[22px] leading-none font-bold text-primary-strong';
  return (
    <section className="flex flex-col gap-2.5 lg:col-span-2" aria-label="Les familles demandent">
      <h2 className={surtitre}>Les familles demandent · {JOURS_DES_DEMANDES} jours</h2>
      {demandes.total === 0 ? (
        <p className="m-0 rounded-lg bg-muted px-4 py-3 text-[15px] text-muted-foreground">
          Aucune demande comptée. Elles viendront de « Demander la vérification » sur une fiche et
          du test d’orientation.
        </p>
      ) : (
        <div className="grid gap-3 lg:grid-cols-2">
          <section
            className="flex flex-col overflow-hidden rounded-lg border border-border bg-card"
            aria-label="Vérifications demandées"
          >
            <h3 className="m-0 border-b border-border bg-muted px-4 py-2.5 font-sans text-sm font-bold">
              Vérifications demandées
            </h3>
            {demandes.verifications.length === 0 ? (
              <p className="m-0 px-4 py-3 text-[15px] text-muted-foreground">Aucune.</p>
            ) : (
              <ul className="m-0 list-none p-0">
                {demandes.verifications.slice(0, 5).map((v) => (
                  <li key={v.ecoleId} className={separee}>
                    <a
                      href={`#ecoles/fiche/${v.ecoleId}`}
                      onClick={(e) => {
                        e.preventDefault();
                        aller(`ecoles/fiche/${v.ecoleId}`);
                      }}
                      aria-label={`${v.nom} : ${v.nombre} demande${v.nombre > 1 ? 's' : ''}`}
                      className={cn(
                        ligne,
                        'text-foreground no-underline outline-none focus-visible:ring-[3px] focus-visible:ring-ring [@media(hover:hover)]:hover:bg-muted',
                      )}
                    >
                      <span className={nombre}>{v.nombre}</span>
                      <span className="flex min-w-0 flex-1 flex-col">
                        <b className="truncate">{v.nom}</b>
                        <span className="text-sm text-muted-foreground">
                          depuis le {jourLisible(v.depuis)}
                        </span>
                      </span>
                      <IconeAdmin nom="suivant" taille={18} />
                    </a>
                  </li>
                ))}
              </ul>
            )}
          </section>
          <section
            className="flex flex-col overflow-hidden rounded-lg border border-border bg-card"
            aria-label="Tests d’orientation sans résultat"
          >
            <h3 className="m-0 border-b border-border bg-muted px-4 py-2.5 font-sans text-sm font-bold">
              Tests d’orientation sans résultat
            </h3>
            {demandes.orientations.length === 0 ? (
              <p className="m-0 px-4 py-3 text-[15px] text-muted-foreground">Aucun.</p>
            ) : (
              <ul className="m-0 list-none p-0">
                {demandes.orientations.slice(0, 5).map((o) => (
                  <li key={o.sujet} className={cn(ligne, separee)}>
                    <span className={nombre}>{o.nombre}</span>
                    <span className="flex min-w-0 flex-1 flex-col">
                      <b>{o.sujet}</b>
                      <span className="text-sm text-muted-foreground">
                        depuis le {jourLisible(o.depuis)}
                      </span>
                    </span>
                  </li>
                ))}
              </ul>
            )}
          </section>
        </div>
      )}
    </section>
  );
}

/** Un chiffre de « Cette semaine » : le nombre en serif, ce qu'il compte en gras, sur la bande. */
function Chiffre({ nombre, children }: { nombre: number; children: React.ReactNode }) {
  return (
    <li className="flex min-h-[70px] items-center gap-4 rounded-lg bg-muted px-4 py-3">
      <span className="w-12 shrink-0 font-serif text-[30px] leading-none font-bold text-primary-strong">
        {nombre}
      </span>
      <span className="text-[15px] [&_b]:text-base">{children}</span>
    </li>
  );
}

export function Aujourdhui({
  admin,
  surCompte,
  surRelais,
  secondFacteurActif = false,
}: {
  admin: PortAdministration;
  surCompte: (n: number) => void;
  surRelais: (n: number) => void;
  /** La session est en `aal2` : « Va bien » le dit. Faux ou inconnu : rien n'est dit. */
  secondFacteurActif?: boolean;
}) {
  const [vue, setVue] = useState<Vue | null>(null);
  const [zones, setZones] = useState<DivisionVue[]>([]);
  const [renvoyees, setRenvoyees] = useState<ReturnType<typeof resumerLesRenvoyees> | null>(null);
  const [pretes, setPretes] = useState<number | null>(null);
  const [paie, setPaie] = useState<{ relais: number; total: number } | 'panne' | null>(null);
  // Lot 2 du site public (15/11) : les demandes des familles des 30 derniers jours, sans nom ni numéro.
  const [demandes, setDemandes] = useState<DemandesResumees | null>(null);
  // Les messages reçus (refonte, lot 3B2), à ne pas confondre avec ces demandes : ce que Contact et l'annuaire ont envoyé.
  const [messages, setMessages] = useState<
    ReturnType<typeof resumerPourAujourdhui> | 'panne' | null
  >(null);
  const [erreur, setErreur] = useState<string | null>(null);
  // Les corrections d'école à relire (lot 2 SaaS) et les signaux des téléphones des 7 derniers jours : nuls tant qu'ils ne se lisent pas.
  const [corrections, setCorrections] = useState<number | 'panne' | null>(null);
  const [signaux, setSignaux] = useState<number | 'panne' | null>(null);
  // Lot B (03/12) : les écoles dont le dernier responsable est parti ; la carte n'apparaît que s'il y en a.
  const [aReprendre, setAReprendre] = useState<EcoleAReprendre[] | 'panne' | null>(null);

  useEffect(() => {
    let abandonne = false;
    Promise.all([admin.vueEnsemble(14), admin.divisions(), admin.relevesDecides()])
      .then(([v, d, decides]) => {
        if (abandonne) return;
        setVue(v);
        setRenvoyees(resumerLesRenvoyees(decides, new Date()));
        setZones(zonesOuvertesRacines(d));
        setErreur(null);
        // Le menu dit combien de fiches attendent, d'où qu'on arrive.
        surCompte(v.aValider.nombre);
        surRelais(v.relais.enAttente);
      })
      .catch((e: unknown) => {
        if (abandonne) return;
        setErreur(
          e instanceof ErreurDecision
            ? e.message
            : 'La base ne répond pas. Vérifie le réseau et recharge la page.',
        );
      });
    // Les deux lectures secondaires ne bloquent jamais la page.
    void admin
      .ecolesPretes()
      .then((n) => !abandonne && setPretes(n))
      .catch(() => undefined);
    void admin
      .soldesPaie()
      .then(
        (l) =>
          !abandonne &&
          setPaie({
            relais: l.filter((x) => x.resteXaf > 0).length,
            total: l.reduce((t, x) => t + Math.max(x.resteXaf, 0), 0),
          }),
      )
      .catch(() => !abandonne && setPaie('panne'));
    void admin
      .demandesDesFamilles(ajouterJours(jourDuCongo(), -JOURS_DES_DEMANDES))
      .then((d) => !abandonne && setDemandes(resumerDemandes(d)))
      .catch(() => undefined);
    void admin
      .ecolesAReprendre()
      .then((l) => !abandonne && setAReprendre(l))
      .catch(() => !abandonne && setAReprendre('panne'));
    void admin
      .propositionsARelire('a_traiter')
      .then((l) => !abandonne && setCorrections(l.length))
      .catch(() => !abandonne && setCorrections('panne'));
    void admin
      .erreursRecentes(debutDePeriode(periodeParDefaut, new Date()))
      .then((j) => !abandonne && setSignaux(j.length))
      .catch(() => !abandonne && setSignaux('panne'));
    void admin
      .resumeMessages()
      .then((r) => !abandonne && setMessages(resumerPourAujourdhui(r, new Date())))
      .catch(() => !abandonne && setMessages('panne'));
    return () => {
      abandonne = true;
    };
  }, [admin, surCompte, surRelais]);

  const semaine = vue?.recusParJour.slice(-7) ?? [];
  const recusSemaine = semaine.reduce((somme, j) => somme + j.total, 0);
  const essaiSemaine = semaine.reduce((somme, j) => somme + j.essai, 0);
  const plusAncienne = vue?.aValider.plusAncienneLe
    ? ageDe(vue.aValider.plusAncienneLe, new Date())
    : null;
  const maximum = Math.max(1, ...(vue?.recusParJour.map((j) => j.total) ?? []));
  const ecoles = zones.reduce((t, z) => t + z.ecoles, 0);
  // Ticket 292 : chaque file de « Ce qui t'attend », dans l'ordre de toujours ; `rangerLesFiles` fait monter celles où un
  // geste attend. Singulier pour 0 et 1, jamais un zéro inventé (nul tant que ça ne se lit pas).
  // Un nombre inconnu (lecture en cours ou en panne) se dit au pluriel : « ne se lisent pas pour l’instant ».
  const pluriel = (n: number | null, un: string, plusieurs: string) =>
    n === null || n > 1 ? plusieurs : un;
  const nombreDe = <T,>(v: T | 'panne' | null, n: (v: T) => number) =>
    v === null || v === 'panne' ? null : n(v);
  const nCorrections = nombreDe(corrections, (n) => n);
  const nMessages = nombreDe(messages, (m) => m.nombre);
  const nPaie = nombreDe(paie, (p) => p.relais);
  const nReprendre = nombreDe(aReprendre, (l) => l.length);
  const nSignaux = nombreDe(signaux, (n) => n);
  const files = rangerLesFiles(
    vue
      ? [
          {
            cle: 'valider',
            titre: pluriel(vue.aValider.nombre, 'fiche à valider', 'fiches à valider'),
            nombre: vue.aValider.nombre,
            detail: plusAncienne
              ? `la plus ancienne attend ${plusAncienne.texte}${vue.aValider.depuisPlusDe24h > 0 ? ` · ${vue.aValider.depuisPlusDe24h} depuis plus de 24 h` : ''}`
              : '',
            attention: vue.aValider.depuisPlusDe24h > 0,
            geste: 'Valider',
            chemin: 'valider',
          },
          {
            cle: 'candidatures',
            titre: 'relais en attente d’activation',
            nombre: vue.relais.enAttente,
            detail: 'à activer, ou origine à vérifier pour un ancien compte',
            geste: 'Traiter',
            chemin: 'candidatures',
          },
          {
            cle: 'corrections',
            titre: pluriel(
              nCorrections,
              'correction d’école à relire',
              'corrections d’école à relire',
            ),
            nombre: nCorrections,
            panne: corrections === 'panne',
            detail:
              corrections === 'panne'
                ? 'ne se lisent pas pour l’instant'
                : 'proposées par les écoles, rien n’est publié avant ta décision',
            geste: 'Relire',
            chemin: 'corrections',
          },
          {
            cle: 'messages',
            titre: pluriel(nMessages, 'message reçu', 'messages reçus'),
            nombre: nMessages,
            panne: messages === 'panne',
            detail:
              messages === null || messages === 'panne'
                ? 'ne se lisent pas pour l’instant'
                : messages.detail,
            attention: messages !== null && messages !== 'panne' && messages.attention,
            geste: 'Lire',
            chemin: 'demandes',
          },
          {
            cle: 'renvoyees',
            titre: pluriel(
              renvoyees?.nombre ?? null,
              'fiche renvoyée aux relais',
              'fiches renvoyées aux relais',
            ),
            nombre: renvoyees?.nombre ?? null,
            detail: renvoyees?.plusAncienne
              ? `la plus ancienne attend son relais ${renvoyees.plusAncienne.texte}`
              : '',
            geste: 'Voir',
            chemin: adresseDeFile('renvoyees'),
          },
          {
            cle: 'paie',
            titre: 'relais à payer',
            nombre: nPaie,
            panne: paie === 'panne',
            detail:
              paie === null || paie === 'panne'
                ? 'la paie ne se lit pas pour l’instant'
                : `${francs(paie.total)} restent dus`,
            geste: 'Payer',
            chemin: 'paie',
          },
          // Ces deux files n'ont pas de repère : cachées quand rien n'attend, mais lues avant de dire « à jour ».
          {
            cle: 'reprendre',
            sansRepere: true,
            titre: pluriel(nReprendre, 'école à reprendre', 'écoles à reprendre'),
            nombre: nReprendre,
            panne: aReprendre === 'panne',
            detail:
              aReprendre === null || aReprendre === 'panne'
                ? 'ne se lisent pas pour l’instant'
                : aReprendre.length === 1
                  ? `${aReprendre[0]!.etablissement} : le dernier responsable est parti, vérifie le prochain contact`
                  : 'le dernier responsable est parti : vérifie le prochain contact',
            attention: nReprendre !== null && nReprendre > 0,
            geste: 'Reprendre',
            chemin:
              Array.isArray(aReprendre) && aReprendre.length === 1 && aReprendre[0]!.siteId
                ? `ecoles/fiche/${aReprendre[0]!.siteId}`
                : 'ecoles',
          },
          {
            cle: 'sante',
            sansRepere: true,
            titre: pluriel(nSignaux, 'signal d’un téléphone', 'signaux des téléphones'),
            nombre: nSignaux,
            panne: signaux === 'panne',
            detail:
              signaux === null || signaux === 'panne'
                ? 'ne se lisent pas pour l’instant'
                : `des relais, ces ${periodeParDefaut} derniers jours`,
            attention: nSignaux !== null && nSignaux > 0,
            geste: 'Lire',
            chemin: 'sante',
          },
        ]
      : [],
  );
  const publiees = zones.reduce((t, z) => t + z.publiees, 0);

  return (
    <>
      <TitreEcran
        titre="Aujourd’hui"
        regles={
          <>
            <p>Ce qui t’attend d’abord, puis les chiffres de la semaine.</p>
            <p>
              Des nombres, jamais un objectif : tu compares à ce que tu sais. Un relais « actif » a
              envoyé une fiche cette semaine ; la dernière ouverture de l’application n’est
              enregistrée nulle part.
            </p>
            <p>
              Les écoles amorcées par NTanova (importées ou ajoutées) ne comptent jamais comme «
              relevées par un relais ». Les jours sont ceux de Pointe-Noire.
            </p>
          </>
        }
      />

      {erreur && (
        <Bandeau ton="erreur" icone="alerte">
          <p>{erreur}</p>
        </Bandeau>
      )}

      {vue === null && !erreur && (
        <p className="m-0 text-muted-foreground" aria-busy="true">
          Chargement…
        </p>
      )}

      {vue && (
        <div className="grid grid-cols-[minmax(0,1fr)] items-start gap-6 lg:grid-cols-[minmax(0,1fr)_280px] lg:gap-7">
          <div className="flex flex-col gap-6">
            <section className="flex flex-col gap-2.5" aria-label="Ce qui t’attend">
              <h2 className={surtitre}>Ce qui t’attend</h2>
              {files.aJour && (
                <Bandeau ton="envoye" icone="coche">
                  <p>
                    <b>Tout est à jour.</b> Aucune fiche, aucun relais, aucun message n’attend de
                    geste.
                  </p>
                </Bandeau>
              )}
              {files.actives.length > 0 && (
                <ul className="m-0 flex list-none flex-col gap-2.5 p-0">
                  {files.actives.map(({ cle, panne, ...file }) => (
                    <Attente key={cle} {...file} ton={panne ? 'neutre' : 'attente'} />
                  ))}
                </ul>
              )}
              {files.reperes.length > 0 && (
                // Les files vides restent en repères : on sait qu'elles ont été lues, sans qu'elles prennent la place.
                <div className="flex flex-col gap-1 rounded-lg bg-muted px-4 py-3">
                  <p className="m-0 text-sm font-bold text-muted-foreground">Rien n’attend</p>
                  <ul
                    aria-label="Rien n’attend"
                    className="m-0 grid list-none gap-x-6 gap-y-1 p-0 text-[15px] text-muted-foreground sm:grid-cols-2"
                  >
                    {files.reperes.map((f) => (
                      <li key={f.cle} className="flex min-h-7 items-baseline gap-2">
                        <span className="w-5 shrink-0 text-center font-serif text-lg font-bold">
                          {f.nombre ?? '–'}
                        </span>
                        <span>
                          {f.titre}
                          {f.nombre === null && <span> · lecture…</span>}
                        </span>
                      </li>
                    ))}
                  </ul>
                </div>
              )}
            </section>

            {pretes !== null && pretes > 0 && (
              <section className="flex flex-col gap-2.5" aria-label="À mettre en ligne">
                <h2 className={surtitre}>À mettre en ligne</h2>
                <ul className="m-0 flex list-none flex-col gap-2.5 p-0">
                  <Attente
                    titre={pretes > 1 ? 'écoles prêtes à publier' : 'école prête à publier'}
                    nombre={pretes}
                    detail="acceptées, pas encore sur ntanova.com"
                    geste="Publier"
                    chemin="ecoles"
                  />
                </ul>
              </section>
            )}

            {(secondFacteurActif || signaux === 0) && (
              <section className="flex flex-col gap-2.5" aria-label="Va bien">
                <h2 className={surtitre}>Va bien</h2>
                <ul className="m-0 flex list-none flex-col gap-1.5 rounded-lg bg-muted px-4 py-3 text-[15px]">
                  {signaux === 0 && (
                    <li>
                      <b>Envois des relais</b> : aucun signal d’échec depuis {periodeParDefaut}{' '}
                      jours
                    </li>
                  )}
                  {secondFacteurActif && (
                    <li>
                      <b>Double vérification</b> : active sur ce compte
                    </li>
                  )}
                </ul>
              </section>
            )}
          </div>

          <section className="flex flex-col gap-2.5" aria-label="Cette semaine">
            <h2 className={surtitre}>Cette semaine</h2>
            <ul className="m-0 flex list-none flex-col gap-2.5 p-0">
              <Chiffre nombre={recusSemaine}>
                <b>relevés reçus</b>
                {essaiSemaine > 0 && <span> · dont {essaiSemaine} du lot d’essai</span>}
              </Chiffre>
              <Chiffre nombre={vue.relais.ontEnvoye7j}>
                <b>relais actifs sur {vue.relais.actifs}</b>
              </Chiffre>
              <Chiffre nombre={ecoles}>
                <b>
                  école{ecoles > 1 ? 's' : ''}, {publiees} publiée{publiees > 1 ? 's' : ''}
                </b>
              </Chiffre>
              <Chiffre nombre={vue.contacts.confirmes7j}>
                <b>
                  contact{vue.contacts.confirmes7j > 1 ? 's' : ''} confirmé
                  {vue.contacts.confirmes7j > 1 ? 's' : ''}
                </b>
              </Chiffre>
            </ul>
          </section>

          {demandes && <DemandesDesFamilles demandes={demandes} />}

          <details className="group rounded-lg border border-border bg-card lg:col-span-2">
            <summary className="flex min-h-12 cursor-pointer list-none items-center gap-2 px-4 text-[15px] font-bold text-primary-strong [&::-webkit-details-marker]:hidden">
              <IconeAdmin
                nom="suivant"
                taille={18}
                className="transition-transform group-open:rotate-90"
              />
              Le détail
            </summary>
            <div className="flex flex-col gap-5 border-t border-border p-4">
              <dl className="m-0 grid gap-x-6 gap-y-1.5 text-[15px] sm:grid-cols-[max-content_1fr] [&_dd]:m-0 [&_dt]:text-muted-foreground">
                <dt>Délai de décision</dt>
                <dd>
                  {vue.decisions.delaiMoyenHeures === null
                    ? '—'
                    : `${String(vue.decisions.delaiMoyenHeures).replace('.', ',')} h`}{' '}
                  en moyenne, sur {vue.decisions.nombre} décision
                  {vue.decisions.nombre > 1 ? 's' : ''} des 30 derniers jours
                </dd>
                <dt>Photo de l’enseigne</dt>
                <dd>
                  {vue.enseigne.avecPhoto} sur {vue.enseigne.total} nouvelles fiches des 30 derniers
                  jours
                </dd>
                <dt>Contacts confirmés</dt>
                <dd>{vue.contacts.confirmesTotal} au total</dd>
              </dl>

              <section className="flex flex-col gap-2" aria-label="Relevés reçus par jour">
                <h3 className="m-0 font-serif text-lg">Relevés reçus par jour</h3>
                <div className={cadreTableau}>
                  <table className={tableau}>
                    <thead>
                      <tr>
                        <th scope="col">Jour</th>
                        <th scope="col">Reçus</th>
                        <th scope="col">Dont lot d’essai</th>
                        <th scope="col">
                          <span className="sr-only">Barre</span>
                        </th>
                      </tr>
                    </thead>
                    <tbody>
                      {[...vue.recusParJour].reverse().map((j) => (
                        <tr key={j.jour}>
                          <th scope="row">{jourLisible(j.jour)}</th>
                          <td>{j.total}</td>
                          <td>{j.essai}</td>
                          <td className="w-2/5" aria-hidden="true">
                            {j.total > 0 && (
                              <span
                                className="block h-2.5 rounded-full bg-primary"
                                style={{ inlineSize: `${(j.total / maximum) * 100}%` }}
                              />
                            )}
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              </section>

              <section className="flex flex-col gap-2" aria-label="Écoles par zone ouverte">
                <h3 className="m-0 font-serif text-lg">Écoles par zone ouverte</h3>
                <div className={cadreTableau}>
                  <table className={tableau}>
                    <thead>
                      <tr>
                        <th scope="col">Zone</th>
                        <th scope="col">Écoles</th>
                        <th scope="col">Publiées</th>
                        <th scope="col">Relevées par un relais</th>
                        <th scope="col">Ajoutées par NTanova</th>
                        <th scope="col">Importées</th>
                      </tr>
                    </thead>
                    <tbody>
                      {zones.map((z) => (
                        <tr key={z.id}>
                          <th scope="row">{z.nom}</th>
                          <td>{z.ecoles}</td>
                          <td>{z.publiees}</td>
                          <td>{z.relevees}</td>
                          <td>{z.ajoutees}</td>
                          <td>{z.importees}</td>
                        </tr>
                      ))}
                      {zones.length === 0 && (
                        <tr>
                          <td colSpan={6} className="text-muted-foreground">
                            Aucune zone n’est ouverte aux relais.
                          </td>
                        </tr>
                      )}
                    </tbody>
                  </table>
                </div>
              </section>
            </div>
          </details>
        </div>
      )}
    </>
  );
}
