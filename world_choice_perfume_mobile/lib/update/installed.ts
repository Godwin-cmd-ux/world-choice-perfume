/**
 * Which official release is installed right now.
 *
 * Android's versionName only changes when a new APK is installed — an OTA
 * update swaps the JavaScript bundle and leaves both versionName and
 * versionCode untouched. So "what release am I on?" cannot be answered from
 * the native version alone.
 *
 * Two separate facts are kept:
 *
 *   native version + versionCode  — read from the installed APK (authoritative
 *                                   after a reinstall);
 *   last applied OTA release      — written to storage only after an OTA has
 *                                   been fetched and the app has restarted into
 *                                   it, so a failed download never claims the
 *                                   new version.
 *
 * A new APK resets the baseline: when the installed build number is higher
 * than the recorded OTA build, the native values win and the stale OTA record
 * is dropped.
 */
import AsyncStorage from '@react-native-async-storage/async-storage';
import Constants from 'expo-constants';
import * as Updates from 'expo-updates';
import { compareVersions } from './version';

const APPLIED_KEY = 'world-choice-perfume/app-update/applied-release';
const PENDING_KEY = 'world-choice-perfume/app-update/pending-ota';

export interface InstalledRelease {
  /** The official release version the user is effectively running. */
  version: string;
  /** Android versionCode of the installed APK (null when unknown). */
  build_number: number | null;
  /** Expo runtime version/fingerprint the installed binary was built with. */
  runtime_fingerprint: string | null;
  /** Whether the effective version came from the APK or from an applied OTA. */
  source: 'apk' | 'ota';
}

export interface RecordedRelease {
  version: string;
  build_number: number | null;
  update_id?: string | null;
  recorded_at: string;
}

/** The version baked into the installed APK (expo-constants, no extra module). */
export function nativeAppVersion(): string | null {
  const native = Constants.nativeAppVersion;
  if (typeof native === 'string' && native.trim() !== '') return native.trim();
  const configured = Constants.expoConfig?.version;
  return typeof configured === 'string' && configured.trim() !== '' ? configured.trim() : null;
}

/** Android versionCode of the installed APK. */
export function nativeBuildNumber(): number | null {
  const native = Constants.nativeBuildVersion;
  const parsed = typeof native === 'string' ? Number.parseInt(native, 10) : NaN;
  return Number.isFinite(parsed) && parsed > 0 ? parsed : null;
}

/**
 * The Expo runtime version the installed binary carries. Under the fingerprint
 * runtime policy this is the native fingerprint hash; under appVersion it is
 * the marketing version. Either way it is what an OTA bundle must match.
 */
export function runtimeFingerprint(): string | null {
  try {
    const runtime = Updates.runtimeVersion;
    return typeof runtime === 'string' && runtime.trim() !== '' ? runtime.trim() : null;
  } catch {
    return null;
  }
}

async function readRecord(key: string): Promise<RecordedRelease | null> {
  try {
    const raw = await AsyncStorage.getItem(key);
    if (!raw) return null;
    const parsed = JSON.parse(raw) as RecordedRelease;
    if (!parsed || typeof parsed.version !== 'string') return null;
    return parsed;
  } catch {
    return null;
  }
}

async function writeRecord(key: string, value: RecordedRelease | null): Promise<void> {
  try {
    if (value === null) await AsyncStorage.removeItem(key);
    else await AsyncStorage.setItem(key, JSON.stringify(value));
  } catch {
    // Storage is a convenience, never authority: a failed write only means the
    // app may ask the server about the same release again.
  }
}

/**
 * Record an OTA that is about to be applied. It is only promoted to "applied"
 * on the next launch, once the running bundle is confirmed to be that update.
 */
export async function markOtaPending(release: { version: string; build_number: number | null; updateId: string | null }): Promise<void> {
  await writeRecord(PENDING_KEY, {
    version: release.version,
    build_number: release.build_number,
    update_id: release.updateId,
    recorded_at: new Date().toISOString(),
  });
}

/**
 * Promote a pending OTA to the installed baseline when the running update is
 * the one that was recorded. Returns true when a record was promoted.
 */
export async function confirmPendingOta(): Promise<boolean> {
  const pending = await readRecord(PENDING_KEY);
  if (!pending) return false;

  let runningUpdateId: string | null = null;
  try {
    runningUpdateId = Updates.updateId ?? null;
  } catch {
    runningUpdateId = null;
  }

  const matches = pending.update_id === null || pending.update_id === '' || pending.update_id === runningUpdateId;

  if (!matches) {
    // The reload never happened, or it landed on a different bundle: forget it
    // so the same release is offered again instead of being assumed applied.
    await writeRecord(PENDING_KEY, null);
    return false;
  }

  await writeRecord(APPLIED_KEY, { ...pending, update_id: runningUpdateId });
  await writeRecord(PENDING_KEY, null);
  return true;
}

export async function readAppliedRelease(): Promise<RecordedRelease | null> {
  return readRecord(APPLIED_KEY);
}

export async function clearAppliedRelease(): Promise<void> {
  await writeRecord(APPLIED_KEY, null);
  await writeRecord(PENDING_KEY, null);
}

/** Resolve the release the user is effectively running. */
export async function resolveInstalledRelease(): Promise<InstalledRelease> {
  await confirmPendingOta();

  const nativeVersion = nativeAppVersion();
  const build = nativeBuildNumber();
  const applied = await readAppliedRelease();
  const fingerprint = runtimeFingerprint();

  if (!applied) {
    return {
      version: nativeVersion ?? '0.0.0',
      build_number: build,
      runtime_fingerprint: fingerprint,
      source: 'apk',
    };
  }

  const nativeBuild = build ?? 0;
  const appliedBuild = applied.build_number ?? 0;

  // A newer APK has been installed since the OTA was recorded — the APK is the
  // baseline again and the old OTA record is stale.
  if (nativeBuild > appliedBuild) {
    await writeRecord(APPLIED_KEY, null);

    return {
      version: nativeVersion ?? applied.version,
      build_number: build,
      runtime_fingerprint: fingerprint,
      source: 'apk',
    };
  }

  // Same native build, but an OTA moved the app past the APK's version.
  if (nativeVersion === null || compareVersions(applied.version, nativeVersion) > 0) {
    return {
      version: applied.version,
      build_number: build ?? applied.build_number,
      runtime_fingerprint: fingerprint,
      source: 'ota',
    };
  }

  return {
    version: nativeVersion,
    build_number: build,
    runtime_fingerprint: fingerprint,
    source: 'apk',
  };
}
