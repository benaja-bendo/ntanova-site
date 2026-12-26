/** Étape 3 : la rencontre (la direction et les personnes à contacter). */
import {
  ajouterUnePersonne,
  contactVide,
  erreursEtape3,
  retirerUnePersonne,
  type ContactSaisi,
  type Erreurs,
  type FicheLocale,
} from '@/domain/fiche';
import { PERSONNES_MAX } from '@/domain/contacts';
import { listes, type Valeur } from '@/domain/listes';
import { libelleDirection } from '@/domain/libelles';
import { aller } from '@/lib/navigation';
import { EnteteEtape } from '@/components/relais/composants';
import { Segments, TitreAvecAide } from '@/components/shared/choix';
import { Bandeau, Champ, Erreur, classeBouton, classeChamp } from '@/components/shared/formulaire';
import { EnvoyerSansBonus } from '@/features/ajouter/Bonus';
import { useEnregistrer, type Modifier } from '@/features/ajouter/fiche-en-cours';
import { PiedEtape, BoutonAbandonner } from '@/features/ajouter/composants-etape';
import { ChampsContact } from '@/features/ajouter/ChampsContact';
import { useErreurs } from '@/features/ajouter/useErreurs';

export function Etape3({ fiche, modifier }: { fiche: FicheLocale; modifier: Modifier }) {
  const { erreurs, valider } = useErreurs(erreursEtape3(fiche));
  const contact = fiche.contact ?? contactVide();
  const modifierContact = (champs: Partial<ContactSaisi>) =>
    modifier({ contact: { ...contact, ...champs } });
  // Les personnes en plus de la direction (ticket #96), chacune avec ses propres champs.
  const autres = fiche.autresPersonnes ?? [];
  const modifierAutre = (id: string, champs: Partial<ContactSaisi>) =>
    modifier({ autresPersonnes: autres.map((p) => (p.id === id ? { ...p, ...champs } : p)) });

  // Le contact de la direction est déjà confirmé, ou déjà parti avec la fiche qu'on corrige : rien à redemander.
  const choixDeLaDirection = !fiche.taches || fiche.taches.direction;

  const choisirDirection = (direction: Valeur<'direction_vue'>) =>
    modifier({ direction, contact: direction === 'absente' ? null : contact });

  const enregistrerLaFiche = useEnregistrer(fiche);
  return (
    <EcranEtape3
      fiche={fiche}
      modifier={modifier}
      erreurs={erreurs}
      contact={contact}
      modifierContact={modifierContact}
      autres={autres}
      modifierAutre={modifierAutre}
      choixDeLaDirection={choixDeLaDirection}
      choisirDirection={choisirDirection}
      valider={valider}
      enregistrer={enregistrerLaFiche}
    />
  );
}

