#!/usr/bin/env node
/**
 * Write release-metadata.json next to the downloaded APK.
 *
 * The upload workflow reads this instead of re-deriving anything, so the APK
 * and the version it claims to be always travel together. The version and build
 * number are the ones the developer typed in — this script never invents them.
 */
import crypto from 'node:crypto';
import fs from 'node:fs';

const apkPath = process.env.APK_PATH ?? 'app.apk';

if (!fs.existsSync(apkPath)) {
  console.error(`No APK at ${apkPath}.`);
  process.exit(1);
}

const metadata = {
  version: process.env.VERSION ?? '',
  build_number: Number.parseInt(process.env.BUILD_NUMBER ?? '', 10),
  channel: process.env.CHANNEL ?? 'production',
  release_notes: process.env.RELEASE_NOTES ?? '',
  runtime_fingerprint: process.env.RUNTIME_FINGERPRINT ?? '',
  git_commit_sha: process.env.GIT_SHA ?? '',
  apk_file: 'app.apk',
  apk_sha256: crypto.createHash('sha256').update(fs.readFileSync(apkPath)).digest('hex'),
  apk_bytes: fs.statSync(apkPath).size,
  eas_build_id: process.env.EAS_BUILD_ID ?? '',
};

if (!metadata.version || !Number.isInteger(metadata.build_number) || metadata.build_number < 1) {
  console.error('VERSION and BUILD_NUMBER are required.');
  process.exit(1);
}

fs.writeFileSync('release-metadata.json', `${JSON.stringify(metadata, null, 2)}\n`);
console.log(JSON.stringify(metadata, null, 2));
