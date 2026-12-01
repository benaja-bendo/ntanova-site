/**
 * La double vérification de l'administration (lot 0, volet 3, ticket 248) : après Google, un code à six chiffres d'une
 * application d'authentification. Ces écrans mènent le compte jusqu'au niveau `aal2` ; c'est la base qui ouvre ou ferme
 * l'administration (`est_admin()`), jamais eux.
 */
import { useState } from 'react';
import type { EnrolementTotp, FacteurTotp, PortDoubleVerification } from '../../modele/ports';
import { Bouton } from '@/ui/v2/admin';
import { Bandeau, Champ, classeChamp } from '@/ui/v2/formulaire';
import { TitreEcran } from './Cadre';

const SIX_CHIFFRES = /^\d{6}$/;

function nomParDefaut(facteurs: FacteurTotp[]): string {
  const pris = new Set(facteurs.map((f) => f.nom));
  if (!pris.has('Téléphone')) return 'Téléphone';
  if (!pris.has('Secours')) return 'Secours';
  for (let n = 2; ; n += 1) if (!pris.has(`Secours ${n}`)) return `Secours ${n}`;
}

/** Le champ du code : six chiffres, que le téléphone peut proposer lui-même. */
function ChampCode({
  code,
  setCode,
  erreur,
}: {
  code: string;
  setCode: (c: string) => void;
  erreur: string | undefined;
}) {
  return (
    <Champ
      libelle="Code à six chiffres"
      aide="Le code que montre l’application en ce moment."
      erreur={erreur}
    >
      {(a) => (
        <input
          {...a}
          className={classeChamp}
          inputMode="numeric"
          autoComplete="one-time-code"
          maxLength={6}
          value={code}
          onChange={(e) => setCode(e.target.value.replace(/\D/g, ''))}
        />
      )}
    </Champ>
  );
}

/** Ajouter un facteur : un nom, le code QR, puis un premier code qui le confirme (et passe la session en `aal2`). */
export function Enrolement({
  double,
  facteurs,
  surFini,
  surAnnuler,
}: {
  double: PortDoubleVerification;
  facteurs: FacteurTotp[];
  surFini: () => void;
  surAnnuler?: () => void;
}) {
  const [nom, setNom] = useState(() => nomParDefaut(facteurs));
  const [enCours, setEnCours] = useState<EnrolementTotp | null>(null);
  const [code, setCode] = useState('');
  const [erreur, setErreur] = useState<string | null>(null);
  const [attente, setAttente] = useState(false);

  const commencer = async (e: { preventDefault: () => void }) => {
    e.preventDefault();
    setAttente(true);
    setErreur(null);
    try {
      setEnCours(await double.enroler(nom.trim() || nomParDefaut(facteurs)));
    } catch (x) {
      setErreur(
        String((x as { code?: string }).code ?? x).includes('not_enabled')
          ? 'La double vérification n’est pas activée chez Supabase (Authentication › MFA › TOTP).'
          : 'L’appareil n’a pas pu être ajouté. Change son nom ou réessaie.',
      );
    } finally {
      setAttente(false);
    }
  };
  const confirmer = async (e: { preventDefault: () => void }) => {
    e.preventDefault();
    if (!enCours) return;
    if (!SIX_CHIFFRES.test(code)) return setErreur('Six chiffres.');
    setAttente(true);
    setErreur(null);
    try {
      const r = await double.verifier(enCours.facteurId, code);
      if (r === 'verifie') surFini();
      else setErreur('Ce code ne va pas. Attends le suivant dans l’application, puis réessaie.');
    } catch {
      setErreur('La vérification n’a pas abouti. Vérifie le réseau, puis réessaie.');
    } finally {
      setAttente(false);
    }
  };
  const annuler = async () => {
    if (enCours) await double.abandonner(enCours.facteurId).catch(() => {});
    surAnnuler?.();
  };

  if (!enCours) {
    return (
      <form className="flex flex-col gap-4" onSubmit={(e) => void commencer(e)}>
        <Champ
          libelle="Nom de l’appareil"
          aide="Pour les reconnaître : « Téléphone », « Secours »…"
        >
          {(a) => (
            <input
              {...a}
              className={classeChamp}
              value={nom}
              maxLength={40}
              onChange={(e) => setNom(e.target.value)}
            />
          )}
        </Champ>
        {erreur && <Bandeau ton="erreur">{erreur}</Bandeau>}
        <div className="flex flex-wrap gap-3">
          <Bouton type="submit" enCours={attente} texteEnCours="Préparation…">
            Afficher le code QR
          </Bouton>
          {surAnnuler && (
            <Bouton variante="discret" onClick={() => void annuler()}>
              Plus tard
            </Bouton>
          )}
        </div>
      </form>
    );
  }
  return (
    <form className="flex flex-col gap-4" onSubmit={(e) => void confirmer(e)}>
      <p>Dans l’application d’authentification, ajoute un compte en lisant ce code QR.</p>
      <img
        src={enCours.qr}
        alt="Code QR de la double vérification"
        width={200}
        height={200}
        className="self-start bg-white p-2"
      />
      <p className="text-sm text-muted-foreground">
        Sans appareil photo, saisis cette clé : <code className="break-all">{enCours.secret}</code>
      </p>
      <ChampCode code={code} setCode={setCode} erreur={erreur ?? undefined} />
      <div className="flex flex-wrap gap-3">
        <Bouton type="submit" enCours={attente} texteEnCours="Vérification…">
          Confirmer
        </Bouton>
        <Bouton variante="discret" onClick={() => void annuler()}>
          Annuler
        </Bouton>
      </div>
    </form>
  );
}

