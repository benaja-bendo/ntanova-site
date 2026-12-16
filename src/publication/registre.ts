/**
 * Le registre de la publication ciblée (ticket 311, essai) : un objet durable à stockage SQLite, seul à écrire. Il garde les
 * pages calculées, les retraits, les tâches et leurs reprises. Chaque calcul prend son numéro d'ordre AVANT de lire la base :
 * une tâche ancienne ou rejouée ne remplace jamais une page plus récente, et un retrait l'emporte sur tout calcul commencé
 * avant lui. Une page n'est remplacée qu'entière, vérifiée, dans une seule transaction.
 *
 * Ce qui est à faire vient de la base : chaque décision y écrit une intention numérotée par fiche. Le registre la relève,
 * l'applique si son rang dépasse le dernier appliqué, puis la clôt quand le résultat est acquis. Un accusé perdu la fait
 * relire : elle n'est pas refaite, seulement close.
 */
import { obtenirLecturesDeFiche } from '../infra/index';
import { fichesLiees } from '../modele/liens-de-fiches';
import {
  codeDEchec,
  decisionDImage,
  decisionDeService,
  delaiAvantReprise,
  delaiDuReleve,
  DELAIS_DE_REPRISE_S,
  estRessourceDeFiche,
  refusDEcriture,
  type Decision,
  type GenreDeDemande,
  type Intention,
  type PageGardee,
} from '../modele/publication';
import type { EnvPublication, EtatObjet } from './environnement';
import {
  BudgetDAppels,
  COUT_D_UN_RETABLISSEMENT,
  COUT_D_UNE_TACHE,
  compterLesAppels,
  limiteDAppels,
} from './budget';
import { brancher, lireManifeste } from './manifeste';
import { base, rendreFiche, type FicheCalculee } from './rendu';
import { sourceDe, type SourceDesIntentions } from './source';

const DELAI_D_UN_ESSAI_MS = 20_000;
/** Après un échec définitif, la réparation à la visite attend avant de recommencer. */
const PAUSE_APRES_ECHEC_MS = 60_000;
const TACHES_GARDEES = 500;
/** Les alarmes qui ont travaillé, gardées pour la surveillance (`/etat`) ; les alarmes à vide ne laissent aucune trace. */
const ALARMES_GARDEES = 200;
const RELEVE_PAR_DEFAUT_S = 15;
const ABSENTE = 'absente de la base';

/** Ce qu'a fait le relevé d'une intention. */
export interface Effet {
  numero: number;
  rang: number;
  effet: 'appliquee' | 'ancienne' | 'deja_vue' | 'retiree';
}

export interface DemandeDeService {
  numero: number;
  genre: GenreDeDemande;
  chemin: string;
  construitLe: string;
  /** Les fiches que montre le fichier construit à cette adresse. */
  montre: readonly number[];
}

export interface ReponseDeService {
  decision: Decision;
  chemin?: string;
  html?: string;
  etiquette?: string;
  /** Les fiches que montre ce qui sera servi. */
  montre: readonly number[];
}

interface Prise {
  id: number;
  numero: number;
  essais: number;
  lecture: number;
  lueLe: string;
}

interface LignePage {
  chemin: string;
  html: string | null;
  montre: string;
  revision: string | null;
  lecture: number;
  lue_le: string;
}

const maintenant = () => new Date().toISOString();

export class RegistrePublication {
  private readonly compte = { lignesLues: 0, lignesEcrites: 0, octetsEcrits: 0 };
  private panneAPrevoir = false;
  private readonly source: SourceDesIntentions | null;
  private releveEnCours: Promise<Effet[]> | null = null;
  /** Le budget de l'alarme en cours ; `null` hors alarme (une visite, un essai), où rien n'est différé ni limité. */
  private budget: BudgetDAppels | null = null;

  constructor(
    private readonly etat: EtatObjet,
    private readonly env: EnvPublication,
  ) {
    this.source = sourceDe(env);
    void etat.blockConcurrencyWhile(async () => {
      this.creerTables();
      // Après un redémarrage, les tâches interrompues retrouvent leur alarme.
      await this.armer();
    });
  }

  async fetch(request: Request): Promise<Response> {
    brancher(this.env.ASSETS);
    const chemin = new URL(request.url).pathname;
    const corps: unknown = request.method === 'POST' ? await request.json() : null;
    if (chemin === '/servir') return Response.json(this.servir(corps as DemandeDeService));
    if (chemin === '/images')
      return Response.json(this.jugerImage(corps as { numeros: number[]; construitLe: string }));
    if (chemin === '/relever') return Response.json(await this.relever());
    if (chemin === '/reveiller') {
      await this.armer();
      return Response.json({ ok: true });
    }
    if (chemin === '/reparer') {
      const { numero, attendre } = corps as { numero: number; attendre?: boolean };
      const tache = this.reparer(numero);
      if (attendre && tache) await tache.fin;
      return Response.json({ ok: true });
    }
    if (chemin === '/etat') return Response.json(await this.lisible());
    if (chemin === '/essai') {
      this.panneAPrevoir = (corps as { panne?: string }).panne === 'ecriture';
      return Response.json({ panne: this.panneAPrevoir });
    }
    return new Response(null, { status: 404 });
  }

