// Rapprochement sans valeur personnelle en clair dans le rapport. La cible est exclusivement la pile locale.
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { readdirSync, lstatSync, readFileSync } from 'node:fs';
import { join, relative } from 'node:path';
import { fichier, systeme, executer } from './environnement.mjs';

export const empreinte = (valeur) => createHash('sha256').update(valeur).digest('hex');
export const hashFichier = (nom) => empreinte(readFileSync(nom));
export const transitoires = [
  'sessions',
  'cache',
  'cache_locks',
  'browser_authorizations',
  'browser_connections',
  'oauth_auth_codes',
  'oauth_refresh_tokens',
  'oauth_access_tokens',
  'password_reset_tokens',
];
export const sql = (q) =>
  executer('psql', ['-XAtq', '--set=ON_ERROR_STOP=1', '-c', q], {
    maxBuffer: 24 * 1024 * 1024,
  }).trim();

export function verifierCible() {
  assert.equal(sql('show data_directory'), fichier('pg'));
  assert.equal(
    sql(
      "select current_database() || '|' || current_user || '|' || (inet_server_addr() is null)::text",
    ),
    systeme.PGDATABASE + '|espaces|true',
  );
  assert.equal(
    sql("select count(*) from pg_database where datname='ntanova_source_test' and datallowconn"),
    '0',
  );
  assert.equal(
    sql("select count(*) from pg_stat_activity where datname='ntanova_source_test'"),
    '0',
  );
}
const identifiant = (valeur) => {
  assert.match(valeur, /^[a-z_][a-z0-9_]*$/);
  return '"' + valeur + '"';
};

function definirTables() {
  const inventaire = sql(
    "select t.tablename, string_agg(a.attname,',' order by i.ordre) from pg_tables t left join pg_index k on k.indrelid=('public.'||quote_ident(t.tablename))::regclass and k.indisprimary left join lateral unnest(k.indkey) with ordinality i(num,ordre) on true left join pg_attribute a on a.attrelid=k.indrelid and a.attnum=i.num where t.schemaname='public' group by t.tablename order by t.tablename",
  );
  return inventaire.split('\n').map((ligne) => {
    const [nom, cle] = ligne.split('|');
    if (!cle) throw new Error('Clé primaire absente · ' + nom);
    return { nom, cle: cle.split(',').map(identifiant).join(',') };
  });
}

export function inventorierBase() {
  verifierCible();
  const tables = definirTables();
  const attendues = tables.filter((t) => !transitoires.includes(t.nom));
  const contenu = attendues
    .map(
      ({ nom, cle }) =>
        "select '" +
        nom +
        "' as objet,jsonb_build_array(" +
        cle +
        ")::text as identifiant,encode(sha256(convert_to(to_jsonb(t)::text,'UTF8')),'hex') as empreinte from public." +
        identifiant(nom) +
        ' t',
    )
    .join(' union all ');
  const enregistrements = sql(
    'select json_build_array(objet,identifiant,empreinte) from (' +
      contenu +
      ') lignes order by objet,identifiant',
  );
  const donnees = Object.fromEntries(attendues.map((t) => [t.nom, {}]));
  let nombre = 0;
  for (const ligne of enregistrements.split('\n').filter(Boolean)) {
    const [nom, id, hash] = JSON.parse(ligne);
    assert.ok(!Object.hasOwn(donnees[nom], id), 'Doublon · ' + nom);
    donnees[nom][id] = hash;
    nombre++;
  }
  const proprietaires = sql(
    "select relname,pg_get_userbyid(relowner),relacl,relrowsecurity from pg_class where relnamespace='public'::regnamespace and relkind in ('r','S') order by relname",
  );
  const colonnes = sql(
    "select table_name,column_name,udt_name,column_default,is_nullable from information_schema.columns where table_schema='public' order by table_name,ordinal_position",
  );
  // Après pg_restore, PostgreSQL peut exprimer un transtypage de tableau sur ses éléments.
  // Faire analyser les CHECK et les prédicats des index partiels de la même façon des deux côtés.
  const contraintes = sql(`
    begin;
    set local search_path = pg_catalog, public, pg_temp;
    do $$
      declare rel record; regle record;
      begin
        for rel in select relname, oid from pg_class where relnamespace='public'::regnamespace and relkind='r' loop
          execute format('create temporary table %I (like public.%I)',rel.relname,rel.relname);
          for regle in select conname, pg_get_constraintdef(oid) as def from pg_constraint
                      where conrelid=rel.oid and contype='c' loop
            execute format('alter table pg_temp.%I add constraint %I %s',rel.relname,regle.conname,regle.def);
          end loop;
          for regle in select t.relname as nom, pg_get_expr(i.indpred,i.indrelid) as def
                        from pg_index i join pg_class t on t.oid=i.indexrelid
                        where i.indrelid=rel.oid and i.indpred is not null loop
            execute format('alter table pg_temp.%I add constraint %I check (%s)',rel.relname,'idx_' || regle.nom,regle.def);
          end loop;
        end loop;
      end $$;
    select t.relname,c.conname,c.convalidated,pg_get_constraintdef(c.oid) from pg_constraint c
      join pg_class t on t.oid=c.conrelid
      where (c.connamespace='public'::regnamespace and c.contype<>'c')
         or (c.connamespace=pg_my_temp_schema() and c.contype='c')
      order by t.relname,c.conname;
    rollback;
  `);
  const index = sql(
    "select indexname,split_part(indexdef, ' WHERE ', 1) from pg_indexes where schemaname='public' order by indexname",
  );
  const sequences = sql(
    "select sequencename from pg_sequences where schemaname='public' order by sequencename",
  )
    .split('\n')
    .filter(Boolean);
  const compteurs = sql(
    sequences
      .map((nom) => "select '" + nom + "',last_value,is_called from public." + identifiant(nom))
      .join(' union all '),
  );
  return {
    nombre,
    donnees,
    schema: empreinte([proprietaires, colonnes, contraintes, index, compteurs].join('\n')),
  };
}

