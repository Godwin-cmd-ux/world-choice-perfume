<?php

namespace Tests\Unit;

use App\Services\MobileRelease\SemanticVersion;
use App\Services\MobileRelease\UpdateDecisionEngine;
use Tests\TestCase;

/**
 * The scenarios the update system must never get wrong.
 *
 * The important one is the multiple-release chain from the specification:
 * 1.0.0 (APK) → 1.0.1 (OTA) → 1.1.0 (OTA) → 1.2.0 (APK) → 1.2.1 (OTA).
 * A user on 1.0.0 must be told to install the 1.2.0 APK, not handed an OTA
 * bundle built for a runtime they do not have; a user already on 1.2.0 gets
 * the 1.2.1 OTA.
 */
class UpdateDecisionEngineTest extends TestCase
{
    /** @return array<int, array<string, mixed>> */
    private function chain(): array
    {
        return [
            $this->row('1.0.0', 1, 'full_apk', ['minimum_supported_version' => '1.0.0']),
            $this->row('1.0.1', 1, 'ota', ['eas_update_id' => 'update-1-0-1']),
            $this->row('1.1.0', 1, 'ota', ['eas_update_id' => 'update-1-1-0']),
            $this->row('1.2.0', 12, 'full_apk'),
            $this->row('1.2.1', 12, 'ota', ['eas_update_id' => 'update-1-2-1']),
        ];
    }

    /** @param  array<string, mixed>  $overrides */
    private function row(string $version, int $build, string $type, array $overrides = []): array
    {
        return array_merge([
            'id' => $version,
            'version' => $version,
            'build_number' => $build,
            'release_type' => $type,
            'mandatory' => false,
            'minimum_supported_version' => null,
            'release_notes' => null,
            'channel' => 'production',
            'runtime_fingerprint' => 'fingerprint-'.$build,
            'eas_update_id' => $type === 'ota' ? 'update-'.$version : null,
            'apk_sha256' => $type === 'full_apk' ? str_repeat('a', 64) : null,
            'apk_file_size' => $type === 'full_apk' ? 1000 : null,
            'git_commit_sha' => null,
            'published_at' => '2026-12-01T00:00:00+00:00',
        ], $overrides);
    }

    private function engine(): UpdateDecisionEngine
    {
        return new UpdateDecisionEngine;
    }

    public function test_an_empty_registry_is_not_an_update(): void
    {
        $result = $this->engine()->decide([], '1.0.0', 1, 'fingerprint-1');

        $this->assertSame(UpdateDecisionEngine::NO_UPDATE, $result['decision']);
        $this->assertFalse($result['has_update']);
        $this->assertNull($result['release']);
    }

    public function test_the_installed_version_is_not_offered_an_update(): void
    {
        $result = $this->engine()->decide($this->chain(), '1.2.1', 12, 'fingerprint-12');

        $this->assertSame(UpdateDecisionEngine::NO_UPDATE, $result['decision']);
        $this->assertFalse($result['has_update']);
    }

    public function test_one_older_ota_is_an_ota_update(): void
    {
        $releases = [
            $this->row('1.0.0', 1, 'full_apk'),
            $this->row('1.0.1', 1, 'ota'),
        ];

        $result = $this->engine()->decide($releases, '1.0.0', 1, 'fingerprint-1');

        $this->assertSame(UpdateDecisionEngine::OTA_UPDATE, $result['decision']);
        $this->assertTrue($result['has_update']);
        $this->assertSame('1.0.1', $result['release']['version']);
        $this->assertSame('update-1.0.1', $result['release']['eas_update_id']);
    }

    public function test_a_user_behind_an_intermediate_native_change_must_install_the_apk(): void
    {
        $result = $this->engine()->decide($this->chain(), '1.0.0', 1, 'fingerprint-1');

        $this->assertSame(UpdateDecisionEngine::FULL_INSTALLATION, $result['decision']);
        $this->assertSame('1.2.0', $result['release']['version']);
        $this->assertSame('full_apk', $result['release']['release_type']);
        $this->assertTrue($result['requires_intermediate_install']);
        // After installing 1.2.0 the app checks again and gets the 1.2.1 OTA.
        $this->assertSame('1.2.1', $result['follow_up_ota']['version']);
        $this->assertSame('1.2.1', $result['target_release']['version']);
    }

