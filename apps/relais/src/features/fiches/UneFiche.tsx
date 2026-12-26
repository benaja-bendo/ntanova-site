import { useState } from 'react';
import { ApercuPhotos } from '@/features/ajouter/DejaRecu';
import { ecrirePosition } from '@/domain/coordonnees';
import { avecLaravel, missionsEtPaie } from '@/config/env';
/**
 * « Une de mes fiches » (lot F du ticket 165, canevas « Espace relais ») : ce que le relais lit quand il ouvre une de ses
 * fiches. Où elle en est (envoyée, acceptée, en ligne) ; le message de NTanova ; « Voir la
 * page de l'école » quand elle est en ligne ; ce qui vient de son relevé ; ce qui manque encore ; ce qu'elle rapporte. Tout
 * vient de ce que le téléphone garde : l'écran marche hors ligne.
 */
import { useRelais } from '@/stores/useRelais';
import { appartientAuCompte } from '@/domain/compte';
import { correctionsConnues } from '@/domain/taches';
import {
  ceQuiManqueEncore,
  ceQuiVientDuReleve,
  etapesDeLaFiche,
  raisonDeNTanova,
} from '@/domain/ma-fiche';
import { francs, paieDeLaFiche, vendrediLong } from '@/domain/paie';
import { base, compteConnecte, lireMemoire } from '@/db/base-locale';
import { useRequete } from '@/hooks/useRequete';
import { jour } from '@/components/relais/composants';
import { libelleFonctionCourt } from '@/domain/libelles';
import { aller } from '@/lib/navigation';
import { cn } from '@/lib/utils';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
  IconeAttente,
  IconeCorriger,
  IconeFait,
  IconeOuvrirAilleurs,
  IconeRefus,
  IconeTelephone,
} from '@/components/ui/icones';
import { BarreDuBas, EnTeteRetour } from '@/components/relais/cadre';
import { Bande, ChargementEcran, EtatVide } from '@/components/relais/etats';
import { GestesDeLaFiche } from '@/features/fiches/MesFiches';

