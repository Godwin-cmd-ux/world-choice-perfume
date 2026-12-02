<?php

use App\Services\MobileRelease\SemanticVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The authoritative registry of official application versions.
 *
 * One row per developer-registered version. Nothing writes here automatically
 * from a commit: GitHub Actions may attach an APK artifact or an EAS update
 * reference to a row, but a row only becomes visible to users when an
 * administrator publishes it.
 *
 * The same table, with Row Level Security, is mirrored in
 * supabase/migrations/20261201000000_create_mobile_app_releases.sql for a
 * project that talks to Supabase directly.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mobile_app_releases', function (Blueprint $table) {
            $table->uuid('id')->primary();

            // The official version — assigned by the developer, never derived.
            $table->string('version', 32);
            // Android versionCode. Increases for every APK; an OTA keeps the
            // build number of the APK whose runtime it targets.
            $table->unsignedBigInteger('build_number');

            $table->string('release_type', 16);           // ota | full_apk
            $table->boolean('mandatory')->default(false);
            $table->string('minimum_supported_version', 32)->nullable();
            $table->text('release_notes')->nullable();

            $table->string('channel', 32)->default('production');

            // OTA metadata (EAS Update).
            $table->string('runtime_fingerprint', 128)->nullable();
            $table->string('eas_update_id', 191)->nullable();

            // APK metadata (EAS Build artifact stored on the private disk).
            $table->string('apk_storage_path', 512)->nullable();
            $table->string('apk_sha256', 64)->nullable();
            $table->unsignedBigInteger('apk_file_size')->nullable();
            $table->string('apk_package_name', 191)->nullable();
            $table->unsignedBigInteger('apk_version_code')->nullable();
            $table->string('apk_cert_sha256', 64)->nullable();
            $table->timestamp('apk_verified_at')->nullable();

            $table->string('git_commit_sha', 64)->nullable();

            // draft → pending → published → withdrawn
            $table->string('status', 16)->default('draft');

            $table->string('created_by', 191)->nullable();
            $table->string('approved_by', 191)->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamp('withdrawn_at')->nullable();

            $table->timestamps();

            $table->unique(['version', 'channel']);
            $table->index(['channel', 'status', 'build_number']);
            $table->index(['status', 'release_type']);
        });

        // Baseline row: the version the currently installed production APK was
        // built as. It is a draft — publishing it is a deliberate action, so a
        // half-configured server never tells users to install anything.
        $initial = (string) config('mobile_release.initial_version', '1.0.0');

        if (SemanticVersion::isValid($initial)
            && ! DB::table('mobile_app_releases')->where('version', $initial)->exists()) {
            DB::table('mobile_app_releases')->insert([
                'id' => (string) Str::uuid(),
                'version' => $initial,
                'build_number' => 1,
                'release_type' => 'full_apk',
                'mandatory' => false,
                'minimum_supported_version' => $initial,
                'release_notes' => 'Initial World Choice Perfume Android release.',
                'channel' => 'production',
                'status' => 'draft',
                'created_by' => 'migration',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('mobile_app_releases');
    }
};
