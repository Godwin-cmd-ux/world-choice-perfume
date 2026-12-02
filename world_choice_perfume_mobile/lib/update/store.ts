/**
 * The update controller — one shared state machine for the whole app.
 *
 * Everything that can happen to an update lives here, so the four screens that
 * are allowed to show the modal only render state; they never talk to the
 * network, expo-updates or the installer themselves.
 *
 * Rules enforced here:
 *   - one check at a time, and not more than one per few minutes;
 *   - a failed (offline) check never blocks the app and never clears a
 *     mandatory update that is already known;
 *   - an optional update dismissed in this session does not come back by
 *     navigating between screens (the dismissal lives in memory, so a new
 *     launch asks again);
 *   - a mandatory update cannot be dismissed at all;
 *   - the OTA record is written only after the bundle has been fetched, and
 *     only becomes the installed baseline after the app has restarted into it;
 *   - the downloaded APK must match the published SHA-256 before Android's
 *     installer is opened.
 */
import { useSyncExternalStore } from 'react';
import Constants from 'expo-constants';
import * as Crypto from 'expo-crypto';
import { File as ExpoFile } from 'expo-file-system';
import * as FileSystem from 'expo-file-system/legacy';
import * as IntentLauncher from 'expo-intent-launcher';
import * as Updates from 'expo-updates';
import { fetchReleaseManifest, toReleaseInfo, type ReleaseInfo, type UpdateDecision } from './remote';
import { markOtaPending, resolveInstalledRelease, runtimeFingerprint, type InstalledRelease } from './installed';

/** How often a silent check may run while the app stays open. */
const CHECK_INTERVAL_MS = 5 * 60 * 1000;
/** Even a forced check (returning from the installer) waits this long. */
const FORCED_CHECK_INTERVAL_MS = 30 * 1000;

const DOWNLOAD_FILE_PREFIX = 'wcp-update-';

export type UpdateStatus =
  | 'idle'
  | 'checking'
  | 'available'
  | 'applying'
  | 'downloading'
  | 'installing'
  | 'error';

export interface UpdateState {
  status: UpdateStatus;
  decision: UpdateDecision | null;
  release: ReleaseInfo | null;
  mandatory: boolean;
  /** True when the user chose Later on an optional update this session. */
  dismissed: boolean;
  /** 0..1 while downloading, null when the size is unknown. */
  progress: number | null;
  message: string | null;
  checkedAt: number | null;
  installed: InstalledRelease | null;
}

const initialState: UpdateState = {
  status: 'idle',
  decision: null,
  release: null,
  mandatory: false,
  dismissed: false,
  progress: null,
  message: null,
  checkedAt: null,
  installed: null,
};

let state: UpdateState = initialState;
let inFlight: Promise<void> | null = null;

const listeners = new Set<() => void>();

function emit(patch: Partial<UpdateState>): void {
  state = { ...state, ...patch };
  for (const listener of listeners) listener();
}

export function getUpdateState(): UpdateState {
  return state;
}

export function subscribeUpdateState(listener: () => void): () => void {
  listeners.add(listener);
  return () => {
    listeners.delete(listener);
  };
}

export function useUpdateState(): UpdateState {
  return useSyncExternalStore(subscribeUpdateState, getUpdateState, getUpdateState);
}

function isBusy(status: UpdateStatus): boolean {
  return status === 'applying' || status === 'downloading' || status === 'installing';
}

/**
 * Run the silent check. Concurrent callers share one request, and a check that
 * ran within CHECK_INTERVAL_MS is reused unless `force` is set.
 */
export function ensureUpdateCheck(force = false): Promise<void> {
  if (inFlight) return inFlight;
  if (isBusy(state.status)) return Promise.resolve();

  const now = Date.now();
  const lastCheck = state.checkedAt ?? 0;

  if (lastCheck > 0) {
    const elapsed = now - lastCheck;
    if (force ? elapsed < FORCED_CHECK_INTERVAL_MS : elapsed < CHECK_INTERVAL_MS) {
      return Promise.resolve();
    }
  }

  inFlight = runCheck().finally(() => {
    inFlight = null;
  });

  return inFlight;
}

