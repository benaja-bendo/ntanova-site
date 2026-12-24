import assert from 'node:assert/strict';
import { randomUUID } from 'node:crypto';
import { join } from 'node:path';
import {
  mkdirSync,
  readFileSync,
  writeFileSync,
  existsSync,
  cpSync,
  renameSync,
  readdirSync,
  lstatSync,
  realpathSync,
  statSync,
} from 'node:fs';
import {
  instance,
  dossier,
  fichier,
  espace,
  baseActive,
  arreterBase,
  preparerBase,
  version,
  executer,
  systeme,
} from './environnement.mjs';
import { verifierVersion } from './paquet.mjs';
import {
  hashFichier,
  transitoires,
  inventorierBase,
  comparerBase,
  rapprocherOctets,
  verifierCible,
  sql,
  listerFichiers,
} from './inventaire.mjs';

const cles = ['cle', 'acces', 'stockage/oauth-private.key', 'stockage/oauth-public.key'];
const lire = (chemin) => JSON.parse(readFileSync(chemin, 'utf8'));
const ecrire = (chemin, contenu) =>
  writeFileSync(chemin, JSON.stringify(contenu, null, 2) + '\n', { flag: 'wx' });
const copie = (id) => join(espace, 'sauvegardes', id);
const coffre = (id) => join(espace, 'cles', id);
const prives = () => fichier('stockage/app/private');
const formatId = /^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/;
const duree = (debut) => Math.round(performance.now() - debut);

function prive(chemin) {
  assert.ok(
    realpathSync(chemin) === chemin &&
      lstatSync(chemin).isDirectory() &&
      !(lstatSync(chemin).mode & 0o077),
    'Dossier local privé requis.',
  );
}
function arrete() {
  prive(espace);
  if (existsSync(dossier)) prive(dossier);
  if (existsSync(fichier('frontal.pid')) || baseActive())
    throw new Error('Arrêtez l’instance avant cette opération.');
}
function taille(repertoire) {
  return 1024 * Number(executer('du', ['-sk', repertoire], { cwd: espace }).split(/\s+/)[0]);
}
function controleFichiers(id) {
  assert.match(id, formatId);
  prive(join(espace, 'sauvegardes'));
  prive(join(espace, 'cles'));
  prive(copie(id));
  prive(coffre(id));
  const manifeste = join(copie(id), 'inventaire.json');
  const preuves = lire(join(coffre(id), 'controle.json'));
  assert.equal(hashFichier(manifeste), preuves.manifeste, 'Inventaire modifié');
  const rapport = lire(manifeste);
  assert.equal(rapport.id, id);
  assert.equal(rapport.usage, 'ntanova-fictive-v1');
  assert.equal(
    hashFichier(join(copie(id), 'base.dump')),
    rapport.base,
    'Sauvegarde PostgreSQL modifiée',
  );
  const fichiers = listerFichiers(join(copie(id), 'prive'));
  for (const [nom, info] of Object.entries(rapport.photos)) {
    if (!Object.hasOwn(fichiers, nom)) throw new Error('Photo manquante · ' + info.id);
    if (fichiers[nom].sha256 !== info.sha256 || fichiers[nom].octets !== info.octets)
      throw new Error('Photo altérée · ' + info.id);
  }
  assert.equal(
    Object.keys(fichiers).length,
    Object.keys(rapport.photos).length,
    'Fichier inattendu',
  );
  for (const nom of cles) {
    const f = join(coffre(id), nom);
    assert.ok(realpathSync(f) === f && lstatSync(f).isFile());
    assert.equal(hashFichier(f), preuves.cles[nom], 'Clé non conforme');
  }
  assert.deepEqual(verifierVersion(rapport.version).contenu, rapport.paquet);
  return rapport;
}

