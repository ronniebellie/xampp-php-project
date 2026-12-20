/* Tell open vault pages to lock when the subscriber signs out. */
(function () {
  'use strict';
  function signalLock() {
    try {
      var channel = new BroadcastChannel('rb-vault-lock');
      channel.postMessage({ type: 'lock' });
      channel.close();
    } catch (_) {}
    if (window.RbVault && typeof window.RbVault.lock === 'function') window.RbVault.lock();
  }
  document.addEventListener('submit', function (event) {
    var form = event.target;
    if (!form || !form.getAttribute) return;
    var action = form.getAttribute('action') || '';
    if (action.indexOf('logout.php') !== -1) signalLock();
  }, true);
})();
