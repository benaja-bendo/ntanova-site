#!/usr/bin/env node
// Lot 3c (ticket 316) : la recette en ligne de la publication ciblée, EN LIGNE, avec un pilote GUIDÉ. Elle ne rejoue que sur l'école
// de test (marque « [Test NTanova] » dans son titre) et refuse toute autre adresse que celles qu'elle connaît.
//
//   node outils/recette-en-ligne.mjs --adresse https://publication-essai.ntanova.com \
//        --ecole /ecoles/<nom>-<numéro>/ --temoin /ecoles/<autre-nom>-<autre-numéro>/ [--mesures fichier.json]
//
// Pour chaque geste, le script dit quoi faire (un bouton de l'administration, ou une requête SQL gardée : elle ne touche que
// l'école dont l'institution commence par « [Test NTanova] »), attend « Entrée », puis lit ce que le site en montre et chronomètre.
// Le délai compte depuis l'Entrée : le temps de lire la consigne n'y est pas. La même recette s'éprouve en local, sans personne :
// `outils/recette/repetition-recette-en-ligne.mjs`.
import { createInterface } from 'node:readline/promises';
import { writeFileSync } from 'node:fs';
import {
  adresseAutorisee,
  cheminDeFicheValide,
  jouerLaRecette,
  MARQUE_TEST,
} from './recette/recette-en-ligne.mjs';

const arg = (nom) => {
  const i = process.argv.indexOf(`--${nom}`);
  return i >= 0 ? process.argv[i + 1] : undefined;
};
if (
  process.argv.includes('--help') ||
  process.argv.includes('--aide') ||
  process.argv.length <= 2
) {
  console.log(`Recette en ligne de la publication ciblée, guidée, sur l'école de test seulement.

  node outils/recette-en-ligne.mjs --adresse https://publication-essai.ntanova.com \\
       --ecole /ecoles/<nom>-<numéro>/ --temoin /ecoles/<autre-nom>-<autre-numéro>/ [--mesures fichier.json]

  --adresse   le Worker d'essai ciblé (ou, pour s'exercer, http://127.0.0.1:<port>) ; toute autre adresse est refusée
  --ecole     l'école de test : son titre doit commencer par « ${MARQUE_TEST} »
  --temoin    une vraie école éloignée de plus de 5 km, qui ne doit jamais changer
  --mesures   un fichier où écrire les mesures (JSON)

Le script dit chaque geste à faire, attend Entrée, puis lit ce que le site montre. Il se termine par RECETTE VERTE ou par les échecs.`);
  process.exit(0);
}
const adresse = (arg('adresse') ?? '').replace(/\/$/, '');
const ecole = arg('ecole') ?? '';
const temoin = arg('temoin') ?? '';
const production = process.argv.includes('--production-oui');
const verdict = adresseAutorisee(adresse, { production });
if (!verdict.ok) {
  console.error(`Refusé : ${verdict.raison}`);
  process.exit(2);
}
for (const [nom, chemin] of [
  ['--ecole', ecole],
  ['--temoin', temoin],
])
  if (!cheminDeFicheValide(chemin)) {
    console.error(
      `Refusé : ${nom} doit être une adresse de fiche, de la forme /ecoles/<nom>-<numéro>/ (reçu : « ${chemin} »).`,
    );
    process.exit(2);
  }
const numero = /-(\d+)\/$/.exec(ecole)[1];

const terminal = createInterface({ input: process.stdin, output: process.stdout });
const garde = `from public.institutions i where c.institution_id = i.id and i.name like '${MARQUE_TEST}%' and c.public_number = ${numero}`;
const attendre = async (consigne) => {
  console.log(`\n>>> ${consigne}`);
  await terminal.question('    Entrée quand c’est fait : ');
};
const sql = (texte) => `\n    ${texte.replaceAll('\n', '\n    ')}\n`;

const pilote = {
  horaires: () =>
    attendre(
      `GESTE 1, horaires de l'école de test. Dans l'administration, accepter une correction d'horaires sur l'école de test, OU dans l'éditeur SQL de Supabase :${sql(
        `update public.campuses c set shifts = case when 'soir' = any(c.shifts)\n  then '{matin}'::public.study_shift[] else '{matin,soir}'::public.study_shift[] end\n${garde};`,
      )}`,
    ),
  retirer: () =>
    attendre(
      `GESTE 2, retrait. Dans l'administration, retirer l'école de test (motif : demande de l'école), OU en SQL :${sql(
        `update public.campuses c set publication = 'retiree', retirement_reason = 'demande_ecole'\n${garde};`,
      )}`,
    ),
  retablir: () =>
    attendre(
      `GESTE 3, rétablissement. Dans l'administration, remettre l'école de test en ligne, OU en SQL :${sql(
        `update public.campuses c set publication = 'publiee'\n${garde};`,
      )}`,
    ),
  renommer: async (nom) => {
    const sqlNom = nom.replaceAll("'", "''");
    await attendre(
      `GESTE 4, nom changé. Dans l'administration (Propositions de la direction, ou « Identité » de l'école), changer le nom de l'établissement de test en « ${nom} » ; l'adresse de la fiche change avec lui, l'ancienne doit renvoyer vers la nouvelle. OU, dans l'éditeur SQL de Supabase :${sql(
        `update public.institutions set name = '${sqlNom}', updated_at = now()\n where id in (select c.institution_id from public.campuses c join public.institutions i on i.id = c.institution_id\n   where c.public_number = ${numero} and i.name like '${MARQUE_TEST}%');\nupdate public.campuses c set slug = prive.slug_campus_renomme(c.id, c.division_id, '${sqlNom}'), updated_at = now()\n where c.public_number = ${numero} and c.institution_id in (select id from public.institutions where name like '${MARQUE_TEST}%');`,
      )}`,
    );
    const reponse = await terminal.question(
      '    Colle la NOUVELLE adresse de la fiche (/ecoles/…-' +
        numero +
        '/ ou l’adresse complète) : ',
    );
    const chemin = reponse.trim().replace(/^https?:\/\/[^/]+/, '');
    return { chemin };
  },
  retirerPhoto: () =>
    attendre(
      "GESTE 5, photo retirée. Dans l'administration, retirer la photo publique de l'école de test (si elle n'en a pas, taper Ctrl-C : l'étape reste « ATTENTE »).",
    ),
};

try {
  const resultat = await jouerLaRecette({
    adresse,
    ecole,
    temoin,
    pilote,
    production,
    pasMs: 1000,
  });
  const sortie = arg('mesures');
  if (sortie) writeFileSync(sortie, JSON.stringify(resultat, null, 2));
  terminal.close();
  process.exit(resultat.vert ? 0 : 1);
} catch (e) {
  console.error(String(e.message ?? e));
  terminal.close();
  process.exit(2);
}
