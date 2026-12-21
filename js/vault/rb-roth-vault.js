/* Roth Conversion vault controls. New saves never post scenario contents. */
(function (global) {
  'use strict';

  var listHost = null;

  function accountKey() {
    return global.rbVaultAccountKey || '';
  }

  function statusEl() {
    return document.getElementById('rbVaultStatus');
  }

  function setStatus(text) {
    var el = statusEl();
    if (el) el.textContent = text;
  }

  function ensureSupported() {
    if (!global.RbVault || !global.RbVault.supported()) {
      throw new Error('This browser cannot open the encrypted vault. Roth scenarios were not saved to the server.');
    }
  }

  function clearDecryptedViews() {
    if (listHost) {
      listHost.remove();
      listHost = null;
    }
    var existingList = document.getElementById('rbVaultScenarioList');
    if (existingList) existingList.remove();
    var comparison = document.getElementById('rothVaultComparison');
    if (comparison) comparison.remove();
    var results = document.getElementById('resultsContent');
    if (results && results.querySelector('[data-rb-vault-comparison]')) {
      results.innerHTML = '';
      var resultsDiv = document.getElementById('results');
      if (resultsDiv) resultsDiv.style.display = 'none';
    }
  }

  function renderPanel() {
    var panel = document.getElementById('rbVaultPanel');
    if (!panel || !global.RbVault) return;
    var state = global.RbVault.state();
    var unlocked = state.unlocked;
    panel.querySelector('[data-vault-locked]').hidden = unlocked;
    panel.querySelector('[data-vault-unlocked]').hidden = !unlocked;
    if (!unlocked) {
      clearDecryptedViews();
      setStatus('Vault locked. Saved scenario names and comparisons are hidden. Values currently entered in the calculator remain visible.');
    } else {
      setStatus('Vault unlocked on this browser.');
    }
  }

  async function refreshVaultPresence() {
    var panel = document.getElementById('rbVaultPanel');
    if (!panel) return;
    var exists = false;
    try { exists = await global.RbVault.hasVault(accountKey()); } catch (_) {}
    panel.querySelector('[data-vault-create]').hidden = exists;
    panel.querySelector('[data-vault-unlock]').hidden = !exists;
  }

  function showList(records, mode) {
    clearDecryptedViews();
    listHost = document.createElement('div');
    listHost.id = 'rbVaultScenarioList';
    listHost.setAttribute('data-rb-vault-list', '1');
    listHost.style.cssText = 'margin-top:16px;padding:16px;border:1px solid #cbd5e1;border-radius:8px;background:#fff;';
    var title = document.createElement('p');
    title.textContent = mode === 'compare' ? 'Choose two saved Roth scenarios to compare.' : 'Saved Roth scenarios on this browser.';
    listHost.appendChild(title);
    records.forEach(function (record) {
      var row = document.createElement('div');
      row.style.margin = '8px 0';
      var label = document.createElement('span');
      label.textContent = record.name;
      row.appendChild(label);
      if (mode === 'load') {
        var loadBtn = document.createElement('button');
        loadBtn.type = 'button';
        loadBtn.textContent = 'Load';
        loadBtn.style.marginLeft = '8px';
        loadBtn.addEventListener('click', function () {
          applyScenario(record);
          clearDecryptedViews();
        });
        var deleteBtn = document.createElement('button');
        deleteBtn.type = 'button';
        deleteBtn.textContent = 'Delete';
        deleteBtn.style.marginLeft = '8px';
        deleteBtn.addEventListener('click', async function () {
          if (!confirm('Delete this saved scenario from the local vault?')) return;
          await global.RbVault.deleteRecord(record.id);
          clearDecryptedViews();
        });
        row.appendChild(loadBtn);
        row.appendChild(deleteBtn);
      } else {
        var box = document.createElement('input');
        box.type = 'checkbox';
        box.value = record.id;
        box.style.marginRight = '8px';
        row.insertBefore(box, label);
      }
      listHost.appendChild(row);
    });
    if (mode === 'compare') {
      var go = document.createElement('button');
      go.type = 'button';
      go.textContent = 'Compare selected';
      go.addEventListener('click', function () {
        var chosen = Array.prototype.slice.call(listHost.querySelectorAll('input[type=checkbox]:checked'));
        if (chosen.length !== 2) {
          alert('Select exactly two scenarios.');
          return;
        }
        var first = records.find(function (record) { return record.id === chosen[0].value; });
        var second = records.find(function (record) { return record.id === chosen[1].value; });
        var result1 = global.runRothAnalysis(first.data);
        var result2 = global.runRothAnalysis(second.data);
        clearDecryptedViews();
        global.showRothComparison(first.name, second.name, result1, result2, first.data, second.data);
        var content = document.getElementById('resultsContent');
        if (content && content.firstElementChild) {
          content.firstElementChild.id = 'rothVaultComparison';
          content.firstElementChild.setAttribute('data-rb-vault-comparison', '1');
        }
      });
      listHost.appendChild(go);
    }
    var panel = document.getElementById('rbVaultPanel');
    (panel || document.body).appendChild(listHost);
  }

  function applyScenario(scenario) {
    var form = document.getElementById('rothForm');
    if (form) form.reset();
    Object.keys(scenario.data || {}).forEach(function (key) {
      var input = document.getElementById(key);
      if (!input) return;
      if (input.type === 'checkbox') input.checked = scenario.data[key] === true || scenario.data[key] === 'true' || scenario.data[key] === 'on';
      else input.value = scenario.data[key];
    });
    ['conversionStrategy', 'filingStatus', 'withdrawalMode'].forEach(function (id) {
      var el = document.getElementById(id);
      if (el) el.dispatchEvent(new Event('change'));
    });
    alert('Scenario loaded. Click Calculate to see results.');
  }

  async function ensureUnlocked() {
    ensureSupported();
    if (!global.RbVault.state().unlocked) throw new Error('Unlock the vault to use saved Roth scenarios.');
  }

  async function saveScenario() {
    try {
      await ensureUnlocked();
      var name = prompt('Enter a name for this scenario:', 'My Roth Plan');
      if (!name) return;
      await global.RbVault.saveRecord('roth-conversion', name, global.getRothFormData());
      var status = document.getElementById('saveStatus');
      if (status) {
        status.textContent = 'Saved in the local vault.';
        setTimeout(function () { status.textContent = ''; }, 3000);
      }
    } catch (err) {
      alert(err.message || 'Save failed');
    }
  }

  async function loadScenario() {
    try {
      await ensureUnlocked();
      var records = await global.RbVault.listRecords('roth-conversion');
      if (!records.length) {
        alert('No saved Roth scenarios in this vault yet.');
        return;
      }
      showList(records, 'load');
    } catch (err) {
      alert(err.message || 'Load failed');
    }
  }

  async function compareScenarios() {
    try {
      await ensureUnlocked();
      var records = await global.RbVault.listRecords('roth-conversion');
      if (records.length < 2) {
        alert('Save at least two Roth scenarios before comparing.');
        return;
      }
      showList(records, 'compare');
    } catch (err) {
      alert(err.message || 'Compare failed');
    }
  }

  async function onCreate() {
    try {
      ensureSupported();
      var passphrase = prompt('Choose a vault passphrase of at least 10 characters. This is not your login password.');
      if (!passphrase) return;
      var confirmPass = prompt('Confirm the vault passphrase.');
      if (passphrase !== confirmPass) throw new Error('The vault passphrases did not match.');
      var created = await global.RbVault.createVault(accountKey(), passphrase);
      alert('Save this recovery key now. It is shown once and is not stored on the server:\n\n' + created.recoveryKey);
      await refreshVaultPresence();
      renderPanel();
    } catch (err) {
      alert(err.message || 'Could not create the vault');
    }
  }

  async function onUnlock() {
    try {
      ensureSupported();
      var passphrase = prompt('Enter your vault passphrase.');
      if (!passphrase) return;
      await global.RbVault.unlock(accountKey(), passphrase);
      renderPanel();
    } catch (err) {
      alert(err.message || 'Could not unlock the vault');
    }
  }

  async function onRecover() {
    try {
      ensureSupported();
      var key = prompt('Enter your vault recovery key.');
      if (!key) return;
      await global.RbVault.unlockWithRecovery(accountKey(), key);
      renderPanel();
    } catch (err) {
      alert(err.message || 'Could not unlock with the recovery key');
    }
  }

  async function onExport() {
    try {
      await ensureUnlocked();
      var backup = await global.RbVault.exportBackup();
      var blob = new Blob([JSON.stringify(backup)], { type: 'application/json' });
      var url = URL.createObjectURL(blob);
      var link = document.createElement('a');
      link.href = url;
      link.download = 'ronbelisle-vault-backup.json';
      link.click();
      URL.revokeObjectURL(url);
    } catch (err) {
      alert(err.message || 'Export failed');
    }
  }

  async function onImport(file, recovery) {
    try {
      ensureSupported();
      var text = await file.text();
      var backup = JSON.parse(text);
      var secret = recovery
        ? prompt('Enter the recovery key for this backup.')
        : prompt('Enter the vault passphrase for this backup.');
      if (!secret) return;
      var options = { recovery: !!recovery };
      var exists = await global.RbVault.hasVault(accountKey());
      if (exists && !global.RbVault.state().unlocked) {
        try {
          var resultLocked = await global.RbVault.importBackup(backup, secret, options);
          alert(resultLocked.restoredVault
            ? 'Backup restored. This browser now uses the backup vault credentials.'
            : 'Import finished. Added ' + resultLocked.added + ', skipped duplicates ' + resultLocked.skipped + ', renamed ' + resultLocked.renamed + '. Existing vault records and credentials were kept.');
          await refreshVaultPresence();
          renderPanel();
          return;
        } catch (lockedErr) {
          if (!lockedErr || lockedErr.code !== 'destination_locked') throw lockedErr;
          var destination = prompt('This browser already has a vault. Enter its passphrase to merge the backup. Leave blank to use the existing vault recovery key.');
          if (destination) {
            options.destinationSecret = destination;
          } else {
            var destinationRecovery = prompt('Enter the existing vault recovery key to merge the backup. Existing records will be kept.');
            if (!destinationRecovery) throw lockedErr;
            options.destinationSecret = destinationRecovery;
            options.destinationRecovery = true;
          }
        }
      }
      var result = await global.RbVault.importBackup(backup, secret, options);
      var message = result.restoredVault
        ? 'Backup restored. This browser now uses the backup vault credentials.'
        : 'Import finished. Added ' + result.added + ', skipped duplicates ' + result.skipped + ', renamed ' + result.renamed + '. Existing vault records and credentials were kept.';
      alert(message);
      await refreshVaultPresence();
      renderPanel();
    } catch (err) {
      alert(err.message || 'Import failed');
    }
  }

  function bind() {
    var panel = document.getElementById('rbVaultPanel');
    if (!panel || !global.RbVault) return;
    global.RbVault.setAccount(accountKey());
    global.RbVault.onChange(renderPanel);
    panel.querySelector('[data-action=create]').addEventListener('click', onCreate);
    panel.querySelector('[data-action=unlock]').addEventListener('click', onUnlock);
    panel.querySelector('[data-action=recover]').addEventListener('click', onRecover);
    panel.querySelector('[data-action=lock]').addEventListener('click', function () { global.RbVault.lock(); });
    panel.querySelector('[data-action=export]').addEventListener('click', onExport);
    panel.querySelector('[data-action=import-passphrase]').addEventListener('change', function (event) {
      var file = event.target.files && event.target.files[0];
      if (file) onImport(file, false);
      event.target.value = '';
    });
    panel.querySelector('[data-action=import-recovery]').addEventListener('change', function (event) {
      var file = event.target.files && event.target.files[0];
      if (file) onImport(file, true);
      event.target.value = '';
    });
    ['click', 'keydown', 'input'].forEach(function (name) {
      document.addEventListener(name, function (event) {
        if (!event || event.isTrusted !== true) return;
        global.RbVault.touch();
      }, true);
    });
    refreshVaultPresence().then(renderPanel);
  }

  global.saveScenario = saveScenario;
  global.loadScenario = loadScenario;
  global.compareScenarios = compareScenarios;
  global.rbRothVaultClearViews = clearDecryptedViews;

  document.addEventListener('DOMContentLoaded', bind);
})(window);
