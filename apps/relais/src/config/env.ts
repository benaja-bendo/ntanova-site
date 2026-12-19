/**
 * La configuration de l'application, lue une seule fois dans les variables publiques de Vite (`VITE_…`) : elles
 * finissent dans le navigateur, aucune clé secrète n'y va. Un pilote d'API inconnu est une erreur au démarrage.
 */
import { z } from 'zod';

const schema = z.object({
  VITE_API_DRIVER: z.enum(['supabase', 'faux', 'laravel']).default('supabase'),
  VITE_SUPABASE_URL: z.string().optional(),
  VITE_SUPABASE_PUBLISHABLE_KEY: z.string().optional(),
  VITE_LARAVEL_URL: z.string().optional(),
  VITE_GOOGLE_CLIENT_ID: z.string().optional(),
  VITE_GUIDE_URL: z.string().default('https://ntanova.com/relais/guide/'),
});

const lu = schema.parse(import.meta.env);

export const env = {
  pilote: lu.VITE_API_DRIVER,
  supabaseUrl: lu.VITE_SUPABASE_URL || undefined,
  supabaseCle: lu.VITE_SUPABASE_PUBLISHABLE_KEY || undefined,
  laravelUrl: lu.VITE_LARAVEL_URL || undefined,
  googleClientId: lu.VITE_GOOGLE_CLIENT_ID || undefined,
  guideUrl: lu.VITE_GUIDE_URL,
} as const;
