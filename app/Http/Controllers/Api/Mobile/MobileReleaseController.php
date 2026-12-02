<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use App\Models\MobileAppRelease;
use App\Services\MobileRelease\ReleaseRegistry;
use App\Services\MobileRelease\UpdateDecisionEngine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/**
 * The endpoints the installed app talks to.
 *
 * Only published rows are ever visible here, and a row is only published by an
 * administrator. The client sends what it has installed (release version,
 * Android versionCode, Expo runtime fingerprint) and gets back one decision:
 * nothing to do, an OTA update, or a full APK installation.
 */
class MobileReleaseController extends Controller
{
    public function __construct(private readonly ReleaseRegistry $registry) {}

    /**
     * GET /api/mobile-releases/latest
     *
     * ?version=1.0.0&build_number=1&runtime_fingerprint=<expo fingerprint>&channel=production
     */
    public function latest(Request $request): JsonResponse
    {
        $data = $request->validate([
            'version' => ['required', 'string', 'max:32'],
            'build_number' => ['nullable', 'integer', 'min:0', 'max:2100000000'],
            'runtime_fingerprint' => ['nullable', 'string', 'max:128'],
            'channel' => ['nullable', 'string', 'in:'.implode(',', (array) config('mobile_release.channels', ['production']))],
        ]);

        $channel = (string) ($data['channel'] ?? config('mobile_release.default_channel', 'production'));
        $installedVersion = trim((string) $data['version']);
        $installedBuild = isset($data['build_number']) ? (int) $data['build_number'] : null;
        $fingerprint = isset($data['runtime_fingerprint']) ? (string) $data['runtime_fingerprint'] : null;

        $releases = $this->registry->publishedRows($channel);

        $decision = (new UpdateDecisionEngine)->decide(
            $releases,
            $installedVersion,
            $installedBuild,
            $fingerprint,
        );

        return $this->manifest($decision, $channel, $installedVersion, $installedBuild);
    }

    /**
     * GET /api/mobile-releases/{version} — one published release.
     *
     * Answers 404 for anything that is not published, so a draft version
     * cannot be probed by guessing its number.
     */
    public function show(string $version): JsonResponse
    {
        $release = MobileAppRelease::query()
            ->published()
            ->where('version', $version)
            ->orderByDesc('published_at')
            ->first();

        if (! $release) {
            return response()->json([
                'message' => "No published release exists for version {$version}.",
            ], 404);
        }

        $decision = [
            'decision' => UpdateDecisionEngine::NO_UPDATE,
            'has_update' => false,
            'mandatory' => (bool) $release->mandatory,
            'release' => $release->toManifestRow(),
            'target_release' => $release->toManifestRow(),
            'follow_up_ota' => null,
            'installed' => ['version' => null, 'build_number' => null, 'runtime_fingerprint' => null],
            'requires_intermediate_install' => false,
            'message' => 'Release metadata.',
        ];

        return $this->manifest($decision, (string) $release->channel, '', null);
    }

    /**
     * GET /api/mobile-releases/{release}/download — signed, expiring APK URL.
     *
     * The binary lives on the private disk (outside the web root) and only
     * leaves through this route, after the signature's expiry is checked.
     */
    public function download(Request $request, string $release)
    {
        $model = MobileAppRelease::query()->find($release);

        if (! $model) {
            return response()->json(['message' => 'That release does not exist.'], 404);
        }

        if ($model->status === MobileAppRelease::STATUS_WITHDRAWN) {
            return response()->json([
                'message' => 'This release has been withdrawn. Check for updates again.',
            ], 410);
        }

        if (! $model->isPublished() || ! $model->hasArtifact()) {
            return response()->json(['message' => 'There is no downloadable APK for that release.'], 404);
        }

        $disk = Storage::disk((string) config('mobile_release.disk', 'local'));

        if (! $disk->exists((string) $model->apk_storage_path)) {
            report(new \RuntimeException("Stored APK missing for release {$model->version}: {$model->apk_storage_path}"));

            return response()->json([
                'message' => 'The APK file is not available on the server right now. Please try again later.',
            ], 503);
        }

        return $disk->download(
            (string) $model->apk_storage_path,
            sprintf('world-choice-perfume-%s.apk', $model->version),
            ['Content-Type' => 'application/vnd.android.package-archive']
        );
    }

    /**
     * The manifest shape the app (and the spec) expect: flat release fields
     * plus the decision. A full installation only ever carries an APK URL when
     * the binary really is stored.
     *
     * @param  array<string, mixed>  $decision
     */
    private function manifest(array $decision, string $channel, string $installedVersion, ?int $installedBuild): JsonResponse
    {
        /** @var array<string, mixed>|null $release */
        $release = $decision['release'];

        $payload = [
            'application' => (string) config('mobile_release.application'),
            'platform' => (string) config('mobile_release.platform'),
            'channel' => $channel,
            'decision' => $decision['decision'],
            'has_update' => (bool) $decision['has_update'],
            'mandatory' => (bool) $decision['mandatory'],
            'requires_intermediate_install' => (bool) $decision['requires_intermediate_install'],
            'message' => (string) $decision['message'],
            'installed_version' => $installedVersion !== '' ? $installedVersion : null,
            'installed_build_number' => $installedBuild,
            'version' => null,
            'build_number' => null,
            'release_type' => null,
            'minimum_supported_version' => null,
            'release_notes' => null,
            'runtime_fingerprint' => null,
            'eas_update_id' => null,
            'apk_url' => null,
            'apk_sha256' => null,
            'apk_file_size' => null,
            'apk_expires_at' => null,
            'published_at' => null,
            'target_version' => null,
            'follow_up_ota_version' => null,
            'checked_at' => now()->toIso8601String(),
        ];

        if (is_array($release)) {
            $payload['version'] = $release['version'] ?? null;
            $payload['build_number'] = $release['build_number'] ?? null;
            $payload['release_type'] = $release['release_type'] ?? null;
            $payload['minimum_supported_version'] = $release['minimum_supported_version'] ?? null;
            $payload['release_notes'] = $release['release_notes'] ?? null;
            $payload['runtime_fingerprint'] = $release['runtime_fingerprint'] ?? null;
            $payload['eas_update_id'] = $release['eas_update_id'] ?? null;
            $payload['apk_sha256'] = $release['apk_sha256'] ?? null;
            $payload['apk_file_size'] = $release['apk_file_size'] ?? null;
            $payload['published_at'] = $release['published_at'] ?? null;

            $model = MobileAppRelease::query()->find($release['id'] ?? null);

            if ($model && $model->hasArtifact()) {
                $minutes = (int) config('mobile_release.download_url_ttl_minutes', 120);

                $payload['apk_url'] = URL::temporarySignedRoute(
                    'mobile-releases.download',
                    now()->addMinutes($minutes),
                    ['release' => $model->id]
                );
                $payload['apk_expires_at'] = now()->addMinutes($minutes)->toIso8601String();
            } else {
                // Never hand out a release whose binary is missing: the user
                // would be sent to a download that cannot complete.
                $payload['apk_sha256'] = null;
                $payload['apk_file_size'] = null;
            }
        }

        $target = $decision['target_release'] ?? null;

        if (is_array($target)) {
            $payload['target_version'] = $target['version'] ?? null;
        }

        $followUp = $decision['follow_up_ota'] ?? null;

        if (is_array($followUp)) {
            $payload['follow_up_ota_version'] = $followUp['version'] ?? null;
        }

        return response()->json($payload);
    }
}
