<?php

namespace App\Services\MobileRelease;

use App\Models\MobileAppRelease;
use App\Models\MobileReleaseAuditLog;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * The only code allowed to write to the release registry.
 *
 * It enforces the rules the whole update system depends on:
 *
 *  - a version is a developer decision, validated against semantic versioning;
 *  - every new APK's build number is higher than the last one;
 *  - a published production version can never be replaced by an older one;
 *  - an OTA can only be published for a native build that exists;
 *  - a full APK can only be published once its binary has been inspected and
 *    stored;
 *  - every write leaves an audit entry naming the actor (staff member, the
 *    administrator dashboard, or GitHub Actions).
 */
final class ReleaseRegistry
{
    public const ACTOR_STAFF = 'staff';

    public const ACTOR_ADMIN = 'admin_dashboard';

    public const ACTOR_GITHUB = 'github';

    public function __construct(private readonly ApkInspector $inspector) {}

    /** @return Collection<int, MobileAppRelease> */
    public function releases(?string $channel = null, ?string $status = null): Collection
    {
        $query = MobileAppRelease::query();

        if ($channel !== null) {
            $query->forChannel($channel);
        }

        if ($status !== null) {
            $query->where('status', $status);
        }

        return $query->orderBy('build_number')->orderBy('created_at')->get();
    }

    /** Published rows in decision order (oldest first). */
    public function publishedRows(string $channel): array
    {
        $releases = MobileAppRelease::query()
            ->published()
            ->forChannel($channel)
            ->get()
            ->map(fn (MobileAppRelease $release) => $release->toManifestRow())
            ->all();

        return (new UpdateDecisionEngine)->ordered($releases);
    }

    public function latestPublished(string $channel): ?MobileAppRelease
    {
        return MobileAppRelease::query()
            ->published()
            ->forChannel($channel)
            ->orderByDesc('build_number')
            ->orderByDesc('published_at')
            ->first();
    }

