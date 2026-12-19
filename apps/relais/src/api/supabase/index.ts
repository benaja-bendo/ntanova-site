import { env } from '@/config/env';
import type { Api } from '@/api/contrats';
import { supabase } from './client';
import { creerPortRelais } from './relais';
import { session } from './session';

/** Le pilote Supabase : la base d'aujourd'hui (PostgREST, Auth, Storage), partagée avec le site et l'administration. */
export function creerApiSupabase(): Api {
  if (!env.supabaseUrl || !env.supabaseCle) {
    throw new Error(
      'VITE_SUPABASE_URL et VITE_SUPABASE_PUBLISHABLE_KEY manquent (voir .env.example).',
    );
  }
  return { nom: 'supabase', session, relais: creerPortRelais(supabase) };
}
