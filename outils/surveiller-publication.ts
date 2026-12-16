#!/usr/bin/env node
/**
 * Lot 3c (ticket 316) : la publication ciblée va-t-elle bien ? UNE commande, en LECTURE SEULE : elle ne fait que des GET, ne décide
 * rien, ne lit pas la base (la clé publique seulement, si on la donne, pour comparer une fiche) et n'écrit nulle part.
 *
 *   PUBLICATION_ADRESSE=https://publication-essai.ntanova.com PUBLICATION_SECRET=… \
 *     node outils/surveiller-publication.ts [--fiche /ecoles/<nom>-<numéro>/] [--json]
 *
 * `PUBLICATION_SECRET` se lit dans l'environnement ; il n'est ni affiché, ni gardé, ni mis dans une adresse. Avec `--fiche`, et si
 * `PUBLIC_SUPABASE_URL` et `PUBLIC_SUPABASE_PUBLISHABLE_KEY` sont posées (valeurs publiques du site), la révision d'horaires servie
 * est comparée à celle de la base.
 *
 * Sortie : « OK », « ATTENTION » ou « PANNE » en première ligne, puis une ligne par constat ; code de sortie 0, 1 ou 2.
 * Les seuils sont ceux de B-SEANCE.md, fixés avant les mesures : un relevé de moins de 60 s est sain, de plus de 180 s en panne ;
 * une tâche en attente depuis plus de 300 s ou en cours depuis plus de 120 s est suspecte ; une alarme ne dépasse pas sa limite.
 */

export interface EtatDuRegistre {
  maintenant: number;
  source: boolean;
  alarme: number | null;
  releves: {
    echecs: number;
    reussiLe: string | null;
    prochain: number;
    erreur: string | null;
  } | null;
  taches: {
    id: number;
    numero: number;
    etat: string;
    cree_le: string;
    fini_le: string | null;
    erreur: string | null;
  }[];
  tachesParEtat: { etat: string; n: number }[];
  appliques: { numero: number; etat: string; erreur: string | null }[];
  retraits: { numero: number; actif: number }[];
  alarmesMax: { appels: number; nombre: number };
  limiteDAppels: number;
  construitLe: string | null;
}

export type Gravite = 'OK' | 'ATTENTION' | 'PANNE';
export interface Constat {
  gravite: Gravite;
  texte: string;
}

export const SEUILS = {
  releveSainS: 60,
  relevePanneS: 180,
  echecsDeReleveAvantPanne: 3,
  attenteSuspecteS: 300,
  enCoursSuspectS: 120,
} as const;

const secondes = (ms: number) => Math.round(ms / 1000);
const pire = (a: Gravite, b: Gravite): Gravite =>
  a === 'PANNE' || b === 'PANNE'
    ? 'PANNE'
    : a === 'ATTENTION' || b === 'ATTENTION'
      ? 'ATTENTION'
      : 'OK';