    /**
     * Register a version. Never publishes — a new row always starts as a draft
     * or a pending release, whatever the caller asks for.
     *
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, string $actor, string $actorType): MobileAppRelease
    {
        $channel = (string) ($data['channel'] ?? config('mobile_release.default_channel'));
        $version = trim((string) ($data['version'] ?? ''));
        $type = (string) ($data['release_type'] ?? '');
        $buildNumber = (int) ($data['build_number'] ?? 0);

        $this->assertChannel($channel);
        $this->assertVersion($version);
        $this->assertType($type);

        if ($buildNumber < 1) {
            throw ValidationException::withMessages([
                'build_number' => 'The Android build number (versionCode) must be a positive whole number.',
            ]);
        }

        if (MobileAppRelease::query()->where('version', $version)->where('channel', $channel)->exists()) {
            throw ValidationException::withMessages([
                'version' => "Version {$version} is already registered on the {$channel} channel.",
            ]);
        }

        if ($type === MobileAppRelease::TYPE_FULL_APK) {
            $highest = (int) MobileAppRelease::query()
                ->where('release_type', MobileAppRelease::TYPE_FULL_APK)
                ->max('build_number');

            if ($buildNumber <= $highest) {
                throw ValidationException::withMessages([
                    'build_number' => "Build numbers must increase for every new APK. The highest registered APK build number is {$highest}.",
                ]);
            }
        } else {
            // An OTA is built against an installed native runtime, so the
            // build number must be one an APK actually shipped.
            $exists = MobileAppRelease::query()
                ->where('build_number', $buildNumber)
                ->where('release_type', MobileAppRelease::TYPE_FULL_APK)
                ->exists();

            if (! $exists) {
                throw ValidationException::withMessages([
                    'build_number' => "An OTA update targets an installed APK, so build number {$buildNumber} must match a registered full APK build.",
                ]);
            }
        }

        $release = MobileAppRelease::create([
            'version' => $version,
            'build_number' => $buildNumber,
            'release_type' => $type,
            'mandatory' => filter_var($data['mandatory'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'minimum_supported_version' => $this->nullableVersion($data['minimum_supported_version'] ?? null),
            'release_notes' => $this->nullableText($data['release_notes'] ?? null),
            'channel' => $channel,
            'runtime_fingerprint' => $this->nullableText($data['runtime_fingerprint'] ?? null),
            'eas_update_id' => $this->nullableText($data['eas_update_id'] ?? null),
            'git_commit_sha' => $this->nullableText($data['git_commit_sha'] ?? null),
            'status' => ($data['status'] ?? 'draft') === MobileAppRelease::STATUS_PENDING
                ? MobileAppRelease::STATUS_PENDING
                : MobileAppRelease::STATUS_DRAFT,
            'created_by' => $actor,
        ]);

        $this->audit($release, 'release.registered', $actor, $actorType, [
            'version' => $release->version,
            'build_number' => $release->build_number,
            'release_type' => $release->release_type,
            'channel' => $release->channel,
        ]);

        return $release;
    }

    /**
     * Update a release. Version, build number and release type are frozen once
     * a release is published; the update policy (mandatory / minimum supported
     * version / notes) stays editable so an administrator can widen or tighten
     * an already-published release.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(MobileAppRelease $release, array $data, string $actor, string $actorType): MobileAppRelease
    {
        if ($release->status === MobileAppRelease::STATUS_WITHDRAWN) {
            throw ValidationException::withMessages([
                'status' => 'A withdrawn release cannot be edited. Register a new version instead.',
            ]);
        }

        $changes = [];

        if (array_key_exists('mandatory', $data)) {
            $changes['mandatory'] = filter_var($data['mandatory'], FILTER_VALIDATE_BOOLEAN);
        }

        if (array_key_exists('minimum_supported_version', $data)) {
            $changes['minimum_supported_version'] = $this->nullableVersion($data['minimum_supported_version']);
        }

        if (array_key_exists('release_notes', $data)) {
            $changes['release_notes'] = $this->nullableText($data['release_notes']);
        }

        if ($release->status !== MobileAppRelease::STATUS_PUBLISHED) {
            foreach (['runtime_fingerprint', 'eas_update_id', 'git_commit_sha'] as $field) {
                if (array_key_exists($field, $data)) {
                    $changes[$field] = $this->nullableText($data[$field]);
                }
            }

            if (array_key_exists('status', $data)) {
                $status = (string) $data['status'];

                if (! in_array($status, [MobileAppRelease::STATUS_DRAFT, MobileAppRelease::STATUS_PENDING], true)) {
                    throw ValidationException::withMessages([
                        'status' => 'Use the publish or withdraw action to change a release\'s publication state.',
                    ]);
                }

                $changes['status'] = $status;
            }
        }

        if ($changes !== []) {
            $release->fill($changes)->save();

            $this->audit($release, 'release.updated', $actor, $actorType, [
                'changes' => array_keys($changes),
                'mandatory' => $release->mandatory,
                'minimum_supported_version' => $release->minimum_supported_version,
            ]);
        }

        return $release->refresh();
    }

    public function publish(MobileAppRelease $release, string $actor, string $actorType): MobileAppRelease
    {
        // Idempotent: a repeated publish request succeeds and changes nothing.
        if ($release->isPublished()) {
            return $release;
        }

        if (! in_array($release->status, [MobileAppRelease::STATUS_DRAFT, MobileAppRelease::STATUS_PENDING], true)) {
            throw ValidationException::withMessages([
                'status' => 'Only a draft or pending release can be published.',
            ]);
        }

        if ($release->isOta()) {
            if (! $release->eas_update_id || ! $release->runtime_fingerprint) {
                throw ValidationException::withMessages([
                    'eas_update_id' => 'An OTA release needs both an EAS update reference and the runtime fingerprint it targets.',
                ]);
            }
        } else {
            if (! $release->hasArtifact()) {
                throw ValidationException::withMessages([
                    'apk' => 'This full APK release has no stored APK yet. Upload the build artifact before publishing.',
                ]);
            }

            if ($release->apk_verified_at === null) {
                throw ValidationException::withMessages([
                    'apk' => 'The APK has not been verified yet. Re-upload it so the server can inspect it.',
                ]);
            }
        }

        // No silent downgrade on the same channel.
        $published = MobileAppRelease::query()
            ->published()
            ->forChannel($release->channel)
            ->where('id', '<>', $release->id)
            ->get();

        foreach ($published as $other) {
            if (SemanticVersion::isGreater($other->version, $release->version)) {
                throw ValidationException::withMessages([
                    'version' => "Version {$other->version} is already published on {$release->channel}. Version {$release->version} would be a downgrade.",
                ]);
            }

            if ((int) $other->build_number > (int) $release->build_number) {
                throw ValidationException::withMessages([
                    'build_number' => "Build number {$other->build_number} is already published on {$release->channel}. Build numbers must increase.",
                ]);
            }
        }

        $release->fill([
            'status' => MobileAppRelease::STATUS_PUBLISHED,
            'approved_by' => $actor,
            'approved_at' => now(),
            'published_at' => now(),
        ])->save();

        $this->audit($release, 'release.published', $actor, $actorType, [
            'version' => $release->version,
            'build_number' => $release->build_number,
            'release_type' => $release->release_type,
            'mandatory' => $release->mandatory,
            'channel' => $release->channel,
        ]);

        return $release->refresh();
    }

    public function withdraw(MobileAppRelease $release, string $actor, string $actorType): MobileAppRelease
    {
        if ($release->status === MobileAppRelease::STATUS_WITHDRAWN) {
            return $release;
        }

        if (! $release->isPublished()) {
            throw ValidationException::withMessages([
                'status' => 'Only a published release can be withdrawn.',
            ]);
        }

        $release->fill([
            'status' => MobileAppRelease::STATUS_WITHDRAWN,
            'withdrawn_at' => now(),
        ])->save();

        $this->audit($release, 'release.withdrawn', $actor, $actorType, [
            'version' => $release->version,
            'build_number' => $release->build_number,
        ]);

        return $release->refresh();
    }

    /**
     * Store a built APK against a registered version.
     *
     * The binary is inspected before it is kept: package identifier, version
     * code, size and — when a certificate is pinned — the signing identity.
     * Re-uploading the identical file is a no-op; a different file for the same
     * version is a conflict, never a silent replacement.
     *
     * @param  array<string, mixed>  $meta
     * @return array{release: MobileAppRelease, idempotent: bool}
     */
    public function storeArtifact(
        MobileAppRelease $release,
        UploadedFile $file,
        array $meta,
        string $actor,
        string $actorType,
    ): array {
        if ($release->status === MobileAppRelease::STATUS_WITHDRAWN) {
            throw ValidationException::withMessages([
                'apk' => 'This release has been withdrawn. Register a new version for a new build.',
            ]);
        }

        $maxBytes = (int) config('mobile_release.max_apk_bytes', 314572800);

        if ($file->getSize() > $maxBytes || $file->getSize() <= 0) {
            throw ValidationException::withMessages([
                'apk' => 'The APK must be larger than 0 bytes and smaller than '.round($maxBytes / 1048576).' MB.',
            ]);
        }

        $realPath = (string) $file->getRealPath();
        $sha256 = hash_file('sha256', $realPath);
        $inspection = $this->inspector->inspect($realPath);

        if ($inspection['error'] !== null) {
            throw ValidationException::withMessages(['apk' => $inspection['error']]);
        }

        $expectedPackage = (string) config('mobile_release.package_name');

        if ($inspection['package'] !== $expectedPackage) {
            throw ValidationException::withMessages([
                'apk' => "This APK's package is {$inspection['package']}, but the application is {$expectedPackage}. A build for another app can never be released here.",
            ]);
        }

        if ((int) $inspection['version_code'] !== (int) $release->build_number) {
            throw ValidationException::withMessages([
                'apk' => "This APK's versionCode is {$inspection['version_code']}, but the registered build number is {$release->build_number}.",
            ]);
        }

        $pinned = $this->inspector->normaliseFingerprint((string) config('mobile_release.apk_cert_sha256'));

        if ($pinned !== '' && $inspection['cert_sha256'] !== null
            && $this->inspector->normaliseFingerprint($inspection['cert_sha256']) !== $pinned) {
            throw ValidationException::withMessages([
                'apk' => 'The APK is signed with a different certificate than the installed application. Android would refuse it as an update.',
            ]);
        }

        if ($release->hasArtifact()) {
            if (hash_equals((string) $release->apk_sha256, (string) $sha256)) {
                return ['release' => $release, 'idempotent' => true];
            }

            throw new ConflictHttpException('A different APK is already stored for this version. Register a new version for a new build.');
        }

        $disk = (string) config('mobile_release.disk', 'local');
        $directory = trim((string) config('mobile_release.directory', 'mobile-releases'), '/');
        $filename = sprintf('%s-%d-%s.apk', $release->version, $release->build_number, substr($sha256, 0, 12));

        $path = Storage::disk($disk)->putFileAs($directory, $file, $filename);

        if (! is_string($path) || $path === '') {
            throw ValidationException::withMessages([
                'apk' => 'The APK could not be stored. Check that the storage disk is writable.',
            ]);
        }

        $release->fill([
            'apk_storage_path' => $path,
            'apk_sha256' => (string) $sha256,
            'apk_file_size' => (int) $file->getSize(),
            'apk_package_name' => $inspection['package'],
            'apk_version_code' => (int) $inspection['version_code'],
            'apk_cert_sha256' => $inspection['cert_sha256'],
            'apk_verified_at' => now(),
            'git_commit_sha' => $release->git_commit_sha ?: $this->nullableText($meta['git_commit_sha'] ?? null),
            'status' => $release->status === MobileAppRelease::STATUS_DRAFT
                ? MobileAppRelease::STATUS_PENDING
                : $release->status,
        ])->save();

        $this->audit($release, 'artifact.uploaded', $actor, $actorType, [
            'sha256' => $sha256,
            'bytes' => (int) $file->getSize(),
            'package' => $inspection['package'],
            'version_code' => $inspection['version_code'],
            'cert_sha256' => $inspection['cert_sha256'],
        ]);

        return ['release' => $release->refresh(), 'idempotent' => false];
    }

