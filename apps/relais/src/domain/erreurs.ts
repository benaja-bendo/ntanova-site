/** Les erreurs que l'API traduit dans les termes de l'application : la file d'envoi sait chacune les traiter. */

/** Une erreur de réseau : l'envoi sera rejoué plus tard. */
export class ErreurReseau extends Error {
  override name = 'ErreurReseau';
}

/** La session est perdue : le relais doit se reconnecter. */
export class ErreurSession extends Error {
  override name = 'ErreurSession';
}

/**
 * La base a répondu qu'elle refuse (un compte inactif, une règle non respectée) : rejouer l'envoi ne sert à rien.
 * La fiche sort de la file avec ce message, que le relais lit. `code` est celui de la base (`42501`, `23514`…),
 * ou `403` pour un refus de droits du stockage.
 */
export class ErreurRejet extends Error {
  override name = 'ErreurRejet';
  code: string;
  constructor(code: string, message: string) {
    super(message);
    this.code = code;
  }
}

// Le site public ----------------------------------------------------------------