/** Le jugement, sans réseau : l'état lu et l'heure, rien d'autre. */
export function jugerEtat(etat: EtatDuRegistre): { gravite: Gravite; constats: Constat[] } {
  const constats: Constat[] = [];
  const noter = (gravite: Gravite, texte: string) => constats.push({ gravite, texte });
  const maintenant = etat.maintenant;

  if (!etat.source) {
    noter(
      'ATTENTION',
      "Aucun consommateur : le Worker n'a pas son jeton de relevé (PUBLICATION_RELEVE_JETON). Normal avant l'activation ; rien n'est publié.",
    );
  } else if (!etat.releves) {
    noter('ATTENTION', 'Le relevé est configuré mais sans état : le registre vient de démarrer.');
  } else {
    const { echecs, reussiLe, erreur } = etat.releves;
    if (reussiLe === null) {
      noter(
        echecs >= SEUILS.echecsDeReleveAvantPanne ? 'PANNE' : 'ATTENTION',
        `Aucun relevé réussi encore (${echecs} échec(s)${erreur ? `, ${erreur}` : ''}).`,
      );
    } else {
      const age = secondes(maintenant - Date.parse(reussiLe));
      const gravite: Gravite =
        age <= SEUILS.releveSainS && echecs === 0
          ? 'OK'
          : age > SEUILS.relevePanneS || echecs >= SEUILS.echecsDeReleveAvantPanne
            ? 'PANNE'
            : 'ATTENTION';
      noter(
        gravite,
        `Dernier relevé réussi il y a ${age} s${echecs ? `, ${echecs} échec(s) de suite${erreur ? ` (${erreur})` : ''}` : ''}.`,
      );
    }
    if (etat.releves.prochain) {
      const dans = secondes(etat.releves.prochain - maintenant);
      noter(
        'OK',
        dans >= 0 ? `Prochain relevé dans ${dans} s.` : `Prochain relevé en retard de ${-dans} s.`,
      );
    }
  }

  const par = Object.fromEntries(etat.tachesParEtat.map((t) => [t.etat, t.n]));
  const echoues = par['echec'] ?? 0;
  const attente = etat.taches.filter((t) => t.etat === 'attente');
  const enCours = etat.taches.filter((t) => t.etat === 'en_cours');
  const plusVieille = (liste: typeof attente) =>
    liste.length ? secondes(maintenant - Math.min(...liste.map((t) => Date.parse(t.cree_le)))) : 0;
  noter(
    echoues > 0 ? 'ATTENTION' : 'OK',
    echoues > 0
      ? `${echoues} tâche(s) en échec (la fiche reste dans son état précédent) : ${etat.taches
          .filter((t) => t.etat === 'echec')
          .slice(0, 5)
          .map((t) => `fiche ${t.numero} (${t.erreur ?? '?'})`)
          .join(', ')}.`
      : 'Aucune tâche en échec.',
  );
  const vieilleAttente = plusVieille(attente);
  noter(
    vieilleAttente > SEUILS.attenteSuspecteS ? 'ATTENTION' : 'OK',
    `${par['attente'] ?? 0} tâche(s) en attente${attente.length ? ` (la plus ancienne : ${vieilleAttente} s)` : ''}, ${par['en_cours'] ?? 0} en cours.`,
  );
  const vieilleEnCours = plusVieille(enCours);
  if (vieilleEnCours > SEUILS.enCoursSuspectS)
    noter('ATTENTION', `Une tâche est en cours depuis ${vieilleEnCours} s : suspecte.`);

  const abandonnees = etat.appliques.filter((a) => a.etat === 'abandonnee');
  noter(
    abandonnees.length ? 'ATTENTION' : 'OK',
    abandonnees.length
      ? `${abandonnees.length} intention(s) abandonnée(s), à relancer à la maintenance : fiches ${abandonnees
          .slice(0, 8)
          .map((a) => a.numero)
          .join(', ')}.`
      : 'Aucune intention abandonnée.',
  );
  noter(
    'OK',
    `${etat.retraits.filter((r) => r.actif === 1).length} retrait(s) actif(s) notés par le registre.`,
  );

  const { appels, nombre } = etat.alarmesMax;
  noter(
    appels > etat.limiteDAppels ? 'PANNE' : 'OK',
    nombre === 0
      ? 'Aucune alarme n’a encore travaillé.'
      : `Alarme la plus lourde : ${appels} appels sortants sur ${etat.limiteDAppels} permis (${nombre} alarme(s) avec travail).`,
  );
  noter(
    'OK',
    etat.construitLe
      ? `Construction servie : ${etat.construitLe}.`
      : 'Construction servie : inconnue (manifeste illisible).',
  );

  return { gravite: constats.reduce<Gravite>((g, c) => pire(g, c.gravite), 'OK'), constats };
}