async function runCheck(): Promise<void> {
  emit({ status: 'checking', message: null });

  try {
    const installed = await resolveInstalledRelease();

    const manifest = await fetchReleaseManifest({
      version: installed.version,
      build_number: installed.build_number,
      runtime_fingerprint: installed.runtime_fingerprint,
      // Only the production channel is offered to ordinary users.
      channel: 'production',
    });

    const release = toReleaseInfo(manifest);

    if (!release) {
      emit({
        status: 'idle',
        decision: manifest.decision,
        release: null,
        mandatory: false,
        dismissed: false,
        progress: null,
        message: null,
        checkedAt: Date.now(),
        installed,
      });
      return;
    }

    const mandatory = manifest.mandatory === true || release.mandatory;

    emit({
      status: 'available',
      decision: manifest.decision,
      release,
      mandatory,
      // A mandatory release clears any earlier dismissal.
      dismissed: mandatory ? false : state.dismissed,
      progress: null,
      message: null,
      checkedAt: Date.now(),
      installed,
    });
  } catch {
    // Offline, timeout or a server problem: stay silent and keep whatever the
    // user already knew (including a mandatory release) instead of pretending
    // there is nothing to do.
    emit({
      status: state.release ? 'available' : 'idle',
      message: null,
      checkedAt: Date.now(),
    });
  }
}

/** The user pressed Later on an optional update. */
export function dismissOptionalUpdate(): void {
  if (state.mandatory) return;
  if (!state.release) return;

  emit({ dismissed: true, message: null });
}

/** "Update Now" for an EAS OTA update. */
export async function applyOtaUpdate(): Promise<void> {
  const release = state.release;

  if (!release || release.release_type !== 'ota') return;
  if (isBusy(state.status)) return;

  emit({ status: 'applying', progress: null, message: 'Preparing the update…' });

  try {
    if (!Updates.isEnabled) {
      throw new Error('updates_disabled');
    }

    const installedRuntime = runtimeFingerprint();

    if (release.runtime_fingerprint && installedRuntime && release.runtime_fingerprint !== installedRuntime) {
      throw new Error('runtime_mismatch');
    }

    const check = await Updates.checkForUpdateAsync();

    if (!check.isAvailable) {
      throw new Error('no_update_for_runtime');
    }

    const fetched = await Updates.fetchUpdateAsync();

    emit({ progress: 1, message: 'Applying the update…' });

    // Recorded before the reload; promoted to the installed baseline only when
    // the app comes back up on that bundle (lib/update/installed.ts).
    await markOtaPending({
      version: release.version,
      build_number: release.build_number,
      updateId: fetched.manifest?.id ?? null,
    });

    await Updates.reloadAsync();
  } catch (error) {
    emit({ status: 'error', progress: null, message: otaFailureMessage(error) });
  }
}

