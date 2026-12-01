/**
 * Zod, tel que le modèle l'emploie : sans compilation à la volée (lot 0, volet 3, ticket 248). Zod 4 essaie
 * `new Function('')` pour accélérer ses schémas ; la politique de sécurité du contenu (`outils/csp.mjs`) l'interdit, et
 * le navigateur le signale comme une violation. `jitless` : les mêmes vérifications, sans cet essai.
 */
import { z } from 'zod';

z.config({ jitless: true });

export { z };