  /**
   * Une alarme est petite (ticket 316, lot 3c) : elle relève la file si l'heure est venue, puis recalcule les pages une à une tant
   * que son budget d'appels le permet, puis clôt ce qu'elle peut. Tout ce qu'elle laisse reprend à l'alarme suivante, armée aussitôt.
   * Un retrait ne passe jamais après un calcul : il est posé au relevé, avant toute page.
   */
  async alarm(): Promise<void> {
    brancher(this.env.ASSETS);
    const budget = new BudgetDAppels(limiteDAppels(this.env));
    const debut = Date.now();
    let erreur: string | null = null;
    this.budget = budget;
    try {
      await compterLesAppels(budget, async () => {
        if (this.source && Date.now() >= this.etatDuReleve().prochain) await this.relever(true);
        const instant = Date.now();
        for (const t of this.sql<{ id: number; numero: number; essais: number }>(
          `select id, numero, essais from taches where etat = 'en_cours' and echeance <= ?`,
          instant,
        ))
          this.echouer(t, 'interrompue ou trop longue');
        const dues = this.sql<{ id: number }>(
          `select id from taches where etat = 'attente' and echeance <= ? order by id`,
          instant,
        );
        for (const t of dues) {
          // Une page recalculée coûte jusqu'à une trentaine d'appels : la suivante attend l'alarme d'après.
          if (!budget.neuf && budget.restant < COUT_D_UNE_TACHE) break;
          await this.traiter(t.id);
        }
        await this.acquitter();
      });
    } catch (e) {
      erreur = codeDEchec(e instanceof Error ? e.message : String(e));
      console.warn(`publication : alarme en échec : ${erreur}`);
    } finally {
      this.budget = null;
    }
    this.noterAlarme(budget, Date.now() - debut, erreur);
    await this.armer();
  }

  /** Une ligne par alarme qui a travaillé : ce que la surveillance lit pour dire le plus d'appels qu'une alarme ait faits. */
  private noterAlarme(b: BudgetDAppels, ms: number, erreur: string | null): void {
    if (b.taches + b.intentions + b.accuses === 0 && erreur === null) return;
    const [ligne] = this.sql<{ id: number }>(
      `insert into alarmes (le, appels, taches, intentions, accuses, ms, erreur) values (?, ?, ?, ?, ?, ?, ?) returning id`,
      maintenant(),
      b.appels,
      b.taches,
      b.intentions,
      b.accuses,
      ms,
      erreur,
    );
    this.sql('delete from alarmes where id <= ?', ligne!.id - ALARMES_GARDEES);
    console.log(
      `publication : alarme ${JSON.stringify({ appels: b.appels, taches: b.taches, intentions: b.intentions, accuses: b.accuses, ms })}`,
    );
  }

  // Les intentions -------------------------------------------------------------------------------------------------------

  /** Un seul relevé à la fois : l'alarme et un réveil ne s'entremêlent pas. */
  private relever(dansLAlarme = false): Promise<Effet[]> {
    this.releveEnCours ??= this.releverUneFois(dansLAlarme).finally(
      () => (this.releveEnCours = null),
    );
    return this.releveEnCours;
  }

  private async releverUneFois(dansLAlarme: boolean): Promise<Effet[]> {
    if (!this.source) return [];
    const effets: Effet[] = [];
    const intervalle = Number(this.env.PUBLICATION_RELEVE_S ?? RELEVE_PAR_DEFAUT_S) * 1000;
    let erreur: string | null = null;
    try {
      // La source fournit au plus une intention ouverte par école. Garder la série et
      // le délai de reprise du lot, même si seules certaines écoles restent à traiter.
      for (const i of await this.source.lire()) {
        // Dans une alarme, ce qui dépasserait le budget reste ouvert à la source : elle le représentera, rien n'est clos ici.
        if (
          dansLAlarme &&
          this.budget &&
          i.genre === 'retablissement' &&
          this.budget.restant < COUT_D_UN_RETABLISSEMENT
        )
          continue;
        try {
          effets.push(await this.appliquer(i));
          if (this.budget) this.budget.intentions += 1;
        } catch (e) {
          const code = codeDEchec(e instanceof Error ? e.message : String(e));
          erreur ??= `intention:${code}`;
          console.warn(`publication : intention ${i.numero} rang ${i.rang} en échec : ${code}`);
        }
      }
    } catch (e) {
      erreur = codeDEchec(e instanceof Error ? e.message : String(e));
    }
    if (erreur === null) {
      this.sql(
        'update releve set echecs = 0, erreur = null, reussi_le = ?, prochain = ? where id = 1',
        maintenant(),
        Date.now() + delaiDuReleve(0, intervalle),
      );
    } else {
      const echecs = this.etatDuReleve().echecs + 1;
      this.sql(
        'update releve set echecs = ?, erreur = ?, prochain = ? where id = 1',
        echecs,
        erreur,
        Date.now() + delaiDuReleve(echecs, intervalle),
      );
      console.warn(`publication : relevé en échec (${echecs}) : ${erreur}`);
    }
    await this.acquitter();
    // Dans l'alarme, c'est elle qui arme, une seule fois, après avoir noté son travail.
    if (!dansLAlarme) await this.armer();
    return effets;
  }

