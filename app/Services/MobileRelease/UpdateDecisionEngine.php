<?php

namespace App\Services\MobileRelease;

/**
 * The version-based update decision engine.
 *
 * It answers one question for an installed app: of the releases published
 * between what is installed and the newest one, what does the user have to do?
 *
 * The rule that makes this more than "is there something newer" is the
 * intermediate native change: an app on 1.0.0 cannot simply receive the
 * 1.2.1 OTA if 1.2.0 shipped a new native runtime, because the OTA bundle was
 * built against that runtime. Every published release in the window is
 * examined, and the newest full APK in it becomes the installation target.
 * After installing it the client checks again and picks up the later OTA, so
 * the user never has to install every intermediate OTA one by one.
 *
 * The engine is deliberately pure: it takes rows and installed values and
 * returns a decision. No HTTP, no database, no clock — which is what makes the
 * multiple-release scenarios testable.
 */
final class UpdateDecisionEngine
{
    public const NO_UPDATE = 'no_update';

    public const OTA_UPDATE = 'ota_update';

    public const FULL_INSTALLATION = 'full_installation';

    public const INCOMPATIBLE = 'incompatible_or_unsupported';

    /**
     * @param  array<int, array<string, mixed>>  $releases  published rows (any order)
     * @param  string  $installedVersion  the last applied official release version
     * @param  int|null  $installedBuild  the installed Android versionCode
     * @param  string|null  $installedFingerprint  the installed Expo runtime fingerprint
     * @return array{
     *     decision: string,
     *     has_update: bool,
     *     mandatory: bool,
     *     release: array<string, mixed>|null,
     *     target_release: array<string, mixed>|null,
     *     follow_up_ota: array<string, mixed>|null,
     *     installed: array<string, mixed>,
     *     requires_intermediate_install: bool,
     *     message: string
     * }
     */
    public function decide(
        array $releases,
        string $installedVersion,
        ?int $installedBuild,
        ?string $installedFingerprint,
    ): array {
        $ordered = $this->ordered($releases);

        $installed = [
            'version' => $installedVersion,
            'build_number' => $installedBuild,
            'runtime_fingerprint' => $installedFingerprint,
        ];

        if ($ordered === []) {
            return $this->result(
                self::NO_UPDATE,
                $installed,
                null,
                false,
                'No application release has been published yet.'
            );
        }

        $baselineIndex = $this->baselineIndex($ordered, $installedVersion, $installedBuild);

        if ($baselineIndex === null) {
            return $this->result(
                self::INCOMPATIBLE,
                $installed,
                null,
                false,
                'This installed version is older than anything in the release registry. Install the latest application to continue.'
            );
        }

        $baseline = $ordered[$baselineIndex];
        $target = $ordered[count($ordered) - 1];
        $window = array_slice($ordered, $baselineIndex + 1);

        if ($window === []) {
            return $this->result(
                self::NO_UPDATE,
                $installed,
                null,
                false,
                'This is the latest published version.'
            );
        }

        // The newest full APK in the window: any new native runtime between the
        // installed build and the target forces a reinstall, and the APK that
        // carries that runtime (or the newest one after it) is what to install.
        $installTarget = null;
        foreach ($window as $release) {
            if ($this->isFullApk($release) && $this->buildNumber($release) > $this->buildNumber($baseline)) {
                $installTarget = $release;
            }
        }

        $targetFingerprintCompatible = $this->fingerprintsMatch(
            $installedFingerprint,
            $target['runtime_fingerprint'] ?? null
        );

        if ($installTarget === null && ! $targetFingerprintCompatible) {
            // An OTA bundle built for another native runtime can never be
            // applied, and there is no APK in the window to fall back to.
            return $this->result(
                self::INCOMPATIBLE,
                $installed,
                null,
                true,
                'The latest release needs a newer native application than this one. Install the latest application to continue.'
            );
        }

        $mandatory = $this->isMandatory($window, $installedVersion);

        if ($installTarget !== null) {
            $followUp = null;

            if ($installTarget !== $target
                && $this->isOta($target)
                && $this->fingerprintsMatch($installTarget['runtime_fingerprint'] ?? null, $target['runtime_fingerprint'] ?? null)) {
                // After installing the intermediate APK the app checks again
                // and receives this OTA — it is reported so the modal can say
                // so, but it is never offered as a download in this step.
                $followUp = $target;
            }

            $result = $this->result(
                self::FULL_INSTALLATION,
                $installed,
                $installTarget,
                $mandatory,
                'A new native application is required to reach the latest version.'
            );
            $result['follow_up_ota'] = $followUp;
            $result['target_release'] = $target;
            $result['requires_intermediate_install'] = $installTarget !== $target;

            return $result;
        }

        return $this->result(
            self::OTA_UPDATE,
            $installed,
            $target,
            $mandatory,
            'A compatible update is available.'
        );
    }

