#!/usr/bin/env node
'use strict';

const { chromium } = require('playwright');
const http = require('http');
const fs = require('fs');
const path = require('path');

const root = path.resolve(__dirname, '..');
const port = 8765;

function contentType(file) {
  if (file.endsWith('.js')) return 'application/javascript';
  if (file.endsWith('.html')) return 'text/html';
  return 'application/octet-stream';
}

const server = http.createServer((req, res) => {
  const urlPath = decodeURIComponent((req.url || '/').split('?')[0]);
  const file = path.join(root, urlPath.replace(/^\//, ''));
  if (!file.startsWith(root) || !fs.existsSync(file) || fs.statSync(file).isDirectory()) {
    res.writeHead(404);
    res.end('missing');
    return;
  }
  res.writeHead(200, { 'Content-Type': contentType(file) });
  res.end(fs.readFileSync(file));
});

(async () => {
  await new Promise((resolve) => server.listen(port, '127.0.0.1', resolve));
  const browser = await chromium.launch({
    executablePath: process.env.CHROME_PATH || '/usr/bin/google-chrome',
    args: ['--no-sandbox']
  });
  const page = await browser.newPage();
  const requests = [];
  page.on('request', (req) => requests.push(req.method() + ' ' + req.url()));
  await page.goto('http://127.0.0.1:' + port + '/dev/roth-vault-harness.html');
  await page.waitForFunction(() => document.getElementById('status').textContent !== 'ready');
  const status = await page.textContent('#status');
  const log = await page.textContent('#log');
  if (status !== 'passed') {
    throw new Error('Chrome harness failed:\n' + log);
  }
  const leaked = requests.filter((line) => /save_scenario|load_scenarios|412000|fictional-vault-pass/.test(line));
  if (leaked.length) throw new Error('Vault harness sent a forbidden request: ' + leaked.join(', '));

  const unsupported = await browser.newPage();
  await unsupported.goto('http://127.0.0.1:' + port + '/dev/roth-vault-unsupported.html');
  const unsupportedStatus = await unsupported.textContent('#status');
  if (unsupportedStatus !== 'unsupported') throw new Error('Missing hash-wasm was not reported as unsupported');

  await browser.close();
  server.close();
  process.stdout.write(log + '\nPASS Chrome vault harness\nPASS missing library support\n');
})().catch((err) => {
  console.error(err);
  server.close();
  process.exit(1);
});
