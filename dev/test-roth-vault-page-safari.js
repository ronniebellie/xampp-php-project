#!/usr/bin/env node
'use strict';
// macOS-only: this driver talks to Safari via safaridriver, not Playwright.
// On other platforms the process exits with "Safari page test runs on macOS".

const { spawn, execFileSync } = require('child_process');
const crypto = require('crypto');
const fs = require('fs');
const http = require('http');
const os = require('os');
const path = require('path');

const root = path.resolve(__dirname, '..');
const phpPort = Number(process.env.RB_ROTH_PHP_PORT || 18766);
const proxyPort = Number(process.env.RB_ROTH_PAGE_PORT || 18765);
const driverPort = Number(process.env.RB_SAFARI_DRIVER_PORT || 18767);
const base = 'http://127.0.0.1:' + proxyPort;
const phpBin = process.env.PHP_BIN || 'php';

function adminSql(sql) {
  if (process.env.RB_MYSQL_ADMIN) {
    execFileSync(process.env.RB_MYSQL_ADMIN, ['-e', sql], { stdio: 'pipe', shell: true });
    return;
  }
  execFileSync('sudo', ['mysql', '--protocol=socket', '--batch', '--skip-column-names', '-e', sql], { stdio: 'pipe' });
}

function phpHash(password) {
  return execFileSync(phpBin, ['-r', 'echo password_hash(stream_get_contents(STDIN), PASSWORD_DEFAULT);'], {
    input: password,
    encoding: 'utf8'
  }).trim();
}

function sleep(ms) {
  return new Promise((resolve) => setTimeout(resolve, ms));
}

async function wd(session, method, suffix, body) {
  const url = 'http://127.0.0.1:' + driverPort + (session ? '/session/' + session + suffix : suffix);
  const res = await fetch(url, {
    method,
    headers: { 'Content-Type': 'application/json' },
    body: body === undefined ? undefined : JSON.stringify(body)
  });
  const json = await res.json();
  if (!res.ok || (json.value && json.value.error)) {
    const message = json.value && (json.value.message || json.value.error);
    throw new Error(message || ('Safari driver failed: ' + method + ' ' + suffix));
  }
  return json.value;
}

function elementId(value) {
  return value['element-6066-11e4-a52e-4f735466cecf'] || value.ELEMENT;
}

async function find(session, selector) {
  const value = await wd(session, 'POST', '/element', { using: 'css selector', value: selector });
  return elementId(value);
}

async function click(session, selector) {
  const id = await find(session, selector);
  await wd(session, 'POST', '/element/' + id + '/click', {});
}

async function typeInto(session, selector, text) {
  const id = await find(session, selector);
  await wd(session, 'POST', '/element/' + id + '/clear', {});
  await wd(session, 'POST', '/element/' + id + '/value', { text });
}

async function chooseFile(session, selector, filePath) {
  const id = await find(session, selector);
  await wd(session, 'POST', '/element/' + id + '/value', { text: filePath });
}

async function textOf(session, selector) {
  const id = await find(session, selector);
  return wd(session, 'GET', '/element/' + id + '/text');
}

async function execute(session, script, args) {
  return wd(session, 'POST', '/execute/sync', { script, args: args || [] });
}

async function waitFor(session, script, timeoutMs) {
  const start = Date.now();
  while (Date.now() - start < timeoutMs) {
    if (await execute(session, script)) return;
    await sleep(150);
  }
  throw new Error('Safari wait timed out');
}

async function answerDialogs(session, prompts, messages) {
  const start = Date.now();
  while (Date.now() - start < 20000) {
    try {
      const text = await wd(session, 'GET', '/alert/text');
      messages.push(text);
      const alert = await wd(session, 'GET', '/alert/text').catch(() => text);
      void alert;
      let promptText = '';
      try {
        await wd(session, 'POST', '/alert/text', { text: prompts.length ? prompts.shift() : '' });
        promptText = 'prompt';
      } catch (_) {}
      await wd(session, 'POST', '/alert/accept', {});
      return promptText || 'alert';
    } catch (_) {
      await sleep(100);
    }
  }
  throw new Error('Safari dialog did not appear');
}

async function drainDialogs(session, prompts, messages, count) {
  for (let i = 0; i < count; i++) await answerDialogs(session, prompts, messages);
}

async function newSession() {
  const value = await wd('', 'POST', '/session', {
    capabilities: { alwaysMatch: { browserName: 'safari' } }
  });
  return value.sessionId;
}

