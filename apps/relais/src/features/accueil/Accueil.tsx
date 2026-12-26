/**
 * L'accueil du relais, sans mission ni paie : les fiches que NTanova lui renvoie, sa semaine, et « Ajouter une école » toujours
 * sous le pouce. Tout se lit dans le téléphone : il marche hors ligne.
 */
import { useState } from 'react';
import { Link } from 'react-router';
import { demonstration } from '@/config/env';
import { BarreDuBas, PastilleEnLigne, Surtitre } from '@/components/relais/cadre';
import { Bande, Ebauche } from '@/components/relais/etats';
import { Button } from '@/components/ui/button';
import { IconeAide, IconeAjouter, IconeAlerte } from '@/components/ui/icones';
import { base, compteConnecte, lireMemoire } from '@/db/base-locale';
import { missionsDeLAccueil, semaineDuRelais } from '@/domain/accueil-relais';
import { appartientAuCompte, duBrouillon } from '@/domain/compte';
import { jourDuCongo } from '@/domain/date-declaration';
import type { FicheLocale } from '@/domain/fiche';
import type { ReleveRecu } from '@/domain/types';
import { CarteACorriger, DEJA_UNE_FICHE, EtatEnvoi } from '@/features/missions/Accueil';
import { PresDeVous } from '@/features/accueil/PresDeVous';
import { useApplicationInstallee, useEnLigne } from '@/hooks/useEnLigne';
import { useRequete } from '@/hooks/useRequete';
import { aller } from '@/lib/navigation';
import { commencerCorrection, commencerVisiteLibre } from '@/services/actions-fiches';

const PREMIERS_GESTES = [
  'Passez devant une école, partout au Congo.',
  'Photographiez son enseigne, et notez ce que vous voyez.',
  'Envoyez. Sans réseau, la fiche attend dans le téléphone.',
];

export interface PropsVueAccueil {
  prenom: string;
  /** `undefined` : pas encore lus. */
  releves: readonly ReleveRecu[] | undefined;
  locales: readonly FicheLocale[] | undefined;
  brouillon: boolean;
  maintenant: number;
  peutAjouter: boolean;
  avis?: string | null;
  etats?: React.ReactNode;
  presDeVous?: React.ReactNode;
  surAjouter: () => void;
  surCorriger: (recu: ReleveRecu) => void;
}

