#!/usr/bin/env node
/**
 * POST the published EAS update to the release registry.
 *
 * The registry never publishes as a result: the row lands as `pending` and an
 * administrator approves it. CI holds only the GitHub machine token, which the
 * publish route refuses.
 *
 * Values arrive as environment variables so release notes with quotes or line
 * breaks cannot break the JSON body.
 */
const apiBase = (process.env.API_BASE ?? '').replace(/\/+$/, '');
const token = process.env.RELEASE_GITHUB_TOKEN ?? '';

const required = ['VERSION', 'BUILD_NUMBER', 'CHANNEL', 'RUNTIME_FINGERPRINT', 'EAS_UPDATE_ID'];
const missing = required.filter((key) => !process.env[key]);

if (!apiBase || !token) {
  missing.push('API_BASE/RELEASE_GITHUB_TOKEN');
}

if (missing.length > 0) {
  console.error(`Missing values: ${missing.join(', ')}`);
  process.exit(1);
}

const payload = {
  version: process.env.VERSION,
  build_number: Number.parseInt(process.env.BUILD_NUMBER, 10),
  channel: process.env.CHANNEL,
  runtime_fingerprint: process.env.RUNTIME_FINGERPRINT,
  eas_update_id: process.env.EAS_UPDATE_ID,
  git_commit_sha: process.env.GIT_SHA || null,
  release_notes: process.env.RELEASE_NOTES || null,
  mandatory: process.env.MANDATORY === 'true',
};

const response = await fetch(`${apiBase}/admin/mobile-releases/ota-publish`, {
  method: 'POST',
  headers: {
    Accept: 'application/json',
    'Content-Type': 'application/json',
    Authorization: `Bearer ${token}`,
  },
  body: JSON.stringify(payload),
});

const body = await response.text();

if (!response.ok) {
  console.error(`The registry refused the update (${response.status}): ${body}`);
  process.exit(1);
}

console.log(body);
