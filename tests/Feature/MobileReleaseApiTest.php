<?php

namespace Tests\Feature;

use App\Models\MobileAppRelease;
use App\Models\MobileReleaseAuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The release API end to end: what an installed app receives, who may publish,
 * and what the registry refuses.
 */
class MobileReleaseApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'mobile_release.tokens.admin' => 'test-admin-token',
            'mobile_release.tokens.github' => 'test-github-token',
            'mobile_release.package_name' => 'com.worldchoiceperfume.app',
            'mobile_release.disk' => 'local',
            'mobile_release.directory' => 'mobile-releases',
        ]);

        Storage::fake('local');

        // The migration seeds the 1.0.0 baseline; each test builds its own chain.
        MobileAppRelease::query()->delete();
    }

    private function admin(): array
    {
        return ['Authorization' => 'Bearer test-admin-token', 'Accept' => 'application/json'];
    }

    private function github(): array
    {
        return ['Authorization' => 'Bearer test-github-token', 'Accept' => 'application/json'];
    }

    /** @param  array<string, mixed>  $overrides */
    private function release(array $overrides = []): MobileAppRelease
    {
        $attributes = array_merge([
            'version' => '1.0.0',
            'build_number' => 1,
            'release_type' => MobileAppRelease::TYPE_FULL_APK,
            'channel' => 'production',
            'status' => MobileAppRelease::STATUS_PUBLISHED,
            'runtime_fingerprint' => 'fingerprint-1',
            'published_at' => now(),
            'minimum_supported_version' => '1.0.0',
        ], $overrides);

        if ($attributes['release_type'] === MobileAppRelease::TYPE_FULL_APK) {
            $attributes = array_merge([
                'apk_storage_path' => 'mobile-releases/test.apk',
                'apk_sha256' => str_repeat('b', 64),
                'apk_file_size' => 2048,
                'apk_package_name' => 'com.worldchoiceperfume.app',
                'apk_version_code' => $attributes['build_number'],
                'apk_verified_at' => now(),
            ], $attributes);

            Storage::disk('local')->put('mobile-releases/test.apk', 'fake-apk-binary');
        }

        return MobileAppRelease::create($attributes);
    }

    public function test_the_update_check_needs_the_installed_version(): void
    {
        $this->getJson('/api/mobile-releases/latest')->assertStatus(422);
    }

    public function test_nothing_published_means_no_update(): void
    {
        $response = $this->getJson('/api/mobile-releases/latest?version=1.0.0&build_number=1');

        $response->assertOk();
        $response->assertJsonPath('decision', 'no_update');
        $response->assertJsonPath('has_update', false);
    }

    public function test_a_compatible_ota_is_offered_with_its_eas_reference(): void
    {
        $this->release();
        $this->release([
            'version' => '1.0.1',
            'release_type' => MobileAppRelease::TYPE_OTA,
            'eas_update_id' => 'eas-update-1-0-1',
            'status' => MobileAppRelease::STATUS_PUBLISHED,
        ]);

        $response = $this->getJson('/api/mobile-releases/latest?version=1.0.0&build_number=1&runtime_fingerprint=fingerprint-1');

        $response->assertOk();
        $response->assertJsonPath('decision', 'ota_update');
        $response->assertJsonPath('version', '1.0.1');
        $response->assertJsonPath('release_type', 'ota');
        $response->assertJsonPath('eas_update_id', 'eas-update-1-0-1');
        $response->assertJsonPath('apk_url', null);
    }

    public function test_a_native_change_returns_a_signed_apk_download(): void
    {
        $this->release();
        $this->release([
            'version' => '1.1.0',
            'build_number' => 2,
            'release_type' => MobileAppRelease::TYPE_FULL_APK,
            'runtime_fingerprint' => 'fingerprint-2',
            'status' => MobileAppRelease::STATUS_PUBLISHED,
        ]);

        $response = $this->getJson('/api/mobile-releases/latest?version=1.0.0&build_number=1&runtime_fingerprint=fingerprint-1');

        $response->assertOk();
        $response->assertJsonPath('decision', 'full_installation');
        $response->assertJsonPath('version', '1.1.0');
        $response->assertJsonPath('build_number', 2);
        $this->assertNotNull($response->json('apk_url'));
        $this->assertSame(str_repeat('b', 64), $response->json('apk_sha256'));

        // The URL is signed: an unsigned request to the same route is refused.
        $url = parse_url((string) $response->json('apk_url'));
        $this->get($url['path'].'?'.$url['query'])->assertOk();

        // The unsigned form of the same route is not a public mirror.
        $this->get('/api/mobile-releases/'.$response->json('apk_sha256').'/download')->assertNotFound();
    }

    public function test_draft_releases_are_invisible_to_the_app(): void
    {
        $this->release();
        $this->release([
            'version' => '1.0.1',
            'release_type' => MobileAppRelease::TYPE_OTA,
            'eas_update_id' => 'eas-draft',
            'status' => MobileAppRelease::STATUS_DRAFT,
        ]);

        $this->getJson('/api/mobile-releases/latest?version=1.0.0&build_number=1')
            ->assertOk()
            ->assertJsonPath('decision', 'no_update');
    }

    public function test_the_admin_routes_reject_anonymous_callers(): void
    {
        $this->getJson('/api/admin/mobile-releases')->assertUnauthorized();
        $this->postJson('/api/admin/mobile-releases', [])->assertUnauthorized();
    }

    public function test_github_may_upload_but_may_not_publish(): void
    {
        $release = $this->release(['status' => MobileAppRelease::STATUS_PENDING]);

        $this->withHeaders($this->github())
            ->postJson("/api/admin/mobile-releases/{$release->id}/publish")
            ->assertStatus(403);

        $this->assertSame(MobileAppRelease::STATUS_PENDING, $release->fresh()->status);
    }

    public function test_an_administrator_registers_and_publishes_an_ota_release(): void
    {
        $this->release();

        $created = $this->withHeaders($this->admin())->postJson('/api/admin/mobile-releases', [
            'version' => '1.0.1',
            'build_number' => 1,
            'release_type' => 'ota',
            'runtime_fingerprint' => 'fingerprint-1',
            'eas_update_id' => 'eas-update-1-0-1',
            'release_notes' => 'Faster checkout.',
        ]);

        $created->assertCreated();
        $created->assertJsonPath('release.status', 'draft');

        $id = $created->json('release.id');

        $published = $this->withHeaders($this->admin())
            ->postJson("/api/admin/mobile-releases/{$id}/publish");

        $published->assertOk();
        $published->assertJsonPath('release.status', 'published');

        $this->assertDatabaseHas('mobile_app_releases', [
            'id' => $id,
            'status' => MobileAppRelease::STATUS_PUBLISHED,
            'approved_by' => 'admin_dashboard',
        ]);

        $this->assertSame(1, MobileReleaseAuditLog::query()->where('action', 'release.published')->count());

        // And the app now sees it.
        $this->getJson('/api/mobile-releases/latest?version=1.0.0&build_number=1&runtime_fingerprint=fingerprint-1')
            ->assertOk()
            ->assertJsonPath('decision', 'ota_update')
            ->assertJsonPath('version', '1.0.1');
    }

    public function test_an_ota_without_an_eas_reference_cannot_be_published(): void
    {
        $this->release();

        $created = $this->withHeaders($this->admin())->postJson('/api/admin/mobile-releases', [
            'version' => '1.0.1',
            'build_number' => 1,
            'release_type' => 'ota',
        ]);

        $this->withHeaders($this->admin())
            ->postJson('/api/admin/mobile-releases/'.$created->json('release.id').'/publish')
            ->assertStatus(422);
    }

    public function test_build_numbers_must_increase_for_new_apks(): void
    {
        $this->release(['version' => '1.0.0', 'build_number' => 1]);

        $this->withHeaders($this->admin())->postJson('/api/admin/mobile-releases', [
            'version' => '1.1.0',
            'build_number' => 1,
            'release_type' => 'full_apk',
        ])->assertStatus(422)->assertJsonValidationErrors('build_number');
    }

    public function test_a_downgrade_cannot_be_published(): void
    {
        $this->release(['version' => '1.2.0', 'build_number' => 12]);

        $older = $this->release([
            'version' => '1.1.0',
            'build_number' => 11,
            'status' => MobileAppRelease::STATUS_PENDING,
        ]);

        $this->withHeaders($this->admin())
            ->postJson("/api/admin/mobile-releases/{$older->id}/publish")
            ->assertStatus(422)
            ->assertJsonValidationErrors('version');
    }

    public function test_withdrawing_a_release_takes_it_away_from_the_app(): void
    {
        $this->release();
        $ota = $this->release([
            'version' => '1.0.1',
            'release_type' => MobileAppRelease::TYPE_OTA,
            'eas_update_id' => 'eas-update-1-0-1',
        ]);

        $this->getJson('/api/mobile-releases/latest?version=1.0.0&build_number=1')
            ->assertJsonPath('decision', 'ota_update');

        $this->withHeaders($this->admin())
            ->postJson("/api/admin/mobile-releases/{$ota->id}/withdraw")
            ->assertOk()
            ->assertJsonPath('release.status', 'withdrawn');

        $this->getJson('/api/mobile-releases/latest?version=1.0.0&build_number=1')
            ->assertJsonPath('decision', 'no_update');
    }

    public function test_an_upload_that_is_not_an_apk_is_refused(): void
    {
        $release = $this->release([
            'version' => '1.1.0',
            'build_number' => 2,
            'status' => MobileAppRelease::STATUS_PENDING,
            'apk_storage_path' => null,
            'apk_sha256' => null,
            'apk_file_size' => null,
            'apk_package_name' => null,
            'apk_version_code' => null,
            'apk_verified_at' => null,
        ]);

        $this->withHeaders($this->github())
            ->post('/api/admin/mobile-releases/upload-artifact', [
                'release_id' => $release->id,
                'apk' => UploadedFile::fake()->create('not-an-apk.apk', 64, 'application/vnd.android.package-archive'),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('apk');

        $this->assertNull($release->fresh()->apk_storage_path);
    }

    public function test_the_public_metadata_route_only_answers_for_published_versions(): void
    {
        $this->release(['version' => '1.0.0']);
        $this->release([
            'version' => '1.0.1',
            'release_type' => MobileAppRelease::TYPE_OTA,
            'eas_update_id' => 'eas-draft',
            'status' => MobileAppRelease::STATUS_DRAFT,
        ]);

        $this->getJson('/api/mobile-releases/1.0.0')
            ->assertOk()
            ->assertJsonPath('version', '1.0.0');

        $this->getJson('/api/mobile-releases/1.0.1')->assertNotFound();
    }
}