  /**
   * L'identité et le rang viennent de la base. Une intention plus ancienne que la dernière appliquée est close sans effet ;
   * la même, relue parce que l'accusé s'est perdu, n'est pas refaite. Le rang n'est noté qu'une fois le geste posé : une
   * interruption avant le fait simplement rejouer, et tous les gestes le supportent.
   */
  private async appliquer({ id, numero, rang, genre, revision }: Intention): Promise<Effet> {
    const [vue] = this.sql<{ rang: number }>('select rang from appliques where numero = ?', numero);
    if (vue && rang < vue.rang) {
      await this.clore(id, 'faite', null);
      return { numero, rang, effet: 'ancienne' };
    }
    if (vue && rang === vue.rang) {
      this.sql('update appliques set accuse = 0 where numero = ?', numero);
      return { numero, rang, effet: 'deja_vue' };
    }
    const depuis = this.suivant();
    let effet: Effet['effet'] = 'appliquee';
    let etat = 'en_cours';
    if (genre === 'retrait') {
      await this.retirer(numero, 'demande');
      etat = 'faite';
      this.noter(numero, rang, id, etat, depuis, revision);
    } else if (genre === 'retablissement') {
      await this.retablir(numero);
      this.noter(numero, rang, id, etat, depuis, revision);
    } else {
      // Une publication ne lève pas un retrait demandé ; seulement le constat d'une absence, que la base contredit.
      this.sql('update retraits set actif = 0 where numero = ? and motif = ?', numero, ABSENTE);
      this.noter(numero, rang, id, etat, depuis, revision);
      if (this.publier(numero, 'publication') === null) {
        effet = 'retiree';
        this.sql("update appliques set etat = 'faite' where numero = ?", numero);
      }
    }
    return { numero, rang, effet };
  }

  private noter(
    numero: number,
    rang: number,
    intention: string,
    etat: string,
    depuis: number,
    revision: string | null,
  ) {
    this.sql(
      `insert into appliques (numero, rang, intention, etat, depuis, revision, erreur, accuse) values (?, ?, ?, ?, ?, ?, null, 0)
       on conflict (numero) do update set rang = excluded.rang, intention = excluded.intention, etat = excluded.etat,
         depuis = excluded.depuis, revision = excluded.revision, erreur = null, accuse = 0`,
      numero,
      rang,
      intention,
      etat,
      depuis,
      revision,
    );
  }

  /**
   * Clôt à la source ce qui est acquis : une page lue après l'intention, ou la fiche fermée depuis ; l'abandon après les
   * essais prévus. Une tâche disparue est reprise.
   */
  private async acquitter(): Promise<void> {
    if (!this.source) return;
    for (const a of this.sql<{ numero: number; depuis: number }>(
      "select numero, depuis from appliques where etat = 'en_cours'",
    )) {
      const acquise = this.sql(
        `select 1 from pages p join appliques a on a.numero = p.numero
         where p.numero = ? and p.lecture > ? and p.html is not null and p.revision is a.revision
         union all select 1 from retraits where numero = ? and actif = 1 and seq > ?`,
        a.numero,
        a.depuis,
        a.numero,
        a.depuis,
      );
      if (acquise.length > 0) {
        this.sql("update appliques set etat = 'faite' where numero = ?", a.numero);
        continue;
      }
      const [derniere] = this.sql<{ etat: string; erreur: string | null; lecture: number | null }>(
        'select etat, erreur, lecture from taches where numero = ? order by id desc limit 1',
        a.numero,
      );
      if (derniere && ['attente', 'en_cours'].includes(derniere.etat)) continue;
      if (derniere?.etat === 'echec' && (derniere.lecture ?? 0) > a.depuis)
        this.sql(
          "update appliques set etat = 'abandonnee', erreur = ? where numero = ?",
          codeDEchec(derniere.erreur ?? ''),
          a.numero,
        );
      else if (this.publier(a.numero, 'reprise de l’intention') === null)
        this.sql("update appliques set etat = 'faite' where numero = ?", a.numero);
    }
    // Réserver avant le premier await : les calculs qui finissent en parallèle
    // ne renvoient pas tout le stock. -1 = envoi sans confirmation, jamais un succès.
    // Après panne ou interruption, la source représente chaque intention encore
    // ouverte et appliquer remet son accusé à 0, sans rejouer le geste.
    // Dans une alarme, chaque accusé est un appel : pas plus que le budget n'en laisse, le reste attend l'alarme suivante.
    const permis = this.budget ? Math.min(20, this.budget.restant) : 20;
    if (permis <= 0) return;
    for (const a of this.sql<{
      numero: number;
      intention: string;
      etat: 'faite' | 'abandonnee';
      erreur: string | null;
    }>(
      `update appliques set accuse = -1 where numero in (
         select numero from appliques where etat <> 'en_cours' and accuse = 0 order by depuis limit ?
       ) returning numero, intention, etat, erreur`,
      permis,
    )) {
      if (await this.clore(a.intention, a.etat, a.erreur)) {
        if (this.budget) this.budget.accuses += 1;
        this.sql(
          'update appliques set accuse = 1 where numero = ? and intention = ?',
          a.numero,
          a.intention,
        );
      }
    }
  }

