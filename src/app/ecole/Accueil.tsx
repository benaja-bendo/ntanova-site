/**
 * L'Accueil de Mon école (lot B, 05/12 ; planches `Cn-p2-accueil-tel` et `-ordi` ; ticket 291) : « Bonjour », puis en
 * haut les deux gestes de la page (« Gérer ma page », « Voir la page publique » et son lien à copier), puis la correction
 * à reprendre ou à suivre, puis ce que l'école peut corriger d'ici (horaires, équipements et services, et le mot de la
 * direction quand l'accès couvre tout l'établissement). À l'ordinateur, une seconde colonne : le suivi et les horaires.
 *
 * Écarts voulus avec la planche : « frais », « présentation en trois phrases » et « photo de l'entrée » ne sont pas
 * proposés, aucune de ces rubriques n'étant encore modifiable d'ici ; une action n'apparaît que le jour où elle existe.
 * « Voir la page publique » n'apparaît que si la fiche est publiée et a une adresse (`lienFichePublique`). Aucune
 * pastille ni cloche : seule une vraie question de NTanova s'annonce (sur « Suivi »).
 */
import { useState } from 'react';
import { texteDuContact } from '../../modele/contact-propose';
import type { PageEquipements } from '../../modele/equipements-proposes';
import { libellesDesHoraires } from '../../modele/presentation-fiche';
import {
  correctionOuverte,
  libelleRubrique,
  lienFichePublique,
  propositionSuivie,
  publicationDesHoraires,
  type RubriqueVitrine,
} from '../../modele/vitrine-ecole';
import { cn } from '@/lib/utils';
import { v2 } from '@/ui/v2/classes';
import { Icone } from '@/ui/icones/Icone';
import {
  EtatDeLecture,
  gesteDuSite,
  phraseDeLaCorrection,
  phraseDeLaSaisie,
  phraseDuSuivi,
  suiviesDuSite,
  type EtatPageDuSite,
  type Lecture,
  type Suivie,
} from './MaPage';
import type { RubriqueEcole } from './session-onglet';

/** Ce que dit la rubrique des équipements aujourd'hui, en quelques mots. */
function etatDesEquipements(e: PageEquipements): string {
  const presents = e.lignes.filter((l) => l.etat === 'present').length;
  return presents
    ? `${presents} renseigné${presents > 1 ? 's' : ''}`
    : 'Aucun équipement renseigné';
}

/** Un geste de l'Accueil : un titre, une ligne qui dit pourquoi, et la rubrique qu'il ouvre. */
function Action({
  titre,
  detail,
  surClic,
}: {
  titre: string;
  detail: string;
  surClic: () => void;
}) {
  return (
    <li>
      <button
        type="button"
        onClick={surClic}
        className="flex min-h-16 w-full cursor-pointer items-center gap-3 rounded-xl border border-border bg-card px-4 py-2.5 text-left font-sans text-foreground outline-none focus-visible:ring-[3px] focus-visible:ring-ring [@media(hover:hover)]:hover:bg-muted"
      >
        <span className="flex min-w-0 flex-1 flex-col leading-tight">
          <b className="text-base">{titre}</b>
          <span className="text-sm text-muted-foreground">{detail}</span>
        </span>
        <Icone nom="suite" style={{ width: 20, height: 20 }} className="shrink-0" aria-hidden />
      </button>
    </li>
  );
}

/** Une ligne du suivi : la rubrique, puis ce que dit le suivi de sa correction. */
function LigneDeSuivi({ s, lecture }: { s: Suivie; lecture: Extract<Lecture, { etat: 'pret' }> }) {
  return (
    <li>
      <b>{libelleRubrique[s.rubrique]}</b> : {phraseDeLaCorrection(s, lecture).phrase}
    </li>
  );
}

