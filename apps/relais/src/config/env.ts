/**
 * La configuration de l'application, lue une seule fois dans les variables publiques de Vite (`VITE_…`) : elles
 * finissent dans le navigateur, aucune clé secrète n'y va. Un pilote d'API inconnu est une erreur au démarrage.
 */
import { z } from '@/domain/zod';

const schema = z.object({
  VITE_API_DRIVER: z.enum(['supabase', 'faux', 'laravel']).default('supabase'),
  VITE_SUPABASE_URL: z.string().optional(),
  VITE_SUPABASE_PUBLISHABLE_KEY: z.string().optional(),
  VITE_GOOGLE_CLIENT_ID: z.string().optional(),
  VITE_DEMONSTRATION: z.string().optional(),
  VITE_GUIDE_URL: z.string().default('https://ntanova.com/relais/guide/'),
});

const lu = schema.parse(import.meta.env);

export const env = {
  pilote: lu.VITE_API_DRIVER,
  supabaseUrl: lu.VITE_SUPABASE_URL || undefined,
  supabaseCle: lu.VITE_SUPABASE_PUBLISHABLE_KEY || undefined,
  googleClientId: lu.VITE_GOOGLE_CLIENT_ID || undefined,
  guideUrl: lu.VITE_GUIDE_URL,
} as const;

/** L'application parle à Laravel : session du site, reprises d'envoi. Ne dit rien d'une démonstration. */
export const avecLaravel = env.pilote === 'laravel';

/**
 * Les missions et la paie, chez le relais. Éteintes avec Laravel : ni menu, ni écran, ni montant, et leurs anciennes adresses
 * ramènent à l'accueil. Le code et les données restent pour l'ancienne base.
 */
export const missionsEtPaie = !avecLaravel;

/** Des écoles inventées : l'écran le dit, et n'active pas la localisation de l'appareil de lui-même. Posé à la construction. */
export const demonstration = lu.VITE_DEMONSTRATION === '1';
