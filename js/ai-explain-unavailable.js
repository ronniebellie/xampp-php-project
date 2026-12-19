(function () {
  function hideAiExplain() {
    ['explainResultsBtn', 'explainResultsBtnInResults', 'explainResultsModalOverlay'].forEach(function (id) {
      var el = document.getElementById(id);
      if (!el) return;
      el.hidden = true;
      el.setAttribute('aria-hidden', 'true');
      if (el.tagName === 'BUTTON') el.disabled = true;
    });
    document.querySelectorAll('p').forEach(function (p) {
      if (/AI-generated plain-language explanations/i.test(p.textContent || '')) {
        p.textContent = 'Plain-language takeaways on this page are generated in your browser. Personalized AI explanations are unavailable.';
      }
    });
  }
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', hideAiExplain);
  } else {
    hideAiExplain();
  }
})();
