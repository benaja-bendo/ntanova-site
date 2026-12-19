import { createClient, type SupabaseClient } from '@supabase/supabase-js';
import { env } from '@/config/env';
import { stockageSession } from '@/api/commun/stockage-session';

const PUBLIC_SUPABASE_URL = env.supabaseUrl;
const PUBLIC_SUPABASE_PUBLISHABLE_KEY = env.supabaseCle;

/** La session est gardée sous ce nom dans le téléphone (IndexedDB) : on la relit sans réseau. */
export const CLE_SESSION = 'ntanova-session';

let client: SupabaseClient | null = null;

export function supabase(): SupabaseClient {
  if (client) return client;
  if (!PUBLIC_SUPABASE_URL || !PUBLIC_SUPABASE_PUBLISHABLE_KEY) {
    throw new Error(
      'VITE_SUPABASE_URL et VITE_SUPABASE_PUBLISHABLE_KEY manquent (voir .env.example).',
    );
  }
  client = createClient(PUBLIC_SUPABASE_URL, PUBLIC_SUPABASE_PUBLISHABLE_KEY, {
    auth: {
      storageKey: CLE_SESSION,
      storage: stockageSession,
      persistSession: true,
      autoRefreshToken: true,
      detectSessionInUrl: false,
    },
  });
  return client;
}

/** Extrait le jeton d'accès d'une session sérialisée par Supabase Auth, sans jamais lever d'erreur. */
export function lireJetonAcces(brut: string | null): string | null {
  if (!brut) return null;
  try {
    const d = JSON.parse(brut) as { access_token?: unknown } | null;
    return typeof d?.access_token === 'string' && d.access_token ? d.access_token : null;
  } catch {
    return null;
  }
}

/** Révoque la session chez Supabase Auth avec `keepalive` (aboutit même si la page change ou se ferme aussitôt). */
export async function revoquerSessionAuth(accessToken: string | null): Promise<void> {
  if (!accessToken || !PUBLIC_SUPABASE_URL || !PUBLIC_SUPABASE_PUBLISHABLE_KEY) return;
  await fetch(`${PUBLIC_SUPABASE_URL}/auth/v1/logout?scope=local`, {
    method: 'POST',
    keepalive: true,
    headers: {
      apikey: PUBLIC_SUPABASE_PUBLISHABLE_KEY,
      Authorization: `Bearer ${accessToken}`,
    },
  });
}
