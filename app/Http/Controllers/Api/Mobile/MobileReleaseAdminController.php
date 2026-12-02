<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureMobileReleaseActor;
use App\Models\MobileAppRelease;
use App\Models\MobileReleaseAuditLog;
use App\Services\MobileRelease\ReleaseRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Administrator and machine endpoints for the release registry.
 *
 * The same routes serve two callers with different rights:
 *   - the Streamlit dashboard (admin token) reviews, registers, publishes and
 *     withdraws;
 *   - GitHub Actions (github token) may only attach an artifact or an EAS
 *     update reference, and may never publish.
 *
 * Route-level middleware enforces that split; this controller only validates
 * and delegates to ReleaseRegistry, which owns the release rules.
 */
class MobileReleaseAdminController extends Controller
{
    public function __construct(private readonly ReleaseRegistry $registry) {}

    /** GET /api/admin/mobile-releases */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'channel' => ['nullable', 'string', 'in:'.implode(',', (array) config('mobile_release.channels', ['production']))],
            'status' => ['nullable', 'string', 'in:draft,pending,published,withdrawn'],
        ]);

        $releases = $this->registry->releases($data['channel'] ?? null, $data['status'] ?? null)
            ->sortByDesc(fn (MobileAppRelease $release) => [$release->build_number, $release->created_at?->timestamp ?? 0])
            ->values();

        $current = $this->registry->latestPublished((string) ($data['channel'] ?? config('mobile_release.default_channel', 'production')));

        return response()->json([
            'releases' => $releases->map(fn (MobileAppRelease $release) => $release->toAdminArray())->all(),
            'current' => $current?->toAdminArray(),
            'counts' => [
                'draft' => $releases->where('status', MobileAppRelease::STATUS_DRAFT)->count(),
                'pending' => $releases->where('status', MobileAppRelease::STATUS_PENDING)->count(),
                'published' => $releases->where('status', MobileAppRelease::STATUS_PUBLISHED)->count(),
                'withdrawn' => $releases->where('status', MobileAppRelease::STATUS_WITHDRAWN)->count(),
            ],
            'default_channel' => (string) config('mobile_release.default_channel', 'production'),
            'package_name' => (string) config('mobile_release.package_name'),
        ]);
    }

    /** GET /api/admin/mobile-releases/{id} */
    public function show(string $id): JsonResponse
    {
        return response()->json(['release' => $this->find($id)->toAdminArray()]);
    }

    /** POST /api/admin/mobile-releases — register a version (never publishes). */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'version' => ['required', 'string', 'max:32'],
            'build_number' => ['required', 'integer', 'min:1'],
            'release_type' => ['required', 'string', 'in:ota,full_apk'],
            'channel' => ['nullable', 'string'],
            'mandatory' => ['nullable'],
            'minimum_supported_version' => ['nullable', 'string', 'max:32'],
            'release_notes' => ['nullable', 'string', 'max:4000'],
            'runtime_fingerprint' => ['nullable', 'string', 'max:128'],
            'eas_update_id' => ['nullable', 'string', 'max:191'],
            'git_commit_sha' => ['nullable', 'string', 'max:64'],
            'status' => ['nullable', 'string', 'in:draft,pending'],
        ]);

        $actor = $this->actor($request);
        $release = $this->registry->create($data, $actor['label'], $actor['type']);

        return response()->json([
            'release' => $release->toAdminArray(),
            'message' => "Version {$release->version} registered as a {$release->status} {$release->release_type} release.",
        ], 201);
    }

    /** PUT /api/admin/mobile-releases/{id} — policy edits / approval state. */
    public function update(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'mandatory' => ['nullable'],
            'minimum_supported_version' => ['nullable', 'string', 'max:32'],
            'release_notes' => ['nullable', 'string', 'max:4000'],
            'runtime_fingerprint' => ['nullable', 'string', 'max:128'],
            'eas_update_id' => ['nullable', 'string', 'max:191'],
            'git_commit_sha' => ['nullable', 'string', 'max:64'],
            'status' => ['nullable', 'string', 'in:draft,pending'],
        ]);

        $actor = $this->actor($request);
        $release = $this->registry->update($this->find($id), $data, $actor['label'], $actor['type']);

        return response()->json([
            'release' => $release->toAdminArray(),
            'message' => "Version {$release->version} updated.",
        ]);
    }

    /** POST /api/admin/mobile-releases/{id}/publish */
    public function publish(Request $request, string $id): JsonResponse
    {
        $actor = $this->actor($request);
        $release = $this->registry->publish($this->find($id), $actor['label'], $actor['type']);

        return response()->json([
            'release' => $release->toAdminArray(),
            'message' => "Version {$release->version} is now published on {$release->channel}.",
        ]);
    }

    /** POST /api/admin/mobile-releases/{id}/withdraw */
    public function withdraw(Request $request, string $id): JsonResponse
    {
        $actor = $this->actor($request);
        $release = $this->registry->withdraw($this->find($id), $actor['label'], $actor['type']);

        return response()->json([
            'release' => $release->toAdminArray(),
            'message' => "Version {$release->version} has been withdrawn.",
        ]);
    }

    /**
     * POST /api/admin/mobile-releases/upload-artifact (GitHub Actions)
     *
     * Identifies the release by id, or creates the pending row from the
     * developer-supplied version + build number typed into the workflow.
     */
    public function uploadArtifact(Request $request): JsonResponse
    {
        $data = $request->validate([
            'apk' => ['required', 'file', 'max:'.(int) config('mobile_release.max_apk_bytes', 314572800) / 1024],
            'release_id' => ['nullable', 'uuid'],
            'version' => ['nullable', 'string', 'max:32', 'required_without:release_id'],
            'build_number' => ['nullable', 'integer', 'min:1', 'required_without:release_id'],
            'channel' => ['nullable', 'string'],
            'runtime_fingerprint' => ['nullable', 'string', 'max:128'],
            'git_commit_sha' => ['nullable', 'string', 'max:64'],
            'release_notes' => ['nullable', 'string', 'max:4000'],
        ]);

        $actor = $this->actor($request);

        $release = isset($data['release_id']) && $data['release_id']
            ? $this->find((string) $data['release_id'])
            : $this->findOrRegisterForArtifact($data, $actor);

        $result = $this->registry->storeArtifact(
            $release,
            $request->file('apk'),
            $data,
            $actor['label'],
            $actor['type'],
        );

        return response()->json([
            'release' => $result['release']->toAdminArray(),
            'idempotent' => $result['idempotent'],
            'message' => $result['idempotent']
                ? 'That exact APK is already stored for this version.'
                : 'APK stored and verified. It is waiting for administrator approval.',
        ], $result['idempotent'] ? 200 : 201);
    }

    /**
     * POST /api/admin/mobile-releases/ota-publish (GitHub Actions)
     *
     * Records the EAS update reference for a version the developer registered.
     * The EAS bundle itself is already on the staging/production branch; this
     * row is what makes it reachable, and only after an administrator publishes
     * it.
     */
    public function otaPublish(Request $request): JsonResponse
    {
        $data = $request->validate([
            'version' => ['required', 'string', 'max:32'],
            'build_number' => ['required', 'integer', 'min:1'],
            'runtime_fingerprint' => ['required', 'string', 'max:128'],
            'eas_update_id' => ['required', 'string', 'max:191'],
            'channel' => ['nullable', 'string'],
            'git_commit_sha' => ['nullable', 'string', 'max:64'],
            'release_notes' => ['nullable', 'string', 'max:4000'],
            'mandatory' => ['nullable'],
        ]);

        $channel = (string) ($data['channel'] ?? config('mobile_release.default_channel', 'production'));
        $actor = $this->actor($request);

        $release = MobileAppRelease::query()
            ->where('version', $data['version'])
            ->where('channel', $channel)
            ->first();

        if ($release === null) {
            $release = $this->registry->create([
                'version' => $data['version'],
                'build_number' => $data['build_number'],
                'release_type' => MobileAppRelease::TYPE_OTA,
                'channel' => $channel,
                'runtime_fingerprint' => $data['runtime_fingerprint'],
                'eas_update_id' => $data['eas_update_id'],
                'git_commit_sha' => $data['git_commit_sha'] ?? null,
                'release_notes' => $data['release_notes'] ?? null,
                'mandatory' => $data['mandatory'] ?? false,
                'status' => MobileAppRelease::STATUS_PENDING,
            ], $actor['label'], $actor['type']);
        } elseif (! $release->isPublished()) {
            $release = $this->registry->update($release, [
                'runtime_fingerprint' => $data['runtime_fingerprint'],
                'eas_update_id' => $data['eas_update_id'],
                'git_commit_sha' => $data['git_commit_sha'] ?? $release->git_commit_sha,
                'release_notes' => $data['release_notes'] ?? $release->release_notes,
                'status' => MobileAppRelease::STATUS_PENDING,
            ], $actor['label'], $actor['type']);
        }

        return response()->json([
            'release' => $release->toAdminArray(),
            'message' => "EAS update {$data['eas_update_id']} recorded for version {$release->version}. It is waiting for administrator approval.",
        ], 201);
    }

    /**
     * GET /api/admin/mobile-releases/latest-published
     *
     * What GitHub Actions compares a freshly computed fingerprint against, to
     * decide whether a push needs a new native build or a plain OTA.
     */
    public function latestPublished(Request $request): JsonResponse
    {
        $channel = (string) $request->query('channel', config('mobile_release.default_channel', 'production'));
        $release = $this->registry->latestPublished($channel);

        if ($release === null) {
            return response()->json([
                'release' => null,
                'message' => "Nothing has been published on the {$channel} channel yet.",
            ]);
        }

        $published = $this->registry->publishedRows($channel);

        return response()->json([
            'release' => $release->toAdminArray(),
            'latest_version' => $release->version,
            'latest_build_number' => (int) $release->build_number,
            'runtime_fingerprint' => $release->runtime_fingerprint,
            'releases_count' => count($published),
        ]);
    }

    /** GET /api/admin/mobile-releases/audit-logs */
    public function auditLogs(Request $request): JsonResponse
    {
        $limit = min(200, max(1, (int) $request->query('limit', 50)));

        $logs = MobileReleaseAuditLog::query()
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (MobileReleaseAuditLog $log) => [
                'id' => $log->id,
                'release_id' => $log->release_id,
                'version' => $log->version,
                'action' => $log->action,
                'actor' => $log->actor,
                'actor_type' => $log->actor_type,
                'details' => $log->details,
                'ip_address' => $log->ip_address,
                'created_at' => $log->created_at?->toIso8601String(),
            ])
            ->all();

        return response()->json(['logs' => $logs]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{type: string, label: string}
     */
    private function actor(Request $request): array
    {
        $actor = EnsureMobileReleaseActor::actor($request) ?? ['type' => 'admin_dashboard', 'label' => 'unknown'];

        $type = match ($actor['type']) {
            'github' => ReleaseRegistry::ACTOR_GITHUB,
            'staff' => ReleaseRegistry::ACTOR_STAFF,
            default => ReleaseRegistry::ACTOR_ADMIN,
        };

        return ['type' => $type, 'label' => (string) $actor['label']];
    }

    private function find(string $id): MobileAppRelease
    {
        $release = MobileAppRelease::query()->find($id);

        abort_if($release === null, 404, 'That release does not exist.');

        return $release;
    }

    /**
     * The workflow registers the version the developer typed in; the row is
     * created in pending state and this method never publishes it.
     *
     * @param  array<string, mixed>  $data
     * @param  array{type: string, label: string}  $actor
     */
    private function findOrRegisterForArtifact(array $data, array $actor): MobileAppRelease
    {
        $channel = (string) ($data['channel'] ?? config('mobile_release.default_channel', 'production'));

        $release = MobileAppRelease::query()
            ->where('version', $data['version'])
            ->where('channel', $channel)
            ->first();

        if ($release !== null) {
            return $release;
        }

        return $this->registry->create([
            'version' => $data['version'],
            'build_number' => $data['build_number'],
            'release_type' => MobileAppRelease::TYPE_FULL_APK,
            'channel' => $channel,
            'runtime_fingerprint' => $data['runtime_fingerprint'] ?? null,
            'git_commit_sha' => $data['git_commit_sha'] ?? null,
            'release_notes' => $data['release_notes'] ?? null,
            'status' => MobileAppRelease::STATUS_PENDING,
        ], $actor['label'], $actor['type']);
    }
}