export function UneFiche({ releveId }: { releveId: string }) {
  const { api } = useRelais();
  const [photos, montrer] = useState(false);
  const site = api.session.adresses?.().site.replace(/\/$/, '') ?? '';
  const recus = useRequete(() => lireMemoire('releves'));
  const paie = useRequete(async () => (await lireMemoire('paie')) ?? null);
  // Ses fiches dans le téléphone : celle-ci tant qu'elle n'est pas partie, et une correction qui en serait déjà partie.
  const locales = useRequete(async () => {
    const compte = await compteConnecte();
    return (await base.fiches.where('etat').notEqual('brouillon').toArray()).filter((f) =>
      appartientAuCompte(f, compte),
    );
  });

  if (recus === undefined || paie === undefined || locales === undefined)
    return <ChargementEcran titre="Une de mes fiches" />;
  const recu = (recus ?? []).find((r) => r.id === releveId);
  const locale = locales.find((f) => f.id === releveId);

  if (!recu) {
    return (
      <div className="ecran">
        <EnTeteRetour
          titre={locale ? locale.nomEnseigne || 'Fiche sans nom' : 'Une de mes fiches'}
          sousTitre={
            locale
              ? locale.etat === 'refusee'
                ? avecLaravel
                  ? 'Envoi refusé'
                  : 'Refusée par la base'
                : 'Sur le téléphone'
              : undefined
          }
          retour="fiches"
          libelleRetour="Retour à mes fiches"
        />
        <main className="flex flex-1 flex-col gap-3.5 px-4 py-3.5">
          {locale ? (
            <>
              {(!avecLaravel || locale.etat !== 'refusee') && (
                <Bande ton="neutre" icone={<IconeTelephone />}>
                  {avecLaravel ? (
                    <p>
                      La réception reste à confirmer. Laissez cette fiche sur le téléphone et
                      rouvrez l’application en ligne pour reprendre l’envoi.
                    </p>
                  ) : (
                    <p>
                      <b>NTanova ne l’a pas encore reçue.</b> Elle part dès que le téléphone
                      capte&nbsp;; son détail s’affiche ensuite ici.
                    </p>
                  )}
                </Bande>
              )}
              <GestesDeLaFiche id={locale.id} />
            </>
          ) : (
            <EtatVide
              titre="Cette fiche n’est plus dans votre liste."
              action={
                <Button variant="outline" onClick={() => aller('fiches')}>
                  Retour à mes fiches
                </Button>
              }
            />
          )}
        </main>
        <BarreDuBas />
      </div>
    );
  }

  const etapes = etapesDeLaFiche(recu);
  const raison = raisonDeNTanova(recu);
  const contenu = ceQuiVientDuReleve(recu);
  const manques = recu.statut === 'refuse' ? [] : ceQuiManqueEncore(recu);
  const sesPaies = paie ? paieDeLaFiche(paie, recu.id) : null;
  // Une correction partie du téléphone : la fiche reste « à corriger » chez NTanova jusqu'à sa décision.
  const corrigee = correctionsConnues(recus, locales).get(recu.id);
  const enLigne = recu.statut === 'accepte' && recu.pageEnLigne != null;
  const paieTexte = phraseDeLaPaie(recu.statut, sesPaies, paie === null);

  return (
    <div className="ecran">
      <EnTeteRetour
        titre={recu.nomEnseigne}
        sousTitre={`Relevée ${quandCourt(recu.prisLe)}`}
        retour="fiches"
        libelleRetour="Retour à mes fiches"
      />
      <main className="flex flex-1 flex-col gap-3.5 px-4 py-3.5">
        <ol
          aria-label="Où en est la fiche"
          className="m-0 grid list-none grid-cols-3 rounded-lg border border-border bg-card px-2 py-3.5"
        >
          {etapes.map((e) => (
            <li key={e.cle} className="flex flex-col items-center gap-1 text-center">
              <span
                aria-hidden
                className={cn(
                  'flex size-7 items-center justify-center rounded-full',
                  e.etat === 'faite' && 'bg-primary text-primary-foreground',
                  e.etat === 'en_cours' && 'border-2 border-primary bg-card text-primary',
                  e.etat === 'a_venir' && 'border-2 border-border bg-card',
                  e.etat === 'arretee' && 'bg-destructive text-blanc',
                )}
              >
                {e.etat === 'faite' && <IconeFait className="size-4 [stroke-width:2.6]" />}
                {e.etat === 'en_cours' && <IconeAttente className="size-4" />}
                {e.etat === 'arretee' && <IconeRefus className="size-4 [stroke-width:2.6]" />}
              </span>
              <b className={cn('text-sm', e.etat === 'a_venir' && 'text-muted-foreground')}>
                {e.libelle}
              </b>
            </li>
          ))}
        </ol>

        {enLigne && (
          <Bande ton="succes" icone={<IconeFait />}>
            <p>
              <b>La page de l’école est en ligne.</b> Merci&nbsp;!
            </p>
          </Bande>
        )}
        {raison && (
          <Bande
            ton={
              recu.statut === 'refuse'
                ? 'danger'
                : recu.statut === 'accepte'
                  ? 'succes'
                  : 'attention'
            }
            icone={
              recu.statut === 'refuse' ? (
                <IconeRefus />
              ) : recu.statut === 'accepte' ? (
                <IconeFait />
              ) : (
                <IconeCorriger />
              )
            }
          >
            <p>
              <b>NTanova&nbsp;:</b> «&nbsp;{raison}&nbsp;»
            </p>
          </Bande>
        )}
        {recu.statut === 'a_corriger' && corrigee && (
          <Badge variant="neutre" className="self-start">
            {corrigee}
          </Badge>
        )}
        {!(recu.statut === 'a_corriger' && corrigee) && <GestesDeLaFiche id={recu.id} />}
        {enLigne && (
          <Button variant="outline" size="lg" className="w-full" asChild>
            <a href={`${site}/ecoles/${recu.pageEnLigne}/`} target="_blank" rel="noopener">
              <IconeOuvrirAilleurs />
              Voir la page de l’école
            </a>
          </Button>
        )}

        <section
          aria-labelledby="titre-releve"
          className="flex flex-col rounded-lg border border-border bg-card px-3.5 pt-3 pb-1"
        >
          <h2 id="titre-releve" className="m-0 pb-1.5 font-serif text-lg font-bold">
            Ce que j’ai relevé
          </h2>
          {enLigne && (
            <p className="m-0 pb-2.5 text-[15px] text-muted-foreground">
              La page de l’école peut montrer autre chose : NTanova garde parfois ce qu’elle disait
              déjà.
            </p>
          )}
          <dl className="m-0">
            {[
              ...contenu,
              ...(avecLaravel && recu.position
                ? [{ libelle: 'Position relevée', valeur: ecrirePosition(recu.position) }]
                : []),
              ...(recu.contactConfirmeLe
                ? [
                    {
                      libelle: 'Le contact de la direction',
                      valeur: `Confirmé · ${recu.contactFonction ? libelleFonctionCourt[recu.contactFonction] : ''}`,
                    },
                  ]
                : []),
            ].map((c) => (
              <div
                key={c.libelle}
                className="flex items-start gap-2.5 border-t border-border py-2.5"
              >
                <IconeFait className="mt-[3px] size-[18px] text-primary [stroke-width:2.4]" />
                <span className="flex flex-col">
                  <dt className="font-bold">{c.libelle}</dt>
                  <dd className="m-0 text-[13px] text-muted-foreground">{c.valeur}</dd>
                </span>
              </div>
            ))}
          </dl>
          {avecLaravel && recu.photos.length > 0 && (
            <div className="mb-3 flex flex-col gap-2">
              {recu.statut === 'accepte' && recu.photosSurLaPage?.length === 0 && (
                <p className="m-0 border-t border-border pt-2.5 text-[15px] text-muted-foreground">
                  {recu.photos.length > 1
                    ? 'NTanova a reçu vos photos. Aucune n’est sur la page.'
                    : 'NTanova a reçu votre photo. Elle n’est pas sur la page.'}
                </p>
              )}
              <Button
                variant="outline"
                size="lg"
                aria-expanded={photos}
                onClick={() => montrer(!photos)}
              >
                {photos ? 'Masquer les photos' : 'Voir les photos reçues'}
              </Button>
              {photos && <ApercuPhotos releveId={recu.id} roles={recu.photos} />}
            </div>
          )}
        </section>

        {manques.length > 0 && (
          <section
            aria-labelledby="titre-manques"
            className="flex flex-col rounded-lg border border-border bg-card px-3.5 pt-3 pb-1"
          >
            <h2 id="titre-manques" className="m-0 pb-1.5 font-serif text-lg font-bold">
              Ce qui manque encore
            </h2>
            <ul className="m-0 list-none p-0">
              {manques.map((m) => (
                <li key={m} className="flex items-start gap-2.5 border-t border-border py-2.5">
                  <span
                    aria-hidden
                    className="mx-[5px] mt-2 size-2 shrink-0 rounded-full bg-ambre"
                  />
                  <b>{m}</b>
                </li>
              ))}
            </ul>
          </section>
        )}

        {missionsEtPaie && (
          <section
            aria-label="Ce qu’elle rapporte"
            className={cn(
              'flex justify-between gap-2.5 rounded-md px-3.5 py-3 text-[15px]',
              sesPaies ? 'bg-succes text-succes-foreground' : 'bg-muted text-foreground',
            )}
          >
            <span>{paieTexte.texte}</span>
            {paieTexte.montant && (
              <b className="whitespace-nowrap tabular-nums">{paieTexte.montant}</b>
            )}
          </section>
        )}
      </main>
      <BarreDuBas />
    </div>
  );
}