  /** Un accusé qui n’arrive pas est repris à la prochaine présentation. */
  private async clore(id: string, issue: 'faite' | 'abandonnee', erreur: string | null) {
    try {
      await this.source!.clore(id, issue, erreur);
      return true;
    } catch {
      console.warn(`publication : accusé non reçu pour ${id}`);
      return false;
    }
  }

  /**
   * Inscrit le calcul d'une page. Dans une alarme, il attend son tour (la boucle de l'alarme le prend quand son budget le permet) ;
   * partout ailleurs (une visite qui répare une page, un relevé demandé), il part aussitôt, comme avant. `fin` se résout alors
   * avec le calcul ; différé, elle se résout tout de suite : personne n'attend une page que l'alarme calculera.
   */
  private publier(
    numero: number,
    motif: string,
    immediat = this.budget === null,
  ): { fin: Promise<void> } | null {
    if (this.retiree(numero)) return null;
    const id = this.sql<{ id: number }>(
      `insert into taches (numero, motif, etat, echeance, cree_le) values (?, ?, 'attente', ?, ?) returning id`,
      numero,
      motif,
      Date.now(),
      maintenant(),
    )[0]!.id;
    if (!immediat) return { fin: Promise.resolve() };
    const fin = this.traiter(id);
    this.etat.waitUntil(fin);
    return { fin };
  }

  /** Le retrait est posé d'abord, sans attendre : aucune lecture ni aucun calcul ne passe avant lui. */
  private async retirer(numero: number, motif: string): Promise<number[]> {
    const aRecalculer = new Set<number>();
    this.etat.storage.transactionSync(() => {
      const seq = this.suivant();
      this.sql(
        `insert into retraits (numero, seq, actif, motif, le) values (?, ?, 1, ?, ?)
         on conflict (numero) do update set seq = excluded.seq, actif = 1, motif = excluded.motif, le = excluded.le`,
        numero,
        seq,
        motif,
        maintenant(),
      );
      this.sql(
        `update taches set etat = 'annulee', fini_le = ? where numero = ? and etat in ('attente', 'en_cours')`,
        maintenant(),
        numero,
      );
      this.sql('update pages set html = null where numero = ?', numero);
      for (const p of this.sql<{ numero: number; montre: string }>(
        'select numero, montre from pages where numero <> ? and html is not null',
        numero,
      ))
        if ((JSON.parse(p.montre) as number[]).includes(numero)) {
          this.sql('update pages set html = null where numero = ?', p.numero);
          aRecalculer.add(p.numero);
        }
    });
    for (const n of await this.fichesConstruitesQuiMontrent(numero)) aRecalculer.add(n);
    for (const n of aRecalculer) this.publier(n, `retrait de ${numero}`);
    return [...aRecalculer];
  }

