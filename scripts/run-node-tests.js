'use strict';
/**
 * Run Node tests under dev/*.js plus the Roth and managed-vs-Vanguard engines.
 * Safari vault coverage is macOS-only and is skipped elsewhere.
 */
const { spawnSync } = require('child_process');
const fs = require('fs');
const path = require('path');

const root = path.resolve(__dirname, '..');
const files = fs.readdirSync(path.join(root, 'dev'))
  .filter((name) => name.startsWith('test-') && name.endsWith('.js'))
  .map((name) => path.join('dev', name))
  .sort();
files.push('roth-conv/engine.test.js');
if (!files.includes('dev/test-managed-vs-vanguard-projection.js')) {
  files.push('dev/test-managed-vs-vanguard-projection.js');
}

let failed = 0;
for (const file of files) {
  if (file.endsWith('test-roth-vault-page-safari.js') && process.platform !== 'darwin') {
    console.log('SKIP ' + file + ' (macOS Safari only)');
    continue;
  }
  console.log('RUN ' + file);
  const result = spawnSync(process.execPath, [file], { cwd: root, stdio: 'inherit' });
  if (result.status !== 0) {
    failed++;
    console.error('FAIL ' + file);
  }
}
if (failed) {
  console.error(failed + ' Node suite(s) failed');
  process.exit(1);
}
console.log('All selected Node suites passed');
