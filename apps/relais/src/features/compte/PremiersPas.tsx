/**
 * « Tester mon téléphone » (ticket #79) : la position, la photo et la connexion, AVANT la première fiche. Un relais ne
 * découvrait une position refusée ou une photo qui ne part pas que devant l'école, souvent sans réseau.
 *
 * Rien n'est envoyé : ni photo, ni position. La photo de test est allégée, rangée dans la base du téléphone puis relue
 * comme le fera l'envoi (le chemin qui a échoué sur iPhone), puis effacée. Le résultat de chaque test est écrit au
 * journal (`test_*`) : l'administration le lit dans « Santé » avant que le relais soit sur le terrain.
 *
 * Rien n'est obligatoire : le relais peut passer ses premiers pas et commencer une fiche.
 */
import { useState } from 'react';
import { lireErreurPosition } from '@/domain/aide-position';
import { limiterLeTemps } from '@/domain/delai';
import { lireLesOctets } from '@/domain/octets-photo';
import {
  messageDeSupportPremiersPas,
  testsTermines,
  verdictConnexion,
  verdictPhoto,
  verdictPosition,
  type ResultatsTests,
  type Verdict,
} from '@/domain/premiers-pas';
import { PRECISION_SUFFISANTE_M } from '@/domain/geo';
import { lienContact } from '@/domain/liens-demandes';
import { garder, lireMemoire, oublier } from '@/db/base-locale';
import { Entete, Navigation } from '@/components/relais/composants';
import { Bandeau, classeBouton } from '@/components/shared/formulaire';
import { aller } from '@/lib/navigation';
import { useRelais } from '@/stores/useRelais';
import { environnementActuel, etatDeLAutorisation } from '@/services/environnement';
import { journaliser } from '@/db/journal';
import { alleger } from '@/services/photo';
import { mesurerPosition } from '@/services/position';
import { useReprisePosition } from '@/services/reprise-position';
import { AidePosition } from '@/features/ajouter/AidePosition';

type Test = 'position' | 'photo' | 'connexion';

function LeVerdict({ verdict }: { verdict: Verdict }) {
  return (
    <Bandeau ton={verdict.bon ? 'envoye' : 'attente'} icone={verdict.bon ? 'coche' : 'alerte'}>
      <p role="status">{verdict.phrase}</p>
    </Bandeau>
  );
}

const LIEN_CONTACT_TESTS = lienContact({
  depuis: 'direct',
  sujet: 'site',
  motif: 'relais-tests',
});

