/*
 * YourPWR admin kit: tabs, copy buttons and an "unsaved changes" hint.
 * No libraries, no outside requests. Everything works without it (the tab row
 * is hidden and every section is shown in turn), so this only adds comfort.
 */
(function () {
  'use strict';

  var root = document.querySelector('.ypwr');
  if (!root) { return; }

  var page = '';
  try { page = new URLSearchParams(window.location.search).get('page') || ''; } catch (e) { page = ''; }
  var storeKey = 'ypwr-tab:' + page;

  function store(value) {
    try { window.sessionStorage.setItem(storeKey, value); } catch (e) { /* storage may be blocked */ }
  }
  function recall() {
    try { return window.sessionStorage.getItem(storeKey) || ''; } catch (e) { return ''; }
  }

  /* ---------------- tabs ---------------- */
  var tabs = [].slice.call(root.querySelectorAll('[role="tab"][data-ypwr-tab]'));

  function panelFor(tab) {
    return document.getElementById(tab.getAttribute('aria-controls'));
  }

  function show(id, focus) {
    var found = false;
    tabs.forEach(function (tab) {
      var on = tab.getAttribute('data-ypwr-tab') === id;
      found = found || on;
      tab.classList.toggle('is-active', on);
      tab.setAttribute('aria-selected', on ? 'true' : 'false');
      tab.setAttribute('tabindex', on ? '0' : '-1');
      var panel = panelFor(tab);
      if (panel) { panel.classList.toggle('is-active', on); }
      if (on && focus) { tab.focus(); }
    });
    if (found) {
      store(id);
      if (window.history && window.history.replaceState) {
        try { window.history.replaceState(null, '', '#t-' + id); } catch (e) { /* ignore */ }
      }
    }
    return found;
  }

  if (tabs.length) {
    root.classList.add('ypwr-js');

    tabs.forEach(function (tab, i) {
      tab.addEventListener('click', function () { show(tab.getAttribute('data-ypwr-tab'), false); });
      tab.addEventListener('keydown', function (ev) {
        var next = -1;
        if (ev.key === 'ArrowRight' || ev.key === 'ArrowDown') { next = (i + 1) % tabs.length; }
        else if (ev.key === 'ArrowLeft' || ev.key === 'ArrowUp') { next = (i - 1 + tabs.length) % tabs.length; }
        else if (ev.key === 'Home') { next = 0; }
        else if (ev.key === 'End') { next = tabs.length - 1; }
        if (next >= 0) {
          ev.preventDefault();
          show(tabs[next].getAttribute('data-ypwr-tab'), true);
        }
      });
    });

    var wanted = '';
    var hash = window.location.hash || '';
    if (hash.indexOf('#t-') === 0) { wanted = hash.slice(3); }
    if (!wanted || !tabs.some(function (t) { return t.getAttribute('data-ypwr-tab') === wanted; })) { wanted = recall(); }
    if (!wanted || !show(wanted, false)) { show(tabs[0].getAttribute('data-ypwr-tab'), false); }

    /* A link such as href="#t-emails" switches tab without a reload. */
    root.addEventListener('click', function (ev) {
      var a = ev.target.closest ? ev.target.closest('a[href^="#t-"]') : null;
      if (!a) { return; }
      var id = a.getAttribute('href').slice(3);
      if (show(id, true)) { ev.preventDefault(); }
    });

    /* Before saving, show the tab that holds a field the browser says is wrong. */
    var form = root.querySelector('form.ypwr-form');
    if (form) {
      form.addEventListener('invalid', function (ev) {
        var panel = ev.target.closest ? ev.target.closest('[role="tabpanel"]') : null;
        if (panel && !panel.classList.contains('is-active')) {
          var tab = document.getElementById(panel.getAttribute('aria-labelledby'));
          if (tab) { show(tab.getAttribute('data-ypwr-tab'), false); }
        }
      }, true);
    }
  }

  /* ---------------- unsaved changes ---------------- */
  var settingsForm = root.querySelector('form.ypwr-form');
  if (settingsForm) {
    var hint = root.querySelector('[data-ypwr-dirty]');
    var calm = root.querySelector('[data-ypwr-clean]');
    var dirty = false;
    var mark = function () {
      if (dirty) { return; }
      dirty = true;
      if (hint) { hint.hidden = false; }
      if (calm) { calm.hidden = true; }
    };
    settingsForm.addEventListener('input', mark);
    settingsForm.addEventListener('change', mark);
    settingsForm.addEventListener('submit', function () { dirty = false; });
  }

  /* ---------------- copy buttons ---------------- */
  root.addEventListener('click', function (ev) {
    var btn = ev.target.closest ? ev.target.closest('[data-ypwr-copy]') : null;
    if (!btn) { return; }
    var el = document.getElementById(btn.getAttribute('data-ypwr-copy'));
    if (!el) { return; }
    var text = ('value' in el) ? el.value : el.textContent;
    var done = function () {
      var old = btn.textContent;
      btn.textContent = 'Copied';
      window.setTimeout(function () { btn.textContent = old; }, 1600);
    };
    var fallback = function () {
      try {
        if (el.select) { el.select(); }
        else {
          var r = document.createRange(); r.selectNodeContents(el);
          var s = window.getSelection(); s.removeAllRanges(); s.addRange(r);
        }
        if (document.execCommand('copy')) { done(); }
      } catch (e) { /* the text stays selected so it can be copied by hand */ }
    };
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(text).then(done, fallback);
    } else {
      fallback();
    }
  });
})();

/* The "Copy the text" button on the Privacy policy wording card. */
(function () {
  var button = document.getElementById('pwr-copy-policy');
  var box = document.getElementById('pwr-policy-text');
  var done = document.getElementById('pwr-copy-policy-done');
  if (!button || !box) { return; }
  button.addEventListener('click', function () {
    var finish = function (ok) { done.textContent = ok ? 'Copied.' : 'Could not copy. Use a download instead.'; };
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(box.value).then(function () { finish(true); }, function () { finish(false); });
      return;
    }
    try { box.select(); finish(document.execCommand('copy')); } catch (e) { finish(false); }
  });
})();
