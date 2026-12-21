<?php

namespace Tests\Fixtures;

/** Les cinq tables métier de 20261124140000_messages_stockage.sql. Ni secrets d'envoi ni adresses réelles. */
final class MessagesSupabaseDeTest
{
    public const SCHEMA = <<<'SQL'
        create table prive.public_requests (
            id bigint generated always as identity primary key,
            reference text unique not null,
            kind text not null,
            state text default 'recue',
            received_at timestamptz not null default now(),
            current_revision integer default 1,
            opened_at timestamptz,
            opened_revision integer,
            campus_id uuid,
            decision text, decision_note text, decided_at timestamptz,
            reply_channel text not null, reply_state text not null, replied_on date,
            spam_since timestamptz, closed_at timestamptz,
            follows_id bigint, redirected_from_id bigint,
            row_version integer default 1,
            limit_reached_at timestamptz
        );
        create table prive.public_request_versions (
            request_id bigint references prive.public_requests,
            revision integer not null,
            content jsonb not null,
            late boolean default false,
            received_at timestamptz default now(),
            primary key(request_id, revision)
        );
        create table prive.public_request_events (
            id bigint generated always as identity primary key,
            request_id bigint references prive.public_requests,
            what text not null, detail text, at timestamptz default now(), by_user uuid
        );
        create table prive.public_request_notices (
            request_id bigint primary key references prive.public_requests,
            state text not null, attempts integer default 0,
            last_error text, sent_at timestamptz
        );
        create table prive.public_request_removals (
            request_id bigint primary key references prive.public_requests,
            outcome text, check_kind text, check_note text, checked_at timestamptz,
            targets text[], target_campus_id uuid, target_photo_id uuid,
            removed_at timestamptz, publish_requested_at timestamptz, publish_run text,
            production_seen_on date, essai_seen_on date, seen_at timestamptz
        );
        SQL;
}
