// Counts this visit: the path the server named, where the reader came from, language and width. No cookie, no id.
(() => {
    const { to, path } = document.currentScript.dataset;
    if (navigator.doNotTrack === '1' || navigator.globalPrivacyControl === true) return;
    let from = '';
    try { from = new URL(document.referrer).hostname; } catch { /* opened directly */ }
    fetch(to, { method: 'POST', keepalive: true, credentials: 'omit', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ p: path, r: from, l: navigator.language, w: innerWidth }) }).catch(() => {});
})();