    /**
     * Sort oldest → newest by Android versionCode, then by semantic version
     * for releases that share a build number (an OTA keeps the APK's code).
     *
     * @param  array<int, array<string, mixed>>  $releases
     * @return array<int, array<string, mixed>>
     */
    public function ordered(array $releases): array
    {
        $ordered = array_values(array_filter($releases, static fn ($release) => is_array($release)));

        usort($ordered, function (array $a, array $b): int {
            $byBuild = $this->buildNumber($a) <=> $this->buildNumber($b);

            if ($byBuild !== 0) {
                return $byBuild;
            }

            return SemanticVersion::compare($a['version'] ?? null, $b['version'] ?? null);
        });

        return $ordered;
    }

    /**
     * The newest published release the installed app already has — matched on
     * both the version and the native build, because an applied OTA changes
     * the version but never the Android versionCode.
     *
     * @param  array<int, array<string, mixed>>  $ordered
     */
    private function baselineIndex(array $ordered, string $installedVersion, ?int $installedBuild): ?int
    {
        $index = null;

        foreach ($ordered as $position => $release) {
            $buildFits = $installedBuild === null || $this->buildNumber($release) <= $installedBuild;
            $versionFits = SemanticVersion::compare($release['version'] ?? null, $installedVersion) <= 0;

            if ($buildFits && $versionFits) {
                $index = $position;
            }
        }

        return $index;
    }

    /**
     * Any mandatory release in the window (or a minimum supported version the
     * app is below) makes the update mandatory — a mandatory step in the
     * middle of a chain of optional releases must not be skippable.
     *
     * @param  array<int, array<string, mixed>>  $window
     */
    private function isMandatory(array $window, string $installedVersion): bool
    {
        $minimumRequired = null;

        foreach ($window as $release) {
            if (! empty($release['mandatory'])) {
                return true;
            }

            $minimum = $release['minimum_supported_version'] ?? null;

            if (is_string($minimum) && SemanticVersion::isValid($minimum)
                && ($minimumRequired === null || SemanticVersion::isGreater($minimum, $minimumRequired))) {
                $minimumRequired = $minimum;
            }
        }

        return $minimumRequired !== null
            && SemanticVersion::compare($installedVersion, $minimumRequired) < 0;
    }

    /**
     * An unknown fingerprint on either side is not treated as a mismatch: older
     * clients and staging rows do not always carry one, and the Expo runtime
     * enforces the real check when the update is fetched.
     */
    private function fingerprintsMatch(?string $installed, ?string $release): bool
    {
        $installed = is_string($installed) ? trim($installed) : '';
        $release = is_string($release) ? trim($release) : '';

        if ($installed === '' || $release === '') {
            return true;
        }

        return strcasecmp($installed, $release) === 0;
    }

    private function isOta(array $release): bool
    {
        return ($release['release_type'] ?? null) === 'ota';
    }

    private function isFullApk(array $release): bool
    {
        return ($release['release_type'] ?? null) === 'full_apk';
    }

    private function buildNumber(array $release): int
    {
        return (int) ($release['build_number'] ?? 0);
    }

    /**
     * @param  array<string, mixed>  $installed
     * @param  array<string, mixed>|null  $release
     * @return array<string, mixed>
     */
    private function result(
        string $decision,
        array $installed,
        ?array $release,
        bool $mandatory,
        string $message,
    ): array {
        return [
            'decision' => $decision,
            'has_update' => in_array($decision, [self::OTA_UPDATE, self::FULL_INSTALLATION], true),
            'mandatory' => $mandatory && in_array($decision, [self::OTA_UPDATE, self::FULL_INSTALLATION], true),
            'release' => $release,
            'target_release' => $release,
            'follow_up_ota' => null,
            'installed' => $installed,
            'requires_intermediate_install' => false,
            'message' => $message,
        ];
    }
}
