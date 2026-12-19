import assert from 'node:assert/strict';
import { join } from 'node:path';
import { readFileSync, writeFileSync } from 'node:fs';
import { outils, systeme, instance, noms, executer, lire, fichier } from './environnement.mjs';
import { requete } from './verifier-hotes.mjs';
import { sql } from './inventaire.mjs';

export const commande = (...args) =>
  executer(process.execPath, [join(outils, 'commande.mjs'), ...args], {
    env: { ...systeme, NTANOVA_INSTANCE: instance },
  }).trim();
export const memoireVersion = (p) => p.locator('meta[name=version-relais]').getAttribute('content');
export const marques = () => JSON.parse(readFileSync(fichier('temoins.json'), 'utf8'));
export const garder = (valeur) =>
  writeFileSync(fichier('temoins.json'), JSON.stringify(valeur, null, 2) + '\n');
export async function sante(revision) {
  assert.equal(lire('version'), revision);
  for (const hote of noms) {
    const rep = await requete(hote, '/up');
    assert.equal(rep.statusCode, 200);
    assert.equal(rep.headers['x-ntanova-version'], revision);
  }
  for (const chemin of ['/index.html', '/sw.js', '/manifest.webmanifest'])
    assert.equal((await requete(noms[2], chemin)).statusCode, 200);
  const pid = lire('frontal.pid');
  commande('demarrer');
  assert.equal(lire('frontal.pid'), pid, 'Un autre frontal a été lancé');
  assert.ok(Math.abs(Number(lire('derniere-minute')) - Math.floor(Date.now() / 60000)) <= 1);
  assert.equal(sql('select count(*) from jobs'), '0');
}
export async function basculer(revision) {
  assert.equal(instance, 'recette');
  const debut = performance.now();
  commande('arreter');
  commande('version', revision);
  commande('demarrer');
  await sante(revision);
  const duree = Math.round(performance.now() - debut);
  console.log(
    'Version ' + revision.slice(0, 8) + ' · 3 hôtes sains, un seul frontal en ' + duree + ' ms.',
  );
  return duree;
}
export function dossiers() {
  return sql(
    "select count(*) from school_reports where origin='relais' and status='soumis' and campus_id is null",
  );
}

export function tracerEtat() {
  return {
    fiches: dossiers(),
    retrait: sql('select publication from campuses where public_number=458206'),
    suspension: sql(
      "select a.status from relay_applications a join users u on u.id=a.user_id where u.email='temporaire@exemple.test'",
    ),
    privilege: sql(
      "select count(*) from model_has_roles r join users u on u.id=r.model_id join roles f on r.role_id=f.id where u.email='temporaire@exemple.test' and f.name='relais'",
    ),
    attributions: sql(
      'select count(*) from school_memberships m join campuses c using(institution_id) where c.public_number=458203',
    ),
    provenance: sql('select count(*) from field_submissions'),
    catalogue: sql('select count(*) from campuses'),
    droits: sql(
      "select string_agg(m.status,',' order by m.status) from school_memberships m join users u on u.id=m.user_id where u.email='depart@exemple.test'",
    ),
    restreint: sql(
      "select count(*) from school_memberships m join users u on u.id=m.user_id join campuses c on c.id=m.campus_id where u.email='alex@exemple.test' and m.role='gestionnaire_de_page' and c.public_number=458204",
    ),
  };
}
