<?php

namespace Tests\Fixtures;

/**
 * Copie fictive des vues consultées pour le catalogue. Les colonnes de travail et les révisions
 * servies restent volontairement distinctes. Les relations faibles permettent de jouer un orphelin.
 */
final class CatalogueSupabaseDeTest
{
    public const TABLES = [
        'public.education_domains', 'public.campus_cycles', 'public.campus_programs', 'public.campus_fees',
        'public.public_campus_redirects', 'public.public_campus_admissions', 'public.public_campus_accreditations',
        'public.public_campus_posts', 'public.campus_openings', 'public.campus_class_sizes', 'public.campus_media',
        'public.public_campus_photos', 'prive.revision_visible',
        'public.field_submission_photos', 'public.missions', 'prive.school_invitations', 'prive.school_invitation_mails',
    ];

    public const SCHEMA = <<<'SQL'
        drop table if exists public.education_domains, public.campus_cycles, public.campus_programs, public.campus_fees,
            public.public_campus_redirects, public.public_campus_admissions, public.public_campus_accreditations,
            public.public_campus_posts, public.campus_openings, public.campus_class_sizes, public.campus_media,
            public.public_campus_photos, public.field_submission_photos, public.missions cascade;

        create table prive.school_invitations (
            id uuid primary key default gen_random_uuid(), membership_id uuid, accepted_by uuid, institution_id uuid,
            campus_id uuid, role text, status text, email text, token_hash text
        );
        create table prive.school_invitation_mails (
            invitation_id uuid primary key, state text, lease_token uuid
        );
        create table public.field_submission_photos (
            id uuid primary key default gen_random_uuid(), submission_id uuid, role text, storage_path text
        );
        create table public.missions (
            id uuid primary key default gen_random_uuid(), campus_id uuid, relay_id uuid, status text
        );

        alter table public.institutions add column acronym text, add column founded_year smallint,
            add column website_url text, add column facebook_url text, add column facebook_public boolean default false;
        alter table public.campuses add column curriculum_note text, add column teaching_languages text[] default '{}',
            add column located_at timestamptz, add column profile_declared_on date, add column profile_source text,
            add column languages_source text, add column languages_declared_on date,
            add column public_phone text, add column sign_phone text, add column show_openings_public boolean default false,
            add column show_class_sizes_public boolean default false;
        create table prive.revision_visible (
            campus_id uuid primary key, public_phone text, public_phone_agreed_on date, shifts text[],
            shifts_revision uuid default gen_random_uuid(), shifts_source text, shifts_declared_on date,
            facts jsonb default '[]', contact_deadlines jsonb default '[]', statement_body text, statement_stated_on date
        );
        create view prive.horaires_a_publier as
            select campus_id, shifts_revision as revision, shifts_source as source, shifts_declared_on as declared_on
            from prive.revision_visible;
        create view public.public_campuses as
        select c.id, c.institution_id, c.public_number, c.slug, c.curriculum_note, c.teaching_languages, c.profile_source,
            c.profile_declared_on, c.located_at, c.show_openings_public, c.show_class_sizes_public,
            coalesce(v.shifts, c.shifts) as shifts, v.shifts_revision, v.public_phone, v.public_phone_agreed_on,
            case when v.public_phone is null then c.sign_phone end as signboard_phone,
            (v.public_phone is not null and v.public_phone = c.sign_phone) as public_phone_on_signboard,
            coalesce(v.facts, '[]'::jsonb) as facts, coalesce(v.contact_deadlines, '[]'::jsonb) as contact_deadlines,
            case when c.verification_state = 'verifiee' then v.statement_body end as statement_body,
            case when c.verification_state = 'verifiee' then v.statement_stated_on end as statement_stated_on
        from public.campuses c left join prive.revision_visible v on v.campus_id = c.id
        where c.publication = 'publiee';

