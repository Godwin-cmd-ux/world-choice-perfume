#!/usr/bin/env node
/**
 * Read `eas update --json` output and expose the update id + runtime version to
 * the workflow.
 *
 * It also refuses an update whose runtimeVersion is not the fingerprint the
 * build was checked against — that would be an OTA bundle no installed app can
 * apply, which is worse than no update at all.
 */
import fs from 'node:fs';

function setOutput(key, value) {
  const file = process.env.GITHUB_OUTPUT;
  const text = String(value ?? '').replace(/\r?\n/g, ' ').trim();

  if (file) fs.appendFileSync(file, `${key}=${text}\n`);
  console.log(`${key}=${text}`);
}

const file = process.env.UPDATE_FILE ?? 'update.json';
let payload;

try {
  payload = JSON.parse(fs.readFileSync(file, 'utf8'));
} catch (error) {
  console.error(`Could not read ${file}: ${error.message}`);
  process.exit(1);
}

// `eas update` has returned { updates: [...] } and, in some versions, an array.
const updates = Array.isArray(payload) ? payload : payload?.updates ?? [];
const first = updates[0] ?? payload?.update ?? null;

const id = first?.id ?? first?.updateId ?? '';
const runtimeVersion = String(first?.runtimeVersion ?? first?.runtime_version ?? '').trim();

if (!id) {
  console.error('No update id was present in the EAS output.');
  process.exit(1);
}

const expected = (process.env.EXPECTED_RUNTIME_VERSION ?? '').trim();

if (expected && runtimeVersion && runtimeVersion !== expected) {
  console.error(
    `The update was published for runtime "${runtimeVersion}" but this build's fingerprint is "${expected}". Installed apps could never apply it.`,
  );
  process.exit(1);
}

setOutput('update_id', id);
setOutput('runtime_version', runtimeVersion);