/** "Download Now" for a new APK: download, verify, hand to Android. */
export async function downloadAndInstallApk(): Promise<void> {
  const release = state.release;

  if (!release || release.release_type !== 'full_apk' || !release.apk_url || !release.apk_sha256) return;
  if (isBusy(state.status)) return;

  const directory = FileSystem.documentDirectory;

  if (!directory) {
    emit({ status: 'error', message: 'This device has no storage available for the download.' });
    return;
  }

  const target = `${directory}${DOWNLOAD_FILE_PREFIX}${release.version}.apk`;

  emit({ status: 'downloading', progress: 0, message: 'Downloading the new application…' });

  try {
    // A previous interrupted attempt must not be resumed into the new file.
    await FileSystem.deleteAsync(target, { idempotent: true }).catch(() => undefined);

    const download = FileSystem.createDownloadResumable(release.apk_url, target, {}, (progress) => {
      if (progress.totalBytesExpectedToWrite > 0) {
        emit({ progress: progress.totalBytesWritten / progress.totalBytesExpectedToWrite });
      }
    });

    const result = await download.downloadAsync();

    if (!result || result.status !== 200) {
      throw new Error('download_failed');
    }

    emit({ status: 'downloading', progress: 1, message: 'Checking the file is genuine…' });

    const digest = await sha256OfFile(result.uri);
    const expected = release.apk_sha256.replace(/[^0-9a-fA-F]/g, '').toLowerCase();

    if (!digest || digest !== expected) {
      await FileSystem.deleteAsync(target, { idempotent: true }).catch(() => undefined);
      throw new Error('checksum_mismatch');
    }

    emit({ status: 'installing', message: 'Opening the Android installer…' });

    const contentUri = await FileSystem.getContentUriAsync(result.uri);

    await IntentLauncher.startActivityAsync('android.intent.action.VIEW', {
      data: contentUri,
      type: 'application/vnd.android.package-archive',
      // FLAG_GRANT_READ_URI_PERMISSION — the installer reads our content URI.
      flags: 1,
    });

    emit({
      status: 'installing',
      progress: null,
      message: 'Finish installing in the Android installer. This app will switch to the new version.',
    });
  } catch (error) {
    emit({ status: 'error', message: apkFailureMessage(error) });
  }
}

/** Retry the check after a failure, keeping the same release if it is still offered. */
export async function retryUpdateCheck(): Promise<void> {
  if (isBusy(state.status)) return;

  const keepRelease = state.release;
  emit({ status: state.release ? 'available' : 'idle', message: null });

  await ensureUpdateCheck(true);

  if (!state.release && keepRelease) {
    // Still nothing new was returned; the next launch will ask again.
    emit({ status: 'idle', release: null, mandatory: false });
  }
}

/** Reset the dismissed flag (used when the app returns to the foreground). */
export function resetSessionDismissal(): void {
  if (state.dismissed) emit({ dismissed: false });
}

async function sha256OfFile(uri: string): Promise<string | null> {
  try {
    const bytes = await new ExpoFile(uri).bytes();
    const digest = await Crypto.digest(Crypto.CryptoDigestAlgorithm.SHA256, bytes);

    return Array.from(new Uint8Array(digest))
      .map((byte) => byte.toString(16).padStart(2, '0'))
      .join('');
  } catch {
    return null;
  }
}

function otaFailureMessage(error: unknown): string {
  const code = error instanceof Error ? error.message : '';

  if (code === 'updates_disabled') {
    return 'This build cannot apply updates inside the app. Please download and install the latest application.';
  }

  if (code === 'runtime_mismatch' || code === 'no_update_for_runtime') {
    return 'The available update does not match this installed application. Please download and install the latest application.';
  }

  return 'The update could not be downloaded. Check your connection and try again.';
}

function apkFailureMessage(error: unknown): string {
  const code = error instanceof Error ? error.message : '';

  if (code === 'checksum_mismatch') {
    return 'The downloaded file failed its security check and was deleted. Please try again.';
  }

  if (code === 'download_failed') {
    return 'The download did not complete. Check your connection and try again.';
  }

  return 'Android could not open the installer. Allow "Install unknown apps" for World Choice Perfume in Settings, then tap Download Now again.';
}

/** Open the system setting that permits installing our own APK. */
export async function openInstallPermissionSettings(): Promise<void> {
  const packageName = Constants.expoConfig?.android?.package;

  try {
    await IntentLauncher.startActivityAsync('android.settings.MANAGE_UNKNOWN_APP_SOURCES', {
      data: packageName ? `package:${packageName}` : undefined,
    });
  } catch {
    // Some Android builds name the screen differently; the modal's instructions
    // still tell the user where to look.
  }
}
