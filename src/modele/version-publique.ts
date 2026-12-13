/**
 * La version d'une école publiée : son `updated_at`, lu à la construction puis à la visite (ticket 316, essai). Sans
 * dépendance : la construction (`outils/publication.mjs`, sous Node) s'en sert aussi.
 */
const DATE_DE_LA_BASE =
  /^(\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d)(?:\.(\d{1,6}))?(Z|[+-](?:0\d|1[0-5]):[0-5]\d)$/;

/**
 * L'instant d'une version, microsecondes PostgreSQL comprises, ou `null` si ce n'est pas une date complète avec son fuseau.
 * Une date impossible (30 février) est refusée : `Date.parse` la reporterait au mois suivant.
 */
export function instantDeVersion(version: unknown): string | null {
  const m = typeof version === 'string' ? DATE_DE_LA_BASE.exec(version) : null;
  if (!m) return null;
  const [, locale, fraction = '', fuseau] = m;
  const sansFuseau = Date.parse(`${locale}Z`);
  if (Number.isNaN(sansFuseau) || new Date(sansFuseau).toISOString().slice(0, 19) !== locale)
    return null;
  return `${Date.parse(`${locale}${fuseau}`) / 1000}.${fraction.padEnd(6, '0')}`;
}

/** Les numéros des ressources construites dont la version manque ou n'est pas une date valide. */
export function numerosSansVersion(
  ressources: readonly string[],
  versions: Readonly<Record<string, unknown>>,
): string[] {
  const numeros = ressources.map((r) => /([1-9]\d{5})(?:\/|\.[a-z]+)$/.exec(r)?.[1] ?? r);
  return [...new Set(numeros)].filter((n) => instantDeVersion(versions[n]) === null);
}
