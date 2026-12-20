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
    if (await readVault(accountKey)) throw new Error('A vault already exists for this account on this browser.');
    var vaultRaw = randomBytes(32);
    var recoveryRaw = randomBytes(32);
    var salt = randomBytes(16);
    var passKey = await derivePassphraseKey(passphrase, salt);
    var recoveryKey = await importKey(recoveryRaw);
    var doc = {
      format: FORMAT,
      accountKey: accountKey,
      kdf: Object.assign({}, KDF, { salt: bytesToB64(salt) }),
      wrappedByPassphrase: await encryptBytes(passKey, vaultRaw, aad(accountKey, 'wrap-passphrase')),
      wrappedByRecovery: await encryptBytes(recoveryKey, vaultRaw, aad(accountKey, 'wrap-recovery')),
      records: [],
      updatedAt: new Date().toISOString()
    };
    await writeVault(doc);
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
    var doc = await readVault(state.accountKey);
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
    await writeVault(doc);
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
    var doc = await readVault(state.accountKey);
    var record = {
      id: bytesToB64(randomBytes(16)).replace(/[+/=]/g, ''),
      name: trimmed,
      calculatorType: calculatorType,
      data: data,
      updatedAt: new Date().toISOString()
    };
    doc.records.push(await encryptRecord(state.vaultKey, state.accountKey, record));
    doc.updatedAt = record.updatedAt;
    await writeVault(doc);
    state.records = await loadDecrypted(doc, state.vaultKey);
    touch();
    notify();
    return record.id;
  }

  async function deleteRecord(id) {
    await requireUnlocked();
    var doc = await readVault(state.accountKey);
    doc.records = doc.records.filter(function (record) { return record.id !== id; });
    doc.updatedAt = new Date().toISOString();
    await writeVault(doc);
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

  async function importBackup(backup, unlockSecret, options) {
    options = options || {};
    if (!backup || backup.format !== 'rb-vault-backup' || !backup.vault) throw new Error('This file is not a vault backup.');
    var incoming = backup.vault;
    if (incoming.accountKey !== state.accountKey) throw new Error('This backup belongs to a different account.');
    var existing = await readVault(state.accountKey);
    if (!existing) {
      await writeVault(incoming);
    }
    if (!state.vaultKey) {
      if (options.recovery) await unlockWithRecovery(state.accountKey, unlockSecret);
      else await unlock(state.accountKey, unlockSecret);
    }
    var sourceKey = state.vaultKey;
    if (existing) {
      var passKey = null;
      var vaultRaw;
      try {
        if (options.recovery) {
          var recoveryKey = await importKey(parseRecoveryKey(unlockSecret));
          vaultRaw = await decryptBytes(recoveryKey, incoming.wrappedByRecovery, aad(incoming.accountKey, 'wrap-recovery'));
        } else {
          passKey = await derivePassphraseKey(unlockSecret, b64ToBytes(incoming.kdf.salt));
          vaultRaw = await decryptBytes(passKey, incoming.wrappedByPassphrase, aad(incoming.accountKey, 'wrap-passphrase'));
        }
      } catch (_) {
        throw new Error('The backup could not be unlocked.');
      }
      sourceKey = await importKey(vaultRaw);
      vaultRaw.fill(0);
    }
    var imported = [];
    for (var i = 0; i < incoming.records.length; i++) {
      imported.push(await decryptRecord(sourceKey, incoming.accountKey, incoming.records[i]));
    }
    var current = await listRecords();
    var seen = {};
    current.forEach(function (record) { seen[fingerprint(record)] = true; });
    var added = 0;
    var skipped = 0;
    var renamed = 0;
    var journal = [];
    try {
      for (var j = 0; j < imported.length; j++) {
        var item = imported[j];
        if (seen[fingerprint(item)]) {
          skipped++;
          continue;
        }
        var name = item.name;
        var nameTaken = current.some(function (record) { return record.name === name && record.calculatorType === item.calculatorType; });
        if (nameTaken) {
          name = name + ' (imported)';
          renamed++;
        }
        var id = await saveRecord(item.calculatorType, name, item.data);
        journal.push(id);
        added++;
        current.push({ id: id, name: name, calculatorType: item.calculatorType, data: item.data });
        seen[fingerprint({ name: name, calculatorType: item.calculatorType, data: item.data })] = true;
      }
    } catch (err) {
      err.importJournal = journal;
      throw err;
    }
    return { added: added, skipped: skipped, renamed: renamed, replaced: 0 };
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
