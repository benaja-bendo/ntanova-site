import type { ReactNode } from 'react';
import { v2 } from '@/ui/v2/classes';
import type { FormulaireEcole } from '../../modele/correction-ecole';
import type { Erreurs } from '../../modele/fiche';
import { listes, type Valeur } from '../../modele/listes';
import { libelleNiveau, libelleTypeEcole } from '../../modele/libelles';
import { Champ, Choix } from '@/ui/v2/formulaire';

/** Les champs d'une fiche : ceux qu'on corrige, et ceux d'une école qu'on ajoute. */
export function ChampsFiche({
  champs,
  erreurs,
  changer,
  apresNom,
  apresNiveaux,
  sansNomNiType = false,
}: {
  champs: FormulaireEcole;
  erreurs: Erreurs;
  changer: (nouveaux: Partial<FormulaireEcole>) => void;
  /** Ticket 203 (A4) : « En bref » ajoute le sigle et le nom du site sous le nom. */
  apresNom?: ReactNode;
  /** 29/11 : « En bref » ajoute les horaires et les langues du site sous les niveaux. */
  apresNiveaux?: ReactNode;
  /** Ticket 236 : un nouveau site garde le nom et le type de l'école. */
  sansNomNiType?: boolean;
}) {
  const basculerNiveau = (n: Valeur<'niveau'>) =>
    changer({
      niveaux: champs.niveaux.includes(n)
        ? champs.niveaux.filter((x) => x !== n)
        : listes.niveau.filter((x) => x === n || champs.niveaux.includes(x)),
    });
  return (
    <>
      {!sansNomNiType && (
        <Champ libelle="Nom" erreur={erreurs.nom}>
          {(a) => (
            <input
              {...a}
              className={v2.champ}
              type="text"
              autoComplete="off"
              value={champs.nom}
              onChange={(ev) => changer({ nom: ev.target.value })}
            />
          )}
        </Champ>
      )}
      {apresNom}
      {!sansNomNiType && (
        <Champ libelle="Type d'école" erreur={erreurs.typeEcole}>
          {(a) => (
            <select
              {...a}
              className={v2.champ}
              value={champs.typeEcole}
              onChange={(ev) => changer({ typeEcole: ev.target.value as Valeur<'type_ecole'> })}
            >
              {(Object.keys(libelleTypeEcole) as Valeur<'type_ecole'>[]).map((t) => (
                <option key={t} value={t}>
                  {libelleTypeEcole[t]}
                </option>
              ))}
            </select>
          )}
        </Champ>
      )}
      <div className={v2.large}>
        <Choix
          legende="Niveaux"
          options={listes.niveau.map((n) => ({ valeur: n, libelle: libelleNiveau[n] }))}
          valeurs={champs.niveaux}
          surChoix={basculerNiveau}
          erreur={erreurs.niveaux}
        />
      </div>
      {apresNiveaux}
      <Champ libelle="Programme et langues" facultatif erreur={erreurs.programme}>
        {(a) => (
          <input
            {...a}
            className={v2.champ}
            type="text"
            autoComplete="off"
            value={champs.programme}
            onChange={(ev) => changer({ programme: ev.target.value })}
          />
        )}
      </Champ>
      <Champ libelle="Repère" facultatif erreur={erreurs.repere}>
        {(a) => (
          <input
            {...a}
            className={v2.champ}
            type="text"
            autoComplete="off"
            value={champs.repere}
            onChange={(ev) => changer({ repere: ev.target.value })}
          />
        )}
      </Champ>
      <Champ libelle="Numéro sur l'enseigne" facultatif erreur={erreurs.numeroEnseigne}>
        {(a) => (
          <input
            {...a}
            className={v2.champ}
            type="tel"
            inputMode="tel"
            autoComplete="off"
            placeholder="+242 …"
            value={champs.numeroEnseigne}
            onChange={(ev) => changer({ numeroEnseigne: ev.target.value })}
          />
        )}
      </Champ>
    </>
  );
}
