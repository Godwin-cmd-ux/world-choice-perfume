#!/usr/bin/env node
/**
 * Compare the fingerprint of the current checkout with the last published
 * release and classify the next step.
 *
 * Equality → the native runtime is unchanged, so an EAS OTA update can carry
 * this change to installed builds. Difference (or no published release at all)
 * → a new signed APK is required.
 *
 * The published release is read from the Laravel release API, not from git:
 * the question is what the users are actually running.
 */
import fs from 'node:fs';

function setOutput(key, value) {
  const text = String(value ?? '').replace(/\r?\n/g, ' ').trim();
  const file = process.env.GITHUB_OUTPUT;

  if (file) fs.appendFileSync(file, `${key}=${text}\n`);
  console.log(`${key}=${text}`);
}

function fingerprintFrom(payload) {
  if (!payload || typeof payload !== 'object') return '';

  // `eas fingerprint:generate --json` has used both shapes.
  return String(payload.hash ?? payload.fingerprintHash ?? payload.fingerprint ?? '').trim();
}

const file = process.env.FINGERPRINT_FILE ?? 'fingerprint.json';
const apiBase = (process.env.RELEASE_API_BASE ?? '').replace(/\/+$/, '');
const token = process.env.RELEASE_GITHUB_TOKEN ?? '';
const channel = process.env.RELEASE_CHANNEL ?? 'production';

let fingerprint = '';

try {
  fingerprint = fingerprintFrom(JSON.parse(fs.readFileSync(file, 'utf8')));
} catch (error) {
  console.error(`Could not read the fingerprint file ${file}: ${error.message}`);
  process.exit(1);
}

if (!fingerprint) {
  console.error('The fingerprint output did not contain a hash.');
  process.exit(1);
}

setOutput('fingerprint', fingerprint);

if (!apiBase || !token) {
  // Configured but not reachable: fail closed and ask for a build, because
  // shipping an OTA bundle against an unknown runtime is the one mistake that
  // can break installed apps.
  setOutput('native_change', 'true');
  setOutput('published_version', '');
  setOutput('published_fingerprint', '');
  setOutput('advice', 'The release API is not configured (MOBILE_RELEASE_API_BASE / MOBILE_RELEASE_GITHUB_TOKEN). Treating this change as native — run the APK build workflow.');
  process.exit(0);
}

let published = null;

try {
  const response = await fetch(`${apiBase}/admin/mobile-releases/latest-published?channel=${encodeURIComponent(channel)}`, {
    headers: { Accept: 'application/json', Authorization: `Bearer ${token}` },
  });

  if (!response.ok) {
    throw new Error(`release API answered ${response.status}`);
  }

  const body = await response.json();
  published = body?.release ?? null;
} catch (error) {
  console.error(`Could not read the published release: ${error.message}`);
  setOutput('native_change', 'true');
  setOutput('advice', 'The release registry could not be reached, so this change is treated as native. Fix the API connection before publishing.');
  process.exit(0);
}

if (!published) {
  setOutput('native_change', 'true');
  setOutput('published_version', '');
  setOutput('published_fingerprint', '');
  setOutput('advice', 'Nothing is published yet: the first release of this update system must be a full APK.');
  process.exit(0);
}

const publishedFingerprint = String(published.runtime_fingerprint ?? '').trim();
const changed = publishedFingerprint === '' || publishedFingerprint !== fingerprint;

setOutput('published_version', published.version ?? '');
setOutput('published_fingerprint', publishedFingerprint);
setOutput('native_change', changed ? 'true' : 'false');
setOutput(
  'advice',
  changed
    ? 'The native runtime changed: publish a **full APK** (Build APK → Upload release) and register the new version.'
    : 'The native runtime is unchanged: this change can ship as an **OTA update** (Publish OTA).',
);
