<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One official application version (World Choice Perfume, Android).
 *
 * Release types:
 *   ota       — a JavaScript/asset change published with EAS Update for an
 *               existing native runtime.
 *   full_apk  — a new signed APK that must be installed, because the native
 *               runtime changed.
 *
 * Statuses:
 *   draft      — registered, not reviewed.
 *   pending    — prepared by CI or the dashboard, waiting for approval.
 *   published  — visible to users (the only status the public API returns).
 *   withdrawn  — no longer offered; kept for history and audit.
 */
class MobileAppRelease extends Model
{
    use HasUuids;

    public const TYPE_OTA = 'ota';

    public const TYPE_FULL_APK = 'full_apk';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PENDING = 'pending';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_WITHDRAWN = 'withdrawn';

    protected $table = 'mobile_app_releases';

    protected $fillable = [
        'version', 'build_number', 'release_type', 'mandatory',
        'minimum_supported_version', 'release_notes', 'channel',
        'runtime_fingerprint', 'eas_update_id',
        'apk_storage_path', 'apk_sha256', 'apk_file_size', 'apk_package_name',
        'apk_version_code', 'apk_cert_sha256', 'apk_verified_at',
        'git_commit_sha', 'status', 'created_by', 'approved_by', 'approved_at',
        'published_at', 'withdrawn_at',
    ];

    protected function casts(): array
    {
        return [
            'build_number' => 'integer',
            'mandatory' => 'boolean',
            'apk_file_size' => 'integer',
            'apk_version_code' => 'integer',
            'approved_at' => 'datetime',
            'published_at' => 'datetime',
            'withdrawn_at' => 'datetime',
            'apk_verified_at' => 'datetime',
        ];
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(MobileReleaseAuditLog::class, 'release_id');
    }

    public function scopePublished($query)
    {
        return $query->where('status', self::STATUS_PUBLISHED);
    }

    public function scopeForChannel($query, string $channel)
    {
        return $query->where('channel', $channel);
    }

    public function isPublished(): bool
    {
        return $this->status === self::STATUS_PUBLISHED;
    }

    public function isOta(): bool
    {
        return $this->release_type === self::TYPE_OTA;
    }

    public function isFullApk(): bool
    {
        return $this->release_type === self::TYPE_FULL_APK;
    }

    public function hasArtifact(): bool
    {
        return is_string($this->apk_storage_path) && $this->apk_storage_path !== ''
            && is_string($this->apk_sha256) && $this->apk_sha256 !== '';
    }

    /**
     * The shape the decision engine and the public manifest work with — the
     * registry columns an installed app's decision depends on, and nothing
     * else (no storage paths, no internal ids beyond the download route).
     *
     * @return array<string, mixed>
     */
    public function toManifestRow(): array
    {
        return [
            'id' => $this->id,
            'version' => $this->version,
            'build_number' => (int) $this->build_number,
            'release_type' => $this->release_type,
            'mandatory' => (bool) $this->mandatory,
            'minimum_supported_version' => $this->minimum_supported_version,
            'release_notes' => $this->release_notes,
            'channel' => $this->channel,
            'runtime_fingerprint' => $this->runtime_fingerprint,
            'eas_update_id' => $this->eas_update_id,
            'apk_sha256' => $this->apk_sha256,
            'apk_file_size' => $this->apk_file_size === null ? null : (int) $this->apk_file_size,
            'git_commit_sha' => $this->git_commit_sha,
            'published_at' => $this->published_at?->toIso8601String(),
        ];
    }

    /**
     * The administrator-facing shape (the Streamlit dashboard and the staff
     * API read this — never the public manifest).
     *
     * @return array<string, mixed>
     */
    public function toAdminArray(): array
    {
        return array_merge($this->toManifestRow(), [
            'apk_package_name' => $this->apk_package_name,
            'apk_version_code' => $this->apk_version_code,
            'apk_cert_sha256' => $this->apk_cert_sha256,
            'apk_verified_at' => $this->apk_verified_at?->toIso8601String(),
            'has_artifact' => $this->hasArtifact(),
            'status' => $this->status,
            'created_by' => $this->created_by,
            'approved_by' => $this->approved_by,
            'approved_at' => $this->approved_at?->toIso8601String(),
            'withdrawn_at' => $this->withdrawn_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ]);
    }
}
