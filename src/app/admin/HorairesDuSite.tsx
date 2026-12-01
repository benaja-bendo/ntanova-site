import { cn } from '@/lib/utils';
import { v2 } from '@/ui/v2/classes';
import { Champ, Choix } from '@/ui/v2/formulaire';
import { dejaNote, type SaisieProfil } from '../../modele/correction-ecole';
import { jourDuCongo } from '../../modele/date-declaration';
import type { Erreurs } from '../../modele/fiche';
import { libelleHoraire, libelleLangue } from '../../modele/libelles';
import { listes } from '../../modele/listes';
import { dateLongue } from '../../modele/pointe-noire';
import type { ProfilDuSite } from '../../modele/ports';

const QUI_LE_DIT = [
  { valeur: 'ecole', libelle: 'L’école' },
  { valeur: 'administration', libelle: 'NTanova' },
] as const;

/** Coche ou décoche une valeur, en gardant l'ordre de la liste fermée. */
function basculer<T extends string>(liste: readonly T[], valeurs: readonly T[], valeur: T): T[] {
  return valeurs.includes(valeur)
    ? valeurs.filter((x) => x !== valeur)
    : liste.filter((x) => x === valeur || valeurs.includes(x));
}

/**
 * 29/11 : les horaires et les langues du site, dans « En bref » (`set_campus_profile`). Les deux listes restent côte à côte ;
 * depuis le lot 2 SaaS (ticket 258), la base date seulement la rubrique qui change (les deux si le profil est redit). Rien n'est choisi d'avance, ni la source ni le
 * jour ; ce qui est déjà noté se lit sous le jour.
 */
export function HorairesDuSite({
  avant,
  saisie,
  changer,
  erreurs,
  maternelle,
}: {
  avant: ProfilDuSite | null | undefined;
  saisie: SaisieProfil;
  changer: (nouveaux: Partial<SaisieProfil>) => void;
  erreurs: Erreurs;
  /** Le site a une crèche ou une maternelle : la question d'une famille est « mi-temps ou plein temps ? ». */
  maternelle: boolean;
}) {
  const avecProfil = saisie.horaires.length > 0 || saisie.langues.length > 0;
  // Lot 2 SaaS : chaque rubrique a sa provenance ; seule celle qui change prend la source et le jour saisis.
  const deja = dejaNote(avant, dateLongue);
  return (
    <>
      <div className={v2.large}>
        <Choix
          legende="Horaires"
          options={listes.study_shift.map((h) => ({ valeur: h, libelle: libelleHoraire[h] }))}
          valeurs={saisie.horaires}
          surChoix={(h) => changer({ horaires: basculer(listes.study_shift, saisie.horaires, h) })}
        />
        {maternelle && (
          <p className={cn(v2.mention, 'mt-2 mb-0')}>
            Une maternelle : le matin seulement, ou toute la journée.
          </p>
        )}
      </div>
      <div className={v2.large}>
        <Choix
          legende="Langues d’enseignement"
          options={listes.teaching_language.map((l) => ({ valeur: l, libelle: libelleLangue[l] }))}
          valeurs={saisie.langues}
          surChoix={(l) =>
            changer({ langues: basculer(listes.teaching_language, saisie.langues, l) })
          }
        />
      </div>
      {avecProfil && (
        <>
          <div className={v2.large}>
            <Choix
              legende="Qui le dit"
              options={QUI_LE_DIT}
              valeurs={saisie.source ? [saisie.source] : []}
              surChoix={(v) => changer({ source: saisie.source === v ? '' : v })}
              erreur={erreurs['sourceProfil']}
            />
          </div>
          <Champ libelle="Dit le" aide={deja} erreur={erreurs['ditLeProfil']}>
            {(a) => (
              <input
                {...a}
                className={v2.champ}
                type="date"
                max={jourDuCongo()}
                value={saisie.ditLe}
                onChange={(ev) => changer({ ditLe: ev.target.value })}
              />
            )}
          </Champ>
        </>
      )}
    </>
  );
}
