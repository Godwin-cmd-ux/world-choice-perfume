/**
 * The update check against the Laravel release API.
 *
 * The server is the only place that knows the published release registry, so
 * this client sends what it has installed and trusts the answer — but it still
 * validates the payload before acting on it. A malformed or contradictory
 * manifest results in "no update" rather than a modal that cannot be honoured.
 */
import { API_BASE, REQUEST_TIMEOUT_MS } from '../config';
import { isValidVersion } from './version';

export type UpdateDecision = 'no_update' | 'ota_update' | 'full_installation' | 'incompatible_or_unsupported';

export interface ReleaseManifest {
  decision: UpdateDecision;
  has_update: boolean;
  mandatory: boolean;
  version: string | null;
  build_number: number | null;
  release_type: 'ota' | 'full_apk' | null;
  release_notes: string | null;
  minimum_supported_version: string | null;
  runtime_fingerprint: string | null;
  eas_update_id: string | null;
  apk_url: string | null;
  apk_sha256: string | null;
  apk_file_size: number | null;
  target_version: string | null;
  follow_up_ota_version: string | null;
  requires_intermediate_install: boolean;
  message: string | null;
}

export interface ReleaseCheckInput {
  version: string;
  build_number: number | null;
  runtime_fingerprint: string | null;
  channel?: 'production' | 'staging';
}

function asRecord(value: unknown): Record<string, unknown> | null {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
    ? (value as Record<string, unknown>)
    : null;
}

function text(value: unknown): string | null {
  return typeof value === 'string' && value.trim() !== '' ? value.trim() : null;
}

function number(value: unknown): number | null {
  const parsed = typeof value === 'number' ? value : Number.parseInt(String(value ?? ''), 10);
  return Number.isFinite(parsed) ? parsed : null;
}

function decision(value: unknown): UpdateDecision {
  switch (value) {
    case 'ota_update':
    case 'full_installation':
    case 'incompatible_or_unsupported':
    case 'no_update':
      return value;
    default:
      return 'no_update';
  }
}

/**
 * GET /api/mobile-releases/latest
 *
 * Throws on network failure/timeout; the controller treats that as "could not
 * check right now" and keeps any previously known mandatory policy.
 */
export async function fetchReleaseManifest(input: ReleaseCheckInput): Promise<ReleaseManifest> {
  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), REQUEST_TIMEOUT_MS);

  const query = new URLSearchParams({ version: input.version });

  if (input.build_number !== null && input.build_number > 0) {
    query.set('build_number', String(input.build_number));
  }

  if (input.runtime_fingerprint) {
    query.set('runtime_fingerprint', input.runtime_fingerprint);
  }

  if (input.channel) {
    query.set('channel', input.channel);
  }

  let response: Response;

  try {
    response = await fetch(`${API_BASE}/mobile-releases/latest?${query.toString()}`, {
      method: 'GET',
      headers: { Accept: 'application/json' },
      signal: controller.signal,
    });
  } finally {
    clearTimeout(timer);
  }

  if (!response.ok) {
    throw new Error(`Release check failed with status ${response.status}`);
  }

  const data = asRecord(await response.json().catch(() => null));

  if (!data) {
    throw new Error('Release check returned an unreadable body.');
  }

  const releaseType = data.release_type === 'ota' || data.release_type === 'full_apk' ? data.release_type : null;

  return {
    decision: decision(data.decision),
    has_update: data.has_update === true,
    mandatory: data.mandatory === true,
    version: text(data.version),
    build_number: number(data.build_number),
    release_type: releaseType,
    release_notes: text(data.release_notes),
    minimum_supported_version: text(data.minimum_supported_version),
    runtime_fingerprint: text(data.runtime_fingerprint),
    eas_update_id: text(data.eas_update_id),
    apk_url: text(data.apk_url),
    apk_sha256: text(data.apk_sha256),
    apk_file_size: number(data.apk_file_size),
    target_version: text(data.target_version),
    follow_up_ota_version: text(data.follow_up_ota_version),
    requires_intermediate_install: data.requires_intermediate_install === true,
    message: text(data.message),
  };
}

export interface ReleaseInfo {
  version: string;
  build_number: number | null;
  release_type: 'ota' | 'full_apk';
  release_notes: string | null;
  mandatory: boolean;
  runtime_fingerprint: string | null;
  eas_update_id: string | null;
  apk_url: string | null;
  apk_sha256: string | null;
  apk_file_size: number | null;
  follow_up_ota_version: string | null;
}

/**
 * Turn a manifest into something the UI can act on, or null when the manifest
 * is not internally consistent (e.g. an OTA without an EAS reference, or an
 * install prompt without a download URL and checksum).
 */
export function toReleaseInfo(manifest: ReleaseManifest): ReleaseInfo | null {
  if (!manifest.has_update || !manifest.version || !isValidVersion(manifest.version)) return null;

  if (manifest.decision === 'ota_update') {
    if (manifest.release_type !== 'ota' || !manifest.eas_update_id) return null;

    return {
      version: manifest.version,
      build_number: manifest.build_number,
      release_type: 'ota',
      release_notes: manifest.release_notes,
      mandatory: manifest.mandatory,
      runtime_fingerprint: manifest.runtime_fingerprint,
      eas_update_id: manifest.eas_update_id,
      apk_url: null,
      apk_sha256: null,
      apk_file_size: null,
      follow_up_ota_version: null,
    };
  }

  if (manifest.decision === 'full_installation') {
    if (manifest.release_type !== 'full_apk' || !manifest.apk_url || !manifest.apk_sha256) return null;

    return {
      version: manifest.version,
      build_number: manifest.build_number,
      release_type: 'full_apk',
      release_notes: manifest.release_notes,
      mandatory: manifest.mandatory,
      runtime_fingerprint: manifest.runtime_fingerprint,
      eas_update_id: null,
      apk_url: manifest.apk_url,
      apk_sha256: manifest.apk_sha256,
      apk_file_size: manifest.apk_file_size,
      follow_up_ota_version: manifest.follow_up_ota_version,
    };
  }

  return null;
}
