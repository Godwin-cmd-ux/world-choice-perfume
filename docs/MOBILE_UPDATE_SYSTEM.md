# World Choice Perfume — Mobile Update Management System

The Android app is distributed as a signed APK from `config/app_download.php`
(the public "Download Our App" button). Google Play is not involved. This
document describes the system that decides, for every installed app, whether it
needs an **OTA update** (JavaScript/assets, no reinstall) or a **full APK
installation**, and how that release is produced, approved and delivered.

Nothing in this system derives a version from git commits. **The developer
registers every official version by hand** in the release dashboard.

---

## 1. Architecture

```
DEVELOPER (dashboard)                DEVELOPER (workflow_dispatch inputs)
        │                                        │
        ▼                                        ▼
  Supabase/Postgres  ◄──────────── GitHub Actions ─────────────► EAS
  mobile_app_releases              fingerprint analysis            ├─ EAS Update (OTA)
  (authoritative versions)         tests                            └─ EAS Build (signed APK)
        ▲                                        │
        │                                        ▼
  Streamlit dashboard ──── admin token ──► Laravel release API ◄── APK upload (CI token)
                                               │  private disk + audit log
                                               ▼
                                     GET /api/mobile-releases/latest
                                               │
                                               ▼
                                   World Choice Perfume app
                                    (decision → modal → action)
```

Ownership is deliberately split so there is exactly one source of truth for each
thing:

| Thing | Owner |
| --- | --- |
| Which official versions exist, and their policy | `mobile_app_releases` (Supabase/Postgres) |
| APK binary, checksum, secure download | Laravel (private disk + signed route) |
| Native compatibility analysis | GitHub Actions (`@expo/fingerprint`) |
| OTA bundle | EAS Update |
| Signed APK | EAS Build, using the **existing** keystore |
| Human approval | Streamlit dashboard (admin token) |
| The update decision | Laravel (`UpdateDecisionEngine`) |

The app never reads Supabase and never holds a service-role key. It asks
Laravel one question and acts on the answer.

---

## 2. How the decision is made

`app/Services/MobileRelease/UpdateDecisionEngine.php` is pure — rows in, decision
out — and is covered by `tests/Unit/UpdateDecisionEngineTest.php`.

The app sends what it is running:

```
GET /api/mobile-releases/latest?version=1.0.0&build_number=1&runtime_fingerprint=<fingerprint>
```

The engine:

1. orders every **published** release on the channel by Android versionCode, then
   by semantic version;
