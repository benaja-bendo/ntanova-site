import assert from 'node:assert/strict';
import { executer, noms } from './environnement.mjs';
import { requete } from './verifier-hotes.mjs';

export const sql = (texte) =>
  executer('psql', ['-XAt', '-v', 'ON_ERROR_STOP=1', '-c', texte]).trim();

export async function verifierCatalogue() {
  assert.equal(
    sql("select count(*) from pg_database where datname = 'ntanova_source_test' and datallowconn"),
    '0',
  );
  assert.equal(
    sql("select count(*) from pg_stat_activity where datname = 'ntanova_source_test'"),
    '0',
  );
  assert.equal(
    sql(
      'select count(distinct institution_id) from campuses where public_number in (458201,458203)',
    ),
    '2',
  );
  assert.equal(
    sql(
      'select count(distinct institution_id) from campuses where public_number in (458201,458202)',
    ),
    '1',
  );
  assert.equal(
    sql(
      'select count(*) from school_memberships m join campuses c using(institution_id) where c.public_number=458203',
    ),
    '0',
  );
  assert.equal(
    sql('select count(*) from campus_public_numbers where number between 458201 and 458208'),
    '8',
  );
  assert.equal(sql("select count(*) from import_exceptions where reason='ambiguite'"), '2');
  assert.equal(sql("select count(*) from campus_aliases where address_path='congo/pirogues'"), '0');
  assert.equal(
    sql(
      "select count(*) from field_submissions f join campuses c on f.campus_id=c.id join users u on u.id=f.relay_id where u.email='relais@exemple.test' and f.longitude=11.88941 and f.status='accepte' and c.longitude=11.88944 and c.public_number=458203 and c.position_source='relais' and c.origin='field'",
    ),
    '1',
  );
  assert.equal(
    sql(
      "select count(*) from campuses where public_number=458205 and publication='retiree' and private_status='a_verifier'",
    ),
    '1',
  );
  assert.equal(
    sql(
      "select count(*) from campuses where public_number=458207 and publication='brouillon' and source_publication='prete'",
    ),
    '1',
  );
  for (const [adresse, statut] of [
    ['ecole-des-pirogues-458201', 200],
    ['ecole-des-pirogues-rive-458202', 200],
    ['ecole-des-pirogues-458203', 200],
    ['ecole-des-roseaux-458205', 404],
    ['458205', 404],
    ['458207', 404],
    ['458208', 404],
  ]) {
    assert.equal((await requete(noms[0], '/ecoles/' + adresse + '/')).statusCode, statut, adresse);
  }
  console.log(
    'Catalogue vérifié hors source · homonymes, second site, fiche sans mandat, provenance, relevé, retraits et numéros réservés.',
  );
}
if (import.meta.main) await verifierCatalogue();
