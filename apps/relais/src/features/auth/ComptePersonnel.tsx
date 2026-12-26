import { useEffect, useState } from 'react';
import { classeBouton } from '@/components/shared/formulaire';
import { useEnLigne } from '@/hooks/useEnLigne';
import { useRelais } from '@/stores/useRelais';

export function ComptePersonnel() {
  const { api } = useRelais();
  const enLigne = useEnLigne();
  const [message, setMessage] = useState(api.session.motifDeFermeture?.());
  const [enAttente, attendre] = useState(true);
  const [essai, setEssai] = useState(0);
  useEffect(() => {
    if (!enLigne || !api.session.resoudreFermeture) return;
    let actif = true;
    void api.session.resoudreFermeture().then((fait) => {
      if (actif) {
        attendre(!fait);
        setMessage(api.session.motifDeFermeture?.());
      }
    });
    return () => {
      actif = false;
    };
  }, [api, enLigne, essai]);

  return (
    <div className="ecran">
      <main className="flex flex-1 flex-col justify-center gap-5 px-6 py-10">
        <img src="/favicon.svg" alt="NTanova" width={48} height={37} />
        <h1 className="m-0 font-serif text-[28px] leading-tight font-bold">
          Application verrouillée
        </h1>
        <p role="status">{message ?? 'Ouvrez votre compte personnel pour ouvrir l’application.'}</p>
        <p>
          Les fiches en attente restent sur cet appareil. Seul leur auteur peut reprendre l’envoi.
        </p>
        {!enLigne ? (
          <p className="font-bold">La connexion demande du réseau.</p>
        ) : enAttente ? (
          <button className={classeBouton({ size: 'lg' })} onClick={() => setEssai((n) => n + 1)}>
            Réessayer la déconnexion
          </button>
        ) : (
          <a className={classeBouton({ size: 'lg' })} href="/ouvrir">
            Se connecter
          </a>
        )}
      </main>
    </div>
  );
}