  /** Seul geste qui lève un retrait. La fiche ne revient qu'une fois recalculée : jamais le fichier d'avant. */
  private async retablir(numero: number): Promise<number[]> {
    // Après recalcul sans l'école retirée, montre ne contient plus le lien. Retrouver les
    // dépendances absentes du manifeste avant de lever le retrait, y compris après redémarrage.
    const aRecalculer = [numero, ...(await this.fichesConstruitesQuiMontrent(numero, true))];
    const candidates = new Set(
      this.sql<{ numero: number }>(
        `select numero from pages union select numero from taches where etat in ('attente','en_cours')`,
      ).map((p) => p.numero),
    );
    for (const n of aRecalculer) candidates.delete(n);
    const b = base();
    if (b && candidates.size) {
      const lectures = await obtenirLecturesDeFiche();
      const controle = new AbortController();
      try {
        aRecalculer.push(
          ...(await dansLeDelai(
            lectures.lireVoisinesAuRetour(
              b,
              numero,
              candidates,
              new Set(this.retirees()),
              controle.signal,
            ),
            DELAI_D_UN_ESSAI_MS,
          )),
        );
      } finally {
        // La course seule laisserait les lectures expirées continuer au relevé suivant.
        controle.abort();
      }
    }
    this.etat.storage.transactionSync(() => {
      const instant = maintenant();
      // Garde l'instant du rétablissement (y compris si retrait + rétablissement se sont enchaînés avant le relevé).
      const maj = this.sql(
        'update retraits set actif = 0, le = ? where numero = ? returning numero',
        instant,
        numero,
      );
      if (maj.length === 0)
        this.sql(
          `insert into retraits (numero, seq, actif, motif, le) values (?, ?, 0, 'retablissement', ?)`,
          numero,
          this.suivant(),
          instant,
        );
      this.sql(
        `insert into pages (numero, chemin, html, montre, revision, lecture, lue_le) values (?, '', null, '[]', null, 0, ?)
         on conflict (numero) do update set html = null, lue_le = excluded.lue_le`,
        numero,
        instant,
      );
    });
    for (const n of aRecalculer) this.publier(n, `rétablissement de ${numero}`);
    return aRecalculer;
  }

  /** Les fiches construites qui montrent celle-ci ; sauf `toutes`, celles qu'aucun calcul plus récent n'a remplacées. */
  private async fichesConstruitesQuiMontrent(numero: number, toutes = false): Promise<number[]> {
    const { pages, construitLe } = await lireManifeste();
    return Object.values(pages)
      .filter((p) => p.genre === 'fiche' && !p.renvoi && p.numero !== numero)
      .filter((p) => p.montre.includes(numero))
      .map((p) => p.numero)
      .filter((n) => {
        if (toutes) return true;
        const [gardee] = this.sql<{ lue_le: string }>(
          'select lue_le from pages where numero = ?',
          n,
        );
        return !gardee || gardee.lue_le <= construitLe;
      });
  }

  private reparer(numero: number): { fin: Promise<void> } | null {
    const [recente] = this.sql(
      `select 1 from taches where numero = ?
       and (etat in ('attente', 'en_cours') or (etat = 'echec' and fini_le > ?)) limit 1`,
      numero,
      new Date(Date.now() - PAUSE_APRES_ECHEC_MS).toISOString(),
    );
    return recente ? null : this.publier(numero, 'page périmée à la visite', true);
  }

  // Le traitement --------------------------------------------------------------------------------------------------------

  private prendre(id: number): Prise | null {
    return this.etat.storage.transactionSync(() => {
      const [t] = this.sql<{ numero: number; essais: number }>(
        `select numero, essais from taches where id = ? and etat = 'attente'`,
        id,
      );
      if (!t) return null;
      const essais = t.essais + 1;
      // Le numéro d'ordre est pris avant toute lecture de la base.
      const lecture = this.suivant();
      this.sql(
        `update taches set etat = 'en_cours', essais = ?, echeance = ?, lecture = ?, erreur = null where id = ?`,
        essais,
        Date.now() + DELAI_D_UN_ESSAI_MS,
        lecture,
        id,
      );
      return { id, numero: t.numero, essais, lecture, lueLe: maintenant() };
    });
  }

  private async traiter(id: number): Promise<void> {
    const prise = this.prendre(id);
    if (!prise) return;
    if (this.budget) this.budget.taches += 1;
    await this.armer();
    const debut = Date.now();
    try {
      const fiche = await dansLeDelai(
        rendreFiche(this.env, this.etat, prise.numero, this.retirees()),
        DELAI_D_UN_ESSAI_MS,
      );
      if (fiche === null) await this.constaterAbsence(prise, Date.now() - debut);
      else this.ecrire(prise, fiche, Date.now() - debut);
    } catch (e) {
      this.echouer(prise, e instanceof Error ? e.message : String(e));
    }
    await this.acquitter();
    await this.armer();
  }