export function sauvegarder() {
  assert.equal(instance, 'recette');
  arrete();
  prive(dossier);
  assert.ok(version && existsSync(fichier('acces')) && existsSync(fichier('pg/PG_VERSION')));
  const paquet = verifierVersion(version);
  const id = randomUUID();
  const debut = performance.now();
  preparerBase();
  try {
    verifierCible();
    assert.equal(
      sql(
        "select count(*) from pg_stat_activity where datname=current_database() and pid<>pg_backend_pid() and backend_type='client backend'",
      ),
      '0',
    );
    assert.equal(
      sql(
        "select count(*) from users where email not like '%@exemple.test' and email not like '%@example.test'",
      ),
      '0',
    );
    assert.equal(
      sql(
        "select count(*) from pg_database where datname='ntanova_source_test' and not datallowconn",
      ),
      '1',
    );
    assert.equal(
      sql(
        "select count(*) from users where email='admin@exemple.test' and two_factor_confirmed_at is not null",
      ),
      '1',
    );
    const photos = rapprocherOctets();
    assert.ok(Object.keys(photos).length, 'La sauvegarde doit contenir au moins une photo.');
    const inventaire = inventorierBase();
    for (const base of ['sauvegardes', 'cles']) {
      mkdirSync(join(espace, base), { recursive: true });
      prive(join(espace, base));
      mkdirSync(join(espace, base, id));
    }
    const archive = join(copie(id), 'base.dump');
    executer('pg_dump', [
      '--format=custom',
      '--no-owner',
      '--no-acl',
      '--file',
      archive,
      ...transitoires.map((t) => '--exclude-table-data=public.' + t),
      systeme.PGDATABASE,
    ]);
    cpSync(prives(), join(copie(id), 'prive'), { recursive: true });
    const empreintes = {};
    for (const nom of cles) {
      assert.ok(lstatSync(fichier(nom)).isFile());
      cpSync(fichier(nom), join(coffre(id), nom));
      empreintes[nom] = hashFichier(fichier(nom));
    }
    comparerBase(inventaire, inventorierBase());
    const manifeste = join(copie(id), 'inventaire.json');
    ecrire(manifeste, {
      usage: 'ntanova-fictive-v1',
      id,
      version,
      paquet: paquet.contenu,
      base: hashFichier(archive),
      inventaire,
      photos,
      transitoires,
    });
    ecrire(join(coffre(id), 'controle.json'), {
      cles: empreintes,
      manifeste: hashFichier(manifeste),
    });
    controleFichiers(id);
    return {
      id,
      version,
      lignes: inventaire.nombre,
      photos: Object.keys(photos).length,
      dump: statSync(archive).size,
      octets: taille(copie(id)),
      dureeMs: duree(debut),
    };
  } finally {
    arreterBase();
  }
}