export function listerFichiers(dossier) {
  const liste = {};
  function visiter(parent) {
    for (const nom of readdirSync(parent).sort()) {
      const cible = join(parent, nom);
      const info = lstatSync(cible);
      if (info.isDirectory()) {
        visiter(cible);
        continue;
      }
      assert.ok(info.isFile(), 'Fichier ordinaire requis dans la copie');
      liste[relative(dossier, cible)] = { octets: info.size, sha256: hashFichier(cible) };
    }
  }
  assert.ok(lstatSync(dossier).isDirectory());
  visiter(dossier);
  return liste;
}

export function rapprocherOctets(repertoire = fichier('stockage/app/private')) {
  const fichiers = listerFichiers(repertoire);
  const lignes = sql(
    'select p.path,p.id,p.size,p.sha256,r.author_id,r.id from school_report_photos p join school_reports r on r.id=p.school_report_id order by p.path',
  );
  const connus = {};
  for (const ligne of lignes.split('\n').filter(Boolean)) {
    const [chemin, id, taille, sha256, auteur, rapport] = ligne.split('|');
    if (!Object.hasOwn(fichiers, chemin)) throw new Error('Photo manquante · ' + id);
    if (fichiers[chemin].octets !== Number(taille) || fichiers[chemin].sha256 !== sha256)
      throw new Error('Photo altérée · ' + id);
    assert.ok(auteur && rapport && !Object.hasOwn(connus, chemin));
    connus[chemin] = { id, auteur, rapport, sha256, octets: Number(taille) };
  }
  // Les dérivés publics ont leur propre empreinte et restent sur le disque privé.
  if (sql("select to_regclass('public.campus_media') is not null") === 't') {
    const medias = sql(
      "select storage_path,id,sha256 from campus_media union all select thumb_path,id,thumb_sha256 from campus_media where thumb_path is not null",
    );
    for (const ligne of medias.split('\n').filter(Boolean)) {
      const [chemin,id,sha256] = ligne.split('|');
      if (!Object.hasOwn(fichiers, chemin)) throw new Error('Photo manquante · ' + id);
      assert.equal(fichiers[chemin].sha256,sha256,'Média altéré · ' + id);
      assert.ok(!Object.hasOwn(connus, chemin), 'Référence de média en double');
      connus[chemin] = { id, sha256, octets:fichiers[chemin].octets };
    }
  }
  // Le fond de carte est le seul fichier absent de la base : il suit la copie, avec son empreinte.
  const carte = 'annuaire/congo.pmtiles';
  if (Object.hasOwn(fichiers, carte)) connus[carte] = { id: 'fond de carte', ...fichiers[carte] };
  assert.deepEqual(
    Object.keys(fichiers).sort(),
    Object.keys(connus).sort(),
    'Objet privé sans référence',
  );
  return connus;
}

export function comparerBase(avant, apres) {
  assert.equal(
    apres.schema,
    avant.schema,
    'Écart de structure, de séquence ou de droits PostgreSQL',
  );
  assert.deepEqual(Object.keys(apres.donnees), Object.keys(avant.donnees), 'Tables différentes');
  for (const [nom, lignes] of Object.entries(avant.donnees)) {
    const autre = apres.donnees[nom];
    if (Object.keys(autre).length !== Object.keys(lignes).length)
      throw new Error('Nombre de lignes différent · ' + nom);
    for (const [id, hash] of Object.entries(lignes))
      if (autre[id] !== hash) throw new Error('Contenu ou identifiant différent · ' + nom);
  }
  assert.equal(apres.nombre, avant.nombre);
}
