/**
 * Le registre de la publication ciblée (ticket 311, essai) : un objet durable à stockage SQLite, seul à écrire. Il garde les
 * pages calculées, les retraits, les tâches et leurs reprises. Chaque calcul prend son numéro d'ordre AVANT de lire la base :
 * une tâche ancienne ou rejouée ne remplace jamais une page plus récente, et un retrait l'emporte sur tout calcul commencé
 * avant lui. Une page n'est remplacée qu'entière, vérifiée, dans une seule transaction.
 */
import { fichesLiees } from '../modele/liens-de-fiches';
import {
  decisionDeService,
  delaiAvantReprise,
  DELAIS_DE_REPRISE_S,
  refusDEcriture,
  type Decision,
  type PageGardee,
} from '../modele/publication';
import type { EnvPublication, EtatObjet } from './environnement';
import { brancher, lireManifeste } from './manifeste';
import { rendreFiche, type FicheCalculee } from './rendu';

const DELAI_D_UN_ESSAI_MS = 20_000;
/** Après un échec définitif, la réparation à la visite attend avant de recommencer. */
const PAUSE_APRES_ECHEC_MS = 60_000;
const TACHES_GARDEES = 500;

export interface DemandeDeService {
  numero: number;
  genre: 'fiche' | 'lienCourt' | 'photos';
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

export interface Evenement {
  type: 'publication' | 'retrait' | 'retablissement';
  numero: number;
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

  constructor(
    private readonly etat: EtatObjet,
    private readonly env: EnvPublication,
  ) {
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
    if (chemin === '/evenement') return Response.json(await this.evenement(corps as Evenement));
    if (chemin === '/reparer') {
      this.reparer((corps as { numero: number }).numero);
      return Response.json({ ok: true });
    }
    if (chemin === '/etat') return Response.json(await this.lisible());
    if (chemin === '/essai') {
      this.panneAPrevoir = (corps as { panne?: string }).panne === 'ecriture';
      return Response.json({ panne: this.panneAPrevoir });
    }
    return new Response(null, { status: 404 });
  }

  async alarm(): Promise<void> {
    brancher(this.env.ASSETS);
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
    await Promise.all(dues.map((t) => this.traiter(t.id)));
    await this.armer();
  }

  // Les événements -------------------------------------------------------------------------------------------------------

  private async evenement({ type, numero }: Evenement): Promise<unknown> {
    if (type === 'retrait') return { recalculees: await this.retirer(numero, 'demande') };
    if (type === 'retablissement') return { recalculees: await this.retablir(numero) };
    const tache = this.publier(numero, 'publication');
    return tache === null ? { refus: 'retiree' } : { tache };
  }

  private publier(numero: number, motif: string): number | null {
    if (this.retiree(numero)) return null;
    const id = this.sql<{ id: number }>(
      `insert into taches (numero, motif, etat, echeance, cree_le) values (?, ?, 'attente', ?, ?) returning id`,
      numero,
      motif,
      Date.now(),
      maintenant(),
    )[0]!.id;
    this.etat.waitUntil(this.traiter(id));
    return id;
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
    this.etat.storage.transactionSync(() => {
      this.sql('update retraits set actif = 0 where numero = ?', numero);
      this.sql(
        `insert into pages (numero, chemin, html, montre, revision, lecture, lue_le) values (?, '', null, '[]', null, 0, ?)
         on conflict (numero) do update set html = null, lue_le = excluded.lue_le`,
        numero,
        maintenant(),
      );
    });
    // Celles qui l'ont perdue au retrait la retrouvent : recalculées même si un calcul plus récent les avait remplacées.
    const aRecalculer = [numero, ...(await this.fichesConstruitesQuiMontrent(numero, true))];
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

  private reparer(numero: number): void {
    const [recente] = this.sql(
      `select 1 from taches where numero = ?
       and (etat in ('attente', 'en_cours') or (etat = 'echec' and fini_le > ?)) limit 1`,
      numero,
      new Date(Date.now() - PAUSE_APRES_ECHEC_MS).toISOString(),
    );
    if (!recente) this.publier(numero, 'page périmée à la visite');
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
      await this.retirer(prise.numero, 'absente de la base');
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
    if (p?.quand != null) await this.etat.storage.setAlarm(Math.max(Date.now() + 50, p.quand));
    else await this.etat.storage.deleteAlarm();
  }

  // Les visites ----------------------------------------------------------------------------------------------------------

  private servir(o: DemandeDeService): ReponseDeService {
    const retiree = this.retiree(o.numero);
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
      compte: { ...this.compte },
      alarme: await this.etat.storage.getAlarm(),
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