export function Accueil({
  etat,
  prenom,
  libelleDuSite,
  originePublique,
  aller,
}: {
  etat: EtatPageDuSite;
  /** Le premier mot du nom de la personne, s'il est connu. */
  prenom: string | null;
  /** « Site Plateau » ou « Tout l'établissement ». */
  libelleDuSite: string;
  originePublique: string;
  aller: (r: RubriqueEcole, rubriquePage?: RubriqueVitrine | null) => void;
}) {
  const [copie, setCopie] = useState<string | null>(null);
  const { lecture } = etat;
  if (lecture.etat !== 'pret') return <EtatDeLecture etat={etat} />;
  const geste = gesteDuSite(lecture);
  const publication = publicationDesHoraires(lecture.page, propositionSuivie(lecture.propositions));
  const fiche = lienFichePublique(lecture.page, originePublique);
  const suivies = suiviesDuSite(lecture);
  const enCours = suivies.filter((s) => correctionOuverte(s.p));
  const enLigne = suivies.filter((s) => s.p.statut === 'en_ligne');
  const saisi = (r: RubriqueVitrine) => etat.saisies.includes(r);

  const copier = () => {
    if (!fiche) return;
    const impossible = 'Copie impossible ici : ouvrez la page, puis copiez son adresse.';
    if (!navigator.clipboard?.writeText) return setCopie(impossible);
    navigator.clipboard.writeText(fiche).then(
      () => setCopie('Lien copié.'),
      () => setCopie(impossible),
    );
  };

  return (
    <div className="grid gap-4 lg:grid-cols-[minmax(0,1fr)_minmax(0,22rem)] lg:items-start lg:gap-6">
      <div className="flex min-w-0 flex-col gap-4">
        <section className="flex flex-col gap-1" aria-labelledby="accueil-bonjour">
          <h2
            id="accueil-bonjour"
            className="m-0 font-serif text-2xl font-bold text-primary-strong"
          >
            {prenom ? `Bonjour ${prenom}` : 'Bonjour'}
          </h2>
          <p className="text-muted-foreground">
            Voici ce qui aiderait le plus les familles, sur ce site ({libelleDuSite}).
          </p>
        </section>

        {/* Ticket 291 : les deux gestes de la page, en haut, à toute largeur et pendant une saisie. */}
        <section className="flex flex-col gap-2" aria-label="Votre page" data-gestes-de-la-page>
          <div className="flex flex-wrap gap-2">
            <button
              type="button"
              className={cn(v2.bouton, 'max-sm:w-full')}
              onClick={() => aller('page')}
            >
              Gérer ma page
            </button>
            {fiche && (
              <a
                className={cn(v2.boutonSecondaire, 'max-sm:w-full')}
                href={fiche}
                target="_blank"
                rel="noopener"
              >
                Voir la page publique<span className="sr-only"> (nouvel onglet)</span>
              </a>
            )}
            {fiche && (
              <button
                type="button"
                className={cn(v2.boutonSecondaire, 'max-sm:w-full')}
                onClick={copier}
              >
                Copier le lien
              </button>
            )}
          </div>
          {fiche ? (
            <p className="m-0 min-h-5 text-sm text-muted-foreground" role="status">
              {copie}
            </p>
          ) : (
            <p className="m-0 text-sm text-muted-foreground">
              {lecture.page.publie
                ? 'Votre page n’a pas encore d’adresse publique.'
                : 'Votre page n’est pas encore visible des familles.'}
            </p>
          )}
        </section>

        {(geste !== 'gerer' || etat.saisieEnCours) && (
          <section
            className={cn(v2.carte, 'border-2 border-primary')}
            aria-labelledby="accueil-action"
          >
            <h2 id="accueil-action" className={v2.titreSection}>
              {geste === 'repondre'
                ? 'NTanova vous pose une question'
                : geste === 'suivre'
                  ? 'Votre correction est en cours'
                  : 'Votre page'}
            </h2>
            <p>{geste === 'gerer' ? phraseDeLaSaisie(etat.saisies) : phraseDuSuivi(lecture)}</p>
            <button
              type="button"
              className={cn(v2.bouton, 'w-full lg:w-fit')}
              onClick={() =>
                // « Reprendre ma correction » rouvre la rubrique commencée ; sinon on suit la correction.
                geste === 'gerer' ? aller('page', etat.saisies[0] ?? null) : aller('suivi')
              }
            >
              {geste === 'repondre'
                ? 'Répondre à NTanova'
                : geste === 'suivre'
                  ? 'Suivre ma correction'
                  : 'Reprendre ma correction'}
            </button>
          </section>
        )}

        <section aria-labelledby="accueil-familles" className="flex flex-col gap-2">
          <h2 id="accueil-familles" className={v2.titreSection}>
            Ce que vous pouvez corriger
          </h2>
          <ul className="m-0 flex list-none flex-col gap-2 p-0">
            <Action
              titre="Vérifiez votre contact et vos inscriptions"
              detail={
                saisi('contact')
                  ? 'Une saisie est commencée, pas encore envoyée.'
                  : (texteDuContact({
                      telephonePublic: lecture.contact.telephonePublic,
                      numeroEnseigne: lecture.contact.numeroEnseigne,
                      confirme: lecture.contact.confirme,
                      inscriptions: lecture.contact.inscriptions,
                    }) ?? 'Aucun numéro public ni date d’inscription renseignés')
              }
              surClic={() => aller('page', 'contact')}
            />
            <Action
              titre="Vérifiez vos horaires"
              detail={
                saisi('horaires')
                  ? 'Une saisie est commencée, pas encore envoyée.'
                  : lecture.page.horaires.length
                    ? libellesDesHoraires(lecture.page.horaires).join(' · ')
                    : 'Aucun horaire renseigné'
              }
              surClic={() => aller('page', 'horaires')}
            />
            <Action
              titre="Vérifiez vos équipements et services"
              detail={
                saisi('equipements')
                  ? 'Une saisie est commencée, pas encore envoyée.'
                  : etatDesEquipements(lecture.equipements)
              }
              surClic={() => aller('page', 'equipements')}
            />
            {/* Le mot ne se propose qu'avec l'accès à tout l'établissement : sinon, aucune action qui n'existe pas. */}
            {lecture.mot.peutProposer && (
              <Action
                titre="Vérifiez le mot de la direction"
                detail={
                  saisi('mot')
                    ? 'Une saisie est commencée, pas encore envoyée.'
                    : lecture.mot.texte
                      ? 'Commun à tout l’établissement'
                      : 'Aucun mot enregistré'
                }
                surClic={() => aller('page', 'mot')}
              />
            )}
          </ul>
        </section>
      </div>

      <div className="flex min-w-0 flex-col gap-4">
        <section className={v2.carte} aria-labelledby="accueil-suivi">
          <h2 id="accueil-suivi" className={v2.titreSection}>
            Suivi
          </h2>
          {enCours.length === 0 && enLigne.length === 0 ? (
            <p className="text-muted-foreground">Aucune correction en cours.</p>
          ) : (
            <>
              {enCours.length > 0 && (
                <div className="flex flex-col gap-1">
                  <h3 className="m-0 text-xs font-bold tracking-[0.08em] text-muted-foreground uppercase">
                    En cours
                  </h3>
                  <ul className="m-0 flex list-none flex-col gap-1 p-0">
                    {enCours.map((s) => (
                      <LigneDeSuivi key={s.p.id} s={s} lecture={lecture} />
                    ))}
                  </ul>
                </div>
              )}
              {enLigne.length > 0 && (
                <div className="flex flex-col gap-1">
                  <h3 className="m-0 text-xs font-bold tracking-[0.08em] text-muted-foreground uppercase">
                    En ligne
                  </h3>
                  <ul className="m-0 flex list-none flex-col gap-1 p-0">
                    {enLigne.map((s) => (
                      <LigneDeSuivi key={s.p.id} s={s} lecture={lecture} />
                    ))}
                  </ul>
                </div>
              )}
            </>
          )}
          <button type="button" className={cn(v2.lien, 'w-fit')} onClick={() => aller('suivi')}>
            Voir le suivi
          </button>
        </section>

        <section className={v2.carte} aria-labelledby="accueil-horaires">
          <h2 id="accueil-horaires" className={v2.titreSection}>
            Vos horaires
          </h2>
          {/* Revue du fondateur : le catalogue (acceptés par NTanova) n'est pas la fiche (mise en ligne constatée). */}
          <dl className="m-0 flex flex-col gap-1 [&_dd]:m-0 [&_dt]:text-sm [&_dt]:text-muted-foreground">
            <dt>Enregistrés au catalogue</dt>
            <dd className="font-bold">
              {lecture.page.horaires.length
                ? libellesDesHoraires(lecture.page.horaires).join(' · ')
                : 'aucun horaire'}
            </dd>
            <dt className="mt-2">Sur votre page</dt>
            <dd>{publication.phrase}</dd>
          </dl>
        </section>
      </div>
    </div>
  );
}
