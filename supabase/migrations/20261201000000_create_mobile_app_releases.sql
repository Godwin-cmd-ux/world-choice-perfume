-- Mobile application release registry (World Choice Perfume, Android).
--
-- This is the Supabase-hosted form of the registry. The Laravel migration
-- database/migrations/2026_12_01_000001_create_mobile_app_releases_table.php is
-- the DDL used when the application talks to its own Postgres connection; this
-- file exists so a Supabase project can hold the same table with Row Level
-- Security. Run ONE of them for a given database — never both.
--
-- Authority: this table is the single source of official versions. The mobile
-- app's update check never looks at git, and the APK binaries live on the
-- Laravel private disk — rows here only reference them by checksum.

create extension if not exists "pgcrypto";

create table if not exists public.mobile_app_releases (
    id uuid primary key default gen_random_uuid(),
    version varchar(32) not null,
    build_number bigint not null,
    release_type varchar(16) not null check (release_type in ('ota', 'full_apk')),
    mandatory boolean not null default false,
    minimum_supported_version varchar(32),
    release_notes text,
    channel varchar(32) not null default 'production',
    runtime_fingerprint varchar(128),
    eas_update_id varchar(191),
    apk_storage_path varchar(512),
    apk_sha256 varchar(64),
    apk_file_size bigint,
    apk_package_name varchar(191),
    apk_version_code bigint,
    apk_cert_sha256 varchar(64),
    apk_verified_at timestamptz,
    git_commit_sha varchar(64),
    status varchar(16) not null default 'draft'
        check (status in ('draft', 'pending', 'published', 'withdrawn')),
    created_by varchar(191),
    approved_by varchar(191),
    approved_at timestamptz,
    published_at timestamptz,
    withdrawn_at timestamptz,
    created_at timestamptz not null default now(),
    updated_at timestamptz not null default now(),
    constraint mobile_app_releases_version_channel_unique unique (version, channel)
);

create index if not exists mobile_app_releases_channel_status_build_idx
    on public.mobile_app_releases (channel, status, build_number);

create index if not exists mobile_app_releases_status_type_idx
    on public.mobile_app_releases (status, release_type);

create table if not exists public.mobile_release_audit_logs (
    id bigserial primary key,
    release_id uuid,
    version varchar(32),
    action varchar(64) not null,
    actor varchar(191) not null,
    actor_type varchar(32) not null default 'staff',
    details jsonb,
    ip_address varchar(45),
    created_at timestamptz not null default now(),
    updated_at timestamptz not null default now()
);

create index if not exists mobile_release_audit_logs_release_idx
    on public.mobile_release_audit_logs (release_id);

-- ---------------------------------------------------------------------------
-- Row Level Security
--
-- Ordinary users (anon / authenticated) may read published production rows and
-- nothing else. There are deliberately no insert/update/delete policies: writes
-- require the service-role key, which is held only by the Laravel server and
-- never reaches the mobile app or a browser.
-- ---------------------------------------------------------------------------

alter table public.mobile_app_releases enable row level security;
alter table public.mobile_release_audit_logs enable row level security;

drop policy if exists "published production releases are readable" on public.mobile_app_releases;

create policy "published production releases are readable"
    on public.mobile_app_releases
    for select
    to anon, authenticated
    using (status = 'published' and channel = 'production');

-- ---------------------------------------------------------------------------
-- Baseline: the version the installed production APK was built as.
--
-- Inserted as a DRAFT. Publishing is an administrator action performed in the
-- release dashboard (or by the Laravel API with the admin token), so a fresh
-- database can never tell users to install anything by itself.
-- ---------------------------------------------------------------------------

insert into public.mobile_app_releases (
    version, build_number, release_type, mandatory, minimum_supported_version,
    release_notes, channel, status, created_by
)
values (
    '1.0.0', 1, 'full_apk', false, '1.0.0',
    'Initial World Choice Perfume Android release.', 'production', 'draft', 'migration'
)
on conflict (version, channel) do nothing;
