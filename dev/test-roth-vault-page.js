#!/usr/bin/env node
'use strict';

const { chromium, webkit } = require('playwright');
const { spawn, execFileSync } = require('child_process');
const crypto = require('crypto');
const fs = require('fs');
const os = require('os');
const path = require('path');

const root = path.resolve(__dirname, '..');
const port = Number(process.env.RB_ROTH_PAGE_PORT || 18765);
const browserName = process.env.RB_ROTH_BROWSER || 'chrome';
const base = 'http://127.0.0.1:' + port;

function adminSql(sql) {
  execFileSync('sudo', ['mysql', '--protocol=socket', '--batch', '--skip-column-names', '-e', sql], { stdio: 'pipe' });
}

function phpHash(password) {
  return execFileSync('php', ['-r', 'echo password_hash(stream_get_contents(STDIN), PASSWORD_DEFAULT);'], {
    input: password,
    encoding: 'utf8'
  }).trim();
}

function sleep(ms) {
  return new Promise((resolve) => setTimeout(resolve, ms));
}

async function waitForServer() {
  for (let i = 0; i < 40; i++) {
    try {
      const res = await fetch(base + '/auth/login.php');
      if (res.ok) return;
    } catch (_) {}
    await sleep(150);
  }
  throw new Error('Local Roth test server did not start');
}

function attachDialogs(page, state) {
  page.on('dialog', async (dialog) => {
    state.dialogs.push(dialog.message());
    if (dialog.type() === 'prompt') {
      const answer = state.prompts.length ? state.prompts.shift() : '';
      await dialog.accept(answer);
      return;
    }
    await dialog.accept();
  });
}

function captureRequests(page, bucket) {
  page.on('request', (req) => {
    bucket.push({
      method: req.method(),
      url: req.url(),
      body: req.postData() || ''
    });
  });
}

function assertNoVaultLeak(requests, secrets, label) {
  const haystack = requests.map((item) => item.method + ' ' + item.url + ' ' + item.body).join('\n');
  for (const secret of secrets) {
    if (secret && haystack.includes(secret)) {
      throw new Error(label + ' request contained vault or scenario data');
    }
  }
  const forbidden = requests.filter((item) => /save_scenario\.php|load_scenarios\.php/.test(item.url));
  if (forbidden.length) {
    throw new Error(label + ' called a server scenario route');
  }
}

async function signIn(page, email, password) {
  await page.goto(base + '/auth/login.php');
  await page.fill('#email', email);
  await page.fill('#password', password);
  await Promise.all([
    page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
    page.click('button[type=submit]')
  ]);
  await page.goto(base + '/roth-conv/');
  await page.waitForSelector('#rbVaultPanel');
}

async function launchBrowser() {
  if (browserName === 'webkit') {
    return webkit.launch();
  }
  if (browserName === 'safari') {
    throw new Error('Use Safari on macOS through the Safari page driver, not Playwright WebKit.');
  }
  return chromium.launch({
    executablePath: process.env.CHROME_PATH || '/usr/bin/google-chrome',
    args: ['--no-sandbox']
  });
}

