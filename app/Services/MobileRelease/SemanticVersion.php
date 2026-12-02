<?php

namespace App\Services\MobileRelease;

/**
 * Semantic versions (MAJOR.MINOR.PATCH, optional -prerelease and +build).
 *
 * Release order is decided by these numbers, never by commit counts, so the
 * comparison has to be exact: 1.10.0 is newer than 1.9.0, and 2.0.0-beta.1 is
 * older than 2.0.0.
 */
final class SemanticVersion
{
    /**
     * @return array{major: int, minor: int, patch: int, prerelease: string}|null
     */
    public static function parse(?string $value): ?array
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        // Build metadata is not part of precedence.
        $value = preg_replace('/\+.*$/', '', $value) ?? $value;

        if (! preg_match('/^(\d{1,6})\.(\d{1,6})\.(\d{1,6})(?:-([0-9A-Za-z.-]{1,40}))?$/', $value, $matches)) {
            return null;
        }

        return [
            'major' => (int) $matches[1],
            'minor' => (int) $matches[2],
            'patch' => (int) $matches[3],
            'prerelease' => $matches[4] ?? '',
        ];
    }

    public static function isValid(?string $value): bool
    {
        return self::parse($value) !== null;
    }

    /**
     * -1 when $a < $b, 0 when equal, 1 when $a > $b.
     *
     * An invalid version always sorts below a valid one.
     */
    public static function compare(?string $a, ?string $b): int
    {
        $left = self::parse($a);
        $right = self::parse($b);

        if ($left === null && $right === null) {
            return 0;
        }

        if ($left === null) {
            return -1;
        }

        if ($right === null) {
            return 1;
        }

        foreach (['major', 'minor', 'patch'] as $part) {
            if ($left[$part] !== $right[$part]) {
                return $left[$part] <=> $right[$part];
            }
        }

        // A release without a prerelease suffix outranks any prerelease of
        // the same triple.
        if ($left['prerelease'] === $right['prerelease']) {
            return 0;
        }

        if ($left['prerelease'] === '') {
            return 1;
        }

        if ($right['prerelease'] === '') {
            return -1;
        }

        return strnatcasecmp($left['prerelease'], $right['prerelease']) <=> 0;
    }

    public static function isGreater(?string $a, ?string $b): bool
    {
        return self::compare($a, $b) > 0;
    }
}
