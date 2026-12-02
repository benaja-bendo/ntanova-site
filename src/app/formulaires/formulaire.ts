/**
 * Le script des formulaires publics, Contact et annuaire (refonte, lot 3C) : natif, sans cadre, 10 Ko gzip au plus avec ses imports
 * (`pnpm poids`). Le HTML dit tout ; ce script montre, contrôle avant d'envoyer, envoie, et dit ce que le serveur a répondu, rien
 * de plus. Les règles sont dans `modele/demandes.ts` et `modele/envoi-public.ts`.
 *
 * Ce qui ne s'affaiblit pas : un seul envoi en vol ; aucun renvoi automatique ; « enregistré » seulement avec une référence du
 * serveur ; un refus ou une coupure garde la saisie, la clé et la révision ; rien de ce qui est écrit ne passe dans une adresse, la
 * console ou `localStorage`.
 */
import {
  controler,
  revisionDeLEnvoi,
  type Contenu,
  type Erreurs,
  type Issue,
  type Nature,
} from '../../modele/demandes';
import {
  aReprendre,
  BROUILLON_MS,
  cheminFicheConcernee,
  cleDeDemande,
  coordonneeMasquee,
  enAttente,
  estCodeLiaison,
  estNature,
  lireArrivee,
  lireBrouillon,
  nouveauBrouillon,
  type Brouillon,
  type Enveloppe,
  type FicheConcernee,
  type PortDemandes,
} from '../../modele/envoi-public';
import type { MotifContact } from '../../modele/contact-contexte';

export function monter(obtenir: (url: string, cle: string) => Promise<PortDemandes | null>): void {
  const racine = document.querySelector<HTMLElement>('[data-formulaire]');
  if (!racine) return;
  const annuaire = racine.dataset.formulaire === 'annuaire';
  if (racine.dataset.url !== undefined) {
    void obtenir(racine.dataset.url, racine.dataset.cle ?? '').then((port) => {
      if (port || !annuaire) demarrer(racine, port);
    });
  } else if (!annuaire) demarrer(racine, null);
}

type Controle = HTMLInputElement | HTMLTextAreaElement | HTMLSelectElement;
const estCase = (c: Controle): c is HTMLInputElement => c.type === 'radio' || c.type === 'checkbox';
const dans = (liste: string | undefined, v: string) => Boolean(liste?.split(' ').includes(v));
const invalide = (e: Element | null | undefined, v: boolean) =>
  v ? e?.setAttribute('aria-invalid', 'true') : e?.removeAttribute('aria-invalid');

