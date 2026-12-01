import { Fragment, useState } from 'react';
import { cn } from '@/lib/utils';
import { v2 } from '@/ui/v2/classes';
import { IconeMessage, IconeOuvrirAilleurs, IconeProspectus } from '@/ui/shadcn/icones';
import {
  afficheDisponible,
  cheminDeLAffiche,
  cheminDuQr,
  DEROULE_DU_RENDEZ_VOUS,
  lienDeLaPage,
  messageDeLaPage,
} from '../../modele/kit-rendez-vous';
import { afficherTelephone } from '../../modele/telephone';
import { lienWhatsApp } from '../../modele/whatsapp';

/**
 * Le kit du rendez-vous (étape 6 du chantier « page de l'école », D1, ticket 252 ; planche « Kit du rendez-vous » du 29/11) :
 * pour une page publiée, son lien stable, son QR, l'affiche quand la direction a confirmé la page, le message qui lui envoie
 * sa page, et le déroulé du rendez-vous. Ce qui manque à la page reste dans « À compléter » (ses messages et leur suivi) :
 * le kit ne le recopie pas. Rien ne part tout seul et rien n'est noté : ouvrir WhatsApp n'écrit pas en base.
 */
export function KitRendezVous({
  nom,
  numero,
  confirmeeLe,
  telephone,
}: {
  nom: string;
  /** Le numéro public du site : son lien court. */
  numero: number | string;
  /** Le jour de l'accord de la direction ; nul : la page n'est pas confirmée. */
  confirmeeLe: string | null;
  /** Le numéro publié avec l'accord de la direction, quand il existe : WhatsApp s'ouvre sur lui. */
  telephone: string | null;
}) {
  const lien = lienDeLaPage(numero);
  const [copie, setCopie] = useState<string | null>(null);
  const [qrAbsent, setQrAbsent] = useState(false);
  const [message, setMessage] = useState<string | null>(null);
  const messageEcrit = message ?? messageDeLaPage(nom, lien);
  const whatsapp =
    lienWhatsApp(telephone ?? undefined, messageEcrit) ??
    `https://wa.me/?text=${encodeURIComponent(messageEcrit)}`;
  const carte = 'flex flex-col gap-3 rounded-xl border border-border bg-card p-4';

  const copier = () => {
    if (!navigator.clipboard?.writeText) {
      setCopie('Copie impossible ici : sélectionne le lien et copie-le.');
      return;
    }
    navigator.clipboard.writeText(lien).then(
      () => setCopie('Lien copié.'),
      () => setCopie('Copie impossible ici : sélectionne le lien et copie-le.'),
    );
  };

  return (
    <div className="flex flex-col gap-4">
      <section className={carte} aria-labelledby="kit-lien">
        <h3 id="kit-lien" className="m-0 text-[17px]">
          À remettre à l’école
        </h3>
        {/* Le lien en entier, sur deux lignes au besoin (un champ le coupait au téléphone), coupé après une barre oblique ; un toucher le sélectionne. */}
        <div className="flex items-center gap-3 rounded-lg bg-muted px-3 py-2">
          <b className="min-w-0 flex-1 text-[15px] break-words select-all">
            {lien.split(/(?<=\/)/).map((morceau, i) => (
              <Fragment key={i}>
                {morceau}
                <wbr />
              </Fragment>
            ))}
          </b>
          <button type="button" className={v2.boutonSecondairePetit} onClick={copier}>
            Copier
          </button>
        </div>
        <p className="m-0 min-h-5 text-[13px] text-muted-foreground" role="status">
          {copie ?? 'Ce lien ne change pas, même si le nom ou l’adresse de la page changent.'}
        </p>
        <div className="flex items-center gap-4">
          {qrAbsent ? (
            <p className="m-0 text-sm text-muted-foreground">
              Le QR paraît avec la page, après la prochaine mise à jour du site.
            </p>
          ) : (
            <img
              src={cheminDuQr(numero)}
              alt={`QR de la page de ${nom}`}
              width={136}
              height={136}
              className="shrink-0 rounded-md border border-border"
              onError={() => setQrAbsent(true)}
            />
          )}
          <div className="flex min-w-0 flex-col gap-2">
            {!qrAbsent && (
              <a
                className={v2.lien}
                href={cheminDuQr(numero)}
                download={`qr-ntanova-${numero}.svg`}
              >
                Télécharger le QR
              </a>
            )}
            {afficheDisponible(confirmeeLe) ? (
              <a
                className={cn(v2.lien, 'inline-flex items-center gap-1.5')}
                href={cheminDeLAffiche(numero)}
                target="_blank"
                rel="noopener noreferrer"
              >
                <IconeProspectus className="size-4" aria-hidden />
                Affiche à imprimer (A4)
                <IconeOuvrirAilleurs className="size-3.5" aria-hidden />
              </a>
            ) : (
              <p className="m-0 text-sm text-muted-foreground">
                L’affiche se fait quand la direction a confirmé sa page.
              </p>
            )}
          </div>
        </div>
      </section>

      <section className={carte} aria-labelledby="kit-message">
        <h3 id="kit-message" className="m-0 text-[17px]">
          Lui envoyer sa page
        </h3>
        <span className="text-[13px] text-muted-foreground">
          {telephone
            ? `Numéro publié avec son accord : ${afficherTelephone(telephone)}`
            : 'Pas de numéro publié : WhatsApp demandera à qui écrire'}
        </span>
        <textarea
          aria-label="Le message à la direction"
          className={v2.zone}
          rows={6}
          value={messageEcrit}
          onChange={(ev) => setMessage(ev.target.value)}
        />
        <a
          className={cn(v2.boutonSecondaire, 'w-full')}
          href={whatsapp}
          target="_blank"
          rel="noopener noreferrer"
        >
          <IconeMessage className="size-[18px]" aria-hidden />
          Ouvrir dans WhatsApp
        </a>
        <p className="m-0 text-[13px] text-muted-foreground">
          Rien ne part tout seul, et rien n’est noté. Ce qui manque à la page se demande dans « À
          compléter ».
        </p>
      </section>

      <section className={cn(carte, 'bg-muted')} aria-labelledby="kit-deroule">
        <h3 id="kit-deroule" className="m-0 text-[17px]">
          Le rendez-vous
        </h3>
        <ol className="m-0 flex flex-col gap-1.5 pl-5">
          {DEROULE_DU_RENDEZ_VOUS.map((t) => (
            <li key={t}>{t}</li>
          ))}
        </ol>
      </section>
    </div>
  );
}