/** « le 3 novembre », « aujourd'hui », « hier ». */
function quandCourt(date: string): string {
  const j = jour(date);
  return /^(Aujourd|Hier)/.test(j) ? j.charAt(0).toLowerCase() + j.slice(1) : `le ${j}`;
}

function phraseDeLaPaie(
  statut: string,
  p: ReturnType<typeof paieDeLaFiche>,
  paieInconnue: boolean,
): { texte: string; montant: string | null } {
  if (p) {
    const montant = francs(p.montantXaf);
    const quoi = p.genres.includes('mission') ? 'La mission' : 'Cette fiche';
    if (p.etat === 'paye')
      return { texte: `${quoi} : payée${p.payeLe ? ` le ${jour(p.payeLe)}` : ''}`, montant };
    if (p.etat === 'du')
      return {
        texte: `${quoi} : pas encore payée, comptée dans ce que NTanova vous doit`,
        montant,
      };
    if (p.etat === 'a_payer')
      return { texte: `${quoi} : à payer (semaine du ${vendrediLong(p.vendredi)} close)`, montant };
    return { texte: `Comptée dans la paie du ${vendrediLong(p.vendredi)}`, montant };
  }
  if (paieInconnue)
    return { texte: 'La paie s’affiche dès que le téléphone capte.', montant: null };
  if (statut === 'refuse') return { texte: 'Une fiche refusée n’est pas payée.', montant: null };
  if (statut === 'accepte')
    return {
      texte:
        'Elle ne figure dans aucune ligne de paie (lot d’essai, correction, ou école déjà relevée par un autre relais).',
      montant: null,
    };
  return { texte: 'Elle sera payée si NTanova l’accepte.', montant: null };
}