function demarrer(racine: HTMLElement, port: PortDemandes | null): void {
  const un = <T extends HTMLElement = HTMLElement>(nom: string) =>
    racine.querySelector<T>(`[data-${nom}]`);
  const tous = <T extends HTMLElement = HTMLElement>(nom: string) =>
    racine.querySelectorAll<T>(`[data-${nom}]`);
  const form = un<HTMLFormElement>('form');
  const champs = un<HTMLFieldSetElement>('champs');
  const dialogue = un<HTMLDialogElement>('dialogue');
  if (!form || !champs) return;

  const annuaire = racine.dataset.formulaire === 'annuaire';
  const motifs = [...tous('motif')];
  const estMotif = (v: unknown): v is MotifContact => motifs.some((m) => m.dataset.motif === v);
  const cleStock = `ntanova-brouillon-${racine.dataset.formulaire}`;
  /** Le stockage de l'onglet, quand le navigateur le permet. Sans lui, l'envoi marche ; la page dit que la saisie n'est pas gardée. */
  const tenter = <T>(geste: () => T): T | null => {
    try {
      return geste();
    } catch {
      return null;
    }
  };
  const garde = {
    lire: () => tenter(() => sessionStorage.getItem(cleStock)),
    ecrire: (texte: string) =>
      tenter(() => (sessionStorage.setItem(cleStock, texte), true)) === true,
    effacer: () => void tenter(() => sessionStorage.removeItem(cleStock)),
  };
  const arrivee = lireArrivee(new URLSearchParams(location.search), estMotif);
  const controles = [...form.querySelectorAll<Controle>('[data-champ]')];
  const piege = un<HTMLInputElement>('piege');

  let b: Brouillon = nouveauBrouillon(arrivee.origine, annuaire ? null : 'contact');
  let enVol = false;
  /** Un brouillon attend un choix, ou une confirmation est affichée : la page ne doit rien écrire par-dessus. */
  let suspendu = false;
  let passeEnCours: Promise<Enveloppe | 'ferme' | null> | null = null;
  /** Une seule préparation par demande : sans réponse, c'est l'envoi qui redemande, pas chaque lettre tapée. */
  const preparees = new Set<string>();

  const montrer = (e: string | HTMLElement | null, visible: boolean) => {
    const el = typeof e === 'string' ? un(e) : e;
    if (el) el.hidden = !visible;
  };
  const cleChamp = (c: Controle) => (c.type === 'radio' ? `${c.name}=${c.value}` : c.name);
  const ecrire = (nom: string, texte: string) =>
    tous(nom).forEach((e) => {
      e.textContent = texte;
    });
  /** Montre chaque élément dont la liste (`data-natures`…) contient la valeur. */
  const selon = (nom: string, cle: string, valeur: string) =>
    tous(nom).forEach((e) => montrer(e, dans(e.dataset[cle], valeur)));
  const visible = (e: Element) => e.closest('[hidden]') === null;
  const valeur = (champ: string): string =>
    controles.reduce((trouve, c) => {
      if (c.dataset.champ !== champ || !pourCetteNature(c)) return trouve;
      return estCase(c) ? (c.checked ? c.value : trouve) : c.value;
    }, '');
  /** Le libellé choisi, déjà écrit dans la page. */
  const motChoisi = (champ: string): string => {
    for (const c of controles) {
      if (c.dataset.champ !== champ || !pourCetteNature(c)) continue;
      if (c instanceof HTMLSelectElement && c.value) return c.selectedOptions[0]?.text ?? '';
      if (estCase(c) && c.checked) return c.parentElement?.textContent?.trim() ?? '';
    }
    return '';
  };
  /** Ce champ appartient à la demande de la page : les champs d'une autre nature, cachés, gardent leur texte et ne partent pas. */
  function pourCetteNature(c: Element): boolean {
    for (let e = c.closest<HTMLElement>('[data-natures]'); e;) {
      if (!dans(e.dataset.natures, b.nature ?? 'aucune')) return false;
      e = e.parentElement?.closest<HTMLElement>('[data-natures]') ?? null;
    }
    return true;
  }

  // La page suit l'état -----------------------------------------------------------------------------

  const blocMotif = () => motifs.find((m) => m.dataset.motif === b.motif);

  function enTeteContact(): string {
    const t = blocMotif()?.dataset.titre;
    return annuaire
      ? ''
      : [
          b.fiche && `Fiche : ${b.fiche.nom} (n° ${b.fiche.numero})`,
          b.code ? `${t} : ${b.code}` : t,
        ]
          .filter(Boolean)
          .join(' · ');
  }

  function mettreAJourCanaux(): void {
    const m = blocMotif();
    const f = b.fiche;
    const p = f
      ? [f.nom, f.numero, f.lieu ? ` (${f.lieu})` : '', `${location.origin}${f.lien}`]
      : [b.code ?? ''];
    const msg = (
      f
        ? (m?.dataset.waF ?? un('contexte')?.dataset.wa)
        : (b.code && m?.dataset.waC) || m?.dataset.wa
    )?.replace(/\{(\d)\}/g, (_, i: string) => p[+i] ?? '');
    const enc = encodeURIComponent;
    const objet = `NTanova · ${enTeteContact() || 'Contact'}`;
    tous<HTMLAnchorElement>('canal').forEach((a) => {
      const base = a.href.split('?')[0]!;
      a.href = !msg
        ? base
        : a.dataset.canal === 'wa'
          ? `${base}?text=${enc(msg)}`
          : `${base}?subject=${enc(objet)}&body=${enc(msg)}`;
    });
  }

  function rafraichir(): void {
    selon('natures', 'natures', b.nature ?? 'aucune');
    selon('si-reponse', 'siReponse', valeur('reponse'));
    selon('si-sujet', 'siSujet', valeur('sujet'));
    selon('si-info', 'siInfo', valeur('information'));
    const fiche = b.nature && b.nature !== 'absente' ? b.fiche : null;
    montrer('fiche-choisie', fiche !== null);
    montrer('fiche-libre', fiche === null);
    ecrire('fiche-nom', b.fiche?.nom ?? '');
    ecrire('fiche-lieu', b.fiche?.lieu ?? '');
    if (!annuaire) {
      montrer('contexte', Boolean(b.fiche || b.motif || b.code));
      ecrire('fiche-num', b.fiche?.numero ?? '');
      motifs.forEach((m) => montrer(m, m.dataset.motif === b.motif));
      montrer('code', Boolean(b.code));
      ecrire('code', b.code ? `Code ${b.code}` : '');
      montrer(codeSaisie?.parentElement ?? null, b.motif === 'liaison');
      mettreAJourCanaux();
    }
    tous<HTMLAnchorElement>('retour-fiche').forEach((a) => {
      montrer(a, b.fiche !== null);
      if (b.fiche) {
        a.href = b.fiche.lien;
        a.querySelector('span')!.textContent = `Retour à la fiche ${b.fiche.nom}`;
      }
    });
  }

  function lireChamps(): Contenu {
    const c: Contenu = { origine: b.origine };
    const niveaux: string[] = [];
    for (const e of controles) {
      const champ = e.dataset.champ as string;
      if (champ === 'nature' || !pourCetteNature(e)) continue;
      const si = e.closest<HTMLElement>('[data-si-reponse]')?.dataset.siReponse;
      if (si !== undefined && !dans(si, valeur('reponse'))) continue;
      if (estCase(e)) {
        if (!e.checked) continue;
        if (champ === 'niveaux') niveaux.push(e.value);
        else Object.assign(c, { [champ]: champ === 'deLEcole' ? true : e.value });
      } else if (!(champ === 'nomEcole' && b.fiche && b.nature !== 'absente')) {
        Object.assign(c, { [champ]: e.value });
      }
    }
    if (!annuaire) {
      const enTete = enTeteContact();
      if (enTete) c.contexte = enTete.slice(0, 160);
    }
    if (niveaux.length > 0) c.niveaux = niveaux;
    if (b.fiche && b.nature && b.nature !== 'absente') c.fiche = b.fiche.id;
    return c;
  }

  function garder(): void {
    if (!port || suspendu) return;
    b.champs = {};
    for (const c of controles) {
      // La nature n'est pas un texte à reprendre : elle est déjà dans le brouillon.
      if (c.dataset.champ === 'nature') continue;
      const v = estCase(c) ? c.checked : c.value;
      if (v !== '' && v !== false) b.champs[cleChamp(c)] = v;
    }
    b.ecritLe = Date.now();
    const gardee = garde.ecrire(JSON.stringify(b));
    montrer('note-brouillon', gardee);
    montrer('note-sans-brouillon', !gardee);
  }

  function remplir(): void {
    for (const c of controles) {
      const v = b.champs[cleChamp(c)];
      if (estCase(c)) c.checked = c.dataset.champ === 'nature' ? c.value === b.nature : v === true;
      else c.value = typeof v === 'string' ? v : '';
    }
    if (codeSaisie) codeSaisie.value = b.code ?? '';
  }

  /** Les champs tels qu'ils sont partis : reprendre une demande non confirmée renvoie exactement le même texte. */
  function remplirDepuis(contenu: Contenu): void {
    for (const c of controles) {
      const champ = c.dataset.champ as keyof Contenu;
      if ((champ as string) === 'nature' || !pourCetteNature(c)) continue;
      const v = contenu[champ];
      if (estCase(c)) {
        c.checked = Array.isArray(v)
          ? v.includes(c.value)
          : v === (champ === 'deLEcole' || c.value);
      } else c.value = typeof v === 'string' ? v : '';
    }
  }

  // Les erreurs, sous les champs et en résumé ---------------------------------------------------------

  const groupes = () => [...tous('groupe')].filter((g) => pourCetteNature(g) && visible(g));

  function direErreur(groupe: HTMLElement, texte: string): void {
    const zone = groupe.querySelector<HTMLElement>('[data-erreur]');
    if (!zone) return;
    zone.textContent = texte;
    montrer(zone, texte !== '');
    groupe.querySelectorAll<Controle>('[data-champ]').forEach((c) => invalide(c, Boolean(texte)));
  }

  function effacerErreurs(): void {
    tous('groupe').forEach((g) => direErreur(g, ''));
    montrer('resume', false);
  }

  function direErreurs(erreurs: Partial<Record<string, string>>): void {
    effacerErreurs();
    const liste = un('resume-liste');
    const resume = un('resume');
    if (!liste || !resume) return;
    liste.textContent = '';
    const restantes = { ...erreurs };
    for (const g of groupes()) {
      const champ = g.dataset.groupe as string;
      const code = restantes[champ];
      if (!code) continue;
      delete restantes[champ];
      const texte = g.dataset[code] ?? g.dataset.format ?? g.dataset.requis ?? 'À corriger.';
      direErreur(g, texte);
      const aller = document.createElement('button');
      aller.type = 'button';
      aller.textContent = `${g.dataset.libelle} : ${texte}`;
      aller.addEventListener('click', () => {
        [...g.querySelectorAll<Controle>('[data-champ]')].find(visible)?.focus();
      });
      const li = document.createElement('li');
      li.append(aller);
      liste.append(li);
    }
    // Une erreur sans champ à l'écran : l'envoi entier.
    if (Object.keys(restantes).length > 0) {
      const li = document.createElement('li');
      li.textContent =
        (restantes.demande === 'trop_long' ? resume.dataset.trop : resume.dataset.rejet) ?? '';
      liste.append(li);
    }
    const n = liste.childElementCount;
    ecrire(
      'resume-titre',
      n === 1
        ? 'Une information manque ou est à corriger :'
        : `${n} informations manquent ou sont à corriger :`,
    );
    montrer(resume, true);
    resume.focus();
  }

  const codeSaisie = un<HTMLInputElement>('code-in');
  const majCode = (strict: boolean) => {
    const v = codeSaisie?.value.trim() ?? '';
    b.code = estCodeLiaison(v) ? v : null;
    const err = strict && !b.code;
    montrer(codeSaisie?.parentElement?.querySelector<HTMLElement>('.f-erreur') ?? null, err);
    invalide(codeSaisie, err);
    return Boolean(b.code);
  };

  function controlerTout(): { contenu: Contenu; erreurs: Erreurs } | null {
    if (b.nature === null) {
      direErreurs({ nature: 'requis' });
      return null;
    }
    if (!annuaire && b.motif === 'liaison' && codeSaisie && !majCode(true)) {
      codeSaisie.focus();
      return null;
    }
    const lu = controler(b.nature, lireChamps());
    if (Object.keys(lu.erreurs).length > 0) {
      direErreurs(lu.erreurs);
      return null;
    }
    effacerErreurs();
    return lu;
  }

  // L'envoi ------------------------------------------------------------------------------------------

  const cleIci = () => cleDeDemande(b.nature as Nature, b.fiche);

  /** L'enveloppe de la demande de la page : la sienne, sinon un laissez-passer neuf. Aucune ligne n'est écrite par cette demande. */
  async function enveloppe(): Promise<Enveloppe | 'ferme' | null> {
    if (!port) return 'ferme';
    const cle = cleIci();
    const connue = b.enveloppes[cle];
    if (connue) return connue;
    const r = await port.demanderLaissezPasser();
    if (r.genre !== 'accorde') return r.genre === 'ferme' ? 'ferme' : null;
    // Deux demandes simultanées : la première arrivée garde sa clé.
    const e = (b.enveloppes[cle] ??= {
      passe: r.passe,
      fiche: b.fiche,
      dernier: null,
      attente: false,
    });
    garder();
    return e;
  }

  /** Au premier champ rempli : on apprend tôt que les envois sont fermés, avant que la personne n'écrive tout. */
  function preparer(): void {
    if (enVol || suspendu || b.nature === null || b.enveloppes[cleIci()] || passeEnCours) return;
    if (preparees.has(cleIci())) return;
    preparees.add(cleIci());
    passeEnCours = enveloppe();
    void passeEnCours.then((e) => {
      passeEnCours = null;
      if (e === 'ferme' && !enVol && !suspendu) direRefus('ferme', null, false);
    });
  }

  function direRefus(cas: string, deja: string | null, focus = true): void {
    const bloc = un('refus');
    if (!bloc) return;
    let gestes = '';
    tous('cas').forEach((c) => {
      montrer(c, c.dataset.cas === cas);
      if (c.dataset.cas === cas) gestes = c.dataset.gestes ?? '';
    });
    tous('geste').forEach((g) => montrer(g, dans(gestes, g.dataset.geste ?? '')));
    montrer('refus-enregistree', deja !== null);
    ecrire('refus-reference', deja ?? '');
    ecrire('copie', '');
    montrer(bloc, true);
    // Une fiche disparue se corrige puis s'envoie ; pour le reste, les gestes du bloc remplacent le bouton.
    montrer('envoyer', cas === 'ecole_inconnue');
    montrer('autre', false);
    if (focus) bloc.focus();
  }

  function oublierRefus(): void {
    montrer('refus', false);
    montrer('envoyer', true);
    montrer('autre', true);
  }

  function occuper(vol: boolean): void {
    enVol = vol;
    champs!.disabled = vol;
    tous<HTMLButtonElement>('effacer').forEach((b) => {
      b.disabled = vol;
    });
    const bouton = un('envoyer');
    bouton?.setAttribute('aria-busy', String(vol));
    montrer('envoyer-repos', !vol);
    montrer('envoyer-vol', vol);
    tous<HTMLButtonElement>('geste').forEach((g) => g.setAttribute('aria-busy', String(vol)));
    ecrire('statut', vol ? (un('statut')?.dataset.vol ?? '') : '');
  }

  async function envoyer(): Promise<void> {
    // Un seul envoi en vol : les appuis suivants sont ignorés, le bouton le dit (`aria-busy`).
    if (!port || enVol || suspendu) return;
    const lu = controlerTout();
    if (!lu) return;
    occuper(true);
    let issue: Issue | 'ferme';
    try {
      // Une préparation en cours peut être celle d'une autre nature : seule l'enveloppe de cette demande compte.
      const e = (await passeEnCours) === 'ferme' ? 'ferme' : await enveloppe();
      if (e === 'ferme') issue = 'ferme';
      else if (e === null) issue = { genre: 'non_confirme' };
      else {
        const revision = revisionDeLEnvoi(e.dernier, lu.contenu);
        // Écrit AVANT l'envoi : un onglet rechargé pendant le vol reprend la même clé et la même révision.
        e.dernier = { revision, contenu: lu.contenu };
        e.attente = true;
        garder();
        issue = await port.envoyer({
          passe: e.passe,
          revision,
          nature: b.nature as Nature,
          contenu: lu.contenu,
          piege: piege?.value ?? '',
        });
      }
    } catch {
      issue = { genre: 'non_confirme' };
    }
    occuper(false);
    if (issue === 'ferme') direRefus('ferme', null);
    else if (issue.genre === 'enregistre') confirmer(issue, lu.contenu);
    else if (issue.genre === 'non_confirme') {
      garder();
      direRefus('non_confirme', null);
    } else refuser(issue);
  }

  function refuser(issue: Extract<Issue, { genre: 'refuse' }>): void {
    const e = b.enveloppes[cleIci()];
    // Ce texte n'est pas en base, le serveur l'a dit : plus rien n'est « en attente de confirmation ».
    if (e) e.attente = false;
    const deja = issue.dejaEnregistree;
    if (issue.code === 'refusee') {
      oublierRefus();
      direErreurs(issue.erreurs ?? { demande: 'illisible' });
    } else if (issue.code === 'ecole_inconnue') {
      // La fiche n'est plus publiée : on la désigne en texte libre, sous la même clé.
      const avant = cleIci();
      b.fiche = null;
      if (e) {
        delete b.enveloppes[avant];
        b.enveloppes[cleIci()] ??= { ...e, fiche: null };
      }
      rafraichir();
      direRefus('ecole_inconnue', deja, false);
      un('fiche-libre')?.querySelector<HTMLElement>('[data-champ]')?.focus();
    } else {
      direRefus(issue.code === 'expiree' && deja ? 'expiree_connue' : issue.code, deja);
    }
    garder();
  }

  function confirmer(issue: Extract<Issue, { genre: 'enregistre' }>, contenu: Contenu): void {
    const etat = issue.precedente
      ? 'suite'
      : issue.code === 'version_ancienne'
        ? 'ancienne'
        : issue.code === 'mise_a_jour'
          ? 'modifie'
          : 'enregistre';
    selon('codes', 'codes', etat);
    ecrire('ok-reference', issue.reference);
    ecrire('ok-precedente', issue.precedente ?? '');
    const canal = contenu.reponse;
    ecrire(
      'ok-reponse',
      canal === 'whatsapp' || canal === 'email'
        ? `Réponse demandée ${canal === 'email' ? 'par e-mail' : 'sur WhatsApp'} : ${coordonneeMasquee(canal, String(contenu.coordonnee))}`
        : 'Vous n’avez pas demandé de réponse.',
    );
    ecrire(
      'ok-concerne',
      annuaire
        ? (b.fiche?.nom ?? [contenu.nomEcole, contenu.ville].filter(Boolean).join(', '))
        : [motChoisi('sujet') || 'Non précisé', enTeteContact()].filter(Boolean).join(' · '),
    );
    ecrire('ok-retirer', motChoisi('aRetirer'));

    // Effacé après confirmation : cette demande, et elle seule. Un autre texte non confirmé reste, et la page le dit.
    delete b.enveloppes[cleIci()];
    const reste = enAttente(b);
    b.champs = {};
    if (reste) garde.ecrire(JSON.stringify({ ...b, ecritLe: Date.now() }));
    else garde.effacer();
    suspendu = true;
    montrer('autre-attente', reste !== null);
    montrer(form, false);
    montrer('autre', false);
    montrer('confirmation', true);
    un('ok-titre')?.focus();
  }

  /** Un formulaire neuf : aucune clé, aucun texte, aucune fiche. */
  function recommencer(): void {
    // Le serveur peut déjà avoir reçu : garder la clé tant que ce vol n'a pas répondu.
    if (enVol) return;
    garde.effacer();
    b = nouveauBrouillon('direct', annuaire ? null : 'contact');
    suspendu = false;
    form!.reset();
    if (codeSaisie) codeSaisie.value = '';
    majCode(false);
    effacerErreurs();
    oublierRefus();
    montrer('confirmation', false);
    montrer('reprise', false);
    montrer('note-sujet', false);
    montrer(form, true);
    rafraichir();
    controles.find(visible)?.focus();
  }

  /** Reprendre la demande restée sans confirmation, telle qu'elle est partie. */
  function reprendreLAttente(): void {
    const reste = enAttente(b);
    const e = reste && b.enveloppes[reste.cle];
    if (!reste || !e?.dernier) return recommencer();
    suspendu = false;
    b.nature = reste.nature;
    b.fiche = e.fiche;
    form!.reset();
    remplir();
    remplirDepuis(e.dernier.contenu);
    montrer('confirmation', false);
    montrer(form, true);
    rafraichir();
    garder();
    direRefus('non_confirme', null);
  }

  // Les gestes ---------------------------------------------------------------------------------------

  const changerNature = (nature: Nature) => {
    b.nature = nature;
    effacerErreurs();
    oublierRefus();
    rafraichir();
    garder();
    // Revenir à une demande partie sans confirmation : la page le redit, et « Réessayer » porte sa clé.
    if (b.enveloppes[cleIci()]?.attente) direRefus('non_confirme', null, false);
  };

  codeSaisie?.addEventListener('input', () => {
    majCode(false);
    rafraichir();
    garder();
  });
  codeSaisie?.addEventListener('focusout', () => {
    if (codeSaisie.value.trim()) majCode(true);
  });
  form.addEventListener('submit', (ev) => {
    ev.preventDefault();
    void envoyer();
  });
  form.addEventListener('input', (ev) => {
    const c = ev.target as Controle;
    if (c.dataset.champ === undefined) return;
    if (c.dataset.champ === 'nature' && estNature(c.value)) changerNature(c.value);
    else {
      if (c.dataset.champ === 'sujet') montrer('note-sujet', false);
      rafraichir();
      garder();
    }
    // L'erreur s'efface dès qu'on corrige ; le résumé, quand il n'en reste aucune.
    const groupe = c.closest<HTMLElement>('[data-groupe]');
    if (groupe) direErreur(groupe, '');
    if (![...tous('erreur')].some(visible)) montrer('resume', false);
    preparer();
  });
  // Le format d'une coordonnée se dit en quittant le champ, jamais pendant la frappe.
  form.addEventListener('focusout', (ev) => {
    const c = ev.target as Controle;
    const groupe = c.closest<HTMLElement>('[data-groupe="coordonnee"]');
    if (!groupe || enVol || c.value.trim() === '' || b.nature === null) return;
    const code = controler(b.nature, lireChamps()).erreurs.coordonnee;
    if (code) direErreur(groupe, groupe.dataset[code] ?? '');
  });
  const auClic = (nom: string, geste: () => void) =>
    tous(nom).forEach((e) => e.addEventListener('click', geste));
  auClic('effacer', recommencer);
  // Un autre lien a mené ici : effacer l'ancien texte ouvre le formulaire que ce lien demandait.
  auClic('abandonner', () => {
    recommencer();
    b.origine = arrivee.origine;
    void arriver();
  });
  auClic('nouvelle', () => {
    if (enAttente(b)) reprendreLAttente();
    else recommencer();
  });
  auClic('reprendre-autre', reprendreLAttente);
  auClic('fiche-changer', () => {
    b.fiche = null;
    oublierRefus();
    rafraichir();
    garder();
    (annuaire
      ? un('fiche-libre')?.querySelector<HTMLElement>('[data-champ]')
      : (controles.find(visible) ?? un('contexte'))
    )?.focus();
  });
  auClic('vers-retrait', () => {
    const photo = valeur('information') === 'photo';
    for (const c of controles) {
      if (!estCase(c)) continue;
      if (c.dataset.champ === 'nature') c.checked = c.value === 'retrait';
      if (c.dataset.champ === 'aRetirer') c.checked = c.value === (photo ? 'photo' : 'tel');
    }
    changerNature('retrait');
    form.querySelector<HTMLElement>('[name="nature"]:checked')?.focus();
  });
  tous('geste').forEach((g) =>
    g.addEventListener('click', () => {
      if (enVol) return;
      if (g.dataset.geste === 'reessayer') void envoyer();
      else if (g.dataset.geste === 'copier') void copier();
      else if (controlerTout()) {
        if (dialogue?.showModal) dialogue.showModal();
        else if (confirm('Envoyer comme un nouveau message ?')) nouveauMessage();
      }
    }),
  );
  auClic('dialogue-non', () => dialogue?.close());
  auClic('dialogue-oui', () => {
    dialogue?.close();
    nouveauMessage();
  });

  /** Une clé neuve, sur ce seul geste ; l'ancienne demande garde ce qu'elle a reçu. */
  function nouveauMessage(): void {
    delete b.enveloppes[cleIci()];
    void envoyer();
  }

  /** Ce qui est écrit, sans la coordonnée ; pour un retrait, l'école et ce qu'il faut retirer seulement. */
  async function copier(): Promise<void> {
    const c = lireChamps();
    const lignes = annuaire
      ? [
          b.nature === 'absente' || !b.fiche ? c.nomEcole : b.fiche.nom,
          c.ville,
          c.repere,
          ...(b.nature === 'retrait' ? [motChoisi('aRetirer')] : [c.correction, c.autreChose]),
        ]
      : [enTeteContact(), String(c.message ?? '').trim()];
    const zone = un('copie');
    try {
      await navigator.clipboard.writeText(lignes.filter(Boolean).join('\n'));
      ecrire('copie', zone?.dataset.ok ?? '');
    } catch {
      ecrire('copie', zone?.dataset.ko ?? '');
    }
  }

  // Au chargement --------------------------------------------------------------------------------------

  /** Ce que dit l'adresse d'arrivée, pour un formulaire neuf : un choix que la personne vient de faire, et sa fiche. */
  async function arriver(): Promise<void> {
    if (annuaire && arrivee.nature) b.nature = arrivee.nature;
    if (!annuaire) {
      const init = tenter(
        () =>
          JSON.parse(un('contexte')?.dataset.init ?? '') as {
            fiche: FicheConcernee | null;
            motif: MotifContact | null;
          },
      );
      b.motif = arrivee.motif ?? (estMotif(init?.motif) ? init.motif : null);
      if (init?.fiche && !b.fiche) b.fiche = init.fiche;
    }
    const sujetInitial = arrivee.sujet ?? (!annuaire ? (blocMotif()?.dataset.sujet ?? null) : null);
    for (const c of controles) {
      if (c.dataset.champ === 'nature' && estCase(c)) c.checked = c.value === b.nature;
      if (c.dataset.champ === 'sujet' && sujetInitial) {
        c.value = sujetInitial;
        montrer('note-sujet', true);
      }
    }
    rafraichir();
    if (!arrivee.ecole || b.fiche) return;
    const f = await fetch(cheminFicheConcernee(arrivee.ecole), { credentials: 'omit' })
      .then((r) => (r.ok ? (r.json() as Promise<FicheConcernee>) : null))
      .catch(() => null);
    // La personne a pu déjà désigner l'école, commencer ou reprendre autre chose.
    if (
      !f ||
      f.numero !== arrivee.ecole ||
      b.fiche ||
      suspendu ||
      (annuaire && b.champs['ecole-concernee'])
    ) {
      return;
    }
    b.fiche = f;
    rafraichir();
  }

  if (port) {
    const relire = (brut: string | null) => lireBrouillon(brut, Date.now(), estMotif);
    const gardeLu = garde.lire();
    const garde24h = relire(gardeLu);
    if (gardeLu !== null && (!garde24h || !aReprendre(garde24h))) garde.effacer();
    // Le stockage refusé se voit avant d'écrire, pas après avoir perdu un texte.
    if (!garde24h && !garde.ecrire('')) {
      montrer('note-brouillon', false);
      montrer('note-sans-brouillon', true);
    } else if (!garde24h) garde.effacer();
    document.addEventListener('visibilitychange', () => {
      const lu = garde.lire();
      if (lu !== null && !relire(lu)) garde.effacer();
    });
    setTimeout(() => {
      if (!relire(garde.lire())) garde.effacer();
    }, BROUILLON_MS + 1000);

    montrer('sans-script', false);
    if (garde24h && aReprendre(garde24h)) {
      suspendu = true;
      montrer('reprise', true);
      montrer('reprise-attente', enAttente(garde24h) !== null);
      auClic('reprendre', () => {
        b = garde24h;
        suspendu = false;
        remplir();
        montrer('reprise', false);
        montrer(form, true);
        montrer('autre', true);
        rafraichir();
        garder();
        const attente = enAttente(b);
        if (attente && b.nature && attente.cle === cleIci()) direRefus('non_confirme', null);
        else if (attente && Object.keys(b.champs).length === 0) reprendreLAttente();
        else controles.find(visible)?.focus();
      });
    } else {
      montrer(form, true);
      montrer('autre', true);
      void arriver();
    }
  } else void arriver();
  racine.dataset.etat = 'pret';
}
