<?php

namespace Tests\Fixtures;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDO;

/**
 * La source de test de la reprise : une base séparée `ntanova_source_test` (dans le même PostgreSQL que
 * les tests), au schéma minimal de Supabase. Ses tables portent les mêmes noms que celles de Laravel
 * (`institutions`, `campuses`, `school_memberships`) : elles ne peuvent pas cohabiter avec elles.
 * Toutes les données sont fictives (domaine `exemple.test`).
 */
final class SourceSupabaseDeTest
{
    public const BASE = 'ntanova_source_test';

    /** Un vrai hash de Go (GoTrue), `$2a$`, du mot de passe « mot-de-passe-fictif ». */
    public const HASH_2A = '$2a$10$dO1whhXkgsSjuvwktgYWoO7C0201muBvEdtOdhNxcOetzOL4xsCBi';

    public const MOT_DE_PASSE = 'mot-de-passe-fictif';

    /**
     * Crée la base si besoin, refait le schéma et branche la connexion `source`.
     */
    public static function preparer(): Connection
    {
        self::creerLaBaseSiBesoin();

        config(['database.connections.source' => [
            ...config('database.connections.pgsql'),
            'url' => null,
            'database' => self::BASE,
        ]]);
        DB::purge('source');

        /** @var Connection $source */
        $source = DB::connection('source');

        // Le schéma est refait à chaque test : un test peut en retirer une contrainte pour fabriquer une donnée incohérente.
        $source->unprepared(self::SCHEMA);
        $source->unprepared(CatalogueSupabaseDeTest::SCHEMA);
        $source->unprepared(MessagesSupabaseDeTest::SCHEMA);
        self::terrain($source);

        return $source;
    }

    /**
     * Le contenu de toutes les tables, en un seul condensé : deux condensés égaux, rien n'a changé.
     */
    public static function instantane(Connection $source): string
    {
        $parties = [];

        foreach (['public.geo_divisions', 'public.field_submissions', 'public.public_campus_address_resolutions', 'auth.users', 'auth.identities', 'public.profiles', 'public.relais', 'prive.admins', 'public.institutions', 'public.campuses', 'public.campus_public_numbers', 'public.school_memberships',
            'prive.public_requests', 'prive.public_request_versions', 'prive.public_request_events', 'prive.public_request_notices', 'prive.public_request_removals',
            ...CatalogueSupabaseDeTest::TABLES] as $table) {
            $parties[] = $table.'='.$source->scalar("select coalesce(md5(string_agg(t::text, '|' order by t::text)), '') from $table t");
        }

        return implode(';', $parties);
    }

    /**
     * @param  array<string, mixed>  $surcharge
     */
    public static function compte(Connection $source, array $surcharge = [], ?string $nom = 'Personne Fictive'): string
    {
        $id = $surcharge['id'] ?? (string) Str::uuid();

        $source->table('auth.users')->insert([
            'id' => $id,
            'email' => Str::before($id, '-').'@exemple.test',
            'encrypted_password' => self::HASH_2A,
            'email_confirmed_at' => '2026-03-01 08:00:00+00',
            'created_at' => '2026-02-01 08:00:00+00',
            'is_anonymous' => false,
            ...$surcharge,
        ]);

        if ($nom !== null) {
            $source->table('public.profiles')->insert(['id' => $id, 'display_name' => $nom]);
        }

        return $id;
    }

    public static function relais(Connection $source, string $compte, string $statut = 'actif'): void
    {
        $source->table('public.relais')->insert(['id' => $compte, 'statut' => $statut]);
    }

    public static function administrateur(Connection $source, string $compte): void
    {
        $source->table('prive.admins')->insert(['id' => $compte]);
    }

    /**
     * @param  array<string, mixed>  $surcharge
     */
    public static function etablissement(Connection $source, array $surcharge = []): string
    {
        $id = $surcharge['id'] ?? (string) Str::uuid();

        $source->table('public.institutions')->insert([
            'id' => $id,
            'name' => 'Collège Fictif '.Str::before($id, '-'),
            'kind' => 'privee',
            ...$surcharge,
        ]);

        return $id;
    }

    /**
     * @param  array<string, mixed>  $surcharge
     */
    public static function site(Connection $source, string $etablissement, array $surcharge = []): string
    {
        $id = $surcharge['id'] ?? (string) Str::uuid();

        $source->table('public.campuses')->insert([
            'id' => $id,
            'institution_id' => $etablissement,
            'label' => 'Site '.Str::before($id, '-'),
            ...$surcharge,
        ]);

        return $id;
    }