  /**
   * La base ne publie plus cette fiche : un retrait constaté, fermé jusqu'à un rétablissement explicite. Comme une page, ce
   * constat ne compte que s'il est encore le plus récent : jamais après un retrait ou une page plus récente. Tant qu'un autre
   * calcul doit encore lire la base, la fiche est seulement fermée (503) : c'est lui qui décidera.
   */
  private async constaterAbsence(prise: Prise, renduMs: number): Promise<void> {
    if (!this.toujoursEnCours(prise)) return;
    const [page] = this.sql<{ lecture: number }>(
      'select lecture from pages where numero = ?',
      prise.numero,
    );
    const depassee = page !== undefined && page.lecture > prise.lecture;
    const relue =
      this.sql(
        `select 1 from taches where numero = ? and id <> ?
         and (etat = 'attente' or (etat = 'en_cours' and lecture > ?)) limit 1`,
        prise.numero,
        prise.id,
        prise.lecture,
      ).length > 0;
    // Aucune attente entre ces lectures et le retrait : rien ne peut s'intercaler.
    if (!depassee && !relue) {
      await this.retirer(prise.numero, ABSENTE);
      return;
    }
    this.etat.storage.transactionSync(() => {
      if (!depassee)
        this.sql(
          `insert into pages (numero, chemin, html, montre, revision, lecture, lue_le)
           values (?, '', null, '[]', null, ?, ?)
           on conflict (numero) do update set html = null, lecture = excluded.lecture, lue_le = excluded.lue_le`,
          prise.numero,
          prise.lecture,
          prise.lueLe,
        );
      this.sql(
        `update taches set etat = 'ecartee', erreur = ?, fini_le = ?, rendu_ms = ? where id = ?`,
        'absence dépassée par un autre calcul',
        maintenant(),
        renduMs,
        prise.id,
      );
    });
  }

  /** Faux : annulée par un retrait, ou reprise entre-temps ; ce calcul ne compte plus. */
  private toujoursEnCours(prise: Prise): boolean {
    const [t] = this.sql<{ etat: string; essais: number }>(
      'select etat, essais from taches where id = ?',
      prise.id,
    );
    return t?.etat === 'en_cours' && t.essais === prise.essais;
  }

  /** Écrit la page entière et clôt la tâche, ou rien du tout. */
  private ecrire(prise: Prise, fiche: FicheCalculee, renduMs: number): void {
    const montre = fichesLiees(fiche.html);
    const octets = new TextEncoder().encode(fiche.html).length;
    this.etat.storage.transactionSync(() => {
      if (!this.toujoursEnCours(prise)) return;
      const [retrait] = this.sql<{ seq: number; actif: number }>(
        'select seq, actif from retraits where numero = ?',
        prise.numero,
      );
      const [page] = this.sql<{ lecture: number }>(
        'select lecture from pages where numero = ?',
        prise.numero,
      );
      const refus = refusDEcriture({
        retrait: retrait ? { seq: retrait.seq, actif: retrait.actif === 1 } : null,
        lecture: prise.lecture,
        lectureEcrite: page?.lecture ?? null,
        montre,
        retirees: new Set(this.retirees()),
      });
      // Une fiche retirée pendant le calcul : à refaire sans elle.
      if (refus === 'montre-une-retiree') throw new Error('montre une fiche retirée');
      if (refus) {
        this.sql(
          'update taches set etat = ?, erreur = ?, fini_le = ?, rendu_ms = ? where id = ?',
          refus === 'retiree' ? 'annulee' : 'ecartee',
          refus,
          maintenant(),
          renduMs,
          prise.id,
        );
        return;
      }
      // Le rendu et sa relecture peuvent provenir du même instant périmé. La décision fait foi.
      const [attendue] = this.sql<{ revision: string | null }>(
        "select revision from appliques where numero = ? and etat = 'en_cours'",
        prise.numero,
      );
      if (attendue && attendue.revision !== fiche.revision)
        throw new Error('révision différente de la décision');
      this.sql(
        `insert into pages (numero, chemin, html, montre, revision, lecture, lue_le) values (?, ?, ?, ?, ?, ?, ?)
         on conflict (numero) do update set chemin = excluded.chemin, html = excluded.html, montre = excluded.montre,
           revision = excluded.revision, lecture = excluded.lecture, lue_le = excluded.lue_le`,
        prise.numero,
        fiche.chemin,
        fiche.html,
        JSON.stringify(montre),
        fiche.revision,
        prise.lecture,
        prise.lueLe,
      );
      if (this.panneAPrevoir) {
        this.panneAPrevoir = false;
        throw new Error('panne simulée pendant l’écriture');
      }
      this.sql(
        `update taches set etat = 'faite', fini_le = ?, rendu_ms = ?, octets = ? where id = ?`,
        maintenant(),
        renduMs,
        octets,
        prise.id,
      );
      this.compte.octetsEcrits += octets;
      this.sql(
        `delete from taches where etat in ('faite', 'ecartee', 'annulee') and id <= ?`,
        prise.id - TACHES_GARDEES,
      );
    });
  }