export function restaurer(id) {
  assert.ok(['demonstration', 'reprise'].includes(instance));
  arrete();
  if (existsSync(dossier) && readdirSync(dossier).length)
    throw new Error('La restauration exige une cible vierge.');
  const debut = performance.now();
  const rapport = controleFichiers(id);
  mkdirSync(dossier, { recursive: true });
  ecrire(fichier('installation.json'), { instance, id, usage: rapport.usage });
  writeFileSync(fichier('version'), rapport.version, { flag: 'wx' });
  for (const nom of cles) cpSync(join(coffre(id), nom), fichier(nom));
  preparerBase();
  try {
    verifierCible();
    assert.equal(sql("select count(*) from pg_database where datname='ntanova_source_test'"), '0');
    assert.equal(sql("select count(*) from pg_tables where schemaname='public'"), '0');
    executer('pg_restore', [
      '--exit-on-error',
      '--single-transaction',
      '--no-owner',
      '--no-acl',
      '--dbname',
      systeme.PGDATABASE,
      join(copie(id), 'base.dump'),
    ]);
    cpSync(join(copie(id), 'prive'), prives(), { recursive: true });
    const apres = inventorierBase();
    comparerBase(rapport.inventaire, apres);
    const photos = rapprocherOctets();
    assert.deepEqual(photos, rapport.photos);
    for (const nom of Object.keys(photos)) {
      assert.ok(
        readFileSync(join(copie(id), 'prive', nom)).equals(readFileSync(join(prives(), nom))),
        'Octets différents après restauration',
      );
    }
    assert.equal(
      sql('select ' + transitoires.map((t) => '(select count(*) from public.' + t + ')').join('+')),
      '0',
    );
    for (const nom of cles)
      assert.equal(hashFichier(fichier(nom)), hashFichier(join(coffre(id), nom)));
    if (instance === 'reprise') {
      const [chemin] = Object.keys(photos);
      const original = join(prives(), chemin);
      const isole = fichier('photo-temoin-hors-stockage');
      renameSync(original, isole);
      try {
        assert.throws(() => rapprocherOctets(), /Photo manquante/);
      } finally {
        renameSync(isole, original);
      }
      assert.deepEqual(rapprocherOctets(), photos);
      const copieModifiee = structuredClone(apres);
      const [premier] = Object.keys(copieModifiee.donnees.school_memberships);
      copieModifiee.donnees.school_memberships[premier] = 'incoherent';
      assert.throws(() => comparerBase(rapport.inventaire, copieModifiee), /school_memberships/);
    }
    ecrire(fichier('restauration.json'), { id, version: rapport.version });
    return {
      id,
      instance,
      version: rapport.version,
      source: 'absente',
      lignes: apres.nombre,
      tables: Object.keys(apres.donnees).length,
      photos: Object.keys(photos).length,
      essaisNegatifs: instance === 'reprise',
      dureeMs: duree(debut),
      octets: taille(dossier),
    };
  } finally {
    arreterBase();
  }
}

// Une remise à zéro déplace exclusivement une ancienne instance fictive reconnue. Aucun ancien fichier n'est effacé.
export function ranger() {
  assert.ok(['demonstration', 'reprise', 'recette'].includes(instance));
  arrete();
  if (!existsSync(dossier)) return;
  assert.ok(existsSync(fichier('version')) && existsSync(fichier('acces')));
  if (instance !== 'recette') {
    const marque = lire(fichier('installation.json'));
    assert.equal(marque.instance, instance);
    assert.equal(marque.usage, 'ntanova-fictive-v1');
    assert.match(marque.id, formatId);
  } else {
    assert.ok(existsSync(fichier('pg/PG_VERSION')));
    preparerBase();
    try {
      verifierCible();
      assert.equal(sql("select count(*) from users where email='alex@exemple.test'"), '1');
      assert.equal(
        sql(
          "select count(*) from pg_database where datname='ntanova_source_test' and not datallowconn",
        ),
        '1',
      );
    } finally {
      arreterBase();
    }
  }
  const dossierArchives = join(espace, 'archives');
  mkdirSync(dossierArchives, { recursive: true });
  prive(dossierArchives);
  const nom = instance + '-' + randomUUID();
  renameSync(dossier, join(dossierArchives, nom));
  return nom;
}

export function remiseAZero(id) {
  assert.equal(instance, 'demonstration');
  controleFichiers(id);
  const ancien = ranger();
  try {
    return restaurer(id);
  } catch (e) {
    if (ancien) {
      if (existsSync(dossier))
        renameSync(dossier, join(espace, 'archives', 'incomplet-' + randomUUID()));
      renameSync(join(espace, 'archives', ancien), dossier);
    }
    throw e;
  }
}

// Sans Node 24, ce programme ne ferait rien et ne le dirait pas.
if (import.meta.main === undefined) throw new Error('Node 24 requis : nvm use.');
if (import.meta.main) {
  const [action, id] = process.argv.slice(2);
  if (action === 'sauvegarder') console.log(JSON.stringify(sauvegarder()));
  else if (action === 'restaurer') console.log(JSON.stringify(restaurer(id)));
  else if (action === 'ranger') console.log(ranger() ?? 'Vide');
  else throw new Error('Action de sauvegarde inconnue.');
}
