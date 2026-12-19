import { type ContactSaisi, type Erreurs } from '@/domain/fiche';
import { listes } from '@/domain/listes';
import { libelleFonctionCourt } from '@/domain/libelles';
import { Case, Champ, Choix, classeChamp } from '@/components/shared/formulaire';

/**
 * Les champs du contact de la direction : sa fonction, son accord, son nom, son WhatsApp. Ceux de l'étape 3/3, et ceux de
 * « J'ai revu la direction » (ajouter le contact après « À repasser »).
 */
export function ChampsContact({
  contact,
  modifierContact,
  erreurs,
}: {
  contact: ContactSaisi;
  modifierContact: (champs: Partial<ContactSaisi>) => void;
  erreurs: Erreurs;
}) {
  return (
    <>
      <Choix
        legende="Qui ?"
        petites
        options={listes.fonction_direction.map((f) => ({
          valeur: f,
          libelle:
            libelleFonctionCourt[f].charAt(0).toUpperCase() + libelleFonctionCourt[f].slice(1),
        }))}
        valeurs={contact.fonction ? [contact.fonction] : []}
        surChoix={(f) => modifierContact({ fonction: contact.fonction === f ? null : f })}
        erreur={erreurs.fonction}
      />

      {contact.fonction === 'autre' && (
        <Champ libelle="Quelle fonction ?" facultatif erreur={erreurs.precision}>
          {(a) => (
            <input
              {...a}
              className={classeChamp}
              type="text"
              autoComplete="off"
              placeholder="Ex. : propriétaire, enseignant"
              value={contact.precision ?? ''}
              onChange={(e) => modifierContact({ precision: e.target.value })}
            />
          )}
        </Champ>
      )}

      <Champ libelle="Son nom" facultatif erreur={erreurs.nom}>
        {(a) => (
          <input
            {...a}
            className={classeChamp}
            type="text"
            autoComplete="off"
            placeholder="M. ou Mme [Nom]"
            value={contact.nom}
            onChange={(e) => modifierContact({ nom: e.target.value })}
          />
        )}
      </Champ>
      <Champ
        libelle="Son WhatsApp"
        facultatif
        aide={contact.accord ? undefined : 'Seulement avec son accord (case ci-dessous).'}
        erreur={erreurs.whatsapp}
      >
        {(a) => (
          <input
            {...a}
            className={classeChamp}
            type="tel"
            inputMode="tel"
            autoComplete="off"
            placeholder="+242 …"
            disabled={!contact.accord}
            value={contact.whatsapp}
            onChange={(e) => modifierContact({ whatsapp: e.target.value })}
          />
        )}
      </Champ>
      <Case
        checked={contact.accord}
        onChange={(coche) =>
          modifierContact({
            accord: coche,
            accordLe: coche ? new Date().toISOString() : null,
            whatsapp: coche ? contact.whatsapp : '',
          })
        }
      >
        <b>La personne accepte que NTanova lui écrive sur WhatsApp</b>
      </Case>
    </>
  );
}