/** Ce que l'accueil montre, tout déjà lu. */
export function VueAccueil({
  prenom,
  releves,
  locales,
  brouillon,
  maintenant,
  peutAjouter,
  avis,
  etats,
  presDeVous,
  surAjouter,
  surCorriger,
}: PropsVueAccueil) {
  const corrigees = new Set(
    (locales ?? []).map((f) => f.corrigeReleveId).filter((x): x is string => !!x),
  );
  const aCorriger = missionsDeLAccueil(releves ?? [], [], corrigees, jourDuCongo());
  const semaine = semaineDuRelais(releves ?? [], maintenant);
  const neuf = releves?.length === 0 && locales?.length === 0;

  return (
    <div className="ecran">
      <header className="sticky top-0 z-10 flex items-center gap-2.5 border-b border-border bg-card py-2 pr-2 pl-4">
        <img src="/favicon.svg" alt="" width={30} height={23} />
        <h1
          className="m-0 min-w-0 flex-1 wrap-anywhere font-serif text-lg leading-tight font-bold"
          tabIndex={-1}
          data-retour-liste
        >
          Bonjour {prenom}
        </h1>
        <PastilleEnLigne />
        <Link
          to="/aide"
          aria-label="Aide"
          className="flex size-11 items-center justify-center rounded-md text-primary outline-none focus-visible:ring-[3px] focus-visible:ring-ring"
        >
          <IconeAide className="size-6" />
        </Link>
      </header>
      <main className="flex flex-1 flex-col gap-4 p-4">
        {demonstration && (
          <p className="m-0 text-sm text-muted-foreground">
            Démonstration&nbsp;: utilisez uniquement des données fictives.
          </p>
        )}
        {etats}

        {avis && (
          <Bande ton="attention" role="status" icone={<IconeAlerte />}>
            <p>{avis}</p>
          </Bande>
        )}

        {aCorriger.length > 0 && (
          <section className="flex flex-col gap-2" aria-labelledby="titre-corriger">
            <h2 id="titre-corriger" className="m-0 font-serif text-xl font-bold">
              À corriger
            </h2>
            {aCorriger.map((m) => (
              <CarteACorriger
                key={m.id}
                fiche={m}
                surCorriger={() => {
                  const recu = releves?.find((r) => r.id === m.id);
                  if (recu) surCorriger(recu);
                }}
              />
            ))}
          </section>
        )}

        {neuf && !brouillon && (
          <section
            className="flex flex-col gap-3 rounded-lg border border-border bg-card p-4"
            aria-labelledby="titre-bienvenue"
          >
            <h2 id="titre-bienvenue" className="m-0 font-serif text-xl font-bold">
              Bienvenue. Commencez par une école que vous connaissez.
            </h2>
            <ol className="m-0 flex list-decimal flex-col gap-2 pl-5">
              {PREMIERS_GESTES.map((geste) => (
                <li key={geste} className="pl-1">
                  {geste}
                </li>
              ))}
            </ol>
            <p className="m-0 text-muted-foreground">
              NTanova relit chaque fiche avant de publier.
            </p>
          </section>
        )}

        {presDeVous}

        {(releves === undefined || locales === undefined) && <Ebauche className="h-[88px]" />}

        {semaine.envoyees > 0 && (
          <section className="flex flex-col gap-2" aria-label="Cette semaine">
            <Surtitre>Cette semaine</Surtitre>
            <Link
              to="/fiches"
              className="grid auto-cols-fr grid-flow-col gap-2 text-foreground no-underline outline-none focus-visible:ring-[3px] focus-visible:ring-ring"
            >
              {(
                [
                  [semaine.envoyees, semaine.envoyees > 1 ? 'envoyées' : 'envoyée'],
                  [semaine.acceptees, semaine.acceptees > 1 ? 'acceptées' : 'acceptée'],
                  [semaine.enAttente, 'en attente'],
                ] as const
              )
                .filter(([n]) => n > 0)
                .map(([n, mot]) => (
                  <span key={mot} className="flex flex-col rounded-md bg-muted px-3 py-2.5">
                    <b className="font-serif text-[22px] leading-tight text-primary-strong tabular-nums">
                      {n}
                    </b>
                    <span className="text-[13px]">{mot}</span>
                  </span>
                ))}
            </Link>
          </section>
        )}
      </main>
      <div className="sticky bottom-0 z-10">
        <div className="border-t border-border bg-card px-4 py-2.5">
          <Button size="hero" className="w-full" disabled={!peutAjouter} onClick={surAjouter}>
            <IconeAjouter className="size-6" />
            {brouillon ? 'Reprendre la fiche en cours' : 'Ajouter une école'}
          </Button>
        </div>
        <BarreDuBas />
      </div>
    </div>
  );
}

export function Accueil() {
  const enLigne = useEnLigne();
  const installee = useApplicationInstallee();
  const profil = useRequete(() => lireMemoire('profil'));
  // L'heure se lit avec les relevés : jamais pendant le rendu.
  const lecture = useRequete(async () => ({
    releves: await lireMemoire('releves'),
    maintenant: Date.now(),
  }));
  const telephone = useRequete(async () => {
    const compte = await compteConnecte();
    const toutes = await base.fiches.toArray();
    return {
      locales: toutes.filter((f) => appartientAuCompte(f, compte)),
      brouillon: !!duBrouillon(toutes, compte),
    };
  });
  const [avis, setAvis] = useState<string | null>(null);
  const dire = (issue: 'ok' | 'brouillon_existant') => {
    setAvis(issue === 'brouillon_existant' ? DEJA_UNE_FICHE : null);
    if (issue === 'brouillon_existant') window.scrollTo({ top: 0 });
  };

  return (
    <VueAccueil
      prenom={profil?.prenom ?? ''}
      releves={lecture?.releves}
      locales={telephone?.locales}
      brouillon={telephone?.brouillon ?? false}
      maintenant={lecture?.maintenant ?? 0}
      peutAjouter={installee || enLigne}
      avis={avis}
      etats={
        <>
          <EtatEnvoi calme="cacher" />
          {!installee && (
            <Bande ton="attention" role="status" icone={<IconeAlerte />}>
              <p>
                Le mode hors ligne n’est pas encore prêt.{' '}
                {enLigne
                  ? 'Gardez le réseau jusqu’à la disparition de ce message.'
                  : 'Retrouvez du réseau pour ouvrir le formulaire.'}
              </p>
            </Bande>
          )}
        </>
      }
      presDeVous={
        <PresDeVous surChoisir={(ecole) => void commencerVisiteLibre(ecole).then(dire)} />
      }
      surAjouter={() => aller('ajouter/1')}
      surCorriger={(recu) => void commencerCorrection(recu, lecture?.releves ?? []).then(dire)}
    />
  );
}
