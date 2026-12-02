#!/usr/bin/env node
/**
 * Stamp the developer-assigned version + Android versionCode into app.json.
 *
 * EAS reads both values from app.json (cli.appVersionSource is "local"), and
 * this project never derives a version from commits: the numbers passed here
 * are the ones an administrator typed into the release dashboard and the
 * workflow inputs. The file is rewritten, so the release workflow runs this
 * only on the CI checkout.
 *
 *   node scripts/set-build-version.js 1.1.0 2
 */
const fs = require('fs');
const path = require('path');

const [, , version, buildNumber] = process.argv;

if (!version || !/^\d{1,6}\.\d{1,6}\.\d{1,6}(-[0-9A-Za-z.-]{1,40})?$/.test(version)) {
  console.error(`Invalid version "${version ?? ''}". Pass a semantic version such as 1.1.0.`);
  process.exit(1);
}

const code = Number.parseInt(buildNumber ?? '', 10);

if (!Number.isInteger(code) || code < 1) {
  console.error(`Invalid build number "${buildNumber ?? ''}". Pass the Android versionCode, a positive whole number.`);
  process.exit(1);
}

const file = path.join(__dirname, '..', 'app.json');
const config = JSON.parse(fs.readFileSync(file, 'utf8'));

config.expo.version = version;
config.expo.android = { ...(config.expo.android ?? {}), versionCode: code };

fs.writeFileSync(file, `${JSON.stringify(config, null, 2)}\n`);

console.log(`app.json → version ${version}, android.versionCode ${code}`);