    /**
     * @param  array<string, mixed>  $surcharge
     */
    public static function mandat(Connection $source, string $compte, string $etablissement, ?string $site = null, string $role = 'responsable', string $statut = 'actif', array $surcharge = []): string
    {
        $id = $surcharge['id'] ?? (string) Str::uuid();
        $retire = $statut === 'retire';

        $source->table('public.school_memberships')->insert([
            'id' => $id,
            'account_id' => $compte,
            'institution_id' => $etablissement,
            'campus_id' => $site,
            'role' => $role,
            'status' => $statut,
            'institution_name' => 'Nom du moment',
            'campus_name' => $site === null ? null : 'Site du moment',
            'granted_at' => '2026-04-01 09:00:00+00',
            'status_changed_at' => '2026-05-01 09:00:00+00',
            'revoked_at' => $retire ? '2026-05-01 09:00:00+00' : null,
            ...$surcharge,
        ]);

        return $id;
    }

    private static function creerLaBaseSiBesoin(): void
    {
        $config = config('database.connections.pgsql');
        $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s', $config['host'], $config['port'], $config['database']);
        // Une connexion à part : CREATE DATABASE refuse de tourner dans la transaction du test.
        $pdo = new PDO($dsn, $config['username'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

        $existe = $pdo->query("select 1 from pg_database where datname = '".self::BASE."'")->fetchColumn();

        if ($existe === false) {
            $pdo->exec('create database '.self::BASE.' owner '.$config['username']);
        }
    }

    /** Les fonctions SQL sont celles des migrations Astro, sur une source fictive. */
    private static function terrain(Connection $source): void
    {
        $source->unprepared(<<<'SQL'
            drop table if exists public.lots, public.payout_rates, public.payout_batches, public.payout_lines,
                public.payout_statements, public.payout_transfers, public.payout_credits, public.submission_reviews cascade;
            create table public.submission_reviews (submission_id uuid primary key, reviewed_at timestamptz, reviewed_by uuid, changes jsonb);
            alter table public.field_submissions add column decided_at timestamptz, add column payable boolean default true,
                add column direction_seen text, add column corrects_submission_id uuid, add column landmark text,
                add column batch_id uuid, add column contact_confirmed_at timestamptz, add column contact_role text,
                add column trial_validated_at timestamptz;
            alter table public.field_submission_photos add column mime text, add column bytes integer,
                add column width smallint, add column height smallint, add column taken_at timestamptz, add column shows text[],
                add column is_public boolean not null default false, add column received_at timestamptz default now();
            create table prive.media_cleanup_queue (storage_path text);
            create table prive.direction_contacts (id uuid primary key default gen_random_uuid(), submission_id uuid, campus_id uuid,
                kind text default 'personne', source text default 'relais', role text, role_detail text, name text,
                whatsapp text, contact_agreement boolean default false, agreement_at timestamptz, said_note text, corrected_at timestamptz,
                received_at timestamptz default now());
            alter table public.missions add column closed_by_submission_id uuid, add column pay_xaf integer;
            create table public.lots (id uuid primary key, essai boolean);
            create table public.payout_rates (valid_from date, per_submission_xaf integer, per_contact_xaf integer,
                trial_size integer, trial_total_xaf integer);
            insert into public.payout_rates values ('2026-11-13', 500, 0, 3, 1500);
            create table public.payout_batches (id uuid primary key);
            create table public.payout_lines (relay_id uuid, kind text, submission_id uuid, amount_xaf integer);
            create table public.payout_statements (relay_id uuid, paid_at timestamptz, total_xaf integer, reference text);
            create table public.payout_transfers (id uuid primary key default gen_random_uuid(), relay_id uuid, paid_on date,
                amount_xaf integer, reference text, recorded_at timestamptz default now(), recorded_by uuid, cancelled_at timestamptz,
                cancelled_by uuid, cancel_reason text, note text);
            create table public.payout_credits (id uuid primary key default gen_random_uuid(), relay_id uuid, earned_on date,
                amount_xaf integer, reason text, recorded_at timestamptz default now(), recorded_by uuid, cancelled_at timestamptz,
                cancelled_by uuid, cancel_reason text);
            SQL);

        $migrations = base_path('../../supabase/migrations/');
        foreach (['alertes_de_publication' => '20261127100200_publication_et_refus_de_la_direction', 'payable_items_for' => '20261113100000_paie_des_missions',
            'relay_earned_items' => '20261119120000_paie_versements',
            'relay_received' => '20261119120000_paie_versements'] as $nom => $migration) {
            $sql = file_get_contents($migrations.$migration.'.sql');
            $motif = '~^create (?:or replace )?function prive\.'.$nom.'\(.*?^\$\$;~ms';
            if (preg_match($motif, $sql, $fonction) !== 1) {
                throw new \RuntimeException('Fonction historique introuvable.');
            }
            $source->unprepared($fonction[0]);
        }
    }

    private const SCHEMA = <<<'SQL'
        drop schema if exists auth cascade;
        drop schema if exists prive cascade;
        drop table if exists public.geo_divisions, public.field_submissions, public.public_campus_address_resolutions, public.campus_public_numbers, public.profiles, public.relais, public.school_memberships, public.campuses, public.institutions cascade;
        create schema auth;
        create schema prive;

        create table auth.users (
            id uuid primary key,
            email varchar(255),
            encrypted_password varchar(255),
            email_confirmed_at timestamptz,
            created_at timestamptz,
            banned_until timestamptz,
            deleted_at timestamptz,
            raw_user_meta_data jsonb,
            is_anonymous boolean not null default false,
            is_sso_user boolean not null default false
        );
        create unique index users_email_partial_key on auth.users (email) where is_sso_user = false;

        create table auth.identities (
            id uuid primary key default gen_random_uuid(),
            provider_id text not null,
            user_id uuid not null references auth.users(id),
            provider text not null,
            identity_data jsonb not null
        );

        create table public.profiles (
            id uuid primary key,
            display_name text not null default '',
            created_at timestamptz not null default now(),
            updated_at timestamptz not null default now()
        );

        create table public.relais (
            id uuid primary key,
            google_sub text unique,
            prenom text not null default '',
            statut text not null default 'en_attente' check (statut in ('en_attente', 'actif', 'suspendu')),
            cree_le timestamptz not null default now(),
            active_le timestamptz,
            applied_at timestamptz
        );

        create table prive.admins (id uuid primary key);

        create table public.institutions (
            id uuid primary key default gen_random_uuid(),
            name text not null check (length(btrim(name)) between 1 and 200),
            kind text not null default 'non_indique' check (kind in ('publique', 'privee', 'confessionnelle', 'non_indique')),
            created_at timestamptz not null default now(),
            updated_at timestamptz not null default now()
        );

        create table public.campus_public_numbers (number integer primary key);

        create table public.geo_divisions (
            id uuid primary key, parent_id uuid references public.geo_divisions(id), level smallint not null,
            kind text not null, name text not null, country_code text not null, slug text not null, path text not null
        );
        -- Projection de la vue. Deux lignes concurrentes permettent de vérifier une copie incohérente.
        create table public.public_campus_address_resolutions (
            address_path text not null, kind text not null, lookup_slug text not null,
            target_number integer not null, target_slug text not null
        );
        -- Les points WGS84 utilisent ici le type natif PostgreSQL au lieu de PostGIS.
        create table public.field_submissions (
            id uuid primary key, relay_id uuid not null, campus_id uuid, kind text default 'releve',
            position point, accuracy_m real, taken_at timestamptz not null, received_at timestamptz not null default now(),
            sign_name text not null, school_kind text not null default 'non_indique', levels text[] default '{}',
            status text not null default 'a_valider', message_to_relay text
        );

        create table public.campuses (
            division_id uuid references public.geo_divisions(id),
            position point,
            position_source text,
            origin text default 'admin',
            neighbourhood text,
            landmark text,
            surveyed_at timestamptz,
            verification_state text default 'relevee', verified_on date, verified_role text,
            school_declared_on date, public_phone_agreed_on date,
            public_number integer,
            slug text,
            shifts text[] default '{}',
            id uuid primary key default gen_random_uuid(),
            institution_id uuid not null references public.institutions (id),
            label text check (length(btrim(label)) between 1 and 120),
            publication text not null default 'brouillon' check (publication in ('brouillon', 'prete', 'publiee', 'retiree')),
            retired_at timestamptz,
            trashed_at timestamptz,
            created_at timestamptz not null default now(),
            updated_at timestamptz not null default now()
        );

        create table public.school_memberships (
            id uuid primary key default gen_random_uuid(),
            account_id uuid not null references public.profiles (id),
            institution_id uuid not null,
            campus_id uuid,
            role text not null check (role in ('responsable', 'tient_la_page')),
            status text not null default 'actif' check (status in ('actif', 'suspendu', 'retire')),
            institution_name text not null,
            campus_name text,
            can_authorize_public_phone boolean not null default false,
            can_authorize_fees boolean not null default false,
            invitation_id uuid,
            reopened_from uuid,
            granted_at timestamptz not null default now(),
            status_changed_at timestamptz not null default now(),
            revoked_at timestamptz,
            check (role <> 'tient_la_page' or campus_id is not null),
            check ((campus_id is null) = (campus_name is null)),
            check ((status = 'retire') = (revoked_at is not null))
        );
        create unique index school_memberships_un_seul_ouvert on public.school_memberships (account_id, institution_id, campus_id, role)
            nulls not distinct where status in ('actif', 'suspendu');
        SQL;
}