    public function test_a_user_on_the_previous_ota_also_needs_the_apk(): void
    {
        $result = $this->engine()->decide($this->chain(), '1.1.0', 1, 'fingerprint-1');

        $this->assertSame(UpdateDecisionEngine::FULL_INSTALLATION, $result['decision']);
        $this->assertSame('1.2.0', $result['release']['version']);
    }

    public function test_a_user_on_the_native_build_receives_the_next_ota(): void
    {
        $result = $this->engine()->decide($this->chain(), '1.2.0', 12, 'fingerprint-12');

        $this->assertSame(UpdateDecisionEngine::OTA_UPDATE, $result['decision']);
        $this->assertSame('1.2.1', $result['release']['version']);
        $this->assertFalse($result['requires_intermediate_install']);
    }

    public function test_an_incompatible_runtime_is_never_handed_an_ota(): void
    {
        // A release chain with no APK in the window, but the newest OTA was
        // built for a runtime this installation does not have.
        $releases = [
            $this->row('1.0.0', 1, 'full_apk', ['runtime_fingerprint' => 'fingerprint-1']),
            $this->row('1.0.1', 1, 'ota', ['runtime_fingerprint' => 'fingerprint-99']),
        ];

        $result = $this->engine()->decide($releases, '1.0.0', 1, 'fingerprint-1');

        $this->assertSame(UpdateDecisionEngine::INCOMPATIBLE, $result['decision']);
        $this->assertFalse($result['has_update']);
        $this->assertNull($result['release']);
    }

    public function test_an_installation_older_than_every_registered_release_is_unsupported(): void
    {
        $result = $this->engine()->decide($this->chain(), '0.9.0', 0, 'fingerprint-0');

        $this->assertSame(UpdateDecisionEngine::INCOMPATIBLE, $result['decision']);
    }

    public function test_a_mandatory_release_in_the_window_makes_the_whole_update_mandatory(): void
    {
        $releases = [
            $this->row('1.0.0', 1, 'full_apk'),
            $this->row('1.0.1', 1, 'ota', ['mandatory' => true]),
            $this->row('1.0.2', 1, 'ota'),
        ];

        $result = $this->engine()->decide($releases, '1.0.0', 1, 'fingerprint-1');

        $this->assertSame(UpdateDecisionEngine::OTA_UPDATE, $result['decision']);
        $this->assertSame('1.0.2', $result['release']['version']);
        $this->assertTrue($result['mandatory'], 'a mandatory step earlier in the chain cannot be skipped');
    }

    public function test_a_minimum_supported_version_forces_mandatory(): void
    {
        $releases = [
            $this->row('1.0.0', 1, 'full_apk'),
            $this->row('1.1.0', 1, 'ota', ['minimum_supported_version' => '1.1.0']),
        ];

        $result = $this->engine()->decide($releases, '1.0.0', 1, 'fingerprint-1');

        $this->assertTrue($result['mandatory']);
    }

    public function test_semantic_versions_order_numerically_not_lexically(): void
    {
        $this->assertSame(1, SemanticVersion::compare('1.10.0', '1.9.0'));
        $this->assertSame(-1, SemanticVersion::compare('1.9.0', '1.10.0'));
        $this->assertSame(0, SemanticVersion::compare('2.0.0', '2.0.0'));
        $this->assertSame(1, SemanticVersion::compare('2.0.0', '2.0.0-beta.1'));
        $this->assertTrue(SemanticVersion::isValid('1.0.0'));
        $this->assertFalse(SemanticVersion::isValid('v1.0'));
        $this->assertFalse(SemanticVersion::isValid('latest'));
    }

    public function test_releases_are_ordered_by_build_number_then_version(): void
    {
        $ordered = $this->engine()->ordered([
            $this->row('1.1.0', 1, 'ota'),
            $this->row('1.2.0', 12, 'full_apk'),
            $this->row('1.0.0', 1, 'full_apk'),
        ]);

        $this->assertSame(['1.0.0', '1.1.0', '1.2.0'], array_column($ordered, 'version'));
    }
}