    /**
     * @param  array<string, mixed>  $details
     */
    public function audit(
        ?MobileAppRelease $release,
        string $action,
        string $actor,
        string $actorType,
        array $details = [],
    ): MobileReleaseAuditLog {
        return MobileReleaseAuditLog::create([
            'release_id' => $release?->id,
            'version' => $release?->version,
            'action' => $action,
            'actor' => $actor,
            'actor_type' => $actorType,
            'details' => $details,
            'ip_address' => request()?->ip(),
        ]);
    }

    private function assertChannel(string $channel): void
    {
        $channels = (array) config('mobile_release.channels', ['production']);

        if (! in_array($channel, $channels, true)) {
            throw ValidationException::withMessages([
                'channel' => 'Unknown channel. Use one of: '.implode(', ', $channels).'.',
            ]);
        }
    }

    private function assertVersion(string $version): void
    {
        if (! SemanticVersion::isValid($version)) {
            throw ValidationException::withMessages([
                'version' => 'Enter a semantic version such as 1.0.1, 1.1.0 or 2.0.0.',
            ]);
        }
    }

    private function assertType(string $type): void
    {
        if (! in_array($type, [MobileAppRelease::TYPE_OTA, MobileAppRelease::TYPE_FULL_APK], true)) {
            throw ValidationException::withMessages([
                'release_type' => 'Choose either ota or full_apk.',
            ]);
        }
    }

    private function nullableVersion(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $version = trim((string) $value);

        if (! SemanticVersion::isValid($version)) {
            throw ValidationException::withMessages([
                'minimum_supported_version' => 'Enter a semantic version such as 1.0.0.',
            ]);
        }

        return $version;
    }

    private function nullableText(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}
