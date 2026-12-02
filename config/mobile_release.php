<?php

/*
|--------------------------------------------------------------------------
| Mobile application releases (World Choice Perfume APK + OTA)
|--------------------------------------------------------------------------
|
| Everything the update system needs to answer one question: "what should an
| installed app do next?" The registry table lives in the same Postgres
| database as the rest of the application (see the mobile_app_releases
| migration), so the API keeps working whether that database is served by
| Supabase or by the local Postgres connection.
|
| No secret is written here — every value below comes from .env, and the two
| tokens are meant to be dedicated machine credentials (one for GitHub
| Actions, one for the Streamlit administrator dashboard), never a staff
| password or the Supabase service-role key.
|
*/

return [

    /*
    | The application these releases belong to. Kept in the manifest so a
    | client can refuse an answer meant for another app.
    */
    'application' => 'worldchoiceperfume_mobile',

    'platform' => 'android',

    /*
    | The installed Android identity. The upload endpoint refuses an APK whose
    | manifest package is not this one — a build for another app can never be
    | registered or served to World Choice Perfume users.
    */
    'package_name' => env('MOBILE_APP_PACKAGE', 'com.worldchoiceperfume.app'),

    /*
    | Channels. production is what ordinary users ask about; staging is for
    | internal builds and is never returned unless the client asks for it.
    */
    'default_channel' => env('MOBILE_RELEASE_CHANNEL', 'production'),
    'channels' => ['production', 'staging'],

    /*
    | APK storage. The private disk keeps the binary outside the web root;
    | downloads only ever leave through the signed Laravel route.
    */
    'disk' => env('MOBILE_RELEASE_DISK', 'local'),
    'directory' => env('MOBILE_RELEASE_DIRECTORY', 'mobile-releases'),

    /*
    | Upload limits and link lifetime. A signed download URL is issued per
    | manifest check and expires, so a leaked URL is not a permanent mirror.
    */
    'max_apk_bytes' => (int) env('MOBILE_RELEASE_MAX_APK_BYTES', 314572800),
    'download_url_ttl_minutes' => (int) env('MOBILE_RELEASE_DOWNLOAD_TTL_MINUTES', 120),

    /*
    | Pinned signing certificate (SHA-256 fingerprint of the APK signing
    | certificate, uppercase hex, colons optional). When set, an uploaded APK
    | whose certificate cannot be matched is refused, because Android would
    | also refuse it as an update over the installed application.
    |
    | Get it from the existing keystore with:
    |   keytool -list -v -keystore <keystore> -alias <alias>
    | and copy the SHA256 line.
    */
    'apk_cert_sha256' => env('MOBILE_APK_CERT_SHA256'),

    /*
    | Machine credentials. Both are random long strings, set only in .env /
    | the hosting secret store:
    |
    |   github  — GitHub Actions only: fingerprint detection, OTA metadata,
    |             APK artifact upload. It can never publish a release.
    |   admin   — the Streamlit dashboard only: review, approve, publish,
    |             withdraw.
    */
    'tokens' => [
        'github' => env('MOBILE_RELEASE_GITHUB_TOKEN'),
        'admin' => env('MOBILE_RELEASE_ADMIN_TOKEN'),
    ],

    /*
    | The version the very first APK was built with. The migration seeds only
    | this row (as a draft) so the registry has a baseline; publishing it is a
    | deliberate administrator action.
    */
    'initial_version' => '1.0.0',
];