        create table public.public_campus_redirects (
            from_number integer, from_slug text, to_number integer, to_slug text
        );
        create table public.education_domains (
            id smallint primary key, slug text, name text, parent_id smallint, sort_order smallint default 100
        );
        create table public.campus_cycles (
            id uuid primary key default gen_random_uuid(), campus_id uuid, cycle text, created_at timestamptz default now()
        );
        create view public.public_campus_cycles as
            select cc.campus_id, cc.cycle from public.campus_cycles cc join public.public_campuses c on c.id = cc.campus_id;
        create table public.campus_programs (
            id uuid primary key default gen_random_uuid(), campus_cycle_id uuid, domain_id smallint, title text, origin text default 'admin',
            bac_track text, diploma text, rhythms text[] default '{}', duration_years numeric(3,1), admission_level text,
            selection text, application_fee_xaf integer, application_fee_confirmed_on date, diploma_issuer text,
            details_declared_on date, created_at timestamptz default now(), accepted_bac_tracks text[]
        );
        create view public.public_campus_programs as
        select cc.campus_id, cc.cycle, p.title, d.slug as domain_slug, d.name as domain_name, p.bac_track, p.diploma, p.rhythms,
            p.id as program_id, p.duration_years, p.admission_level, p.selection,
            case when p.application_fee_confirmed_on is not null then p.application_fee_xaf end as application_fee_xaf,
            p.diploma_issuer, p.details_declared_on
        from public.campus_programs p join public.campus_cycles cc on cc.id = p.campus_cycle_id
        join public.public_campuses c on c.id = cc.campus_id
        left join public.education_domains d on d.id = p.domain_id;
        create table public.campus_fees (
            id uuid primary key default gen_random_uuid(), campus_id uuid, cycle text, program_id uuid, level_label text,
            minimum integer, maximum integer, period text default 'mois', period_detail text, registration integer,
            re_registration integer, canteen integer, canteen_period text, school_year text, declared_on date,
            confirmed_on date, note text, billed_months smallint, evidence text default 'declaration',
            proof_photo_id uuid, created_at timestamptz default now()
        );

        create table public.public_campus_admissions (
            campus_id uuid, school_year text, documents text[], where_to_apply text, on_site_only boolean,
            declared_on date, steps jsonb default '[]'
        );
        create table public.public_campus_accreditations (
            campus_id uuid, program_id uuid, kind text, custom_kind text, reference text, issued_on date,
            source_label text, source_url text, evidence text
        );
        create table public.public_campus_posts (
            id uuid primary key default gen_random_uuid(), campus_id uuid, kind text, title text, body text,
            published_on date, provided_by_school boolean, media_path text, media_thumb_path text, media_caption text
        );
        create table public.campus_openings (
            id uuid primary key default gen_random_uuid(), campus_id uuid, cycle text, level_label text,
            state text, detail text, said_on date, expires_on date
        );
        create view public.public_campus_openings as
            select o.* from public.campus_openings o join public.public_campuses c on c.id = o.campus_id
            where c.show_openings_public and o.expires_on >= (current_timestamp at time zone 'Africa/Brazzaville')::date;
        create table public.campus_class_sizes (
            id uuid primary key default gen_random_uuid(), campus_id uuid, cycle text, level_label text,
            band text, detail text, said_on date
        );
        create view public.public_campus_class_sizes as
            select s.* from public.campus_class_sizes s join public.public_campuses c on c.id = s.campus_id
            where c.show_class_sizes_public;

        create table public.campus_media (
            id uuid primary key default gen_random_uuid(), campus_id uuid, institution_id uuid, kind text, subject text,
            storage_path text, thumb_path text, width integer, height integer, caption text, sort_order integer default 0,
            taken_at timestamptz, alt_text text, source text, is_public boolean default false
        );
        create view public.public_campus_media as
            select m.* from public.campus_media m where m.is_public and
                exists (select 1 from public.public_campuses c where c.id = m.campus_id or c.institution_id = m.institution_id);
        create table public.public_campus_photos (
            id uuid primary key default gen_random_uuid(), campus_id uuid, storage_path text, taken_at timestamptz
        );
        SQL;
}