(async () => {
  const suffix = crypto.randomBytes(6).toString('hex');
  const dbName = 'rb_m2_roth_' + suffix;
  const dbUser = 'rb_m2_' + suffix;
  const dbPass = crypto.randomBytes(12).toString('hex');
  const loginPass = 'Login-' + crypto.randomBytes(8).toString('hex');
  const vaultPass = 'fictional-vault-pass';
  const email = 'roth-vault-' + suffix + '@example.invalid';
  const work = fs.mkdtempSync(path.join(os.tmpdir(), 'rb-m2-roth-'));
  const rateDir = path.join(work, 'rate');
  fs.mkdirSync(rateDir, { mode: 0o700 });
  const configPath = path.join(work, 'config.php');
  const hash = phpHash(loginPass);
  let server = null;
  let browser = null;
  const results = [];

  function pass(label) {
    results.push('PASS ' + label);
  }

  try {
    adminSql('CREATE DATABASE `' + dbName + '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    adminSql("CREATE USER '" + dbUser + "'@'127.0.0.1' IDENTIFIED BY '" + dbPass + "'");
    adminSql('GRANT SELECT, INSERT, UPDATE, DELETE, CREATE ON `' + dbName + '`.* TO \'' + dbUser + "'@'127.0.0.1'");
    adminSql("CREATE USER '" + dbUser + "'@'localhost' IDENTIFIED BY '" + dbPass + "'");
    adminSql('GRANT SELECT, INSERT, UPDATE, DELETE, CREATE ON `' + dbName + '`.* TO \'' + dbUser + "'@'localhost'");
    fs.writeFileSync(configPath, "<?php\nreturn ['db' => ['host' => '127.0.0.1', 'name' => '" + dbName + "', 'user' => '" + dbUser + "', 'pass' => '" + dbPass + "']];\n", { mode: 0o600 });

    const usersSql = "CREATE TABLE users (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, email VARCHAR(255) NOT NULL UNIQUE, password_hash VARCHAR(255) NOT NULL, full_name VARCHAR(255) NULL, subscription_status VARCHAR(32) NOT NULL DEFAULT 'free', subscription_end_date DATETIME NULL, stripe_subscription_id VARCHAR(255) NULL, last_login DATETIME NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, auth_session_version INT UNSIGNED NOT NULL DEFAULT 1) ENGINE=InnoDB";
    const subsSql = "CREATE TABLE consumer_subscriptions (id INT NOT NULL PRIMARY KEY, stripe_customer_id VARCHAR(255) NULL, stripe_subscription_id VARCHAR(255) NULL, stripe_subscription_created BIGINT NULL, stripe_subscription_status VARCHAR(30) NOT NULL DEFAULT '', status VARCHAR(30) NOT NULL DEFAULT 'inactive', plan VARCHAR(20) NOT NULL DEFAULT 'free', cancel_at_period_end TINYINT(1) NOT NULL DEFAULT 0, trial_ends_at DATETIME NULL, access_ends_at DATETIME NULL, past_due_started_at DATETIME NULL, trial_used_at DATETIME NULL, last_stripe_event_created BIGINT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB";
    const mysqlEnv = Object.assign({}, process.env, { MYSQL_PWD: dbPass });
    execFileSync('mysql', ['--protocol=tcp', '-h', '127.0.0.1', '-u', dbUser, dbName, '-e', usersSql], { stdio: 'pipe', env: mysqlEnv });
    execFileSync('mysql', ['--protocol=tcp', '-h', '127.0.0.1', '-u', dbUser, dbName, '-e', subsSql], { stdio: 'pipe', env: mysqlEnv });
    execFileSync('mysql', ['--protocol=tcp', '-h', '127.0.0.1', '-u', dbUser, dbName, '-e',
      "INSERT INTO users (email, password_hash, full_name, subscription_status) VALUES ('" + email + "', '" + hash.replace(/'/g, "''") + "', 'Roth Vault Tester', 'premium')"
    ], { stdio: 'pipe', env: mysqlEnv });

    server = spawn('php', ['-S', '127.0.0.1:' + port, '-t', root], {
      cwd: root,
      env: Object.assign({}, process.env, {
        RB_CONFIG_FILE: configPath,
        RB_AUTH_RATE_DIR: rateDir,
        RB_ROTH_MIGRATION_ENABLED: '0'
      }),
      stdio: 'ignore'
    });
    await waitForServer();

    browser = await launchBrowser();
    const context = await browser.newContext({ acceptDownloads: true });
    const page = await context.newPage();
    const dialogs = { prompts: [], dialogs: [] };
    const requests = [];
    attachDialogs(page, dialogs);
    captureRequests(page, requests);

    await signIn(page, email, loginPass);
    if (!(await page.locator('[data-action=create]').isVisible())) throw new Error('Create vault was not visible');
    if (!(await page.locator('[data-action=import-passphrase]').isVisible())) throw new Error('Restore with passphrase was hidden before a vault existed');
    if (!(await page.locator('[data-action=import-recovery]').isVisible())) throw new Error('Restore with recovery key was hidden before a vault existed');
    pass(browserName + ' signed-in Premium Roth page shows create and restore before a vault exists');

    const badBackup = path.join(work, 'bad-backup.json');
    fs.writeFileSync(badBackup, '{"format":"nope"}');
    dialogs.prompts.push(vaultPass);
    await page.setInputFiles('[data-action=import-passphrase]', badBackup);
    await page.waitForTimeout(400);
    const storedAfterBad = await page.evaluate(async () => {
      return await new Promise((resolve, reject) => {
        const req = indexedDB.open('rb-financial-vault', 1);
        req.onerror = () => reject(req.error);
        req.onsuccess = () => {
          const db = req.result;
          if (!db.objectStoreNames.contains('vaults')) {
            db.close();
            resolve(null);
            return;
          }
          const get = db.transaction('vaults', 'readonly').objectStore('vaults').getAll();
          get.onsuccess = () => { db.close(); resolve(get.result); };
          get.onerror = () => { db.close(); reject(get.error); };
        };
      });
    });
    if (storedAfterBad && storedAfterBad.length) throw new Error('Malformed restore created a vault');
    pass(browserName + ' malformed restore on an empty browser left storage unchanged');

    dialogs.prompts.push(vaultPass, vaultPass);
    await page.click('[data-action=create]');
    await page.waitForFunction(() => document.querySelector('[data-action=lock]') && !document.querySelector('[data-vault-unlocked]').hidden);
    const recoveryAlert = dialogs.dialogs.find((text) => text.includes('recovery key'));
    const recoveryMatch = recoveryAlert && recoveryAlert.match(/[0-9a-f]{8}(?:-[0-9a-f]{8}){7}/);
    if (!recoveryMatch) throw new Error('Recovery key was not shown after vault creation');
    const recoveryKey = recoveryMatch[0];
    pass(browserName + ' created a vault from the visible control');

    await page.fill('#traditionalIRA', '412000');
    await page.fill('#rothIRA', '27500');
    dialogs.prompts.push('Alex Example Roth');
    await page.click('#saveScenarioBtn');
    await page.waitForFunction(() => (document.getElementById('saveStatus') || {}).textContent === 'Saved in the local vault.');
    await page.fill('#traditionalIRA', '390000');
    dialogs.prompts.push('Blair Example Roth');
    await page.click('#saveScenarioBtn');
    await page.waitForFunction(() => (document.getElementById('saveStatus') || {}).textContent === 'Saved in the local vault.');
    pass(browserName + ' saved two fictitious Roth scenarios from the visible control');

    await page.click('#loadScenarioBtn');
    await page.waitForSelector('#rbVaultScenarioList');
    const listText = await page.textContent('#rbVaultScenarioList');
    if (!listText.includes('Alex Example Roth') || !listText.includes('Blair Example Roth')) {
      throw new Error('Load list did not show the saved fictitious scenarios');
    }
    await page.locator('#rbVaultScenarioList button', { hasText: 'Load' }).first().click();
    await page.waitForTimeout(200);
    pass(browserName + ' loaded a saved scenario from the visible list');

    await page.click('#compareScenariosBtn');
    await page.waitForSelector('#rbVaultScenarioList input[type=checkbox]');
    const boxes = page.locator('#rbVaultScenarioList input[type=checkbox]');
    await boxes.nth(0).check();
    await boxes.nth(1).check();
    await page.click('text=Compare selected');
    await page.waitForSelector('#rothVaultComparison');
    const comparison = await page.textContent('#rothVaultComparison');
    if (!comparison.includes('Alex Example Roth') && !comparison.includes('Blair Example Roth')) {
      throw new Error('Comparison did not show the saved scenario names');
    }
    pass(browserName + ' compared two saved scenarios from the visible control');

    const downloadPromise = page.waitForEvent('download');
    await page.click('[data-action=export]');
    const download = await downloadPromise;
    const backupPath = path.join(work, 'ronbelisle-vault-backup.json');
    await download.saveAs(backupPath);
    const backupText = fs.readFileSync(backupPath, 'utf8');
    if (backupText.includes('Alex Example Roth') || backupText.includes('412000') || backupText.includes(vaultPass) || backupText.includes(recoveryKey.replace(/-/g, ''))) {
      throw new Error('Exported backup was not ciphertext');
    }
    pass(browserName + ' exported an encrypted backup from the visible control');

    await page.click('#loadScenarioBtn');
    await page.waitForSelector('#rbVaultScenarioList');
    await page.locator('#rbVaultScenarioList button', { hasText: 'Delete' }).first().click();
    await page.waitForTimeout(500);
    await page.waitForTimeout(300);
    await page.click('#loadScenarioBtn');
    await page.waitForSelector('#rbVaultScenarioList');
    const afterDelete = await page.textContent('#rbVaultScenarioList');
    if ((afterDelete.match(/Example Roth/g) || []).length !== 1) {
      throw new Error('Delete did not remove one saved scenario');
    }
    pass(browserName + ' deleted a saved scenario from the visible control');

    await page.click('[data-action=lock]');
    await page.waitForFunction(() => document.querySelector('[data-vault-locked]') && !document.querySelector('[data-vault-locked]').hidden);
    if (await page.locator('#rbVaultScenarioList').count()) throw new Error('Lock left the decrypted scenario list visible');
    if (!(await page.locator('[data-action=import-recovery]').isVisible())) throw new Error('Restore was hidden while the vault was locked');
    pass(browserName + ' lock hid saved scenarios and left restore available');

    dialogs.prompts.push(vaultPass);
    await page.click('[data-action=unlock]');
    await page.waitForFunction(() => document.querySelector('[data-action=lock]') && !document.querySelector('[data-vault-unlocked]').hidden);
    pass(browserName + ' unlocked the vault with the passphrase');

    await page.click('[data-action=lock]');
    dialogs.prompts.push(recoveryKey);
    await page.click('[data-action=recover]');
    await page.waitForFunction(() => document.querySelector('[data-action=lock]') && !document.querySelector('[data-vault-unlocked]').hidden);
    pass(browserName + ' unlocked the vault with the recovery key');

    const restoreContext = await browser.newContext({ acceptDownloads: true });
    const restorePage = await restoreContext.newPage();
    const restoreDialogs = { prompts: [], dialogs: [] };
    const restoreRequests = [];
    attachDialogs(restorePage, restoreDialogs);
    captureRequests(restorePage, restoreRequests);
    await signIn(restorePage, email, loginPass);
    restoreDialogs.prompts.push('wrong-passphrase');
    await restorePage.setInputFiles('[data-action=import-passphrase]', backupPath);
    await restorePage.waitForFunction(() => true);
    await restorePage.waitForTimeout(1500);
    const emptyAfterWrong = await restorePage.evaluate(async () => !(await window.RbVault.hasVault(window.rbVaultAccountKey)));
    if (!emptyAfterWrong) throw new Error('Wrong backup passphrase created a vault');
    pass(browserName + ' wrong backup passphrase on an empty browser left storage unchanged');

    restoreDialogs.prompts.push(vaultPass);
    await restorePage.setInputFiles('[data-action=import-passphrase]', backupPath);
    await restorePage.waitForFunction(() => document.querySelector('[data-action=lock]') && !document.querySelector('[data-vault-unlocked]').hidden, null, { timeout: 15000 });
    await restorePage.click('#loadScenarioBtn');
    await restorePage.waitForSelector('#rbVaultScenarioList');
    const restoredList = await restorePage.textContent('#rbVaultScenarioList');
    if (!restoredList.includes('Example Roth')) throw new Error('Passphrase restore did not reopen the saved scenario');
    pass(browserName + ' restored a backup with the passphrase on a new browser');

    const recoveryContext = await browser.newContext({ acceptDownloads: true });
    const recoveryPage = await recoveryContext.newPage();
    const recoveryDialogs = { prompts: [], dialogs: [] };
    const recoveryRequests = [];
    attachDialogs(recoveryPage, recoveryDialogs);
    captureRequests(recoveryPage, recoveryRequests);
    await signIn(recoveryPage, email, loginPass);
    recoveryDialogs.prompts.push(recoveryKey);
    await recoveryPage.setInputFiles('[data-action=import-recovery]', backupPath);
    await recoveryPage.waitForFunction(() => document.querySelector('[data-action=lock]') && !document.querySelector('[data-vault-unlocked]').hidden, null, { timeout: 15000 });
    await recoveryPage.click('#loadScenarioBtn');
    await recoveryPage.waitForSelector('#rbVaultScenarioList');
    const recoveryList = await recoveryPage.textContent('#rbVaultScenarioList');
    if (!recoveryList.includes('Example Roth')) throw new Error('Recovery restore did not reopen the saved scenario');
    pass(browserName + ' restored a backup with the recovery key on a new browser');

    await recoveryPage.click('[data-action=lock]');
    await recoveryPage.waitForFunction(() => document.querySelector('[data-vault-locked]') && !document.querySelector('[data-vault-locked]').hidden);
    recoveryDialogs.prompts.push(vaultPass);
    await recoveryPage.setInputFiles('[data-action=import-passphrase]', backupPath);
    await recoveryPage.waitForFunction(() => document.querySelector('[data-action=lock]') && !document.querySelector('[data-vault-unlocked]').hidden, null, { timeout: 15000 });
    await recoveryPage.click('#loadScenarioBtn');
    await recoveryPage.waitForSelector('#rbVaultScenarioList');
    pass(browserName + ' restored a backup while the vault was locked');

    const secrets = [vaultPass, recoveryKey, recoveryKey.replace(/-/g, ''), 'Alex Example Roth', 'Blair Example Roth', '412000', '390000'];
    assertNoVaultLeak(requests, secrets, browserName + ' original page');
    assertNoVaultLeak(restoreRequests, secrets, browserName + ' restore page');
    assertNoVaultLeak(recoveryRequests, secrets, browserName + ' recovery restore page');
    pass(browserName + ' browser requests contained neither vault secrets nor saved financial contents');

    process.stdout.write(results.join('\n') + '\n');
  } finally {
    if (browser) await browser.close();
    if (server) server.kill('SIGTERM');
    try { adminSql('DROP DATABASE IF EXISTS `' + dbName + '`'); } catch (_) {}
    try { adminSql("DROP USER IF EXISTS '" + dbUser + "'@'127.0.0.1'"); } catch (_) {}
    try { adminSql("DROP USER IF EXISTS '" + dbUser + "'@'localhost'"); } catch (_) {}
    fs.rmSync(work, { recursive: true, force: true });
  }
})().catch((err) => {
  console.error(err && err.stack ? err.stack : err);
  process.exit(1);
});