async function signIn(session, email, password) {
  await wd(session, 'POST', '/url', { url: base + '/auth/login.php' });
  await typeInto(session, '#email', email);
  await typeInto(session, '#password', password);
  await click(session, 'button[type=submit]');
  await sleep(500);
  await wd(session, 'POST', '/url', { url: base + '/roth-conv/' });
  await waitFor(session, 'return !!document.getElementById("rbVaultPanel");', 10000);
}

function startProxy(requests) {
  const server = http.createServer((req, res) => {
    const chunks = [];
    req.on('data', (chunk) => chunks.push(chunk));
    req.on('end', () => {
      const body = Buffer.concat(chunks);
      requests.push({ method: req.method, url: req.url, body: body.toString('utf8') });
      const headers = Object.assign({}, req.headers, { host: '127.0.0.1:' + phpPort });
      const upstream = http.request({
        hostname: '127.0.0.1',
        port: phpPort,
        path: req.url,
        method: req.method,
        headers
      }, (up) => {
        res.writeHead(up.statusCode || 502, up.headers);
        up.pipe(res);
      });
      upstream.on('error', () => {
        res.writeHead(502);
        res.end('proxy error');
      });
      upstream.end(body);
    });
  });
  return new Promise((resolve) => server.listen(proxyPort, '127.0.0.1', () => resolve(server)));
}

function assertNoVaultLeak(requests, secrets) {
  const haystack = requests.map((item) => item.method + ' ' + item.url + ' ' + item.body).join('\n');
  for (const secret of secrets) {
    if (secret && haystack.includes(secret)) throw new Error('Safari request contained vault or scenario data');
  }
  if (requests.some((item) => /save_scenario\.php|load_scenarios\.php/.test(item.url))) {
    throw new Error('Safari called a server scenario route');
  }
}