function EcranEtape3({
  fiche,
  modifier,
  erreurs,
  contact,
  modifierContact,
  autres,
  modifierAutre,
  choixDeLaDirection,
  choisirDirection,
  valider,
  enregistrer,
}: {
  fiche: FicheLocale;
  modifier: Modifier;
  erreurs: Erreurs;
  contact: ContactSaisi;
  modifierContact: (champs: Partial<ContactSaisi>) => void;
  autres: NonNullable<FicheLocale['autresPersonnes']>;
  modifierAutre: (id: string, champs: Partial<ContactSaisi>) => void;
  choixDeLaDirection: boolean;
  choisirDirection: (d: Valeur<'direction_vue'>) => void;
  valider: () => boolean;
  enregistrer: () => Promise<void>;
}) {
  return (
    <div className="ecran">
      <EnteteEtape etape={3} titre="La rencontre" retour="ajouter/2" type={fiche.type} />
      <main className="flex flex-1 flex-col gap-[18px] px-4 py-3.5">
        {!choixDeLaDirection && (
          <section
            className="flex flex-col gap-2.5 rounded-lg border border-border bg-card p-3.5"
            aria-label="Rien à refaire"
          >
            <p>
              <b>{fiche.taches?.libre ? 'Rien à demander ici.' : 'Rien à refaire ici.'}</b>{' '}
              {fiche.taches?.libre
                ? 'Vous passiez devant : personne à rencontrer.'
                : fiche.type === 'correction'
                  ? 'Le contact de la direction est déjà parti avec cette fiche.'
                  : 'Le contact de la direction est déjà confirmé.'}
            </p>
          </section>
        )}

        {choixDeLaDirection && (
          <>
            {fiche.type === 'correction' && fiche.taches?.direction && (
              <Bandeau ton="attente" icone="alerte">
                <p>
                  <b>À redonner.</b> Le contact de la direction n’est pas arrivé chez NTanova avec
                  la première fiche. Donnez-le de nouveau : il reste privé.
                </p>
              </Bandeau>
            )}
            <section className="flex flex-col gap-2" aria-label="La rencontre">
              <TitreAvecAide
                titre="Avez-vous parlé à quelqu’un de l’école&nbsp;?"
                libelleAide="Aide : la rencontre"
                aide={
                  <>
                    <p>
                      Cette partie est privée&nbsp;: seul NTanova la voit, et elle s’efface du
                      téléphone une fois envoyée.
                    </p>
                    <p className="mt-2">
                      À dire&nbsp;: «&nbsp;Votre numéro ne sera jamais publié. NTanova vous écrira
                      au sujet de la fiche de l'école, et l'effacera si vous le demandez.&nbsp;»
                    </p>
                  </>
                }
              />
              <Segments
                legende="Avez-vous parlé à quelqu’un de l’école ?"
                options={listes.direction_vue.map((d) => ({
                  valeur: d,
                  libelle: libelleDirection[d],
                }))}
                valeur={fiche.direction}
                surChoix={choisirDirection}
              />
              {erreurs.direction && <Erreur>{erreurs.direction}</Erreur>}
            </section>

            {fiche.direction === 'vue' && (
              <>
                <section
                  aria-label="La personne"
                  className="flex flex-col gap-3.5 rounded-lg border border-border bg-card p-3.5"
                >
                  <ChampsContact
                    contact={contact}
                    modifierContact={modifierContact}
                    erreurs={erreurs}
                  />
                </section>
                {autres.map((p, i) => (
                  <div
                    key={p.id}
                    className="flex flex-col gap-3.5 rounded-lg border border-border bg-card p-3.5"
                    role="group"
                    aria-label={`Autre personne ${i + 1}`}
                  >
                    <h3 className="m-0 font-serif text-lg font-bold">Une autre personne</h3>
                    <ChampsContact
                      contact={p}
                      modifierContact={(champs) => modifierAutre(p.id, champs)}
                      erreurs={erreursDeLaPersonne(erreurs, i)}
                    />
                    <button
                      type="button"
                      className={classeBouton({ variant: 'link' })}
                      onClick={() =>
                        modifier({
                          autresPersonnes: retirerUnePersonne(fiche, p.id).autresPersonnes ?? [],
                        })
                      }
                    >
                      Retirer cette personne
                    </button>
                  </div>
                ))}
                {autres.length + 1 < PERSONNES_MAX ? (
                  <div className="flex flex-col gap-2.5">
                    <button
                      type="button"
                      className={classeBouton({
                        variant: 'outline',
                        size: 'lg',
                        className: 'w-full',
                      })}
                      onClick={() =>
                        modifier({
                          autresPersonnes:
                            ajouterUnePersonne(fiche, crypto.randomUUID()).autresPersonnes ?? [],
                        })
                      }
                    >
                      Ajouter une autre personne
                    </button>
                  </div>
                ) : (
                  <p className="m-0 text-[13px] text-muted-foreground">
                    Trois personnes au plus par fiche.
                  </p>
                )}
              </>
            )}

            {fiche.direction === 'absente' && (
              <>
                <p className="m-0 text-[13px] text-muted-foreground">
                  La fiche part quand même. Vous repasserez voir la direction.
                </p>
              </>
            )}

            {fiche.direction === 'refus' && (
              <>
                <Champ libelle="Ce qu'on vous a dit" facultatif erreur={erreurs.note}>
                  {(a) => (
                    <textarea
                      {...a}
                      className={classeChamp}
                      rows={3}
                      placeholder="Ex. : la direction ne veut pas apparaître"
                      value={contact.note}
                      onChange={(e) => modifierContact({ note: e.target.value })}
                    />
                  )}
                </Champ>
                <p className="m-0 text-[13px] text-muted-foreground">
                  NTanova lit chaque refus avant de publier quoi que ce soit.
                </p>
              </>
            )}
          </>
        )}

        <Champ libelle="Remarque" facultatif>
          {(a) => (
            <input
              {...a}
              className={classeChamp}
              type="text"
              maxLength={300}
              placeholder="Ex. : inscriptions ouvertes jusqu’au 30"
              value={fiche.remarque ?? ''}
              onChange={(e) => modifier({ remarque: e.target.value })}
            />
          )}
        </Champ>

        <BoutonAbandonner fiche={fiche} />
      </main>
      <PiedEtape>
        <button
          type="button"
          className={classeBouton({ size: 'xl', className: 'w-full' })}
          onClick={() => {
            if (valider()) aller('ajouter/bonus');
          }}
        >
          Suivant : le bonus
        </button>
        <EnvoyerSansBonus avant={valider} enregistrer={enregistrer} />
      </PiedEtape>
    </div>
  );
}

/** Les erreurs d'une personne en plus : celles de `personne<rang>.…`, sous le nom du champ. */
function erreursDeLaPersonne(erreurs: Erreurs, rang: number): Erreurs {
  const prefixe = `personne${rang}.`;
  return Object.fromEntries(
    Object.entries(erreurs)
      .filter(([cle]) => cle.startsWith(prefixe))
      .map(([cle, message]) => [cle.slice(prefixe.length), message]),
  );
}