/** Vérifier un facteur déjà enregistré : la session passe en `aal2`. */
export function Verification({
  double,
  facteurs,
  surFini,
}: {
  double: PortDoubleVerification;
  facteurs: FacteurTotp[];
  surFini: () => void;
}) {
  const verifies = facteurs.filter((f) => f.verifie);
  const [facteur, setFacteur] = useState(verifies[0]?.id ?? '');
  const [code, setCode] = useState('');
  const [erreur, setErreur] = useState<string | null>(null);
  const [attente, setAttente] = useState(false);

  const verifier = async (e: { preventDefault: () => void }) => {
    e.preventDefault();
    if (!SIX_CHIFFRES.test(code)) return setErreur('Six chiffres.');
    setAttente(true);
    setErreur(null);
    try {
      const r = await double.verifier(facteur, code);
      if (r === 'verifie') surFini();
      else setErreur('Ce code ne va pas. Attends le suivant dans l’application, puis réessaie.');
    } catch {
      setErreur('La vérification n’a pas abouti. Vérifie le réseau, puis réessaie.');
    } finally {
      setAttente(false);
    }
  };

  return (
    <form className="flex flex-col gap-4" onSubmit={(e) => void verifier(e)}>
      {verifies.length > 1 && (
        <fieldset className="m-0 flex flex-col gap-2 border-0 p-0">
          <legend className="mb-1 text-sm font-bold">Avec quel appareil&nbsp;?</legend>
          {verifies.map((f) => (
            <label key={f.id} className="flex min-h-11 items-center gap-2">
              <input
                type="radio"
                name="facteur"
                value={f.id}
                checked={facteur === f.id}
                onChange={() => setFacteur(f.id)}
              />
              {f.nom ?? 'Appareil sans nom'}
            </label>
          ))}
        </fieldset>
      )}
      <ChampCode code={code} setCode={setCode} erreur={erreur ?? undefined} />
      <Bouton type="submit" enCours={attente} texteEnCours="Vérification…" className="self-start">
        Vérifier
      </Bouton>
    </form>
  );
}

/** L'écran « Connexion » de l'administration : les appareils de la double vérification, et l'appareil de secours. */
export function EcranConnexion({
  double,
  facteurs,
  aal2Exige,
  surChange,
}: {
  double: PortDoubleVerification;
  facteurs: FacteurTotp[];
  aal2Exige: boolean;
  surChange: () => void;
}) {
  const [ajout, setAjout] = useState(false);
  const verifies = facteurs.filter((f) => f.verifie);
  return (
    <div className="flex max-w-[40rem] flex-col gap-5">
      <TitreEcran
        titre="Connexion"
        regles={
          <p>
            Après Google, un code à six chiffres d’une application d’authentification. Garde deux
            appareils : celui de tous les jours et un de secours, rangé ailleurs. Sans eux, seule la
            maintenance SQL rouvre l’accès (`supabase/schema.md`, « La double vérification »).
          </p>
        }
      />
      <Bandeau ton={aal2Exige ? 'public' : 'attente'}>
        {aal2Exige
          ? 'La base exige la double vérification pour l’administration.'
          : 'La base n’exige pas encore la double vérification. Rien ne l’active seul : une fois deux appareils vérifiés, l’exiger reste un geste de maintenance à part.'}
      </Bandeau>
      <ul className="m-0 flex list-none flex-col gap-2 p-0">
        {verifies.length === 0 && (
          <li className="text-muted-foreground">Aucun appareil pour l’instant.</li>
        )}
        {verifies.map((f) => (
          <li key={f.id} className="rounded-md border border-border bg-card px-3.5 py-3 font-bold">
            {f.nom ?? 'Appareil sans nom'}
          </li>
        ))}
      </ul>
      {ajout ? (
        <Enrolement
          double={double}
          facteurs={facteurs}
          surFini={() => {
            setAjout(false);
            surChange();
          }}
          surAnnuler={() => setAjout(false)}
        />
      ) : (
        <Bouton className="self-start" onClick={() => setAjout(true)}>
          {verifies.length === 0 ? 'Ajouter un appareil' : 'Ajouter un appareil de secours'}
        </Bouton>
      )}
    </div>
  );
}
