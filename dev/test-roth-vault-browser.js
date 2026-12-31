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
  const launch = { headless: true, args: ['--no-sandbox'] };
  if (process.env.CHROME_PATH) launch.executablePath = process.env.CHROME_PATH;
  const browser = await chromium.launch(launch);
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

  const restoreContext = await browser.newContext();
  const restorePage = await restoreContext.newPage();
  await restorePage.goto('http://127.0.0.1:' + port + '/dev/roth-vault-concurrency.html');
  const exported = await restorePage.evaluate(async () => {
    RbVault.setAccount('user:900010');
    const created = await RbVault.createVault('user:900010', 'fictional-vault-pass');
    await RbVault.saveRecord('roth-conversion', 'Alex Example Roth', { traditionalIRA: '412000', rothIRA: '27500' });
    const backup = await RbVault.exportBackup();
    return { backup, recoveryKey: created.recoveryKey };
  });
  const emptyContext = await browser.newContext();
  const emptyPage = await emptyContext.newPage();
  await emptyPage.goto('http://127.0.0.1:' + port + '/dev/roth-vault-concurrency.html');
  const failed = await emptyPage.evaluate(async (payload) => {
    RbVault.setAccount('user:900010');
    let malformed = false;
    let wrong = false;
    try { await RbVault.importBackup({ format: 'nope' }, 'fictional-vault-pass'); } catch (_) { malformed = true; }
    try { await RbVault.importBackup(payload.backup, 'wrong-passphrase'); } catch (_) { wrong = true; }
    const stored = await RbVault.inspectStored('user:900010');
    return { malformed, wrong, created: !!stored };
  }, exported);
  if (!failed.malformed || !failed.wrong || failed.created) {
    throw new Error('Failed restore changed empty storage');
  }
  const corrupt = JSON.parse(JSON.stringify(exported.backup));
  corrupt.vault.records[0].ciphertext = 'AAAA';
  const corruptFailed = await emptyPage.evaluate(async (payload) => {
    RbVault.setAccount('user:900010');
    let failed = false;
    try { await RbVault.importBackup(payload, 'fictional-vault-pass'); } catch (_) { failed = true; }
    return { failed, created: !!(await RbVault.inspectStored('user:900010')) };
  }, corrupt);
  if (!corruptFailed.failed || corruptFailed.created) {
    throw new Error('Unreadable backup created a vault');
  }
  const restored = await emptyPage.evaluate(async (payload) => {
    RbVault.setAccount('user:900010');
    const result = await RbVault.importBackup(payload.backup, payload.recoveryKey, { recovery: true });
    const records = await RbVault.listRecords('roth-conversion');
    return { result, count: records.length, balance: records[0] && records[0].data.traditionalIRA };
  }, exported);
  if (!restored.result.restoredVault || restored.count !== 1 || restored.balance !== '412000') {
    throw new Error('Recovery restore did not reopen the fictitious scenario');
  }

  const lockedContext = await browser.newContext();
  const lockedPage = await lockedContext.newPage();
  await lockedPage.goto('http://127.0.0.1:' + port + '/dev/roth-vault-concurrency.html');
  const lockedMerge = await lockedPage.evaluate(async (payload) => {
    RbVault.setAccount('user:900010');
    await RbVault.createVault('user:900010', 'destination-vault-pass');
    await RbVault.saveRecord('roth-conversion', 'Destination Roth', { traditionalIRA: '1000' });
    RbVault.lock();
    let wrongBackup = false;
    try { await RbVault.importBackup(payload.backup, 'wrong-passphrase'); } catch (err) { wrongBackup = err && err.code === 'backup_credentials'; }
    const afterWrong = await RbVault.inspectStored('user:900010');
    let needsDestination = false;
    try { await RbVault.importBackup(payload.backup, 'fictional-vault-pass'); } catch (err) { needsDestination = err && err.code === 'destination_locked'; }
    const merged = await RbVault.importBackup(payload.backup, 'fictional-vault-pass', { destinationSecret: 'destination-vault-pass' });
    const records = await RbVault.listRecords('roth-conversion');
    RbVault.lock();
    let oldPassFailed = false;
    try { await RbVault.unlock('user:900010', 'fictional-vault-pass'); } catch (_) { oldPassFailed = true; }
    await RbVault.unlock('user:900010', 'destination-vault-pass');
    return {
      wrongBackup,
      unchangedAfterWrong: afterWrong && afterWrong.records.length === 1,
      needsDestination,
      added: merged.added,
      names: records.map((record) => record.name).sort(),
      oldPassFailed
    };
  }, exported);
  if (!lockedMerge.wrongBackup || !lockedMerge.unchangedAfterWrong || !lockedMerge.needsDestination || lockedMerge.added !== 1 || !lockedMerge.oldPassFailed || lockedMerge.names.join(',') !== 'Alex Example Roth,Destination Roth') {
    throw new Error('Locked restore did not keep destination credentials and records');
  }

  const concurrentContext = await browser.newContext();
  const pageA = await concurrentContext.newPage();
  const pageB = await concurrentContext.newPage();
  await pageA.goto('http://127.0.0.1:' + port + '/dev/roth-vault-concurrency.html');
  await pageB.goto('http://127.0.0.1:' + port + '/dev/roth-vault-concurrency.html');
  await pageA.evaluate(async () => {
    RbVault.setAccount('user:900020');
    await RbVault.createVault('user:900020', 'fictional-vault-pass');
    await RbVault.saveRecord('roth-conversion', 'Original', { traditionalIRA: '100000' });
  });
  await Promise.all([
    pageA.evaluate(async () => {
      RbVault.setAccount('user:900020');
      await RbVault.unlock('user:900020', 'fictional-vault-pass');
      await RbVault.saveRecord('roth-conversion', 'Concurrent A', { traditionalIRA: '111111' });
    }),
    pageB.evaluate(async () => {
      RbVault.setAccount('user:900020');
      await RbVault.unlock('user:900020', 'fictional-vault-pass');
      await RbVault.saveRecord('roth-conversion', 'Concurrent B', { traditionalIRA: '222222' });
    })
  ]);
  const names = await pageA.evaluate(async () => {
    RbVault.setAccount('user:900020');
    await RbVault.unlock('user:900020', 'fictional-vault-pass');
    const records = await RbVault.listRecords('roth-conversion');
    return records.map((record) => record.name);
  });
  if (!names.includes('Original') || !names.includes('Concurrent A') || !names.includes('Concurrent B')) {
    throw new Error('Concurrent saves lost a record: ' + names.join(', '));
  }

  const deleteIds = await pageA.evaluate(async () => {
    RbVault.setAccount('user:900020');
    await RbVault.unlock('user:900020', 'fictional-vault-pass');
    const records = await RbVault.listRecords('roth-conversion');
    return {
      a: records.find((record) => record.name === 'Concurrent A').id,
      b: records.find((record) => record.name === 'Concurrent B').id
    };
  });
  await Promise.all([
    pageA.evaluate(async (id) => {
      RbVault.setAccount('user:900020');
      await RbVault.unlock('user:900020', 'fictional-vault-pass');
      await RbVault.deleteRecord(id);
    }, deleteIds.a),
    pageB.evaluate(async (id) => {
      RbVault.setAccount('user:900020');
      await RbVault.unlock('user:900020', 'fictional-vault-pass');
      await RbVault.deleteRecord(id);
    }, deleteIds.b)
  ]);
  const afterDelete = await pageA.evaluate(async () => {
    RbVault.setAccount('user:900020');
    await RbVault.unlock('user:900020', 'fictional-vault-pass');
    return (await RbVault.listRecords('roth-conversion')).map((record) => record.name);
  });
  if (afterDelete.length !== 1 || afterDelete[0] !== 'Original') {
    throw new Error('Concurrent deletes lost the remaining record: ' + afterDelete.join(', '));
  }

  const importSource = await restorePage.evaluate(async () => {
    RbVault.setAccount('user:900030');
    await RbVault.createVault('user:900030', 'fictional-vault-pass');
    await RbVault.saveRecord('roth-conversion', 'Import One', { traditionalIRA: '310001' });
    const first = await RbVault.exportBackup();
    await RbVault.saveRecord('roth-conversion', 'Import Two', { traditionalIRA: '310002' });
    const second = await RbVault.exportBackup();
    return { first, second };
  });
  const importContext = await browser.newContext();
  const importA = await importContext.newPage();
  const importB = await importContext.newPage();
  await importA.goto('http://127.0.0.1:' + port + '/dev/roth-vault-concurrency.html');
  await importB.goto('http://127.0.0.1:' + port + '/dev/roth-vault-concurrency.html');
  await importA.evaluate(async () => {
    RbVault.setAccount('user:900030');
    await RbVault.createVault('user:900030', 'destination-vault-pass');
  });
  await Promise.all([
    importA.evaluate(async (backup) => {
      RbVault.setAccount('user:900030');
      await RbVault.unlock('user:900030', 'destination-vault-pass');
      await RbVault.importBackup(backup, 'fictional-vault-pass');
    }, importSource.first),
    importB.evaluate(async (backup) => {
      RbVault.setAccount('user:900030');
      await RbVault.unlock('user:900030', 'destination-vault-pass');
      await RbVault.importBackup(backup, 'fictional-vault-pass');
    }, importSource.second)
  ]);
  const importedNames = await importA.evaluate(async () => {
    RbVault.setAccount('user:900030');
    await RbVault.unlock('user:900030', 'destination-vault-pass');
    return (await RbVault.listRecords('roth-conversion')).map((record) => record.name).sort();
  });
  if (!importedNames.includes('Import One') || !importedNames.includes('Import Two')) {
    throw new Error('Concurrent imports lost a record: ' + importedNames.join(', '));
  }

  const createContext = await browser.newContext();
  const createA = await createContext.newPage();
  const createB = await createContext.newPage();
  await createA.goto('http://127.0.0.1:' + port + '/dev/roth-vault-concurrency.html');
  await createB.goto('http://127.0.0.1:' + port + '/dev/roth-vault-concurrency.html');
  const createResults = await Promise.all([
    createA.evaluate(async () => {
      RbVault.setAccount('user:900040');
      try {
        await RbVault.createVault('user:900040', 'fictional-vault-pass');
        return 'created';
      } catch (_) {
        return 'rejected';
      }
    }),
    createB.evaluate(async () => {
      RbVault.setAccount('user:900040');
      try {
        await RbVault.createVault('user:900040', 'other-fictional-pass');
        return 'created';
      } catch (_) {
        return 'rejected';
      }
    })
  ]);
  const createdCount = createResults.filter((result) => result === 'created').length;
  const storedCreate = await createA.evaluate(async () => {
    const doc = await RbVault.inspectStored('user:900040');
    return !!doc;
  });
  if (createdCount !== 1 || !storedCreate) {
    throw new Error('Concurrent vault creation did not keep a single vault: ' + createResults.join(', '));
  }

  const cancelContext = await browser.newContext();
  const cancelPage = await cancelContext.newPage();
  await cancelPage.goto('http://127.0.0.1:' + port + '/dev/roth-vault-concurrency.html');
  const cancelNotes = await cancelPage.evaluate(async () => {
    const notes = [];
    function check(cond, label) {
      if (!cond) throw new Error(label);
      notes.push(label);
    }
    async function pauseAt(label, start) {
      let release;
      let reached;
      const paused = new Promise((resolve) => { reached = resolve; });
      const held = new Promise((resolve) => { release = resolve; });
      window.__rbVaultTestGate = async (name) => {
        if (name === label) {
          reached();
          await held;
        }
      };
      const pending = start().then(
        (value) => ({ ok: true, value }),
        (err) => ({ ok: false, code: err && err.code, message: err && err.message })
      );
      await paused;
      return {
        finish: async () => {
          window.__rbVaultTestGate = null;
          release();
          return pending;
        }
      };
    }
    function snapshot() {
      const current = RbVault.state();
      return { accountKey: current.accountKey, unlocked: current.unlocked, recordCount: current.recordCount };
    }

    RbVault.setAccount('user:900050');
    const created = await RbVault.createVault('user:900050', 'fictional-vault-pass');
    await RbVault.saveRecord('roth-conversion', 'Alex Example Roth', { traditionalIRA: '412000' });
    const backup = await RbVault.exportBackup();
    RbVault.lock();

    let paused = await pauseAt('before-unlock-apply', () => RbVault.unlock('user:900050', 'fictional-vault-pass'));
    RbVault.lock();
    let finished = await paused.finish();
    let now = snapshot();
    check(!finished.ok && finished.code === 'cancelled', 'paused unlock is cancelled by lock');
    check(!now.unlocked && now.recordCount === 0 && now.accountKey === 'user:900050', 'lock during unlock leaves the vault locked');

    paused = await pauseAt('before-unlock-apply', () => RbVault.unlock('user:900050', 'fictional-vault-pass'));
    RbVault.setAccount('user:900051');
    finished = await paused.finish();
    now = snapshot();
    check(!finished.ok && finished.code === 'cancelled', 'paused unlock is cancelled by account switch');
    check(!now.unlocked && now.recordCount === 0 && now.accountKey === 'user:900051', 'account switch during unlock keeps the new account locked');

    RbVault.setAccount('user:900050');
    paused = await pauseAt('before-unlock-apply', () => RbVault.unlockWithRecovery('user:900050', created.recoveryKey));
    const channel = new BroadcastChannel('rb-vault-lock');
    channel.postMessage({ type: 'lock' });
    channel.close();
    await new Promise((resolve) => setTimeout(resolve, 50));
    finished = await paused.finish();
    now = snapshot();
    check(!finished.ok && finished.code === 'cancelled', 'paused recovery is cancelled by logout lock');
    check(!now.unlocked && now.recordCount === 0, 'logout lock during recovery leaves the vault locked');

    paused = await pauseAt('before-unlock-apply', () => RbVault.unlockWithRecovery('user:900050', created.recoveryKey));
    RbVault.setAccount('user:900051');
    finished = await paused.finish();
    now = snapshot();
    check(!finished.ok && finished.code === 'cancelled', 'paused recovery is cancelled by account switch');
    check(!now.unlocked && now.recordCount === 0 && now.accountKey === 'user:900051', 'account switch during recovery keeps the new account locked');

    RbVault.setAccount('user:900052');
    paused = await pauseAt('before-create-apply', () => RbVault.createVault('user:900052', 'fictional-vault-pass'));
    RbVault.lock();
    finished = await paused.finish();
    now = snapshot();
    check(!finished.ok && finished.code === 'cancelled', 'paused creation is cancelled by lock');
    check(!now.unlocked && now.recordCount === 0 && now.accountKey === 'user:900052', 'lock during creation leaves the vault locked');

    RbVault.setAccount('user:900053');
    paused = await pauseAt('before-create-apply', () => RbVault.createVault('user:900053', 'fictional-vault-pass'));
    RbVault.setAccount('user:900051');
    finished = await paused.finish();
    now = snapshot();
    check(!finished.ok && finished.code === 'cancelled', 'paused creation is cancelled by account switch');
    check(!now.unlocked && now.recordCount === 0 && now.accountKey === 'user:900051', 'account switch during creation keeps the new account locked');

    RbVault.setAccount('user:900050');
    paused = await pauseAt('before-unlock-apply', () => RbVault.importBackup(backup, 'fictional-vault-pass'));
    RbVault.lock();
    finished = await paused.finish();
    now = snapshot();
    check(!finished.ok && finished.code === 'cancelled', 'paused restore is cancelled by lock');
    check(!now.unlocked && now.recordCount === 0 && now.accountKey === 'user:900050', 'lock during restore leaves the vault locked');

    paused = await pauseAt('before-unlock-apply', () => RbVault.importBackup(backup, 'fictional-vault-pass'));
    RbVault.setAccount('user:900051');
    finished = await paused.finish();
    now = snapshot();
    check(!finished.ok && finished.code === 'cancelled', 'paused restore is cancelled by account switch');
    check(!now.unlocked && now.recordCount === 0 && now.accountKey === 'user:900051', 'account switch during restore keeps the new account locked');

    RbVault.setAccount('user:900050');
    await RbVault.unlock('user:900050', 'fictional-vault-pass');
    paused = await pauseAt('before-records-apply', () => RbVault.saveRecord('roth-conversion', 'Blair Example Roth', { traditionalIRA: '390000' }));
    RbVault.lock();
    finished = await paused.finish();
    now = snapshot();
    check(!finished.ok && finished.code === 'cancelled', 'paused save is cancelled by lock');
    check(!now.unlocked && now.recordCount === 0, 'lock during save does not restore decrypted records');

    const listed = await RbVault.listRecords('roth-conversion').then(() => true, () => false);
    check(!listed, 'cancelled operations leave saved records hidden');
    return { notes, backup };
  });
  if (!cancelNotes || !Array.isArray(cancelNotes.notes) || cancelNotes.notes.length < 16) {
    throw new Error('Cancellation tests failed: ' + JSON.stringify(cancelNotes));
  }

  const emptyRestoreContext = await browser.newContext();
  const emptyRestorePage = await emptyRestoreContext.newPage();
  await emptyRestorePage.goto('http://127.0.0.1:' + port + '/dev/roth-vault-concurrency.html');
  const emptyRestoreNotes = await emptyRestorePage.evaluate(async (backup) => {
    const notes = [];
    function check(cond, label) {
      if (!cond) throw new Error(label);
      notes.push(label);
    }
    let release;
    let reached;
    const paused = new Promise((resolve) => { reached = resolve; });
    const held = new Promise((resolve) => { release = resolve; });
    window.__rbVaultTestGate = async (name) => {
      if (name === 'before-restore-apply') {
        reached();
        await held;
      }
    };
    RbVault.setAccount('user:900050');
    const pending = RbVault.importBackup(backup, 'fictional-vault-pass').then(
      () => ({ ok: true }),
      (err) => ({ ok: false, code: err && err.code })
    );
    await paused;
    RbVault.setAccount('user:900051');
    window.__rbVaultTestGate = null;
    release();
    const finished = await pending;
    const now = RbVault.state();
    check(!finished.ok && finished.code === 'cancelled', 'paused empty-browser restore is cancelled by account switch');
    check(!now.unlocked && now.recordCount === 0 && now.accountKey === 'user:900051', 'account switch during empty-browser restore keeps the new account locked');
    return notes;
  }, cancelNotes.backup);
  if (!Array.isArray(emptyRestoreNotes) || emptyRestoreNotes.length < 2) {
    throw new Error('Empty-browser restore cancellation failed: ' + JSON.stringify(emptyRestoreNotes));
  }

  const unsupported = await browser.newPage();
  await unsupported.goto('http://127.0.0.1:' + port + '/dev/roth-vault-unsupported.html');
  const unsupportedStatus = await unsupported.textContent('#status');
  if (unsupportedStatus !== 'unsupported') throw new Error('Missing hash-wasm was not reported as unsupported');

  await browser.close();
  server.close();
  process.stdout.write(log + '\nPASS Chrome vault harness\nPASS failed restore leaves storage empty\nPASS unreadable backup leaves storage empty\nPASS recovery restore on empty browser\nPASS locked restore keeps destination credentials\nPASS concurrent saves preserve both records\nPASS concurrent deletes preserve the remaining record\nPASS concurrent imports preserve both records\nPASS concurrent vault creation keeps one vault\n' + cancelNotes.notes.concat(emptyRestoreNotes).map((line) => 'PASS ' + line).join('\n') + '\nPASS missing library support\n');
})().catch((err) => {
  console.error(err);
  server.close();
  process.exit(1);
});