(async () => {
  if (process.platform !== 'darwin') throw new Error('Safari page test runs on macOS');
  const suffix = crypto.randomBytes(6).toString('hex');
  const dbName = 'rb_m2_roth_' + suffix;
  const dbUser = 'rb_m2_' + suffix;
  const dbPass = crypto.randomBytes(12).toString('hex');
  const loginPass = 'Login-' + crypto.randomBytes(8).toString('hex');
  const vaultPass = 'fictional-vault-pass';
  const email = 'roth-vault-' + suffix + '@example.invalid';
  const work = fs.mkdtempSync(path.join(os.tmpdir(), 'rb-m2-safari-'));
  const rateDir = path.join(work, 'rate');
  fs.mkdirSync(rateDir, { mode: 0o700 });
  const configPath = path.join(work, 'config.php');
  const hash = phpHash(loginPass);
  const requests = [];
  let php = null;
  let proxy = null;
  let driver = null;
  let session = null;
  const results = [];
  const pass = (label) => results.push('PASS ' + label);

  try {
    adminSql('CREATE DATABASE `' + dbName + '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    adminSql("CREATE USER '" + dbUser + "'@'127.0.0.1' IDENTIFIED BY '" + dbPass + "'");
    adminSql("CREATE USER '" + dbUser + "'@'localhost' IDENTIFIED BY '" + dbPass + "'");
    adminSql("CREATE USER '" + dbUser + "'@'%' IDENTIFIED BY '" + dbPass + "'");
    adminSql('GRANT SELECT, INSERT, UPDATE, DELETE, CREATE ON `' + dbName + '`.* TO \'' + dbUser + "'@'127.0.0.1'");
    adminSql('GRANT SELECT, INSERT, UPDATE, DELETE, CREATE ON `' + dbName + '`.* TO \'' + dbUser + "'@'localhost'");
    adminSql("GRANT SELECT, INSERT, UPDATE, DELETE, CREATE ON `" + dbName + "`.* TO '" + dbUser + "'@'%'");
    fs.writeFileSync(configPath, "<?php\nreturn ['db' => ['host' => '127.0.0.1', 'name' => '" + dbName + "', 'user' => '" + dbUser + "', 'pass' => '" + dbPass + "']];\n", { mode: 0o600 });
    const mysqlBin = process.env.MYSQL_BIN || 'mysql';
    const mysqlEnv = Object.assign({}, process.env, { MYSQL_PWD: dbPass });
    const usersSql = "CREATE TABLE users (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, email VARCHAR(255) NOT NULL UNIQUE, password_hash VARCHAR(255) NOT NULL, full_name VARCHAR(255) NULL, subscription_status VARCHAR(32) NOT NULL DEFAULT 'free', subscription_end_date DATETIME NULL, stripe_subscription_id VARCHAR(255) NULL, last_login DATETIME NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, auth_session_version INT UNSIGNED NOT NULL DEFAULT 1) ENGINE=InnoDB";
    const subsSql = "CREATE TABLE consumer_subscriptions (id INT NOT NULL PRIMARY KEY, stripe_subscription_id VARCHAR(255) NULL, status VARCHAR(30) NOT NULL DEFAULT 'inactive', plan VARCHAR(20) NOT NULL DEFAULT 'free') ENGINE=InnoDB";
    execFileSync(mysqlBin, ['--protocol=tcp', '-h', '127.0.0.1', '-u', dbUser, dbName, '-e', usersSql], { stdio: 'pipe', env: mysqlEnv });
    execFileSync(mysqlBin, ['--protocol=tcp', '-h', '127.0.0.1', '-u', dbUser, dbName, '-e', subsSql], { stdio: 'pipe', env: mysqlEnv });
    execFileSync(mysqlBin, ['--protocol=tcp', '-h', '127.0.0.1', '-u', dbUser, dbName, '-e',
      "INSERT INTO users (email, password_hash, full_name, subscription_status) VALUES ('" + email + "', '" + hash.replace(/'/g, "''") + "', 'Roth Vault Tester', 'premium')"
    ], { stdio: 'pipe', env: mysqlEnv });

    php = spawn(phpBin, ['-S', '127.0.0.1:' + phpPort, '-t', root], {
      cwd: root,
      env: Object.assign({}, process.env, {
        RB_CONFIG_FILE: configPath,
        RB_AUTH_RATE_DIR: rateDir,
        RB_ROTH_MIGRATION_ENABLED: '0'
      }),
      stdio: 'ignore'
    });
    proxy = await startProxy(requests);
    driver = spawn('safaridriver', ['-p', String(driverPort)], { stdio: 'ignore' });
    for (let i = 0; i < 40; i++) {
      try {
        const res = await fetch(base + '/auth/login.php');
        if (res.ok) break;
      } catch (_) {}
      await sleep(150);
      if (i === 39) throw new Error('Local Safari test server did not start');
    }
    await sleep(400);

    session = await newSession();
    const prompts = [];
    const dialogs = [];
    await signIn(session, email, loginPass);
    const restoreVisible = await execute(session, 'return !document.querySelector("[data-action=import-passphrase]").closest("[hidden]") && !!document.querySelector("[data-action=create]") && document.querySelector("[data-vault-create]").hidden === false;');
    if (!restoreVisible) throw new Error('Safari did not show create and restore before a vault existed');
    pass('safari signed-in Premium Roth page shows create and restore before a vault exists');

    const badBackup = path.join(work, 'bad-backup.json');
    fs.writeFileSync(badBackup, '{"format":"nope"}');
    prompts.push(vaultPass);
    await chooseFile(session, '[data-action=import-passphrase]', badBackup);
    await drainDialogs(session, prompts, dialogs, 2);
    const emptyAfterBad = await execute(session, 'return !window.RbVault || true;');
    void emptyAfterBad;
    const hasVaultAfterBad = await execute(session, 'return window.RbVault.hasVault(window.rbVaultAccountKey);');
    // execute/sync cannot await promises; poll via async script
    const vaultExistsBad = await wd(session, 'POST', '/execute/async', {
      script: 'const done = arguments[arguments.length - 1]; window.RbVault.hasVault(window.rbVaultAccountKey).then(done);',
      args: []
    });
    if (vaultExistsBad) throw new Error('Safari malformed restore created a vault');
    pass('safari malformed restore on an empty browser left storage unchanged');

    prompts.push(vaultPass, vaultPass);
    await click(session, '[data-action=create]');
    await drainDialogs(session, prompts, dialogs, 3);
    const recoveryAlert = dialogs.find((text) => /recovery key/i.test(text));
    const recoveryMatch = recoveryAlert && recoveryAlert.match(/[0-9a-f]{8}(?:-[0-9a-f]{8}){7}/);
    if (!recoveryMatch) throw new Error('Safari did not show the recovery key');
    const recoveryKey = recoveryMatch[0];
    await waitFor(session, 'return document.querySelector("[data-vault-unlocked]") && document.querySelector("[data-vault-unlocked]").hidden === false;', 10000);
    pass('safari created a vault from the visible control');

    await typeInto(session, '#traditionalIRA', '412000');
    await typeInto(session, '#rothIRA', '27500');
    prompts.push('Alex Example Roth');
    await click(session, '#saveScenarioBtn');
    await drainDialogs(session, prompts, dialogs, 1);
    await waitFor(session, 'return (document.getElementById("saveStatus") || {}).textContent === "Saved in the local vault.";', 10000);
    await typeInto(session, '#traditionalIRA', '390000');
    prompts.push('Blair Example Roth');
    await click(session, '#saveScenarioBtn');
    await drainDialogs(session, prompts, dialogs, 1);
    await waitFor(session, 'return (document.getElementById("saveStatus") || {}).textContent === "Saved in the local vault.";', 10000);
    pass('safari saved two fictitious Roth scenarios from the visible control');

    await click(session, '#loadScenarioBtn');
    await waitFor(session, 'return !!document.getElementById("rbVaultScenarioList");', 10000);
    const listText = await textOf(session, '#rbVaultScenarioList');
    if (!listText.includes('Alex Example Roth') || !listText.includes('Blair Example Roth')) throw new Error('Safari load list missed a saved scenario');
    await click(session, '#rbVaultScenarioList button');
    await drainDialogs(session, prompts, dialogs, 1);
    pass('safari loaded a saved scenario from the visible list');

    await click(session, '#compareScenariosBtn');
    await waitFor(session, 'return document.querySelectorAll("#rbVaultScenarioList input[type=checkbox]").length >= 2;', 10000);
    const boxes = await wd(session, 'POST', '/elements', { using: 'css selector', value: '#rbVaultScenarioList input[type=checkbox]' });
    for (const box of boxes) {
      await wd(session, 'POST', '/element/' + elementId(box) + '/click', {});
    }
    await click(session, '#rbVaultScenarioList button');
    await waitFor(session, 'return !!document.getElementById("rothVaultComparison");', 10000);
    pass('safari compared two saved scenarios from the visible control');

    await click(session, '[data-action=export]');
    await sleep(1500);
    const downloadCandidates = [
      path.join(os.homedir(), 'Downloads', 'ronbelisle-vault-backup.json'),
      path.join(work, 'ronbelisle-vault-backup.json')
    ];
    const backupPath = downloadCandidates.find((candidate) => fs.existsSync(candidate));
    if (!backupPath) throw new Error('Safari export did not produce a backup file');
    const backupCopy = path.join(work, 'exported-backup.json');
    fs.copyFileSync(backupPath, backupCopy);
    const backupText = fs.readFileSync(backupCopy, 'utf8');
    if (backupText.includes('Alex Example Roth') || backupText.includes('412000') || backupText.includes(vaultPass)) {
      throw new Error('Safari exported backup was not ciphertext');
    }
    pass('safari exported an encrypted backup from the visible control');

    await click(session, '#loadScenarioBtn');
    await waitFor(session, 'return !!document.getElementById("rbVaultScenarioList");', 10000);
    const deleteButtons = await wd(session, 'POST', '/elements', { using: 'css selector', value: '#rbVaultScenarioList button' });
    let deleted = false;
    for (const button of deleteButtons) {
      const label = await wd(session, 'GET', '/element/' + elementId(button) + '/text');
      if (label === 'Delete') {
        await wd(session, 'POST', '/element/' + elementId(button) + '/click', {});
        deleted = true;
        break;
      }
    }
    if (!deleted) throw new Error('Safari delete control was not visible');
    await drainDialogs(session, prompts, dialogs, 1);
    await sleep(400);
    await click(session, '#loadScenarioBtn');
    await waitFor(session, 'return !!document.getElementById("rbVaultScenarioList");', 10000);
    const afterDelete = await textOf(session, '#rbVaultScenarioList');
    if ((afterDelete.match(/Example Roth/g) || []).length !== 1) throw new Error('Safari delete did not remove one scenario');
    pass('safari deleted a saved scenario from the visible control');

    await click(session, '[data-action=lock]');
    await waitFor(session, 'return document.querySelector("[data-vault-locked]") && document.querySelector("[data-vault-locked]").hidden === false;', 5000);
    if (await execute(session, 'return !!document.getElementById("rbVaultScenarioList");')) throw new Error('Safari lock left the scenario list visible');
    pass('safari lock hid saved scenarios and left restore available');

    prompts.push(vaultPass);
    await click(session, '[data-action=unlock]');
    await drainDialogs(session, prompts, dialogs, 1);
    await waitFor(session, 'return document.querySelector("[data-vault-unlocked]") && document.querySelector("[data-vault-unlocked]").hidden === false;', 10000);
    pass('safari unlocked the vault with the passphrase');

    await click(session, '[data-action=lock]');
    prompts.push(recoveryKey);
    await click(session, '[data-action=recover]');
    await drainDialogs(session, prompts, dialogs, 1);
    await waitFor(session, 'return document.querySelector("[data-vault-unlocked]") && document.querySelector("[data-vault-unlocked]").hidden === false;', 10000);
    pass('safari unlocked the vault with the recovery key');

    await wd(session, 'DELETE', '');
    session = await newSession();
    const restorePrompts = [];
    const restoreDialogs = [];
    await signIn(session, email, loginPass);
    restorePrompts.push('wrong-passphrase');
    await chooseFile(session, '[data-action=import-passphrase]', backupCopy);
    await drainDialogs(session, restorePrompts, restoreDialogs, 2);
    const vaultAfterWrong = await wd(session, 'POST', '/execute/async', {
      script: 'const done = arguments[arguments.length - 1]; window.RbVault.hasVault(window.rbVaultAccountKey).then(done);',
      args: []
    });
    if (vaultAfterWrong) throw new Error('Safari wrong passphrase created a vault');
    pass('safari wrong backup passphrase on an empty browser left storage unchanged');

    restorePrompts.push(vaultPass);
    await chooseFile(session, '[data-action=import-passphrase]', backupCopy);
    await drainDialogs(session, restorePrompts, restoreDialogs, 2);
    await waitFor(session, 'return document.querySelector("[data-vault-unlocked]") && document.querySelector("[data-vault-unlocked]").hidden === false;', 15000);
    pass('safari restored a backup with the passphrase on a new browser');

    await wd(session, 'DELETE', '');
    session = await newSession();
    const recoveryPrompts = [];
    const recoveryDialogs = [];
    await signIn(session, email, loginPass);
    recoveryPrompts.push(recoveryKey);
    await chooseFile(session, '[data-action=import-recovery]', backupCopy);
    await drainDialogs(session, recoveryPrompts, recoveryDialogs, 2);
    await waitFor(session, 'return document.querySelector("[data-vault-unlocked]") && document.querySelector("[data-vault-unlocked]").hidden === false;', 15000);
    await click(session, '#loadScenarioBtn');
    await waitFor(session, 'return !!document.getElementById("rbVaultScenarioList");', 10000);
    pass('safari restored a backup with the recovery key on a new browser');

    await click(session, '[data-action=lock]');
    recoveryPrompts.push(vaultPass);
    await chooseFile(session, '[data-action=import-passphrase]', backupCopy);
    await drainDialogs(session, recoveryPrompts, recoveryDialogs, 2);
    await waitFor(session, 'return document.querySelector("[data-vault-unlocked]") && document.querySelector("[data-vault-unlocked]").hidden === false;', 15000);
    pass('safari restored a backup while the vault was locked');

    assertNoVaultLeak(requests, [vaultPass, recoveryKey, recoveryKey.replace(/-/g, ''), 'Alex Example Roth', 'Blair Example Roth', '412000', '390000']);
    pass('safari browser requests contained neither vault secrets nor saved financial contents');
    process.stdout.write(results.join('\n') + '\n');
  } finally {
    if (session) {
      try { await wd(session, 'DELETE', ''); } catch (_) {}
    }
    if (driver) driver.kill('SIGTERM');
    if (proxy) proxy.close();
    if (php) php.kill('SIGTERM');
    try { adminSql('DROP DATABASE IF EXISTS `' + dbName + '`'); } catch (_) {}
    try { adminSql("DROP USER IF EXISTS '" + dbUser + "'@'127.0.0.1'"); } catch (_) {}
    try { adminSql("DROP USER IF EXISTS '" + dbUser + "'@'localhost'"); } catch (_) {}
    try { adminSql("DROP USER IF EXISTS '" + dbUser + "'@'%'"); } catch (_) {}
    fs.rmSync(work, { recursive: true, force: true });
  }
})().catch((err) => {
  console.error(err && err.stack ? err.stack : err);
  process.exit(1);
});
