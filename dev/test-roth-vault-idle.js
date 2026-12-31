#!/usr/bin/env node
'use strict';

const { chromium } = require('playwright');
const http = require('http');
const fs = require('fs');
const path = require('path');

const root = path.resolve(__dirname, '..');
const port = Number(process.env.RB_ROTH_IDLE_PORT || 8768);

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
  const launch = { headless: true, args: ['--no-sandbox'] };
  if (process.env.CHROME_PATH) launch.executablePath = process.env.CHROME_PATH;
  const browser = await chromium.launch(launch);
  const page = await browser.newPage();
  await page.goto('http://127.0.0.1:' + port + '/dev/roth-vault-idle.html');
  await page.waitForFunction(() => document.getElementById('status').textContent !== 'ready');
  const status = await page.textContent('#status');
  const log = await page.textContent('#log');
  if (status !== 'passed') {
    await browser.close();
    throw new Error('Idle regression checks failed:\n' + log);
  }

  const trustedPage = await browser.newPage();
  await trustedPage.goto('http://127.0.0.1:' + port + '/dev/roth-vault-idle.html');
  await trustedPage.waitForFunction(() => document.getElementById('status').textContent !== 'ready');
  await trustedPage.evaluate(async () => {
    if (!RbVault.state().unlocked) await RbVault.unlock('user:900101', 'fictional-vault-pass');
    RbVault.setIdleMs(700);
  });
  await trustedPage.waitForTimeout(350);
  await trustedPage.click('#trustedActivity');
  await trustedPage.waitForTimeout(450);
  const stillUnlocked = await trustedPage.evaluate(() => RbVault.state().unlocked);
  if (!stillUnlocked) throw new Error('Trusted user click did not extend idle');
  await trustedPage.waitForTimeout(500);
  const lockedAfterTrustedIdle = await trustedPage.evaluate(() => !RbVault.state().unlocked);
  if (!lockedAfterTrustedIdle) throw new Error('Idle did not expire after trusted activity stopped');
  await trustedPage.close();
  await browser.close();
  server.close();

  process.stdout.write(log + '\nPASS idle regression checks\nPASS trusted user click extends idle\n');
})().catch((err) => {
  console.error(err);
  server.close();
  process.exit(1);
});
