#!/usr/bin/env node
/**
 * Read `eas build --json` output and expose what the upload job needs.
 *
 * `eas build` without --no-wait finishes before this runs, so the URL here is a
 * finished artifact rather than a pending build. A failed or cancelled build
 * stops the workflow: nothing is ever uploaded for a build that did not succeed.
 */
import fs from 'node:fs';

function setOutput(key, value) {
  const file = process.env.GITHUB_OUTPUT;
  const text = String(value ?? '').replace(/\r?\n/g, ' ').trim();

  if (file) fs.appendFileSync(file, `${key}=${text}\n`);
  console.log(`${key}=${text}`);
}

const file = process.env.BUILD_FILE ?? 'build.json';
let payload;

try {
  payload = JSON.parse(fs.readFileSync(file, 'utf8'));
} catch (error) {
  console.error(`Could not read ${file}: ${error.message}`);
  process.exit(1);
}

const build = Array.isArray(payload) ? payload[0] : payload;

const id = build?.id ?? '';
const status = String(build?.status ?? '').toUpperCase();
const artifactUrl = build?.artifacts?.buildUrl ?? build?.artifactUrl ?? '';
const appVersion = build?.appVersion ?? build?.metadata?.appVersion ?? '';
const appBuildVersion = build?.appBuildVersion ?? build?.metadata?.appBuildVersion ?? '';

if (!id) {
  console.error('No build id was present in the EAS output.');
  process.exit(1);
}

if (status && status !== 'FINISHED') {
  console.error(`The build finished with status ${status}; no artifact was uploaded.`);
  process.exit(1);
}

if (!artifactUrl) {
  console.error('The build has no artifact URL. Was the build profile set to buildType "apk"?');
  process.exit(1);
}

setOutput('build_id', id);
setOutput('status', status);
setOutput('artifact_url', artifactUrl);
setOutput('app_version', appVersion);
setOutput('app_build_version', appBuildVersion);
