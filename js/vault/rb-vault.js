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
    listeners: [],
    records: []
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

  function publicState() {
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

  function touch() {
    clearIdle();
    if (!state.vaultKey) return;
    state.idleTimer = setTimeout(function () { lock('idle'); }, state.idleMs);
  }

  function wipeKey() {
    state.vaultKey = null;
    state.records = [];
    clearIdle();
  }

  function lock(reason) {
    var wasUnlocked = !!state.vaultKey;
    wipeKey();
    if (wasUnlocked || reason) notify();
    return reason || 'lock';
  }

  function broadcastLock() {
    try {
      var channel = new BroadcastChannel(CHANNEL);
      channel.postMessage({ type: 'lock', accountKey: state.accountKey });
      channel.close();
    } catch (_) {}
  }

  async function requireUnlocked() {
    if (!state.vaultKey) throw new Error('Unlock the vault first.');
    touch();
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
    var vaultRaw = randomBytes(32);
    var recoveryRaw = randomBytes(32);
    var salt = randomBytes(16);
    var passKey = await derivePassphraseKey(passphrase, salt);
    var recoveryKey = await importKey(recoveryRaw);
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
    await withAccountLock(accountKey, async function () {
      await insertVaultIfAbsent(doc);
    });
    state.accountKey = accountKey;
    state.vaultKey = await importKey(vaultRaw);
    state.records = [];
    vaultRaw.fill(0);
    touch();
    notify();
    return { recoveryKey: formatRecoveryKey(recoveryRaw) };
  }

  async function unlockWithRaw(accountKey, vaultRaw) {
    var doc = await readVault(accountKey);
    if (!doc) throw new Error('No vault exists for this account on this browser.');
    var vaultKey = await importKey(vaultRaw);
    var records = await loadDecrypted(doc, vaultKey);
    state.accountKey = accountKey;
    state.vaultKey = vaultKey;
    state.records = records;
    vaultRaw.fill(0);
    touch();
    notify();
  }

  async function unlock(accountKey, passphrase) {
    if (!supported()) throw new Error('This browser cannot open the encrypted vault.');
    var doc = await readVault(accountKey);
    if (!doc) throw new Error('No vault exists for this account on this browser.');
    var passKey = await derivePassphraseKey(passphrase, b64ToBytes(doc.kdf.salt));
    var vaultRaw;
    try {
      vaultRaw = await decryptBytes(passKey, doc.wrappedByPassphrase, aad(accountKey, 'wrap-passphrase'));
    } catch (_) {
      throw new Error('The vault passphrase is incorrect.');
    }
    await unlockWithRaw(accountKey, vaultRaw);
  }

  async function unlockWithRecovery(accountKey, recoveryText) {
    if (!supported()) throw new Error('This browser cannot open the encrypted vault.');
    var doc = await readVault(accountKey);
    if (!doc) throw new Error('No vault exists for this account on this browser.');
    var recoveryKey = await importKey(parseRecoveryKey(recoveryText));
    var vaultRaw;
    try {
      vaultRaw = await decryptBytes(recoveryKey, doc.wrappedByRecovery, aad(accountKey, 'wrap-recovery'));
    } catch (_) {
      throw new Error('The recovery key is incorrect.');
    }
    await unlockWithRaw(accountKey, vaultRaw);
  }

  async function changePassphrase(currentPassphrase, nextPassphrase) {
    await requireUnlocked();
    if (!nextPassphrase || nextPassphrase.length < 10) throw new Error('Use a vault passphrase of at least 10 characters.');
    await mutateVault(state.accountKey, async function (doc) {
      if (!doc) throw new Error('No vault exists for this account on this browser.');
      var currentKey = await derivePassphraseKey(currentPassphrase, b64ToBytes(doc.kdf.salt));
      var vaultRaw;
      try {
        vaultRaw = await decryptBytes(currentKey, doc.wrappedByPassphrase, aad(state.accountKey, 'wrap-passphrase'));
      } catch (_) {
        throw new Error('The current vault passphrase is incorrect.');
      }
      var salt = randomBytes(16);
      var nextKey = await derivePassphraseKey(nextPassphrase, salt);
      doc.kdf = Object.assign({}, KDF, { salt: bytesToB64(salt) });
      doc.wrappedByPassphrase = await encryptBytes(nextKey, vaultRaw, aad(state.accountKey, 'wrap-passphrase'));
      doc.updatedAt = new Date().toISOString();
      vaultRaw.fill(0);
      return doc;
    });
    touch();
  }

  async function listRecords(calculatorType) {
    await requireUnlocked();
    return state.records.filter(function (record) {
      return !calculatorType || record.calculatorType === calculatorType;
    }).map(function (record) {
      return { id: record.id, name: record.name, calculatorType: record.calculatorType, data: record.data, updatedAt: record.updatedAt };
    });
  }

  async function saveRecord(calculatorType, name, data) {
    await requireUnlocked();
    var trimmed = String(name || '').trim();
    if (!trimmed || trimmed.length > 255) throw new Error('Scenario name must be 1–255 characters.');
    var record = {
      id: bytesToB64(randomBytes(16)).replace(/[+/=]/g, ''),
      name: trimmed,
      calculatorType: calculatorType,
      data: data,
      updatedAt: new Date().toISOString()
    };
    var doc = await mutateVault(state.accountKey, async function (current) {
      if (!current) throw new Error('No vault exists for this account on this browser.');
      current.records.push(await encryptRecord(state.vaultKey, state.accountKey, record));
      current.updatedAt = record.updatedAt;
      return current;
    });
    state.records = await loadDecrypted(doc, state.vaultKey);
    touch();
    notify();
    return record.id;
  }

  async function deleteRecord(id) {
    await requireUnlocked();
    var doc = await mutateVault(state.accountKey, async function (current) {
      if (!current) throw new Error('No vault exists for this account on this browser.');
      current.records = current.records.filter(function (record) { return record.id !== id; });
      current.updatedAt = new Date().toISOString();
      return current;
    });
    state.records = await loadDecrypted(doc, state.vaultKey);
    touch();
    notify();
  }

  async function exportBackup() {
    await requireUnlocked();
    var doc = await readVault(state.accountKey);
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

    var opened = await openIncomingVault(incoming, unlockSecret, !!options.recovery);
    var existing = await readVault(state.accountKey);

    if (!existing) {
      var restored = JSON.parse(JSON.stringify(incoming));
      restored.revision = 1;
      try {
        await withAccountLock(state.accountKey, async function () {
          await insertVaultIfAbsent(restored);
        });
      } catch (err) {
        opened.vaultRaw.fill(0);
        throw err;
      }
      await unlockWithRaw(state.accountKey, opened.vaultRaw);
      return { added: opened.records.length, skipped: 0, renamed: 0, replaced: 0, restoredVault: true };
    }

    opened.vaultRaw.fill(0);
    if (!state.vaultKey) {
      try {
        if (options.destinationRecovery) await unlockWithRecovery(state.accountKey, options.destinationSecret || '');
        else if (options.destinationSecret) await unlock(state.accountKey, options.destinationSecret);
        else if (options.recovery) await unlockWithRecovery(state.accountKey, unlockSecret);
        else await unlock(state.accountKey, unlockSecret);
      } catch (_) {
        throw vaultError('Unlock the existing vault with its own passphrase or recovery key before restoring this backup.', 'destination_locked');
      }
    }

    var added = 0;
    var skipped = 0;
    var renamed = 0;
    var doc = await mutateVault(state.accountKey, async function (current) {
      added = 0;
      skipped = 0;
      renamed = 0;
      if (!current) throw new Error('No vault exists for this account on this browser.');
      var currentRecords = await loadDecrypted(current, state.vaultKey);
      var seen = {};
      currentRecords.forEach(function (record) { seen[fingerprint(record)] = true; });
      for (var j = 0; j < opened.records.length; j++) {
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
        current.records.push(await encryptRecord(state.vaultKey, state.accountKey, record));
        currentRecords.push(record);
        seen[fingerprint(record)] = true;
        added++;
      }
      current.updatedAt = new Date().toISOString();
      return current;
    });
    state.records = await loadDecrypted(doc, state.vaultKey);
    touch();
    notify();
    return { added: added, skipped: skipped, renamed: renamed, replaced: 0, restoredVault: false };
  }

  async function inspectStored(accountKey) {
    return readVault(accountKey);
  }

  function setAccount(accountKey) {
    if (state.accountKey && state.accountKey !== accountKey) lock('account-switch');
    state.accountKey = accountKey || '';
    notify();
  }

  function onChange(fn) {
    state.listeners.push(fn);
  }

  function setIdleMs(ms) {
    state.idleMs = ms;
    touch();
  }

  try {
    var channel = new BroadcastChannel(CHANNEL);
    channel.onmessage = function (event) {
      if (event && event.data && event.data.type === 'lock') lock('broadcast');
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
    touch: touch,
    state: publicState,
    hasVault: async function (accountKey) { return !!(await readVault(accountKey)); }
  };
})(window);
