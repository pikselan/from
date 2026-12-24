/* From — UI helpers (tanpa framework JS, CSP-friendly) */
(function () {
  'use strict';

  var APP_ROOT = (document.currentScript && document.currentScript.src)
    ? document.currentScript.src.replace(/assets\/app\.js.*$/, '') : '/';
  var KEY = 'from_theme';
  function applyTheme(t) {
    if (t === 'dark') document.documentElement.classList.add('dark');
    else document.documentElement.classList.remove('dark');
  }
  try {
    var saved = localStorage.getItem(KEY);
    applyTheme(saved === 'dark' || saved === 'light'
      ? saved
      : (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light'));
  } catch (e) { /* localStorage terblokir */ }

  function toast(msg, isError) {
    var el = document.createElement('div');
    el.className = 'fixed bottom-5 right-5 z-50 rounded-xl px-4 py-3 text-sm font-semibold text-white shadow-lg transition-opacity ' +
      (isError ? 'bg-rose-600' : 'bg-slate-900 dark:bg-indigo-600');
    el.textContent = msg;
    document.body.appendChild(el);
    setTimeout(function () { el.style.opacity = '0'; }, 2200);
    setTimeout(function () { el.remove(); }, 2600);
  }
  window.fromToast = toast;

  document.addEventListener('click', function (ev) {
    var t = ev.target;
    if (!t || !t.closest) return;

    var themeBtn = t.closest('[data-theme-toggle]');
    if (themeBtn) {
      var next = document.documentElement.classList.contains('dark') ? 'light' : 'dark';
      applyTheme(next);
      try { localStorage.setItem(KEY, next); } catch (e) {}
      return;
    }

    var copyBtn = t.closest('[data-copy]');
    if (copyBtn) {
      var text = copyBtn.getAttribute('data-copy') || '';
      var done = function () { toast('Tersalin ke clipboard ✓'); };
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).then(done, function () { fallbackCopy(text, done); });
      } else {
        fallbackCopy(text, done);
      }
      return;
    }

    if (t.closest('[data-nav-open]')) {
      var side = document.getElementById('app-sidebar');
      var back = document.getElementById('nav-backdrop');
      if (side) side.classList.remove('-translate-x-full');
      if (back) back.classList.remove('hidden');
      return;
    }
    if (t.closest('[data-nav-close]')) {
      var side2 = document.getElementById('app-sidebar');
      var back2 = document.getElementById('nav-backdrop');
      if (side2) side2.classList.add('-translate-x-full');
      if (back2) back2.classList.add('hidden');
      return;
    }

    var auditBtn = t.closest('#run-audit');
    if (auditBtn) {
      auditBtn.disabled = true;
      auditBtn.textContent = '⏳ Menjalankan probe...';
      window.fromApi('/api/audit-run.php', 'POST', {
        site_id: Number(auditBtn.getAttribute('data-site') || 0),
        type: 'both'
      }).then(function (r) {
        auditBtn.disabled = false;
        auditBtn.textContent = '▶ Jalankan Audit Manual';
        if (r.json && r.json.ok) {
          toast('Audit selesai ✓');
          setTimeout(function () { location.reload(); }, 500);
        } else {
          toast((r.json && r.json.error && r.json.error.message) || 'Gagal menjalankan audit', true);
        }
      }).catch(function () {
        auditBtn.disabled = false;
        auditBtn.textContent = '▶ Jalankan Audit Manual';
        toast('Gagal menghubungi server', true);
      });
      return;
    }

    var tab = t.closest('[data-tab]');
    if (tab) {
      var group = tab.getAttribute('data-tab-group') || 'default';
      var name = tab.getAttribute('data-tab');
      document.querySelectorAll('[data-tab][data-tab-group="' + group + '"]').forEach(function (b) {
        b.classList.toggle('bg-indigo-600', b === tab);
        b.classList.toggle('text-white', b === tab);
        b.classList.toggle('text-slate-500', b !== tab);
      });
      document.querySelectorAll('[data-tab-panel][data-tab-group="' + group + '"]').forEach(function (p) {
        p.classList.toggle('hidden', p.getAttribute('data-tab-panel') !== name);
      });
    }
  });

  function fallbackCopy(text, done) {
    var ta = document.createElement('textarea');
    ta.value = text;
    ta.style.position = 'fixed';
    ta.style.opacity = '0';
    document.body.appendChild(ta);
    ta.select();
    try { document.execCommand('copy'); done(); } catch (e) { toast('Gagal menyalin', true); }
    ta.remove();
  }

  window.fromApi = function (url, method, body) {
    var csrf = document.querySelector('meta[name="csrf-token"]');
    var headers = { 'Accept': 'application/json' };
    if (csrf) headers['X-CSRF-Token'] = csrf.getAttribute('content');
    if (body !== undefined) headers['Content-Type'] = 'application/json';
    if (url.charAt(0) === '/') url = APP_ROOT + url.slice(1);
    return fetch(url, {
      method: method || 'GET',
      credentials: 'same-origin',
      headers: headers,
      body: body !== undefined ? JSON.stringify(body) : undefined
    }).then(function (r) { return r.json().then(function (j) { return { status: r.status, json: j }; }); });
  };
})();
