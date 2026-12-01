// Les deux accès d'une restauration doivent désigner le même projet dédié.
const projetEnLigne = 'rtwghmbupzuhptqywezr';
const refSupabase = '[a-z]{20}';
const hoteDirect = new RegExp(`^db\\.(${refSupabase})\\.supabase\\.co$`);
const utilisateurPooleur = new RegExp(`^postgres\\.(${refSupabase})$`);
const hotePooleur = /^[a-z0-9-]+\.pooler\.supabase\.com$/;

function refDuProjet(base) {
  const { hostname, username, port } = base;
  if (hostname === '127.0.0.1' && port === '56522' && username === 'postgres')
    return 'ntanova-recette-cible';
  if (/^(127\.0\.0\.1|localhost)$/.test(hostname) && /^(543|564)/.test(port))
    throw new Error('la base de développement ou la pile source ne peut pas servir de cible.');
  if (port && port !== '5432')
    throw new Error('utiliser la connexion directe ou le pooleur en mode session.');
  const ref = hoteDirect.exec(hostname)?.[1];
  if (ref && username === 'postgres') return ref;
  if (hotePooleur.test(hostname)) {
    const refDuPooleur = utilisateurPooleur.exec(username)?.[1];
    if (refDuPooleur) return refDuPooleur;
  }
  throw new Error('adresse PostgreSQL non reconnue pour une cible dédiée.');
}

try {
  const base = new URL(process.env.RESTAURATION_DB_URL ?? '');
  const ssl = base.searchParams.get('sslmode');
  if (
    !['postgresql:', 'postgres:'].includes(base.protocol) ||
    base.pathname !== '/postgres' ||
    base.hash ||
    [...base.searchParams.keys()].some((cle) => cle !== 'sslmode') ||
    base.searchParams.getAll('sslmode').length > 1 ||
    (ssl !== null && !['require', 'verify-ca', 'verify-full', 'disable'].includes(ssl))
  )
    throw new Error('adresse PostgreSQL ou paramètres de connexion refusés.');
  const projet = refDuProjet(base);
  if (projet === projetEnLigne)
    throw new Error("c'est la base en ligne, partagée par essai et production.");
  const estLocale = projet === 'ntanova-recette-cible';
  if (!estLocale && ssl === 'disable') throw new Error('la cible hébergée exige TLS.');
  if (process.env.RESTAURATION_SUPABASE_URL) {
    const api = new URL(process.env.RESTAURATION_SUPABASE_URL);
    const origine = estLocale ? 'http://127.0.0.1:56521' : `https://${projet}.supabase.co`;
    if (
      api.origin !== origine ||
      api.pathname !== '/' ||
      api.search ||
      api.hash ||
      api.username ||
      api.password
    )
      throw new Error('la base et l’API des photos doivent appartenir à la même cible.');
  }
  console.log(projet);
} catch (erreur) {
  // URL() peut inclure son entrée (et donc le mot de passe) dans l’erreur.
  const raison = erreur instanceof TypeError ? 'adresse illisible.' : erreur.message;
  console.error(`Restauration refusée : ${raison}`);
  process.exitCode = 1;
}
