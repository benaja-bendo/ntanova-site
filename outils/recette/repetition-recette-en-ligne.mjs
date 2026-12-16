#!/usr/bin/env node
// Lot 3c (ticket 316) : la RÉPÉTITION LOCALE de la recette en ligne. Même recette (`recette-en-ligne.mjs`), mais les gestes sont posés
// en SQL sur la pile éphémère et le site est la construction ciblée servie par Wrangler. Elle prouve deux choses :
//   - la recette est VERTE sur un site qui publie comme il le doit ;
//   - la recette est ROUGE quand on introduit un défaut exprès (`--defaut`) : un retrait qui n'arrive jamais jusqu'à l'adresse
//     (`retrait`), un relevé qui ne passe plus, jeton changé à la base (`releve`) : le Worker ne relève plus la file, les fiches des
//     écoles voisines ne suivent plus ; l'adresse de l'école elle-même reste juste, la base confirmant le droit de servir à chaque visite.
//
//   node outils/recette/repetition-recette-en-ligne.mjs [--defaut retrait|releve] [--navigateurs chromium,chrome]
//        [--journal fichier] [--mesures fichier.json]
// Avec `--navigateurs`, la même histoire est rejouée ensuite par chacun de ces navigateurs (`navigateurs-recette.mjs`).
import { writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { creerBanc, RACINE } from './banc-publication.mjs';
import { jouerLaRecette, MARQUE_TEST } from './recette-en-ligne.mjs';
import { jouerSurNavigateur } from './navigateurs-recette.mjs';

const arg = (nom) => {
  const i = process.argv.indexOf(`--${nom}`);
  return i >= 0 ? process.argv[i + 1] : undefined;
};
const DEFAUT = arg('defaut');
if (DEFAUT && !['retrait', 'releve'].includes(DEFAUT)) {
  console.error('--defaut : retrait ou releve.');
  process.exit(2);
}
const banc = creerBanc({
  nom: 'recette-en-ligne',
  port: 4491,
  portRelais: 4492,
  portInspecteur: 9491,
});
const sql = (q) => banc.sql(q);
const NOM_TEST = `${MARQUE_TEST} École de recette`;
const constats = [];
const sortie = [];
const dire = (t) => {
  sortie.push(t);
  console.log(t);
};

let code = 1;
try {
  dire('— Pile éphémère, une école de test, une école témoin');
  await banc.ouvrir();
  banc.pile(['vider', 'source']);
  banc.semerEcoles(4);
  // Le numéro public est tiré par la base : on le lit, on ne le suppose pas.
  const numeroDe = (i) =>
    Number(sql(`select public_number from public.campuses where slug = 'exemple-ecole-${i}'`));
  const NUMERO_TEST = numeroDe(1);
  const NUMERO_TEMOIN = numeroDe(2);
  sql(
    `update public.institutions set name = '${NOM_TEST}' where id = 'a4000000-0000-4000-8000-000000000001'`,
  );
  sql(
    "update public.campuses set slug = 'test-ntanova-ecole-de-recette' where public_number = " +
      NUMERO_TEST,
  );
  // Le témoin est loin de l'école de test (plus de 5 km) : sa fiche ne la cite pas, elle ne doit donc jamais changer.
  sql(
    `update public.campuses set position = extensions.st_setsrid(extensions.st_makepoint(11.80, -4.60), 4326) where public_number = ${NUMERO_TEMOIN}`,
  );
  sql(`update prive.reglages_vitrine set origine_publique = '${banc.origine}'`);
  sql('delete from prive.publication_intentions');
  const chemin = (n) =>
    `/ecoles/${sql(`select slug || '-' || public_number from public.campuses where public_number = ${n}`)}/`;
  const ecole = chemin(NUMERO_TEST);
  const temoin = chemin(NUMERO_TEMOIN);
  dire(`école de test ${ecole} ; témoin ${temoin}`);

  dire('— La construction avec publication, le Worker, le relevé');
  const dossier = join(RACINE, '.publication/recette-en-ligne');
  dire(`construction : ${await banc.construire('.publication/recette-en-ligne', true)} s`);
  sql(`select prive.regler_releve_publication('${banc.jeton}')`);
  await banc.demarrerPublication(dossier, join(banc.travail, 'etat'));
  await banc.etat();

  // Le défaut exprès « releve » : le Worker ne reçoit plus le relevé (jeton faux). Les gestes sur l'école de test arrivent encore à son
  // adresse (la base confirme le droit de servir à la visite) ; ce que la recette doit voir manquer, c'est la fiche de l'école voisine.
  if (DEFAUT === 'releve') {
    dire(
      'DÉFAUT INTRODUIT : le jeton du relevé change à la base ; le Worker garde l’ancien (plus de relevé).',
    );
    sql(
      "select prive.regler_releve_publication('un-autre-jeton-que-le-worker-ne-connait-pas-0001')",
    );
  }

  const pose = (requete) => sql(requete);
  const garde = `public_number = ${NUMERO_TEST}`;
  const pilote = {
    horaires: async () =>
      pose(
        `update public.campuses set shifts = case when 'soir' = any(shifts) then '{matin}'::public.study_shift[] else '{matin,soir}'::public.study_shift[] end where ${garde}`,
      ),
    retirer: async () =>
      pose(
        `update public.campuses set publication = 'retiree', retirement_reason = 'demande_ecole' where ${garde}`,
      ),
    retablir: async () => pose(`update public.campuses set publication = 'publiee' where ${garde}`),
    renommer: async (nom) => {
      pose(
        `update public.institutions set name = '${nom}', updated_at = now() where id = 'a4000000-0000-4000-8000-000000000001';
         update public.campuses c set slug = prive.slug_campus_renomme(c.id, c.division_id, '${nom}'), updated_at = now() where ${garde}`,
      );
      return { chemin: chemin(NUMERO_TEST) };
    },
  };
  // Le défaut « retrait » : un faux Worker qui sert encore l'ancienne page après le retrait : la recette ne lit que l'adresse ;
  // on le simule en remettant la fiche `publiee` dans la base juste après le geste, SANS rien dire au registre (la ligne reste
  // ouverte et close vite) : la base confirme alors les droits à la visite, et la page revient. Le retrait n'arrive jamais.
  if (DEFAUT === 'retrait') {
    dire(
      'DÉFAUT INTRODUIT : une main remet l’école en ligne dès qu’elle est retirée (le retrait n’arrive jamais à l’adresse).',
    );
    const retirer = pilote.retirer;
    pilote.retirer = async () => {
      await retirer();
      pose(`update public.campuses set publication = 'publiee' where ${garde}`);
    };
  }

  const delais = DEFAUT
    ? { publication: 25_000, retrait: 15_000, retablissement: 25_000, nom: 25_000, photo: 5000 }
    : undefined;
  const resultat = await jouerLaRecette({
    adresse: banc.origine,
    ecole,
    temoin,
    pilote,
    pasMs: 400,
    journal: dire,
    ...(delais ? { delais } : {}),
  });
  // Les navigateurs : la même histoire, vue par chacun, à la suite (une école de test, un seul Worker).
  const navigateurs = [];
  const anciens = [ecole];
  for (const cle of (arg('navigateurs') ?? '').split(',').filter(Boolean)) {
    dire(`— Le navigateur « ${cle} »`);
    const courante = chemin(NUMERO_TEST);
    anciens.push(courante);
    const vu = await jouerSurNavigateur({
      cle,
      adresse: banc.origine,
      ecole: courante,
      temoin,
      pilote,
      nouveauNom: `${MARQUE_TEST} École renommée par ${cle}`,
      anciens: [...new Set(anciens)],
      pasMs: 400,
      journal: dire,
      ...(delais ? { delais } : {}),
    });
    anciens.push(vu.chemin);
    navigateurs.push(vu);
  }
  const mesures = arg('mesures');
  if (mesures)
    writeFileSync(
      mesures,
      JSON.stringify({ defaut: DEFAUT ?? null, ...resultat, navigateurs }, null, 2),
    );
  constats.push(resultat);
  // Sans défaut, la recette doit être verte (hors étapes en attente) ; avec défaut, elle doit être rouge : c'est ce qu'on prouve.
  const toutVert = resultat.vert && navigateurs.every((n) => n.vert);
  const toutRouge = !resultat.vert && navigateurs.every((n) => !n.vert);
  code = DEFAUT ? (toutRouge ? 0 : 1) : toutVert ? 0 : 1;
  dire(
    DEFAUT
      ? resultat.vert
        ? 'LA RECETTE N’A PAS VU LE DÉFAUT INTRODUIT : elle est trop indulgente.'
        : `La recette a vu le défaut « ${DEFAUT} » : elle est rouge, comme il faut (${resultat.echecs} échec(s)).`
      : resultat.vert
        ? 'La recette est verte sur le site qui publie comme il le doit.'
        : 'LA RECETTE EST ROUGE SANS DÉFAUT INTRODUIT : à corriger.',
  );
  for (const n of navigateurs)
    dire(`${n.nom} : ${n.vert ? 'recette verte' : `recette rouge (${n.echecs} échec(s))`}`);
} catch (e) {
  console.error(e.stack ?? String(e));
} finally {
  await banc.fermer();
}
process.exit(code);