  private echouer(t: { id: number; numero: number; essais: number }, erreur: string): void {
    const delai = delaiAvantReprise(t.essais, this.delais());
    this.sql(
      `update taches set etat = ?, erreur = ?, echeance = ?, fini_le = ?
       where id = ? and etat = 'en_cours' and essais = ?`,
      delai === null ? 'echec' : 'attente',
      erreur.slice(0, 300),
      delai === null ? null : Date.now() + delai,
      delai === null ? maintenant() : null,
      t.id,
      t.essais,
    );
    console.warn(
      `publication : tâche ${t.id} (fiche ${t.numero}), essai ${t.essais} : ${erreur.slice(0, 200)}` +
        (delai === null ? ' — abandonnée' : ''),
    );
  }

  private async armer(): Promise<void> {
    const [p] = this.sql<{ quand: number | null }>(
      `select min(echeance) as quand from taches where etat in ('attente', 'en_cours')`,
    );
    // Avec une source, l'alarme bat toujours : c'est elle qui relève les décisions, sans que personne n'appelle.
    const quand = [p?.quand, this.source ? this.etatDuReleve().prochain : null].filter(
      (q) => q != null,
    );
    if (quand.length > 0)
      await this.etat.storage.setAlarm(Math.max(Date.now() + 50, Math.min(...quand)));
    else await this.etat.storage.deleteAlarm();
  }

  // Les visites ----------------------------------------------------------------------------------------------------------

  private servir(o: DemandeDeService): ReponseDeService {
    const [retrait] = this.sql<{ actif: number; le: string }>(
      'select actif, le from retraits where numero = ?',
      o.numero,
    );
    const retiree = retrait?.actif === 1;
    if (estRessourceDeFiche(o.genre) || o.genre === 'photos') {
      if (retiree) return { decision: 'retiree', montre: [] };
      // Une ressource statique ou une page de photos construite avant un retrait ou un rétablissement ne se ressert jamais.
      if (retrait && retrait.le > o.construitLe) return { decision: 'perimee', montre: [] };
      return { decision: 'construite', montre: [] };
    }
    const [page] =
      o.genre === 'fiche'
        ? this.sql<LignePage>(
            'select chemin, html, montre, revision, lecture, lue_le from pages where numero = ?',
            o.numero,
          )
        : [];
    const gardee: PageGardee | null = page
      ? {
          chemin: page.chemin,
          lueLe: page.lue_le,
          avecHtml: page.html !== null,
          montre: JSON.parse(page.montre) as number[],
        }
      : null;
    const decision = decisionDeService({
      retiree,
      chemin: o.chemin,
      gardee,
      construiteLe: o.construitLe,
      montreDansLaConstruction: o.montre,
      retirees: this.retireesParmi([...o.montre, ...(gardee?.montre ?? [])]),
    });
    if (decision === 'perimee' && o.genre === 'fiche') this.reparer(o.numero);
    if (decision === 'calculee')
      return {
        decision,
        html: page!.html!,
        etiquette: `W/"${page!.lecture}-${page!.revision ?? ''}"`,
        montre: gardee!.montre,
      };
    if (decision === 'deplacee') return { decision, chemin: page!.chemin, montre: gardee!.montre };
    return { decision, montre: o.montre };
  }

  /** Pour une image, ce que disent les retraits et rétablissements de ses écoles ; un retrait de l'image seule n'y est pas. */
  private jugerImage(o: { numeros: readonly number[]; construitLe: string }): {
    decision: Decision;
  } {
    return {
      decision: decisionDImage(
        o.numeros.map((n) => {
          const [r] = this.sql<{ actif: number; le: string }>(
            'select actif, le from retraits where numero = ?',
            n,
          );
          return {
            retiree: r?.actif === 1,
            retablieDepuis: r !== undefined && r.actif !== 1 && r.le > o.construitLe,
          };
        }),
      ),
    };
  }

  // Le stockage ----------------------------------------------------------------------------------------------------------

  private creerTables(): void {
    for (const requete of [
      'create table if not exists sequence (id integer primary key check (id = 1), valeur integer not null)',
      'insert or ignore into sequence (id, valeur) values (1, 0)',
      `create table if not exists pages (numero integer primary key, chemin text not null, html text,
         montre text not null, revision text, lecture integer not null, lue_le text not null)`,
      `create table if not exists retraits (numero integer primary key, seq integer not null,
         actif integer not null, motif text not null, le text not null)`,
      `create table if not exists taches (id integer primary key autoincrement, numero integer not null,
         motif text not null, etat text not null, essais integer not null default 0, echeance integer,
         lecture integer, erreur text, cree_le text not null, fini_le text, rendu_ms integer, octets integer)`,
      `create table if not exists appliques (numero integer primary key, rang integer not null, intention text not null,
         etat text not null, depuis integer not null, revision text, erreur text, accuse integer not null)`,
      // Gardé ici : l'objet est évincé entre deux battements, sa mémoire ne retient ni l'échec ni la pause.
      `create table if not exists releve (id integer primary key check (id = 1), prochain integer not null,
         echecs integer not null, reussi_le text, erreur text)`,
      'insert or ignore into releve (id, prochain, echecs) values (1, 0, 0)',
      // Une ligne par alarme qui a travaillé (lot 3c) : ce que la surveillance lit, jamais ce que la publication décide.
      `create table if not exists alarmes (id integer primary key autoincrement, le text not null, appels integer not null,
         taches integer not null, intentions integer not null, accuses integer not null, ms integer not null, erreur text)`,
    ])
      this.sql(requete);
  }