2. finds the newest release the installation already has (matching both the
   version *and* the build number, because an applied OTA changes the version
   but never Android's versionCode);
3. examines **every** release between that baseline and the newest one;
4. if any of them is a `full_apk`, the newest such APK becomes the installation
   target — a user on 1.0.0 is never handed the 1.2.1 OTA that was built for the
   1.2.0 native runtime;
5. otherwise the newest OTA is offered, but only when its runtime fingerprint is
   compatible with the installed one;
6. marks the update mandatory if **any** release in the window is mandatory, or
   if the installed version is below `minimum_supported_version`.

Four possible answers:

| Decision | Meaning |
| --- | --- |
| `no_update` | Nothing published is newer than what is installed |
| `ota_update` | A compatible EAS update is available |
| `full_installation` | An APK must be installed |
| `incompatible_or_unsupported` | No compatible path (older than the registry, or runtime mismatch with no APK to install) |

Worked example (the specification's chain):

| Registered | Type | Decision for 1.0.0 (b1) | Decision for 1.1.0 (b1) | Decision for 1.2.0 (b1) |
| --- | --- | --- | --- | --- |
| 1.0.0 | APK | — | — | — |
| 1.0.1 | OTA | | | |
| 1.1.0 | OTA | | | |
| 1.2.0 | APK (build 12) | **install 1.2.0** (+ OTA 1.2.1 after) | **install 1.2.0** | — |
| 1.2.1 | OTA (build 12) | | | **OTA 1.2.1** |

A user never installs every intermediate OTA: after installing the APK the app
checks again and receives the newest compatible OTA in one step.

---

## 3. Current project state (Stage 1 inspection)

Established from the repository, not assumed:

| Item | Value |
| --- | --- |
| Mobile app | `world_choice_perfume_mobile/` (Expo Router, SDK 54, RN 0.81.5) |
| App version | `1.0.0` (`app.json`) |
| Android package | `com.worldchoiceperfume.app` (unchanged) |
| Android versionCode | previously unset; now `1` in `app.json` (local version source) |
| EAS project | `78d50faa-dfff-4eb4-8976-fba6f2c64250` (existing, unchanged) |
| EAS update URL | `https://u.expo.dev/78d50faa-…` (unchanged) |
| Signing | EAS-managed keystore in the existing project — **not regenerated** |
| Backend | Laravel 12, `routes/api.php`, Postgres on the VPS |
| Supabase | `SUPABASE_URL` is **not** configured on this host: `SupabaseService` uses the local Postgres. The registry migration therefore targets that same database (and an equivalent Supabase SQL file is provided). |
| Public navigation | `app/(tabs)/` — Home, Shop, Track, Contact, News, Staff |
| Public app download | `config/app_download.php` (unchanged) |

**Four authorized update screens** (`lib/update/routes.ts`):

1. `app/(tabs)/index.tsx` — Home
2. `app/(tabs)/shop.tsx` — Shop
3. `app/(tabs)/track.tsx` — Track Orders
4. `app/(tabs)/news.tsx` — News

These are the only screens that mount `<UpdateGate />`. If a different four are
wanted, change the list in `lib/update/routes.ts`, move the `<UpdateGate />`
tags, and update this table — nothing else depends on the paths.

---

## 4. Version registry (`mobile_app_releases`)

### Schema

Created by `database/migrations/2026_12_01_000001_create_mobile_app_releases_table.php`
(or `supabase/migrations/20261201000000_create_mobile_app_releases.sql` for a
Supabase-hosted database — run **one**, not both).

| Column | Purpose |
| --- | --- |
| `id` | UUID primary key |
| `version` | Official semantic version, assigned by hand |
| `build_number` | Android versionCode |
| `release_type` | `ota` or `full_apk` |
| `mandatory` | Update cannot be dismissed |
| `minimum_supported_version` | Installations below this must update |
| `release_notes` | Shown in the modal |
| `channel` | `production` / `staging` |
| `runtime_fingerprint` | Expo fingerprint the OTA/APK targets |
| `eas_update_id` | EAS Update reference |
| `apk_storage_path`, `apk_sha256`, `apk_file_size` | APK on Laravel's private disk |
| `apk_package_name`, `apk_version_code`, `apk_cert_sha256`, `apk_verified_at` | What the server verified in the binary |
| `git_commit_sha` | Source commit the release was built from |
| `status` | `draft` → `pending` → `published` → `withdrawn` |
| `created_by`, `approved_by`, `approved_at`, `published_at`, `withdrawn_at` | Who did what, when |

`mobile_release_audit_logs` is the append-only trail: action, actor, actor type
(`staff`, `admin_dashboard`, `github`), details, IP, timestamp.

### Rules the registry enforces

* Version must be valid semver (`1.0.0`, `1.0.1`, `2.0.0-beta.1`).
* `version` is unique per channel.
* **A new `full_apk` must have a build number higher than every existing APK.**
* An `ota` must use the build number of an APK that exists — it is built against
  that installed native runtime.
* Publishing refuses a semantic **downgrade** or a lower build number than an
  already-published release.
* A `full_apk` cannot be published without a stored, verified artifact.
* An `ota` cannot be published without an EAS update id **and** a fingerprint.
* Publishing is idempotent; withdrawing a withdrawn release is a no-op.
* Only `published` + `production` rows are ever visible to the public API.

### Baseline version 1.0.0

The migration inserts `1.0.0` / build `1` as a **draft**. Publishing it is a
deliberate action in the dashboard: it is what tells the app "1.0.0 exists".
Publish it once you have confirmed that the build users are actually running is
`1.0.0` (build 1).

### Applying the migration

On the server (the database is not reachable from a developer machine):

```bash
cd /path/to/world-choice-perfume
php artisan migrate --force
php artisan config:cache
```

The migration is additive (two new tables + one draft row) and has a `down()`.

---

## 5. Laravel release API

### Public

| Method | Path | Purpose |
| --- | --- | --- |
| `GET` | `/api/mobile-releases/latest?version=&build_number=&runtime_fingerprint=&channel=` | The update decision manifest |
| `GET` | `/api/mobile-releases/{version}` | One published release |
| `GET` | `/api/mobile-releases/{id}/download` | Signed, expiring APK download (30/min throttle) |

The manifest (abridged):

```json
{
  "application": "worldchoiceperfume_mobile",
  "channel": "production",
  "decision": "full_installation",
  "has_update": true,
  "mandatory": false,
  "version": "1.2.0",
  "build_number": 12,
  "release_type": "full_apk",
  "minimum_supported_version": "1.0.0",
  "release_notes": "Improved application functionality.",
  "runtime_fingerprint": "…",
  "eas_update_id": null,
  "apk_url": "https://…/api/mobile-releases/<id>/download?expires=…&signature=…",
  "apk_sha256": "…",
  "apk_file_size": 24117248,
  "apk_expires_at": "…",
  "requires_intermediate_install": false,
  "follow_up_ota_version": null,
  "installed_version": "1.0.0",
  "installed_build_number": 1,
  "checked_at": "…"
}
```

`apk_url` is only present when the binary really is stored, and it is a **signed
URL that expires** (default 120 minutes). `GET /latest` is throttled to 60/minute.

### Administrator and machine

All under `/api/admin/mobile-releases`, guarded by
`EnsureMobileReleaseActor`:

| Method | Path | Allowed credentials |
| --- | --- | --- |
| `GET` | `/` | staff session, admin token, CI token |
| `GET` | `/latest-published` | staff, admin, CI |
| `GET` | `/audit-logs` | staff, admin |
| `POST` | `/` (register) | staff, admin |
| `PUT` | `/{id}` (policy) | staff, admin |
| `POST` | `/{id}/publish` | **staff, admin only** |
| `POST` | `/{id}/withdraw` | **staff, admin only** |
| `POST` | `/upload-artifact` | CI, admin |
| `POST` | `/ota-publish` | CI, admin |

CI can attach binaries and EAS references, but the publish route refuses its
token — an automated job can never release a version.

### APK storage and verification

`App\Services\MobileRelease\ApkInspector` reads the APK itself, without
`ext-zip`:

* walks the ZIP central directory and inflates `AndroidManifest.xml` with zlib;
* parses the compiled (binary XML) manifest and reads the **package name** and
  **versionCode**;
* extracts the signing certificate fingerprint from the v1 JAR signature when
  one is present.

`POST /upload-artifact` refuses a file when:

* it is not an Android package, or has no parsable manifest;
* its package is not `MOBILE_APP_PACKAGE`;
* its versionCode differs from the registered build number;
* it is larger than `MOBILE_RELEASE_MAX_APK_BYTES` or empty;
* `MOBILE_APK_CERT_SHA256` is set and the certificate does not match;
* a **different** APK is already stored for that version (409 — re-uploading
  the identical bytes is an idempotent 200).

Storage: `storage/app/private/mobile-releases/` (the `local` disk, outside the
web root, git-ignored). Downloads only leave through the signed route.

---

## 6. GitHub Actions

Four workflows, all under `.github/workflows/`.

| Workflow | Trigger | Does |
| --- | --- | --- |
| `detect-changes.yml` | push/PR touching the app | type check, lint, compute fingerprint, compare with the last **published** release, report OTA vs native |
| `publish-ota.yml` | manual | refuses if the fingerprint moved, publishes with EAS Update, records the update id as pending |
| `build-apk.yml` | manual | stamps the given version + versionCode, builds a signed APK with the existing keystore, attaches the artifact + metadata |
| `upload-release.yml` | after a successful build, or manual | delivers the APK to Laravel (stored + inspected, still pending) |

### Repository configuration

Secrets (Settings → Secrets and variables → Actions):

| Name | Used by | Purpose |
| --- | --- | --- |
| `EXPO_TOKEN` | detect, OTA, build | EAS CLI authentication |
| `MOBILE_RELEASE_GITHUB_TOKEN` | all four | CI credential for Laravel (upload / OTA metadata / fingerprint baseline) |

Variables:

| Name | Example |
| --- | --- |
| `MOBILE_RELEASE_API_BASE` | `https://worldchoiceperfume.com/api` |

Optional: create GitHub **Environments** named `production` (and `staging`) with
required reviewers. `publish-ota` and `build-apk` run in the environment matching
the chosen channel, so a production OTA/build can require a manual approval
before it starts.

### Change detection is fingerprint-based, not filename-based

`eas fingerprint:generate --platform android` hashes the *native* configuration
and native dependencies. It is compared with `runtime_fingerprint` of the last
published release:

* **equal** → the change is JavaScript/assets only → OTA is valid;
* **different** → a new native build is required (config plugins, permissions,
  Gradle, native modules, SDK bumps, new native dependencies such as
  `expo-intent-launcher`).

A `package.json` edit alone is not a native change; adding native code is.
When the API is unreachable the workflow fails closed and treats the change as
native.

### Why publishing to EAS is safe before approval

`app.json` sets `updates.checkAutomatically: "NEVER"`, so an installed app never
downloads a bundle on its own. Only the app's own check — driven by the published
registry — triggers `fetchUpdateAsync()`. An unpublished release therefore cannot
reach a user, even though its bundle exists on the EAS branch.

---

## 7. EAS configuration

`world_choice_perfume_mobile/eas.json`:

```json
{
  "cli": { "version": ">= 6.0.0", "appVersionSource": "local" },
  "build": {
    "production": { "channel": "production", "android": { "buildType": "apk" } },
    "staging":    { "channel": "staging",    "android": { "buildType": "apk" } },
    "aab":        { "channel": "production", "autoIncrement": true, "android": { "buildType": "app-bundle" } },
    "ios":        { "channel": "production", "autoIncrement": true }
  }
}
```

Changes and why:

* `appVersionSource` is now `local` (was `remote`). The Android versionCode must
  be a **developer decision**, and `autoIncrement` would silently assign it. CI
  stamps `app.json` (`scripts/set-build-version.js`) from the workflow inputs.
* A `staging` profile/channel was added. Existing `production`, `aab` and `ios`
  profiles are otherwise unchanged.

`app.json` changes:

* `android.versionCode: 1` (the baseline for `1.0.0`);
* `android.permissions` gains `android.permission.REQUEST_INSTALL_PACKAGES`
  (needed to hand an APK to Android's installer);
* `runtimeVersion.policy` is now `fingerprint` (was `appVersion`);
* `updates.checkAutomatically: "NEVER"`, `fallbackToCacheTimeout: 0`.

### ⚠ The first release must be a full APK

The **installed** 1.0.0 APK was built with the `appVersion` runtime policy and
does not contain the new native modules (`expo-intent-launcher`, `expo-crypto`)
or the install permission. Under `appVersion` every OTA targeted a marketing
version, which would never match a later release — and the new code cannot run
without those native modules.

So: register `1.1.0` (or your chosen version) as **`full_apk`** with
`build_number: 2`, build and publish it. OTA from that APK onward.

Channels must be mapped once in EAS (the build profiles already reference them):

```bash
cd world_choice_perfume_mobile
npx eas-cli channel:edit production --branch production
npx eas-cli channel:edit staging --branch staging
```

---

## 8. Streamlit administrator dashboard

Directory: `update-manager/`.

```bash
cd update-manager
python -m venv .venv && . .venv/bin/activate     # Windows: .venv\Scripts\activate
pip install -r requirements.txt
cp .streamlit/secrets.example.toml .streamlit/secrets.toml   # if not present
$EDITOR .streamlit/secrets.toml                  # password hash + Laravel token
streamlit run app.py --server.port 8501 --server.address 127.0.0.1
```

### Sign-in

`lib/auth.py`:

* password compared against `[admin] password_sha256` with `hmac.compare_digest`
  (a plain `password` is accepted for a first local run, and the dashboard warns
  about it);
* 5 failed attempts lock the form for 5 minutes;
* the session lives in Streamlit's session state only; **Sign out** clears it;
* no password, token or hash is ever rendered or logged.

Generate the hash:

```bash
python -c "import hashlib,getpass;print(hashlib.sha256(getpass.getpass().encode()).hexdigest())"
```

### Sections

Overview · Current production version · Register new version · Pending releases ·
Published releases · OTA management · APK management · Mandatory update
configuration · Minimum supported version · GitHub build status · Release
history · Audit logs · Server connection status.

The dashboard talks **only** to the Laravel admin API with
`MOBILE_RELEASE_ADMIN_TOKEN`; it holds no database credential and cannot bypass
the registry's rules. Its "Preview the update decision" panel calls the same
public manifest endpoint the app uses.

### Deployment

Run it on the VPS, bound to loopback, behind the existing web server:

```bash
streamlit run app.py --server.address 127.0.0.1 --server.port 8501 --server.baseUrlPath release-manager
```

Then reverse-proxy `https://worldchoiceperfume.com/release-manager` to
`127.0.0.1:8501` with HTTPS and (ideally) an IP allow-list. Never expose the
port publicly: the dashboard is the only human gate between a build and users.

---

## 9. Mobile integration

| File | Role |
| --- | --- |
| `lib/update/version.ts` | numeric semver comparison |
| `lib/update/installed.ts` | native version/build + last applied OTA (kept separate) |
| `lib/update/remote.ts` | manifest fetch + payload validation |
| `lib/update/store.ts` | one shared controller (dedupe, OTA apply, APK download/verify/install) |
| `lib/update/routes.ts` | the four authorized routes |
| `components/update/UpdateGate.tsx` | the modal (OTA + APK variants) |
| `app/_layout.tsx` | mandatory-update access guard |

### Startup behaviour

Mounting any of the four screens runs a silent check (deduplicated, at most one
per 5 minutes, and one shared in-flight request). The result is one of the two
modals or nothing. A failed/offline check never blocks the app and never clears a
mandatory update that was already known.

### Modals

OTA — title **New Updates Available!**, message *"Some functionality may fail if
you don't update your application. We recommend installing the latest version to
enjoy the latest improvements and avoid possible problems."*, buttons **Update
Now** / **Later**.

APK — title **Install New Application Please!**, message *"Some functionality may
fail if you don't reinstall the application. Please download and install the
latest application to ensure all features work correctly."*, buttons **Download
Now** / **Later**.

*Later* closes the modal for the rest of the session (in memory only — a new
launch asks again). Mandatory releases have no Later, ignore backdrop taps and
cannot be closed with the Android back button.

### OTA update

`Updates.checkForUpdateAsync()` → `fetchUpdateAsync()` → record the release as
*pending* → `Updates.reloadAsync()`. The recorded release becomes the installed
baseline only when the app restarts **and** `Updates.updateId` matches the
recorded update id (`lib/update/installed.ts`), so a failed or superseded fetch
never claims a version the device is not running. If the build has updates
disabled (Expo Go / dev client), the modal says so instead of pretending.

### APK update

`createDownloadResumable` (with a progress callback) → **SHA-256 of the file is
computed on the device** (`expo-crypto`) and compared with `apk_sha256` from the
manifest; a mismatch deletes the file and refuses to install → `getContentUriAsync`
→ `IntentLauncher.startActivityAsync('android.intent.action.VIEW', …)`.

Because the checksum matches the binary Laravel inspected, the package id,
versionCode and signing certificate were verified server-side for exactly those
bytes; Android then enforces the signature match at install time. A failed launch
offers the *Install unknown apps* settings screen.

The app **never uninstalls itself**. In-place installation works because the
package id and signing key are unchanged and the versionCode is higher; user data
survives. Only a signing-key mismatch would require uninstalling, and that is a
manual, warned action — the server refuses to register an APK signed by a
different key when `MOBILE_APK_CERT_SHA256` is set.

### Mandatory enforcement

Hiding *Later* is not enough. `MandatoryUpdateAccess` in `app/_layout.tsx`:

1. runs the update check at launch no matter which route opened;
2. when a mandatory update is known and the current route is **not** one of the
   four, redirects to Home (an authorized screen) where the modal is shown.

So back button, tab switching, deep links and restarts all end at the prompt
rather than at protected screens.

---

## 10. Release procedures

### A. OTA release (JavaScript/assets only)

```bash
# 1. detect
#    push your change → "Detect mobile changes" reports "Requires a new APK: false"
# 2. register the version in the dashboard
#    version 1.0.1 · build_number 1 · type OTA · channel production · notes
# 3. publish the bundle for that runtime
#    Actions → "Publish OTA update"
#      version=1.0.1  build_number=1  channel=production  notes=…  mandatory=false
# 4. approve
#    Dashboard → Pending releases → review the EAS update id → Approve & publish
```

### B. Full APK release (native change)

```bash
# 1. detect — the report says "Requires a new APK: true"
# 2. register the version in the dashboard
#    version 1.2.0 · build_number 12 · type Full APK · notes
#    (build numbers must increase; 12 > the last APK's build)
# 3. build
#    Actions → "Build APK"  version=1.2.0  build_number=12  channel=production
#    (approve the production environment if configured)
# 4. upload — runs automatically after a successful build
#    Laravel inspects package id + versionCode, computes SHA-256, stores the file
# 5. approve
#    Dashboard → Pending releases → check the APK checksum → Approve & publish
```

Build the APK **after** the OTA that precedes it, so the binary's embedded JS is
the newest approved code. Users who install it then receive the next OTA
normally.

### C. Mandatory update

Dashboard → *Mandatory update configuration* → select the release → tick
mandatory → save (works on a published release too, and is audit-logged).
Or set *Minimum supported version* to force everyone below it.

### D. Rollback / withdrawal

Dashboard → *Published releases* → *Withdraw* (confirm the checkbox). The row
becomes `withdrawn`: it disappears from the manifest, and its download URL answers
410. Because the decision engine only sees published rows, users fall back to the
previous published release.

Withdrawing an OTA does **not** remove a bundle already applied to a device — the
app keeps running it. To move users back you must publish a newer release (a
new OTA or APK); the registry never offers an older version than the one
installed.

---

## 11. Environment variables

Server (`.env`, never committed):

| Name | Purpose |
| --- | --- |
| `MOBILE_APP_PACKAGE` | Installed package id (`com.worldchoiceperfume.app`) |
| `MOBILE_RELEASE_CHANNEL` | Default channel (`production`) |
| `MOBILE_RELEASE_DISK` | APK disk (`local`) |
| `MOBILE_RELEASE_DIRECTORY` | Directory on that disk (`mobile-releases`) |
| `MOBILE_RELEASE_MAX_APK_BYTES` | Upload limit (default 300 MB) |
| `MOBILE_RELEASE_DOWNLOAD_TTL_MINUTES` | Signed URL lifetime (default 120) |
| `MOBILE_APK_CERT_SHA256` | Pinned signing certificate fingerprint |
| `MOBILE_RELEASE_GITHUB_TOKEN` | CI machine credential |
| `MOBILE_RELEASE_ADMIN_TOKEN` | Dashboard machine credential |
| `SUPABASE_URL` / `SUPABASE_SERVICE_ROLE_KEY` | Only if the registry is served by Supabase's PostgREST instead of the local Postgres |

GitHub: secrets `EXPO_TOKEN`, `MOBILE_RELEASE_GITHUB_TOKEN`; variable
`MOBILE_RELEASE_API_BASE`.

Dashboard (`update-manager/.streamlit/secrets.toml`): `[admin] username,
password_sha256`; `[laravel] base_url, token`; optional `[github] repo, token`.

No value above belongs in git, in the app bundle, or in a chat message.

---

## 12. Security model

* HTTPS everywhere; the app talks to `https://worldchoiceperfume.com/api`.
* Two separate machine credentials with different rights: CI can attach, only
  humans can publish.
* Staff sessions are decrypted and re-checked against the users table on every
  call (Super Admin only).
* Supabase/Postgres RLS: anonymous/authenticated roles may only read published
  production rows; there are no write policies (writes need the service role,
  which never leaves the server).
* The service-role key, admin token, CI token and dashboard password are never
  in the app, the bundle, or any response body.
* APK: size, type, package, versionCode, checksum and (when pinned) certificate
  are verified server-side; the file lives outside the web root; downloads are
  signed and expiring.
* Every state change is audit-logged with the actor and IP.
* Publishing is idempotent, and a downgrade is refused.

---

## 13. Verification status

Actually performed while implementing:

| Check | Result |
| --- | --- |
| `tests/Unit/UpdateDecisionEngineTest.php` + `tests/Feature/MobileReleaseApiTest.php` | **26 tests, 87 assertions — passing** (decision chains, mandatory rules, signed download, draft invisibility, credential split, no-downgrade, withdraw, upload refusal of a non-APK) |
| `npx tsc --noEmit` (mobile) | clean |
| `python -m py_compile` (dashboard) | clean |
| Workflow YAML parsed | 4/4 valid |
| `node --check` on every CI script | clean |

**Not performed** (and not claimed):

* no real device or emulator test of the modals, OTA apply or APK install;
* no real APK was inspected (the parser was exercised only through the
  "not an APK" refusal) — the first real upload in the dashboard is the true
  test of `ApkInspector`;
* no EAS build, EAS update or GitHub Actions run was executed;
* no migration was run against the production database;
* the app was not built into a new APK.

---

## 14. Troubleshooting

| Symptom | Cause / fix |
| --- | --- |
| App shows no prompt | Nothing published on `production`. Use *Preview the update decision* with the real installed version. |
| App stuck on an old version after an OTA | `updates.checkAutomatically` must stay `NEVER` and the app must apply the update itself; check that the OTA's runtime fingerprint equals the installed fingerprint. |
| "The available update does not match this installed application" | The OTA was built for another runtime. Publish a full APK instead. |
| Detection says "native change" every time | The last published release has no `runtime_fingerprint` (e.g. the APK was published without one). Set it when uploading, then republish the baseline. |
| Upload refused: package mismatch | The APK was built for another app id. Never change `MOBILE_APP_PACKAGE` to make it fit. |
| Upload refused: versionCode | `app.json` was not stamped. Build via the workflow (it stamps from the inputs) or run `node scripts/set-build-version.js <version> <build>`. |
| `409` on upload | A different APK is already stored for that version. Register a new version for a new build. |
| Dashboard: 401 | `MOBILE_RELEASE_ADMIN_TOKEN` is missing or rotated. Update `secrets.toml` and the server `.env` together. |
| Dashboard: 403 on publish | You are using the CI token. The dashboard needs the admin token. |
| Download 403 / expired | The signed link expired (default 2 h). The app re-checks the manifest and gets a fresh one. |
| Installer will not open | Allow *Install unknown apps* for World Choice Perfume; the modal's **Open install settings** button goes straight there. |
| New APK refuses to install over the old one | Different signing key. Restore the original EAS keystore; do not uninstall users' data to work around it. |
| `earlier OTA missing` after an APK | Expected: the APK carries the JS it was built with; the next OTA brings newer code. |

---

## 15. Acceptance criteria

| # | Criterion | Where |
| --- | --- | --- |
| 1 | Existing app architecture intact | No route, screen or feature removed; four screens gained one tag |
| 2 | 1.0.0 registered | Migration seeds it as a draft |
| 3 | Manual version registration | Dashboard → Register new version |
| 4 | GitHub detects native changes | `detect-changes.yml` + fingerprint |
| 5 | OTA publishing | `publish-ota.yml` |
| 6 | Native changes trigger signed APK builds | `build-apk.yml` (existing keystore) |
| 7 | Laravel stores and serves APKs securely | Private disk + signed route + inspection |
| 8 | Password-protected dashboard | `update-manager/lib/auth.py` |
| 9 | Administrators approve or reject | publish / withdraw |
| 10 | Silent check | `ensureUpdateCheck()` |
| 11 | Correct version comparison | `UpdateDecisionEngine`, semver + versionCode |
| 12 | Intermediate native releases honoured | window scan → newest APK |
| 13 | OTA modal | `UpdateGate` |
| 14 | Installation modal | `UpdateGate` |
| 15 | Only the four screens show a modal | `lib/update/routes.ts` + mounts |
| 16 | Optional updates offer Later | `dismissOptionalUpdate()` |
| 17 | Mandatory cannot be bypassed | no Later, blocked back, app-level redirect |
| 18 | Checksums verified | server (upload) + device (download) |
| 19 | In-place installation | unchanged package id and signer, higher versionCode |
| 20 | User data preserved | no uninstall path in the app |
| 21 | No Play Store dependency | APK from Laravel |
| 22 | Documentation | this file |