export function PremiersPas() {
  const { api, synchroniser } = useRelais();
  const env = environnementActuel();
  const [resultats, setResultats] = useState<ResultatsTests>({});
  const [enCours, setEnCours] = useState<Test | null>(null);
  const [blocage, setBlocage] = useState<
    'refusee' | 'indisponible' | 'trop_longue' | 'absente' | null
  >(null);
  const [erreurPhoto, setErreurPhoto] = useState<string | null>(null);
  const [etatCopie, setEtatCopie] = useState('');

  const noter = (suite: Partial<ResultatsTests>) => {
    setResultats((avant) => ({ ...avant, ...suite }));
    // Lot H : « Compte » dit le dernier résultat de chaque test (« Mon téléphone est prêt », ou ce qui a échoué).
    void lireMemoire('testsDuTelephone').then((avant) =>
      garder('testsDuTelephone', { ...(avant ?? {}), ...suite }),
    );
    // Le journal part avec la prochaine synchronisation : le résultat se lit chez NTanova.
    synchroniser();
  };

  const testerLaPosition = () => {
    setBlocage(null);
    setEnCours('position');
    // Une mesure plus courte que celle d'une fiche : il s'agit de savoir si le téléphone la donne.
    const { fin } = mesurerPosition(() => {}, undefined, 8_000);
    fin
      .then((m) => {
        noter({ position: { ok: true, precisionM: m.precisionM } });
        void journaliser(
          'premiers-pas',
          m.precisionM <= PRECISION_SUFFISANTE_M
            ? 'test_position_ok'
            : 'test_position_approximative',
          `précision ${Math.round(m.precisionM)} m`,
        );
      })
      .catch((e: unknown) => {
        const code = lireErreurPosition(e instanceof Error ? e.message : undefined);
        setBlocage(code);
        noter({ position: { ok: false, erreur: code } });
        void etatDeLAutorisation().then((etat) =>
          journaliser(
            'premiers-pas',
            `test_position_${code}`,
            `autorisation : ${etat}${env.installee ? ' ; écran d’accueil' : ''}`,
          ),
        );
      })
      .finally(() => setEnCours(null));
  };

  // Le relais règle son téléphone, puis revient : le test se relance tout seul.
  useReprisePosition(blocage !== null && blocage !== 'absente', testerLaPosition);

  const testerLaPhoto = async (fichier: File) => {
    setErreurPhoto(null);
    setEnCours('photo');
    try {
      const photo = await alleger(fichier);
      // Rangée dans la base du téléphone, puis relue : c'est ce que fera l'envoi d'une vraie fiche.
      await garder('testPhoto', photo.blob);
      const rangee = await lireMemoire('testPhoto');
      const octets = rangee ? await lireLesOctets(rangee) : null;
      await oublier('testPhoto');
      const ok = octets !== null;
      noter({ photo: { ok, octets: photo.octets } });
      void journaliser(
        'premiers-pas',
        ok ? 'test_photo_ok' : 'test_photo_illisible',
        `${photo.octets} octets ${photo.mime}`,
      );
    } catch (e) {
      await oublier('testPhoto').catch(() => undefined);
      setErreurPhoto('Cette photo ne peut pas être lue. Reprenez-la, ou choisissez-en une autre.');
      void journaliser('premiers-pas', 'photo_illisible', e);
    } finally {
      setEnCours(null);
    }
  };

  const testerLaConnexion = async () => {
    setEnCours('connexion');
    const enLigne = navigator.onLine;
    let repond = false;
    if (enLigne) {
      const reponse = await limiterLeTemps(
        api.relais.monProfil().then(
          () => true,
          () => false,
        ),
        10_000,
        false,
      );
      repond = reponse;
    }
    noter({ connexion: { enLigne, repond } });
    void journaliser(
      'premiers-pas',
      repond ? 'test_connexion_ok' : 'test_connexion_echec',
      enLigne ? 'en ligne' : 'hors ligne',
    );
    setEnCours(null);
  };

  const terminer = async () => {
    await garder('premiersPas', new Date().toISOString());
    aller('missions');
  };

  const p = resultats.position;
  const verdictDeLaPosition = p?.ok ? verdictPosition(p.precisionM) : null;
  const verdictDeLaPhoto = resultats.photo
    ? verdictPhoto({ octets: resultats.photo.octets, relue: resultats.photo.ok })
    : null;
  const verdictDeLaConnexion = resultats.connexion ? verdictConnexion(resultats.connexion) : null;
  const unProbleme =
    [verdictDeLaPosition, verdictDeLaPhoto, verdictDeLaConnexion].some(
      (v) => v !== null && !v.bon,
    ) ||
    (p !== undefined && !p.ok);
  const copierDiagnostic = async () => {
    try {
      await navigator.clipboard.writeText(messageDeSupportPremiersPas(env, resultats));
      setEtatCopie('Détail copié. Collez-le dans votre message sur Contact.');
    } catch {
      setEtatCopie('Copie impossible ici : indiquez quel test a échoué sur Contact.');
    }
  };

  return (
    <div className="ecran">
      <Entete titre="Tester mon téléphone" principal />
      <main className="flex flex-1 flex-col gap-4 px-4 py-3.5">
        <p>
          Deux minutes, avant votre première fiche. <b>Rien n’est envoyé</b> : ni photo, ni
          position. Et rien n’est obligatoire.
        </p>

        <section
          className="flex flex-col gap-2.5 rounded-lg border border-border bg-card p-3.5"
          aria-label="La position"
        >
          <h2 className="m-0 font-serif text-lg font-bold">1. La position</h2>
          <p className="text-muted-foreground">
            C’est ce qui place l’école sur la carte. Il faut que le téléphone la donne.
          </p>
          <button
            type="button"
            className={classeBouton({ variant: 'outline', size: 'lg', className: 'w-full' })}
            disabled={enCours !== null}
            onClick={testerLaPosition}
          >
            {enCours === 'position' ? 'Mesure en cours…' : 'Tester la position'}
          </button>
          {blocage && <AidePosition erreur={blocage} surReessayer={testerLaPosition} />}
          {verdictDeLaPosition && <LeVerdict verdict={verdictDeLaPosition} />}
        </section>

        <section
          className="flex flex-col gap-2.5 rounded-lg border border-border bg-card p-3.5"
          aria-label="La photo"
        >
          <h2 className="m-0 font-serif text-lg font-bold">2. La photo</h2>
          <p className="text-muted-foreground">
            Prenez n’importe quelle photo. Elle est allégée, rangée dans le téléphone puis relue,
            comme pour une vraie fiche, et effacée aussitôt.
          </p>
          <label
            className={classeBouton({ variant: 'outline', size: 'lg', className: 'w-full' })}
            aria-disabled={enCours !== null}
          >
            {enCours === 'photo' ? 'Vérification…' : 'Choisir ou prendre une photo'}
            <input
              type="file"
              accept="image/*"
              className="sr-only"
              disabled={enCours !== null}
              onChange={(e) => {
                const fichier = e.target.files?.[0];
                e.target.value = '';
                if (fichier) void testerLaPhoto(fichier);
              }}
            />
          </label>
          {erreurPhoto && (
            <p
              className="m-0 rounded-md bg-attention px-3 py-2.5 text-sm text-attention-foreground"
              role="status"
            >
              {erreurPhoto}
            </p>
          )}
          {verdictDeLaPhoto && <LeVerdict verdict={verdictDeLaPhoto} />}
        </section>

        <section
          className="flex flex-col gap-2.5 rounded-lg border border-border bg-card p-3.5"
          aria-label="La connexion"
        >
          <h2 className="m-0 font-serif text-lg font-bold">3. La connexion</h2>
          <p className="text-muted-foreground">
            Sans réseau, vous pouvez relever : les fiches partent quand il revient.
          </p>
          <button
            type="button"
            className={classeBouton({ variant: 'outline', size: 'lg', className: 'w-full' })}
            disabled={enCours !== null}
            onClick={() => void testerLaConnexion()}
          >
            {enCours === 'connexion' ? 'Vérification…' : 'Tester la connexion'}
          </button>
          {verdictDeLaConnexion && <LeVerdict verdict={verdictDeLaConnexion} />}
        </section>

        <section
          className="flex flex-col gap-2.5 rounded-lg border border-border bg-card p-3.5"
          aria-label="L’écran d’accueil"
        >
          <h2 className="m-0 font-serif text-lg font-bold">Un conseil</h2>
          {env.installee ? (
            <p>L’application est sur l’écran d’accueil de votre téléphone. C’est le plus sûr.</p>
          ) : env.systeme === 'ios' ? (
            <p>
              Pour l’avoir toujours sous la main : touchez le bouton « Partager » du navigateur,
              puis « Sur l’écran d’accueil ». C’est facultatif.
            </p>
          ) : env.systeme === 'android' ? (
            <p>
              Pour l’avoir toujours sous la main : ouvrez le menu du navigateur, puis « Installer
              l’application » ou « Ajouter à l’écran d’accueil ». C’est facultatif.
            </p>
          ) : (
            <p>Cette application s’utilise surtout sur un téléphone.</p>
          )}
        </section>

        {unProbleme && (
          <div className="flex flex-col gap-2">
            <a
              className={classeBouton({ variant: 'outline', size: 'lg', className: 'w-full' })}
              href={LIEN_CONTACT_TESTS}
              target="_blank"
              rel="noopener noreferrer"
            >
              Écrire à NTanova
            </a>
            <button
              type="button"
              className={classeBouton({ variant: 'outline', size: 'sm', className: 'w-full' })}
              onClick={() => void copierDiagnostic()}
            >
              Copier le détail du test
            </button>
            {etatCopie && (
              <p role="status" className="m-0 text-sm text-muted-foreground">
                {etatCopie}
              </p>
            )}
          </div>
        )}

        <button
          type="button"
          className={classeBouton({ size: 'xl', className: 'w-full' })}
          disabled={!testsTermines(resultats)}
          onClick={() => void terminer()}
        >
          J’ai terminé
        </button>
        <button
          type="button"
          className={classeBouton({ variant: 'outline', size: 'lg', className: 'w-full' })}
          onClick={() => void terminer()}
        >
          Passer ces tests
        </button>
      </main>
      <Navigation />
    </div>
  );
}