/** La fiche servie : sa provenance, sa révision d'horaires et, si l'on peut, celle de la base. */
export async function lireLaFiche(
  adresse: string,
  chemin: string,
  base?: { url: string; cle: string },
  lire: typeof fetch = fetch,
): Promise<Constat[]> {
  if (!/^\/ecoles\/[a-z0-9-]+\/$/.test(chemin))
    return [{ gravite: 'PANNE', texte: `Chemin de fiche invalide : ${chemin}` }];
  const reponse = await lire(`${adresse}${chemin}`, { redirect: 'manual', cache: 'no-store' });
  const html = reponse.status === 200 ? await reponse.text() : '';
  const origine = reponse.headers.get('x-ntanova-fiche');
  const servie = /data-revision-horaires="([^"]*)"/.exec(html)?.[1] ?? null;
  const constats: Constat[] = [
    {
      gravite:
        reponse.status === 200 || reponse.status === 404 || reponse.status === 410
          ? 'OK'
          : 'ATTENTION',
      texte: `Fiche ${chemin} : statut ${reponse.status}${origine ? `, ${origine}` : ''}${servie ? `, révision d'horaires ${servie}` : ''}.`,
    },
  ];
  const numero = /-(\d+)\/$/.exec(chemin)?.[1];
  if (base && numero) {
    const r = await lire(
      `${base.url}/rest/v1/public_campuses?select=shifts_revision&public_number=eq.${numero}`,
      {
        headers: { apikey: base.cle, Authorization: `Bearer ${base.cle}` },
        cache: 'no-store',
      },
    );
    const lignes = r.ok ? ((await r.json()) as { shifts_revision: string | null }[]) : null;
    if (lignes === null)
      constats.push({
        gravite: 'ATTENTION',
        texte: `La base n'a pas répondu (${r.status}) : comparaison impossible.`,
      });
    else if (lignes.length === 0)
      constats.push({
        gravite: reponse.status === 200 ? 'PANNE' : 'OK',
        texte:
          reponse.status === 200
            ? 'La base ne publie plus cette fiche, mais elle est servie.'
            : 'La base ne publie pas cette fiche et elle n’est pas servie.',
      });
    else {
      const attendue = lignes[0]!.shifts_revision;
      constats.push(
        attendue === servie
          ? { gravite: 'OK', texte: 'La révision servie est celle de la base.' }
          : {
              gravite: 'ATTENTION',
              texte: `La révision servie (${servie ?? 'aucune'}) n'est pas celle de la base (${attendue ?? 'aucune'}) : publication en cours ou en retard.`,
            },
      );
    }
  }
  return constats;
}

async function principal(): Promise<number> {
  const adresse = (process.env['PUBLICATION_ADRESSE'] ?? '').replace(/\/$/, '');
  const secret = process.env['PUBLICATION_SECRET'] ?? '';
  const arg = (nom: string) => {
    const i = process.argv.indexOf(`--${nom}`);
    return i >= 0 ? process.argv[i + 1] : undefined;
  };
  if (!/^https?:\/\/[^/\s]+$/.test(adresse) || !secret) {
    console.error(
      'Il faut PUBLICATION_ADRESSE (https://…) et PUBLICATION_SECRET dans l’environnement.',
    );
    return 2;
  }
  const reponse = await fetch(`${adresse}/_publication/etat`, {
    headers: { Authorization: `Bearer ${secret}` },
    cache: 'no-store',
  }).catch((e: unknown) => e as Error);
  if (reponse instanceof Error) {
    console.error(`PANNE : ${adresse} ne répond pas (${reponse.message}).`);
    return 2;
  }
  if (reponse.status === 401 || reponse.status === 403 || reponse.status === 404) {
    console.error(
      `PANNE : l'administration du registre répond ${reponse.status} (secret refusé, ou Worker sans registre).`,
    );
    return 2;
  }
  if (!reponse.ok) {
    console.error(`PANNE : l'administration du registre répond ${reponse.status}.`);
    return 2;
  }
  const etat = (await reponse.json()) as EtatDuRegistre;
  const { gravite, constats } = jugerEtat(etat);
  const fiche = arg('fiche');
  if (fiche) {
    const url = process.env['PUBLIC_SUPABASE_URL'];
    const cle = process.env['PUBLIC_SUPABASE_PUBLISHABLE_KEY'];
    constats.push(...(await lireLaFiche(adresse, fiche, url && cle ? { url, cle } : undefined)));
  }
  const global = constats.reduce<Gravite>((g, c) => pire(g, c.gravite), gravite);
  if (process.argv.includes('--json'))
    console.log(JSON.stringify({ gravite: global, adresse, constats }, null, 2));
  else {
    console.log(`${global} — ${adresse}`);
    for (const c of constats)
      console.log(
        `  ${c.gravite === 'OK' ? '·' : c.gravite === 'ATTENTION' ? '!' : 'X'} ${c.texte}`,
      );
  }
  return global === 'OK' ? 0 : global === 'ATTENTION' ? 1 : 2;
}

if (import.meta.main) process.exit(await principal());
