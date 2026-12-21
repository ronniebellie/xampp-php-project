/* Local encrypted vault. AES-256-GCM via Web Crypto. Argon2id via pinned hash-wasm. */
(function (global) {
  'use strict';

  var FORMAT = 1;
  var DB_NAME = 'rb-financial-vault';
  var STORE = 'vaults';
  var IDLE_MS = 15 * 60 * 1000;
  var KDF = { name: 'argon2id', memorySize: 19456, iterations: 2, parallelism: 1, hashLength: 32 };
  var CHANNEL = 'rb-vault-lock';

  var state = {
    accountKey: '',
    vaultKey: null,
    idleMs: IDLE_MS,
    idleTimer: null,
    lastActivityAt: 0,
    listeners: [],
    records: [],
    epoch: 0
  };

  function bytesToB64(bytes) {
    var bin = '';
    var arr = bytes instanceof Uint8Array ? bytes : new Uint8Array(bytes);
    for (var i = 0; i < arr.length; i++) bin += String.fromCharCode(arr[i]);
    return btoa(bin);
  }

  function b64ToBytes(text) {
    var bin = atob(text);
    var out = new Uint8Array(bin.length);
    for (var i = 0; i < bin.length; i++) out[i] = bin.charCodeAt(i);
    return out;
  }

  function utf8(text) {
    return new TextEncoder().encode(text);
  }

  function fromUtf8(bytes) {
    return new TextDecoder().decode(bytes);
  }

  function randomBytes(length) {
    var out = new Uint8Array(length);
    crypto.getRandomValues(out);
    return out;
  }

  function supported() {
    return !!(global.crypto && crypto.subtle && global.indexedDB && global.hashwasm && typeof global.hashwasm.argon2id === 'function');
  }

  function openDb() {
    return new Promise(function (resolve, reject) {
      var req = indexedDB.open(DB_NAME, 1);
      req.onupgradeneeded = function () {
        var db = req.result;
        if (!db.objectStoreNames.contains(STORE)) db.createObjectStore(STORE, { keyPath: 'accountKey' });
      };
      req.onsuccess = function () { resolve(req.result); };
      req.onerror = function () { reject(req.error || new Error('Vault storage unavailable')); };
    });
  }

  function idbReq(request) {
    return new Promise(function (resolve, reject) {
      request.onsuccess = function () { resolve(request.result); };
      request.onerror = function () { reject(request.error || new Error('Vault storage failed')); };
    });
  }

  async function readVault(accountKey) {
    var db = await openDb();
    try {
      return await idbReq(db.transaction(STORE, 'readonly').objectStore(STORE).get(accountKey));
    } finally {
      db.close();
    }
  }

  async function writeVault(doc) {
    var db = await openDb();
    try {
      await idbReq(db.transaction(STORE, 'readwrite').objectStore(STORE).put(doc));
    } finally {
      db.close();
    }
  }

  function vaultError(message, code) {
    var err = new Error(message);
    err.code = code;
    return err;
  }

  async function withStore(mode, fn) {
    var db = await openDb();
    try {
      return await new Promise(function (resolve, reject) {
        var tx = db.transaction(STORE, mode);
        var store = tx.objectStore(STORE);
        var failure = null;
        function fail(err) {
          if (!failure) failure = err || new Error('Vault storage failed');
        }
        tx.oncomplete = function () {
          if (failure) reject(failure);
          else resolve();
        };
        tx.onerror = function () { fail(tx.error || new Error('Vault storage failed')); };
        tx.onabort = function () {
          reject(failure || tx.error || new Error('Vault storage failed'));
        };
        try {
          fn(store, fail);
        } catch (err) {
          fail(err);
          try { tx.abort(); } catch (_) {}
        }
      });
    } finally {
      db.close();
    }
  }

  async function withAccountLock(accountKey, fn) {
    if (global.navigator && navigator.locks && typeof navigator.locks.request === 'function') {
      return navigator.locks.request('rb-vault:' + accountKey, { mode: 'exclusive' }, function () {
        return fn();
      });
    }
    return fn();
  }

  function revisionOf(doc) {
    return doc && typeof doc.revision === 'number' ? doc.revision : 0;
  }

  async function commitVault(doc, expectedRevision) {
    await withStore('readwrite', function (store, fail) {
      var req = store.get(doc.accountKey);
      req.onsuccess = function () {
        if (revisionOf(req.result) !== expectedRevision) {
          fail(vaultError('Vault changed in another tab.', 'conflict'));
          return;
        }
        doc.revision = expectedRevision + 1;
        store.put(doc);
      };
      req.onerror = function () { fail(req.error || new Error('Vault storage failed')); };
    });
  }

  async function insertVaultIfAbsent(doc) {
    await withStore('readwrite', function (store, fail) {
      var req = store.get(doc.accountKey);
      req.onsuccess = function () {
        if (req.result) {
          fail(vaultError('A vault already exists for this account on this browser.', 'exists'));
          return;
        }
        store.put(doc);
      };
      req.onerror = function () { fail(req.error || new Error('Vault storage failed')); };
    });
  }

  async function mutateVault(accountKey, mutator) {
    return withAccountLock(accountKey, async function () {
      var attempt = 0;
      while (attempt < 8) {
        attempt++;
        var current = await readVault(accountKey);
        var expected = revisionOf(current);
        var next = await mutator(current);
        try {
          await commitVault(next, expected);
          return next;
        } catch (err) {
          if (!err || err.code !== 'conflict' || attempt === 8) throw err;
        }
      }
      throw new Error('Vault changed in another tab.');
    });
  }

  async function importKey(raw) {
    return crypto.subtle.importKey('raw', raw, 'AES-GCM', false, ['encrypt', 'decrypt']);
  }

  async function derivePassphraseKey(passphrase, saltBytes) {
    var hash = await global.hashwasm.argon2id({
      password: passphrase,
      salt: saltBytes,
      parallelism: KDF.parallelism,
      iterations: KDF.iterations,
      memorySize: KDF.memorySize,
      hashLength: KDF.hashLength,
      outputType: 'binary'
    });
    return importKey(hash);
  }

  async function encryptBytes(key, plaintext, aadText) {
    var iv = randomBytes(12);
    var cipher = await crypto.subtle.encrypt(
      { name: 'AES-GCM', iv: iv, additionalData: utf8(aadText) },
      key,
      plaintext
    );
    return { iv: bytesToB64(iv), ciphertext: bytesToB64(cipher) };
  }

  async function decryptBytes(key, packed, aadText) {
    var plain = await crypto.subtle.decrypt(
      { name: 'AES-GCM', iv: b64ToBytes(packed.iv), additionalData: utf8(aadText) },
      key,
      b64ToBytes(packed.ciphertext)
    );
    return new Uint8Array(plain);
  }

  function aad(accountKey, label) {
    return 'rb-vault-v' + FORMAT + '|' + accountKey + '|' + label;
  }

  function notify() {
    state.listeners.forEach(function (fn) {
      try { fn(publicState()); } catch (_) {}
    });
  }

  function idleExpired() {
    return !!(state.vaultKey && state.lastActivityAt && (Date.now() - state.lastActivityAt >= state.idleMs));
  }

  function publicState() {
    checkIdle();
    return {
      supported: supported(),
      accountKey: state.accountKey,
      unlocked: !!state.vaultKey,
      recordCount: state.records.length
    };
  }

  function clearIdle() {
    if (state.idleTimer) {
      clearTimeout(state.idleTimer);
      state.idleTimer = null;
    }
  }

  function scheduleIdle() {
    clearIdle();
    if (!state.vaultKey) return;
    var remaining = state.idleMs - (Date.now() - state.lastActivityAt);
    if (remaining <= 0) {
      lock('idle');
      return;
    }
    state.idleTimer = setTimeout(function () {
      state.idleTimer = null;
      if (idleExpired()) lock('idle');
      else scheduleIdle();
    }, remaining);
  }

  function touch() {
    if (!state.vaultKey) return;
    if (idleExpired()) {
      lock('idle');
      return;
    }
    state.lastActivityAt = Date.now();
    scheduleIdle();
  }

  function checkIdle() {
    if (!idleExpired()) return false;
    lock('idle');
    return true;
  }

  function wipeKey() {
    state.vaultKey = null;
    state.records = [];
    state.lastActivityAt = 0;
    clearIdle();
  }

  function lock(reason) {
    var wasUnlocked = !!state.vaultKey;
    state.epoch += 1;
    wipeKey();
    if (wasUnlocked || reason) notify();
    return reason || 'lock';
  }

  function beginOperation(accountKey) {
    if (accountKey && state.accountKey && state.accountKey !== accountKey) {
      throw vaultError('The vault operation was cancelled.', 'cancelled');
    }
    return { epoch: state.epoch, accountKey: accountKey || state.accountKey };
  }

  function assertOperation(operation) {
    if (!operation || state.epoch !== operation.epoch) {
      throw vaultError('The vault operation was cancelled.', 'cancelled');
    }
    if (state.accountKey && state.accountKey !== operation.accountKey) {
      throw vaultError('The vault operation was cancelled.', 'cancelled');
    }
  }

  async function checkpoint(label) {
    if (typeof global.__rbVaultTestGate === 'function') {
      await global.__rbVaultTestGate(label);
    }
  }

  var lockBroadcastNonce = '';

  function broadcastLock() {
    try {
      lockBroadcastNonce = String(Date.now()) + ':' + String(Math.random());
      var channel = new BroadcastChannel(CHANNEL);
      channel.postMessage({ type: 'lock', accountKey: state.accountKey, nonce: lockBroadcastNonce });
      channel.close();
    } catch (_) {}
  }

  async function requireUnlocked() {
    checkIdle();
    if (!state.vaultKey) throw new Error('Unlock the vault first.');
  }

  async function decryptRecord(vaultKey, accountKey, record) {
    var plain = await decryptBytes(vaultKey, record, aad(accountKey, 'record:' + record.id));
    var parsed = JSON.parse(fromUtf8(plain));
    return {
      id: record.id,
      name: parsed.name,
      calculatorType: parsed.calculatorType,
      data: parsed.data,
      updatedAt: record.updatedAt
    };
  }

  async function encryptRecord(vaultKey, accountKey, record) {
    var payload = utf8(JSON.stringify({
      name: record.name,
      calculatorType: record.calculatorType,
      data: record.data
    }));
    var packed = await encryptBytes(vaultKey, payload, aad(accountKey, 'record:' + record.id));
    return {
      id: record.id,
      iv: packed.iv,
      ciphertext: packed.ciphertext,
      updatedAt: record.updatedAt || new Date().toISOString()
    };
  }

  async function loadDecrypted(doc, vaultKey) {
    var out = [];
    for (var i = 0; i < doc.records.length; i++) {
      out.push(await decryptRecord(vaultKey, doc.accountKey, doc.records[i]));
    }
    out.sort(function (a, b) { return String(b.updatedAt).localeCompare(String(a.updatedAt)); });
    return out;
  }

  function formatRecoveryKey(bytes) {
    var hex = Array.from(bytes).map(function (b) { return b.toString(16).padStart(2, '0'); }).join('');
    return hex.match(/.{1,8}/g).join('-');
  }

  function parseRecoveryKey(text) {
    var hex = String(text || '').toLowerCase().replace(/[^0-9a-f]/g, '');
    if (hex.length !== 64) throw new Error('Recovery key must be 64 hexadecimal characters.');
    var out = new Uint8Array(32);
    for (var i = 0; i < 32; i++) out[i] = parseInt(hex.slice(i * 2, i * 2 + 2), 16);
    return out;
  }

  async function createVault(accountKey, passphrase) {
    if (!supported()) throw new Error('This browser cannot open the encrypted vault.');
    if (!accountKey) throw new Error('Sign in before creating a vault.');
    if (!passphrase || passphrase.length < 10) throw new Error('Use a vault passphrase of at least 10 characters.');
    var operation = beginOperation(accountKey);
    var vaultRaw = randomBytes(32);
    var recoveryRaw = randomBytes(32);
    var salt = randomBytes(16);
    try {
      var passKey = await derivePassphraseKey(passphrase, salt);
      assertOperation(operation);
      var recoveryKey = await importKey(recoveryRaw);
      assertOperation(operation);
      var doc = {
        format: FORMAT,
        revision: 1,
        accountKey: accountKey,
        kdf: Object.assign({}, KDF, { salt: bytesToB64(salt) }),
        wrappedByPassphrase: await encryptBytes(passKey, vaultRaw, aad(accountKey, 'wrap-passphrase')),
        wrappedByRecovery: await encryptBytes(recoveryKey, vaultRaw, aad(accountKey, 'wrap-recovery')),
        records: [],
        updatedAt: new Date().toISOString()
      };
      assertOperation(operation);
      await withAccountLock(accountKey, async function () {
        assertOperation(operation);
        await insertVaultIfAbsent(doc);
      });
      var vaultKey = await importKey(vaultRaw);
      await checkpoint('before-create-apply');
      assertOperation(operation);
      state.accountKey = accountKey;
      state.vaultKey = vaultKey;
      state.records = [];
      touch();
      notify();
      return { recoveryKey: formatRecoveryKey(recoveryRaw) };
    } finally {
      vaultRaw.fill(0);
    }
  }

  async function unlockWithRaw(accountKey, vaultRaw, operation) {
    operation = operation || beginOperation(accountKey);
    try {
      var doc = await readVault(accountKey);
      assertOperation(operation);
      if (!doc) throw new Error('No vault exists for this account on this browser.');
      var vaultKey = await importKey(vaultRaw);
      assertOperation(operation);
      var records = await loadDecrypted(doc, vaultKey);
      await checkpoint('before-unlock-apply');
      assertOperation(operation);
      state.accountKey = accountKey;
      state.vaultKey = vaultKey;
      state.records = records;
      touch();
      notify();
    } finally {
      vaultRaw.fill(0);
    }
  }

  async function unlock(accountKey, passphrase) {
    if (!supported()) throw new Error('This browser cannot open the encrypted vault.');
    var operation = beginOperation(accountKey);
    var doc = await readVault(accountKey);
    assertOperation(operation);
    if (!doc) throw new Error('No vault exists for this account on this browser.');
    var passKey = await derivePassphraseKey(passphrase, b64ToBytes(doc.kdf.salt));
    assertOperation(operation);
    var vaultRaw;
    try {
      vaultRaw = await decryptBytes(passKey, doc.wrappedByPassphrase, aad(accountKey, 'wrap-passphrase'));
    } catch (_) {
      throw new Error('The vault passphrase is incorrect.');
    }
    await unlockWithRaw(accountKey, vaultRaw, operation);
  }

  async function unlockWithRecovery(accountKey, recoveryText) {
    if (!supported()) throw new Error('This browser cannot open the encrypted vault.');
    var operation = beginOperation(accountKey);
    var doc = await readVault(accountKey);
    assertOperation(operation);
    if (!doc) throw new Error('No vault exists for this account on this browser.');
    var recoveryKey = await importKey(parseRecoveryKey(recoveryText));
    assertOperation(operation);
    var vaultRaw;
    try {
      vaultRaw = await decryptBytes(recoveryKey, doc.wrappedByRecovery, aad(accountKey, 'wrap-recovery'));
    } catch (_) {
      throw new Error('The recovery key is incorrect.');
    }
    await unlockWithRaw(accountKey, vaultRaw, operation);
  }

  async function changePassphrase(currentPassphrase, nextPassphrase) {
    await requireUnlocked();
    var operation = beginOperation(state.accountKey);
    var accountKey = state.accountKey;
    if (!nextPassphrase || nextPassphrase.length < 10) throw new Error('Use a vault passphrase of at least 10 characters.');
    await mutateVault(accountKey, async function (doc) {
      assertOperation(operation);
      if (!doc) throw new Error('No vault exists for this account on this browser.');
      var currentKey = await derivePassphraseKey(currentPassphrase, b64ToBytes(doc.kdf.salt));
      assertOperation(operation);
      var vaultRaw;
      try {
        vaultRaw = await decryptBytes(currentKey, doc.wrappedByPassphrase, aad(accountKey, 'wrap-passphrase'));
      } catch (_) {
        throw new Error('The current vault passphrase is incorrect.');
      }
      var salt = randomBytes(16);
      var nextKey = await derivePassphraseKey(nextPassphrase, salt);
      assertOperation(operation);
      doc.kdf = Object.assign({}, KDF, { salt: bytesToB64(salt) });
      doc.wrappedByPassphrase = await encryptBytes(nextKey, vaultRaw, aad(accountKey, 'wrap-passphrase'));
      doc.updatedAt = new Date().toISOString();
      vaultRaw.fill(0);
      return doc;
    });
    assertOperation(operation);
  }

  async function listRecords(calculatorType) {
    await requireUnlocked();
    var operation = beginOperation(state.accountKey);
    assertOperation(operation);
    if (!state.vaultKey) throw new Error('Unlock the vault first.');
    return state.records.filter(function (record) {
      return !calculatorType || record.calculatorType === calculatorType;
    }).map(function (record) {
      return { id: record.id, name: record.name, calculatorType: record.calculatorType, data: record.data, updatedAt: record.updatedAt };
    });
  }

  async function saveRecord(calculatorType, name, data) {
    await requireUnlocked();
    var operation = beginOperation(state.accountKey);
    var accountKey = state.accountKey;
    var vaultKey = state.vaultKey;
    var trimmed = String(name || '').trim();
    if (!trimmed || trimmed.length > 255) throw new Error('Scenario name must be 1–255 characters.');
    var record = {
      id: bytesToB64(randomBytes(16)).replace(/[+/=]/g, ''),
      name: trimmed,
      calculatorType: calculatorType,
      data: data,
      updatedAt: new Date().toISOString()
    };
    var doc = await mutateVault(accountKey, async function (current) {
      assertOperation(operation);
      if (!current) throw new Error('No vault exists for this account on this browser.');
      current.records.push(await encryptRecord(vaultKey, accountKey, record));
      assertOperation(operation);
      current.updatedAt = record.updatedAt;
      return current;
    });
    var records = await loadDecrypted(doc, vaultKey);
    await checkpoint('before-records-apply');
    assertOperation(operation);
    state.records = records;
    notify();
    return record.id;
  }

  async function deleteRecord(id) {
    await requireUnlocked();
    var operation = beginOperation(state.accountKey);
    var accountKey = state.accountKey;
    var vaultKey = state.vaultKey;
    var doc = await mutateVault(accountKey, async function (current) {
      assertOperation(operation);
      if (!current) throw new Error('No vault exists for this account on this browser.');
      current.records = current.records.filter(function (record) { return record.id !== id; });
      current.updatedAt = new Date().toISOString();
      return current;
    });
    var records = await loadDecrypted(doc, vaultKey);
    await checkpoint('before-records-apply');
    assertOperation(operation);
    state.records = records;
    notify();
  }

  async function exportBackup() {
    await requireUnlocked();
    var operation = beginOperation(state.accountKey);
    var doc = await readVault(state.accountKey);
    assertOperation(operation);
    if (!state.vaultKey) throw new Error('Unlock the vault first.');
    return {
      format: 'rb-vault-backup',
      version: FORMAT,
      exportedAt: new Date().toISOString(),
      vault: doc
    };
  }

  function fingerprint(record) {
    return JSON.stringify({ name: record.name, calculatorType: record.calculatorType, data: record.data });
  }

  function validateBackup(backup) {
    if (!backup || backup.format !== 'rb-vault-backup' || !backup.vault || typeof backup.vault !== 'object') {
      throw vaultError('This file is not a vault backup.', 'malformed');
    }
    var vault = backup.vault;
    if (vault.format !== FORMAT || !vault.accountKey || !vault.kdf || !vault.kdf.salt) {
      throw vaultError('This backup is incomplete or uses an unsupported format.', 'malformed');
    }
    if (!vault.wrappedByPassphrase || !vault.wrappedByRecovery || !Array.isArray(vault.records)) {
      throw vaultError('This backup is incomplete or uses an unsupported format.', 'malformed');
    }
    vault.records.forEach(function (record) {
      if (!record || !record.id || !record.iv || !record.ciphertext) {
        throw vaultError('This backup contains an unreadable record.', 'malformed');
      }
    });
    return vault;
  }

  async function openIncomingVault(incoming, unlockSecret, recovery) {
    var vaultRaw;
    try {
      if (recovery) {
        var recoveryKey = await importKey(parseRecoveryKey(unlockSecret));
        vaultRaw = await decryptBytes(recoveryKey, incoming.wrappedByRecovery, aad(incoming.accountKey, 'wrap-recovery'));
      } else {
        var passKey = await derivePassphraseKey(unlockSecret, b64ToBytes(incoming.kdf.salt));
        vaultRaw = await decryptBytes(passKey, incoming.wrappedByPassphrase, aad(incoming.accountKey, 'wrap-passphrase'));
      }
    } catch (_) {
      throw vaultError('The backup could not be unlocked.', 'backup_credentials');
    }
    var sourceKey = await importKey(vaultRaw);
    var records = [];
    try {
      for (var i = 0; i < incoming.records.length; i++) {
        records.push(await decryptRecord(sourceKey, incoming.accountKey, incoming.records[i]));
      }
    } catch (_) {
      vaultRaw.fill(0);
      throw vaultError('The backup could not be opened completely.', 'malformed');
    }
    return { vaultRaw: vaultRaw, records: records };
  }

  async function importBackup(backup, unlockSecret, options) {
    options = options || {};
    if (!supported()) throw new Error('This browser cannot open the encrypted vault.');
    var incoming = validateBackup(backup);
    if (incoming.accountKey !== state.accountKey) throw vaultError('This backup belongs to a different account.', 'account');
    var operation = beginOperation(state.accountKey);
    var accountKey = state.accountKey;

    var opened = await openIncomingVault(incoming, unlockSecret, !!options.recovery);
    try {
      assertOperation(operation);
    } catch (err) {
      opened.vaultRaw.fill(0);
      throw err;
    }
    var existing = await readVault(accountKey);
    assertOperation(operation);
    if (existing && state.vaultKey) checkIdle();

    if (!existing) {
      var restored = JSON.parse(JSON.stringify(incoming));
      restored.revision = 1;
      try {
        await withAccountLock(accountKey, async function () {
          assertOperation(operation);
          await insertVaultIfAbsent(restored);
        });
      } catch (err) {
        opened.vaultRaw.fill(0);
        throw err;
      }
      await checkpoint('before-restore-apply');
      await unlockWithRaw(accountKey, opened.vaultRaw, operation);
      return { added: opened.records.length, skipped: 0, renamed: 0, replaced: 0, restoredVault: true };
    }

    opened.vaultRaw.fill(0);
    if (!state.vaultKey) {
      try {
        if (options.destinationRecovery) await unlockWithRecovery(accountKey, options.destinationSecret || '');
        else if (options.destinationSecret) await unlock(accountKey, options.destinationSecret);
        else if (options.recovery) await unlockWithRecovery(accountKey, unlockSecret);
        else await unlock(accountKey, unlockSecret);
      } catch (err) {
        if (err && err.code === 'cancelled') throw err;
        throw vaultError('Unlock the existing vault with its own passphrase or recovery key before restoring this backup.', 'destination_locked');
      }
      assertOperation(operation);
    }

    var vaultKey = state.vaultKey;
    var added = 0;
    var skipped = 0;
    var renamed = 0;
    var doc = await mutateVault(accountKey, async function (current) {
      assertOperation(operation);
      added = 0;
      skipped = 0;
      renamed = 0;
      if (!current) throw new Error('No vault exists for this account on this browser.');
      var currentRecords = await loadDecrypted(current, vaultKey);
      var seen = {};
      currentRecords.forEach(function (record) { seen[fingerprint(record)] = true; });
      for (var j = 0; j < opened.records.length; j++) {
        assertOperation(operation);
        var item = opened.records[j];
        if (seen[fingerprint(item)]) {
          skipped++;
          continue;
        }
        var name = item.name;
        var nameTaken = currentRecords.some(function (record) {
          return record.name === name && record.calculatorType === item.calculatorType;
        });
        if (nameTaken) {
          name = name + ' (imported)';
          renamed++;
        }
        var record = {
          id: bytesToB64(randomBytes(16)).replace(/[+/=]/g, ''),
          name: name,
          calculatorType: item.calculatorType,
          data: item.data,
          updatedAt: new Date().toISOString()
        };
        current.records.push(await encryptRecord(vaultKey, accountKey, record));
        currentRecords.push(record);
        seen[fingerprint(record)] = true;
        added++;
      }
      current.updatedAt = new Date().toISOString();
      return current;
    });
    var records = await loadDecrypted(doc, vaultKey);
    await checkpoint('before-records-apply');
    assertOperation(operation);
    state.records = records;
    notify();
    return { added: added, skipped: skipped, renamed: renamed, replaced: 0, restoredVault: false };
  }

  async function inspectStored(accountKey) {
    return readVault(accountKey);
  }

  function setAccount(accountKey) {
    accountKey = accountKey || '';
    if (state.accountKey !== accountKey) lock('account-switch');
    state.accountKey = accountKey;
    notify();
  }

  function onChange(fn) {
    state.listeners.push(fn);
  }

  function setIdleMs(ms) {
    state.idleMs = ms;
    if (!state.vaultKey) return;
    state.lastActivityAt = Date.now();
    scheduleIdle();
  }

  function pauseIdleTimerForTest() {
    clearIdle();
  }

  function onPageReturn() {
    checkIdle();
  }

  if (typeof document !== 'undefined' && document.addEventListener) {
    document.addEventListener('visibilitychange', function () {
      if (!document.hidden) onPageReturn();
    });
    document.addEventListener('resume', onPageReturn);
  }
  if (typeof global.addEventListener === 'function') {
    global.addEventListener('pageshow', onPageReturn);
    global.addEventListener('focus', onPageReturn);
  }

  try {
    var channel = new BroadcastChannel(CHANNEL);
    channel.onmessage = function (event) {
      if (event && event.data && event.data.type === 'lock' && event.data.nonce !== lockBroadcastNonce) lock('broadcast');
    };
  } catch (_) {}

  global.RbVault = {
    FORMAT: FORMAT,
    KDF: KDF,
    supported: supported,
    createVault: createVault,
    unlock: unlock,
    unlockWithRecovery: unlockWithRecovery,
    changePassphrase: changePassphrase,
    lock: function () { broadcastLock(); return lock('manual'); },
    listRecords: listRecords,
    saveRecord: saveRecord,
    deleteRecord: deleteRecord,
    exportBackup: exportBackup,
    importBackup: importBackup,
    inspectStored: inspectStored,
    setAccount: setAccount,
    onChange: onChange,
    setIdleMs: setIdleMs,
    pauseIdleTimerForTest: pauseIdleTimerForTest,
    checkIdle: checkIdle,
    touch: touch,
    state: publicState,
    hasVault: async function (accountKey) { return !!(await readVault(accountKey)); }
  };
})(window);