  private sql<T>(requete: string, ...valeurs: unknown[]): T[] {
    const curseur = this.etat.storage.sql.exec(requete, ...valeurs);
    const lignes = curseur.toArray() as T[];
    this.compte.lignesLues += curseur.rowsRead;
    this.compte.lignesEcrites += curseur.rowsWritten;
    return lignes;
  }

  private etatDuReleve(): {
    prochain: number;
    echecs: number;
    reussiLe: string | null;
    erreur: string | null;
  } {
    return this.sql<{
      prochain: number;
      echecs: number;
      reussiLe: string | null;
      erreur: string | null;
    }>('select prochain, echecs, reussi_le as reussiLe, erreur from releve where id = 1')[0]!;
  }

  private suivant(): number {
    return this.sql<{ valeur: number }>(
      'update sequence set valeur = valeur + 1 where id = 1 returning valeur',
    )[0]!.valeur;
  }

  private retiree(numero: number): boolean {
    return this.sql('select 1 from retraits where numero = ? and actif = 1', numero).length > 0;
  }

  private retirees(): number[] {
    return this.sql<{ numero: number }>('select numero from retraits where actif = 1').map(
      (l) => l.numero,
    );
  }

  private retireesParmi(numeros: readonly number[]): Set<number> {
    if (numeros.length === 0) return new Set();
    return new Set(
      this.sql<{ numero: number }>(
        'select numero from retraits where actif = 1 and numero in (select value from json_each(?))',
        JSON.stringify(numeros),
      ).map((l) => l.numero),
    );
  }

  private delais(): number[] {
    const regles = this.env.PUBLICATION_DELAIS;
    return regles ? regles.split(',').map(Number) : DELAIS_DE_REPRISE_S;
  }

  private async lisible(): Promise<unknown> {
    // Ces lectures d'observation ne sont pas comptées : le compte ne dit que le travail de publier et de servir.
    const voir = (requete: string) => this.etat.storage.sql.exec(requete).toArray();
    return {
      seq: (voir('select valeur from sequence where id = 1') as { valeur: number }[])[0]!.valeur,
      retraits: voir('select numero, seq, actif, motif, le from retraits order by seq'),
      pages: voir(
        'select numero, chemin, revision, lecture, lue_le, length(cast(html as blob)) as octets from pages order by numero',
      ),
      taches: voir(
        `select id, numero, motif, etat, essais, erreur, cree_le, fini_le, rendu_ms, octets
         from taches order by id desc limit 100`,
      ),
      appliques: voir('select numero, rang, etat, erreur, accuse from appliques order by numero'),
      // Toutes les tâches, pas seulement les cent dernières : ce qui reste à faire se lit ici.
      tachesParEtat: voir('select etat, count(*) as n from taches group by etat order by etat'),
      releves: this.source
        ? (voir(
            'select echecs, reussi_le as reussiLe, prochain, erreur from releve where id = 1',
          )[0] as object)
        : null,
      compte: { ...this.compte },
      alarme: await this.etat.storage.getAlarm(),
      // Lot 3c : de quoi dire si la publication va bien, sans rien décider ni lire de la base.
      maintenant: Date.now(),
      source: this.source !== null,
      limiteDAppels: limiteDAppels(this.env),
      alarmes: voir(
        'select id, le, appels, taches, intentions, accuses, ms, erreur from alarmes order by id desc limit 30',
      ),
      alarmesMax: voir(
        'select coalesce(max(appels), 0) as appels, count(*) as nombre from alarmes',
      )[0],
      construitLe: await lireManifeste().then(
        (m) => m.construitLe,
        () => null,
      ),
    };
  }
}

/** Une base muette pendant le calcul donne une erreur, pas une attente sans fin. */
function dansLeDelai<T>(promesse: Promise<T>, ms: number): Promise<T> {
  let minuterie: ReturnType<typeof setTimeout> | undefined;
  const echeance = new Promise<never>((_, rejeter) => {
    minuterie = setTimeout(() => rejeter(new Error('calcul trop long')), ms);
  });
  return Promise.race([promesse, echeance]).finally(() => clearTimeout(minuterie));
}
