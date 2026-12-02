/**
 * Version arithmetic for the update system.
 *
 * Update availability is decided by official application versions and Android
 * build numbers — never by how many commits happened since a build. A
 * lexicographic compare would put 1.9.0 above 1.10.0, so the parts are compared
 * numerically.
 */

export type ParsedVersion = { major: number; minor: number; patch: number; prerelease: string };

/** Parse "1.2.3" / "1.2.3-beta.1" / "1.2.3+build"; null when unparseable. */
export function parseVersion(value: string | null | undefined): ParsedVersion | null {
  if (typeof value !== 'string') return null;

  const withoutBuild = value.trim().split('+')[0];
  const match = /^(\d{1,6})\.(\d{1,6})\.(\d{1,6})(?:-([0-9A-Za-z.-]{1,40}))?$/.exec(withoutBuild);

  if (!match) return null;

  return {
    major: Number(match[1]),
    minor: Number(match[2]),
    patch: Number(match[3]),
    prerelease: match[4] ?? '',
  };
}

export function isValidVersion(value: string | null | undefined): boolean {
  return parseVersion(value) !== null;
}

/** -1 when a < b, 0 when equal, 1 when a > b. Invalid versions sort lowest. */
export function compareVersions(a: string | null | undefined, b: string | null | undefined): number {
  const left = parseVersion(a);
  const right = parseVersion(b);

  if (!left && !right) return 0;
  if (!left) return -1;
  if (!right) return 1;

  if (left.major !== right.major) return left.major > right.major ? 1 : -1;
  if (left.minor !== right.minor) return left.minor > right.minor ? 1 : -1;
  if (left.patch !== right.patch) return left.patch > right.patch ? 1 : -1;

  if (left.prerelease === right.prerelease) return 0;
  if (left.prerelease === '') return 1;
  if (right.prerelease === '') return -1;

  return left.prerelease.localeCompare(right.prerelease);
}

/** The newer of two version strings. */
export function maxVersion(a: string, b: string): string {
  return compareVersions(a, b) >= 0 ? a : b;
}
