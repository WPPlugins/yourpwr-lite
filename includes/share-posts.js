/* Advisor Hub, "Social posts" tab. Draws the picture on a canvas in the browser, from the plan
 * the page was given. Nothing typed here is sent anywhere or stored. */
(function () {
  'use strict';
  var root = document.getElementById('pwr-posts');
  var dataEl = document.getElementById('pwr-posts-data');
  if (!root || !dataEl) { return; }
  var D;
  try { D = JSON.parse(dataEl.textContent); } catch (e) { return; }
  var $ = function (id) { return document.getElementById(id); };
  var plan = D.plan || { foods: [], shop: [], score: 0, start: 0 };
  var SANS = 'system-ui,-apple-system,"Segoe UI",Roboto,"Helvetica Neue",Arial,sans-serif';
  var MONO = 'ui-monospace,SFMono-Regular,Menlo,Consolas,monospace';

  var SIZES = [
    { id: 'feed', nav: '4:5 feed', w: 1080, h: 1350, hint: 'Instagram, Facebook and LinkedIn feed posts (1080 x 1350).' },
    { id: 'square', nav: 'Square', w: 1080, h: 1080, hint: 'Works everywhere, including X (1080 x 1080).' },
    { id: 'story', nav: '9:16 story', w: 1080, h: 1920, hint: 'Stories, Reels and TikTok covers (1080 x 1920).' }
  ];
  var CWS = [{ id: 'cream', nav: 'Cream' }, { id: 'green', nav: 'Deep green' }];
  var COL = {
    cream: { bg1: '#f6f1e6', bg2: '#eaf2ee', ink: '#08392f', sub: '#31554b', accent: '#0b6b57', lab: '#0b6b57', avText: '#ffffff' },
    green: { bg1: '#0d5646', bg2: '#08392f', ink: '#ffffff', sub: 'rgba(255,255,255,.82)', accent: '#e9a93a', lab: '#8fd1bd', avText: '#08392f' }
  };

  var foodNames = plan.foods.map(function (f) { return f.n; });
  var top = 0;
  plan.foods.forEach(function (f, i) { if (f.adds > plan.foods[top].adds) { top = i; } });

  var POSTS = [
    { id: 'ten', group: 'From your report', src: true, nav: 'Ten foods', label: 'Your ten foods', head: 'Your ten foods, picked to work together.', sub: 'Not just ten strong foods on their own. The set that covers the most.',
      cap: 'This is the set of ten foods my quiz picked. Not the ten strongest on their own, but the ten that work together. Each has a serving in everyday measures.',
      capS: 'This is a sample set of ten foods from the quiz: not the ten strongest on their own, but the ten that work together. Each has a serving in everyday measures.' },
    { id: 'shop', group: 'From your report', src: true, nav: 'Weekly foods list', label: 'Your week', head: 'A weekly foods list, built for you.', sub: 'The ten foods turned into suggested additions with weekly amounts.',
      cap: 'The last part of the report turns the ten foods into a suggested weekly foods list, so there is less thinking at the supermarket.',
      capS: 'A report ends by turning the ten foods into a suggested weekly foods list, so there is less thinking at the supermarket. This one is a sample.' },
    { id: 'climb', group: 'From your report', src: true, maxPanel: 640, nav: 'Plan builds', label: 'The climb', head: 'Watch your plan build, one food at a time.', sub: 'Tick what you already eat, then see what the next food would add.',
      cap: 'You tick the foods you already eat and the plan builds. It is a projection out of 1000, not a grade.',
      capS: 'The plan builds one food at a time, in this sample. It is a projection out of 1000, not a grade.' },
    { id: 'food', group: 'From your report', src: true, maxPanel: 640, nav: 'One food', label: 'Food by food', head: 'See what each food adds to your plan.', sub: 'Every food shows how many points it adds, and a serving in everyday measures.',
      cap: 'Every food shows how many points it adds to the plan, so you can see which small change matters most.',
      capS: 'Every food shows how many points it adds to the plan, so you can see which small change matters most. This one is a sample.' }
  ];
  // Words that make a health claim or hand out a grade. Matched as whole words.
  var BLOCK = ['cure', 'cures', 'cured', 'curing', 'treat', 'treats', 'treatment', 'diagnose', 'diagnosis', 'detox', 'heal', 'heals', 'healed', 'healing',
    'lose weight', 'weight loss', 'excellent', 'outstanding', 'miracle', 'guaranteed', 'reverse', 'reverses', 'prevent', 'prevents'];

  var PANELS = {};
  var st = { post: 0, size: 0, cw: 'cream', food: top, ctl: {}, defHead: '', defOpen: '' };
  var cur = { text: '', tags: '', ok: true };
  var avatar = null;
  var queued = false;

  function esc(s) { return String(s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function pills(el, arr, key, onPick) {
    el.innerHTML = '';
    arr.forEach(function (x, i) {
      var b = document.createElement('button');
      b.type = 'button'; b.className = 'pwr-pp-pill'; b.textContent = x.nav;
      b.setAttribute('aria-pressed', (key === 'cw' ? x.id === st.cw : i === st[key]) ? 'true' : 'false');
      b.addEventListener('click', function () { if (key === 'cw') { st.cw = x.id; } else { st[key] = i; } onPick(); });
      el.appendChild(b);
    });
  }
  function blocked(text) {
    var low = (' ' + text.toLowerCase() + ' ').replace(/[^a-z ]/g, ' ').replace(/ +/g, ' ');
    for (var i = 0; i < BLOCK.length; i++) { if (low.indexOf(' ' + BLOCK[i] + ' ') > -1) { return BLOCK[i]; } }
    return null;
  }

  function defHead(P) { return P.headFn ? P.headFn() : P.head; }
  function defOpen(P) {
    if (P.open) { return P.open(!!D.own); }
    return D.own
      ? 'I took the quiz myself to see which foods it would pick for me. Here is my set.'
      : 'This is what the quiz builds for the people I work with. Here is a sample set.';
  }
  function setLinkById(id) {
    var links = D.links || [];
    for (var i = 0; i < links.length; i++) { if (links[i].id === id) { $('pp-link-pick').value = String(i); $('pp-link').value = links[i].url || ''; return true; } }
    return false;
  }

  // ------------------------------------------------------------------ drawing
  function rrect(c, x, y, w, h, r) {
    c.beginPath(); c.moveTo(x + r, y); c.arcTo(x + w, y, x + w, y + h, r); c.arcTo(x + w, y + h, x, y + h, r);
    c.arcTo(x, y + h, x, y, r); c.arcTo(x, y, x + w, y, r); c.closePath();
  }
  function setFont(c, weight, px, fam) { c.font = weight + ' ' + Math.round(px) + 'px ' + fam; }
  function spaced(c, px) { if ('letterSpacing' in c) { c.letterSpacing = px + 'px'; } }
  function fit(c, text, maxW) {
    if (c.measureText(text).width <= maxW) { return text; }
    var t = text;
    while (t.length > 1 && c.measureText(t + '…').width > maxW) { t = t.slice(0, -1); }
    return t.replace(/\s+$/, '') + '…';
  }
  // Wraps words into lines no wider than maxW. Each word keeps its colour flag.
  function wrap(c, words, maxW) {
    var lines = [], line = [], width = 0, sp = c.measureText(' ').width;
    words.forEach(function (w) {
      var ww = c.measureText(w.t).width;
      if (line.length && width + sp + ww > maxW) { lines.push(line); line = []; width = 0; }
      width += (line.length ? sp : 0) + ww; line.push(w);
    });
    if (line.length) { lines.push(line); }
    return lines;
  }
  function headWords(head) {
    var i = head.indexOf(','), words = [];
    var a = i > -1 ? head.slice(0, i + 1) : head, b = i > -1 ? head.slice(i + 1) : '';
    if (i === -1) {
      var all = head.split(/\s+/).filter(Boolean);
      if (all.length >= 4) { a = all.slice(0, -2).join(' '); b = all.slice(-2).join(' '); }
    }
    a.split(/\s+/).filter(Boolean).forEach(function (t) { words.push({ t: t, hi: false }); });
    b.split(/\s+/).filter(Boolean).forEach(function (t) { words.push({ t: t, hi: true }); });
    return words;
  }
  function chip(c, x, y, text, bg, fg, px) {
    setFont(c, 700, px, SANS); spaced(c, 0);
    var w = c.measureText(text).width + px * 1.4, h = px * 1.75;
    c.fillStyle = bg; rrect(c, x, y, w, h, h / 2); c.fill();
    c.fillStyle = fg; c.textBaseline = 'middle'; c.fillText(text, x + px * 0.7, y + h / 2 + 1); c.textBaseline = 'alphabetic';
    return w;
  }

  function drawPanel(c, p, x, y, w, h, C) {
    c.save();
    c.shadowColor = 'rgba(0,0,0,.28)'; c.shadowBlur = 56; c.shadowOffsetY = 26;
    c.fillStyle = '#ffffff'; rrect(c, x, y, w, h, 30); c.fill();
    c.restore();
    c.save(); rrect(c, x, y, w, h, 30); c.clip();
    var id = POSTS[st.post].id;
    if (PANELS[id]) { PANELS[id](c, x, y, w, h, POSTS[st.post]); }
    else if (id === 'ten' || id === 'shop') { drawList(c, id, x, y, w, h); }
    else if (id === 'climb') { drawClimb(c, x, y, w, h); }
    else { drawFood(c, x, y, w, h); }
    c.restore();
  }

  // Plain wrapping of a sentence into lines no wider than maxW (the font must be set already).
  function wrapText(c, text, maxW, maxLines) {
    var words = String(text).split(/\s+/), lines = [], line = '';
    words.forEach(function (w) {
      var t = line ? line + ' ' + w : w;
      if (line && c.measureText(t).width > maxW) { lines.push(line); line = w; } else { line = t; }
    });
    if (line) { lines.push(line); }
    if (lines.length > maxLines) { lines = lines.slice(0, maxLines); lines[maxLines - 1] = fit(c, lines[maxLines - 1] + '…', maxW); }
    return lines;
  }

  // Two columns of numbered rows: the ten foods with a serving, or the suggested weekly foods list.
  function drawList(c, id, x, y, w, h) {
    var rows = id === 'ten'
      ? plan.foods.map(function (f) { return { a: f.n, b: [f.serve, f.freq].filter(Boolean) }; })
      : plan.shop.map(function (s) { return { a: s.n, b: [s.amt] }; });
    var n = Math.max(rows.length, 1), per = Math.ceil(n / 2), pad = 34, colW = (w - pad * 2) / 2;
    var rowH = (h - pad * 2) / per, nl = id === 'ten' ? (rowH >= 92 ? 2 : 1) : 1;
    var namePx = Math.min(44, 0.9 * rowH / (1.15 + nl * 0.864)), subPx = namePx * 0.72;
    rows.forEach(function (r, i) {
      var col = i < per ? 0 : 1, row = i % per;
      var cx = x + pad + col * colW, cy = y + pad + row * rowH, dot = Math.min(50, rowH * 0.5);
      c.fillStyle = '#0b6b57'; c.beginPath(); c.arc(cx + dot / 2, cy + rowH / 2, dot / 2, 0, Math.PI * 2); c.fill();
      c.fillStyle = '#fff'; setFont(c, 800, dot * 0.52, SANS); c.textAlign = 'center'; c.textBaseline = 'middle';
      c.fillText(String(i + 1), cx + dot / 2, cy + rowH / 2 + 1); c.textAlign = 'left'; c.textBaseline = 'alphabetic';
      var tx = cx + dot + 16, maxW = colW - dot - 30;
      var subs = r.b.slice(0, nl);
      if (nl === 1 && r.b.length > 1) { subs = [r.b[0]]; }
      var block = namePx * 1.15 + subs.length * subPx * 1.2, top = cy + (rowH - block) / 2;
      setFont(c, 800, namePx, SANS); c.fillStyle = '#10241d';
      c.fillText(fit(c, r.a, maxW), tx, top + namePx);
      setFont(c, 400, subPx, SANS); c.fillStyle = '#566a62';
      subs.forEach(function (t, k) { c.fillText(fit(c, t, maxW), tx, top + namePx * 1.15 + subPx * 1.05 + k * subPx * 1.2); });
    });
  }

  // The score as each food is added in turn: ten bars climbing to where the plan ends up.
  function drawClimb(c, x, y, w, h) {
    var pad = 44, bx = x + pad, bw = w - pad * 2, scale = Math.max(0.85, Math.min(h / 520, 1.15)), climb = plan.climb || [], e = Math.max(0, Math.min(1000, plan.score)), s = Math.max(0, Math.min(1000, plan.start));
    c.textBaseline = 'alphabetic';
    setFont(c, 600, 22 * scale, MONO); spaced(c, 2); c.fillStyle = '#566a62';
    c.fillText('PROJECTED PLAN SCORE, OUT OF 1000', bx, y + pad + 20 * scale); spaced(c, 0);
    var ny = y + pad + 20 * scale + 112 * scale, big = 104 * scale;
    if (e > s) {
      setFont(c, 800, big * 0.7, SANS); c.fillStyle = '#7b8f87'; c.fillText(String(s), bx, ny);
      var sw = c.measureText(String(s)).width;
      setFont(c, 800, big * 0.5, SANS); c.fillText('  →  ', bx + sw, ny);
      var aw = c.measureText('  →  ').width;
      setFont(c, 800, big, SANS); c.fillStyle = '#0b6b57'; c.fillText(String(e), bx + sw + aw, ny);
    } else {
      setFont(c, 800, big, SANS); c.fillStyle = '#0b6b57'; c.fillText(String(e), bx, ny);
    }
    setFont(c, 400, 26 * scale, SANS); c.fillStyle = '#566a62';
    c.fillText('One more food in each bar. A projection, not a grade.', bx, ny + 44 * scale);
    var n = climb.length;
    if (!n) { return; }
    var top = ny + 70 * scale, bottom = y + h - pad - 30 * scale, gap = 12 * scale, cw = (bw - gap * (n - 1)) / n;
    climb.forEach(function (v, i) {
      var bh = Math.max(6, (bottom - top) * Math.max(0, Math.min(1000, v)) / 1000), cx = bx + i * (cw + gap);
      c.fillStyle = i === n - 1 ? '#0b6b57' : '#9ccdbd'; rrect(c, cx, bottom - bh, cw, bh, Math.min(10, cw / 3)); c.fill();
      setFont(c, 600, 20 * scale, MONO); c.fillStyle = '#566a62'; c.textAlign = 'center';
      c.fillText(String(i + 1), cx + cw / 2, bottom + 26 * scale); c.textAlign = 'left';
    });
  }

  // One food in detail: the food with the most points, or the one picked.
  function drawFood(c, x, y, w, h) {
    var f = plan.foods[st.food] || plan.foods[0];
    if (!f) { return; }
    var pad = 44, bx = x + pad, bw = w - pad * 2, scale = Math.max(0.85, Math.min(h / 520, 1.15));
    setFont(c, 800, 74 * scale, SANS); c.fillStyle = '#10241d'; c.textBaseline = 'alphabetic';
    var ty = y + pad + 62 * scale;
    c.fillText(fit(c, f.n, bw), bx, ty);
    var cx = bx, cy = ty + 24 * scale;
    cx += chip(c, cx, cy, f.g.toUpperCase(), '#e8f3ee', '#31554b', 20 * scale) + 12;
    if (f.star) { chip(c, cx, cy, '★ STAR PWR', '#fbefd5', '#7a4f06', 20 * scale); }
    var ly = cy + 36 * scale + 62 * scale, spx = 30 * scale;
    setFont(c, 400, spx, SANS); c.fillStyle = '#41564e';
    var serve = 'A serving: ' + f.serve + (f.freq ? ', ' + f.freq : '');
    var serveLines = wrapText(c, serve, bw, 2);
    serveLines.forEach(function (t, k) {
      if (k === 0) {
        setFont(c, 800, spx, SANS); c.fillStyle = '#10241d'; c.fillText('A serving: ', bx, ly);
        var lw = c.measureText('A serving: ').width;
        setFont(c, 400, spx, SANS); c.fillStyle = '#41564e'; c.fillText(t.replace('A serving: ', ''), bx + lw, ly);
      } else { c.fillText(t, bx, ly + k * spx * 1.3); }
    });
    ly += spx * 1.3 * serveLines.length + 4 * scale;
    var barY = y + h - pad - 70 * scale;
    if (f.lifts && f.lifts.length && ly + 28 * scale * 1.3 < barY - 34 * scale) {
      setFont(c, 400, 28 * scale, SANS); c.fillStyle = '#566a62';
      wrapText(c, 'Adds most to ' + f.lifts.join(' and ') + '.', bw, 2).forEach(function (t, k) { c.fillText(t, bx, ly + k * 28 * scale * 1.3); });
    }
    var top = Math.max.apply(null, plan.foods.map(function (q) { return q.adds; })) || 1, by = y + h - pad - 70 * scale;
    setFont(c, 800, 28 * scale, SANS); c.fillStyle = '#10241d'; c.textAlign = 'right'; c.fillText('+' + f.adds + ' points', bx + bw, by); 
    var pw = c.measureText('+' + f.adds + ' points').width;
    c.textAlign = 'left'; c.fillText(fit(c, 'Adds on top of the others', bw - pw - 20), bx, by);
    var bh = 26 * scale; by += 20 * scale;
    c.fillStyle = '#e6efe9'; rrect(c, bx, by, bw, bh, bh / 2); c.fill();
    c.fillStyle = '#0b6b57'; rrect(c, bx, by, Math.max(bh, bw * f.adds / top), bh, bh / 2); c.fill();
  }

  function draw() {
    var S = SIZES[st.size], P = POSTS[st.post], C = COL[st.cw], cv = $('pp-canvas'), c = cv.getContext('2d');
    if (cv.width !== S.w || cv.height !== S.h) { cv.width = S.w; cv.height = S.h; }
    var W = S.w, H = S.h, M = 70;
    var g = c.createLinearGradient(0, 0, W * 0.4, H); g.addColorStop(0, C.bg1); g.addColorStop(1, C.bg2);
    c.fillStyle = g; c.fillRect(0, 0, W, H);

    var name = $('pp-name').value.trim() || 'Your name', hand = $('pp-hand').value.trim(), head = $('pp-head').value.trim() || defHead(P);
    c.textBaseline = 'alphabetic'; c.textAlign = 'left';
    var topPad = H > 1500 ? 120 : 74;
    setFont(c, 600, 26, MONO); spaced(c, 4); c.fillStyle = C.lab; c.fillText(P.label.toUpperCase(), M, topPad + 26); spaced(c, 0);

    // Headline: shrinks until it fits in three lines (two in the square, which has less room).
    var words = headWords(head), px = H < 1200 ? 78 : 88, lines;
    for (;;) {
      setFont(c, 800, px, SANS); lines = wrap(c, words, W - M * 2 + 6);
      if (lines.length <= (H < 1200 ? 2 : 3) || px <= 54) { break; }
      px -= 4;
    }
    var y = topPad + 26 + 30 + px;
    lines.forEach(function (ln) {
      var x = M;
      ln.forEach(function (w, i) {
        setFont(c, 800, px, SANS); c.fillStyle = w.hi ? C.accent : C.ink;
        c.fillText(w.t, x, y); x += c.measureText(w.t + ' ').width;
      });
      y += px * 1.08;
    });

    // Sub line.
    var spx = H < 1200 ? 32 : 36;
    setFont(c, 400, spx, SANS); c.fillStyle = C.sub;
    var sl = wrap(c, (P.subFn ? P.subFn() : P.sub).split(/\s+/).map(function (t) { return { t: t }; }), W - M * 2).slice(0, 2);
    y += spx * 0.55;
    sl.forEach(function (ln) { c.fillText(ln.map(function (w) { return w.t; }).join(' '), M, y); y += spx * 1.3; });

    // Footer: avatar, name, handle, "Link in bio".
    var fy = H - 44 - 84, noteY = fy - 34;
    setFont(c, 500, 20, MONO); spaced(c, 0.8); c.fillStyle = C.sub; c.globalAlpha = 0.75;
    c.fillText((P.src ? (D.own ? 'My own report. ' : 'Sample report. ') : '') + 'General food guidance, not medical advice.', M, noteY); c.globalAlpha = 1; spaced(c, 0);
    var space = noteY - 40 - (y + 18), panelH = Math.max(space, 260), panelTop = y + 18;
    if (P.maxPanel && panelH > P.maxPanel) { panelTop += (panelH - P.maxPanel) / 2; panelH = P.maxPanel; }
    drawPanel(c, P.id, M + 16, panelTop, W - (M + 16) * 2, panelH, C);

    var ay = fy;
    if (avatar) {
      c.save(); c.beginPath(); c.arc(M + 42, ay + 42, 42, 0, Math.PI * 2); c.clip();
      var ar = avatar.width / avatar.height, dw = ar > 1 ? 84 * ar : 84, dh = ar > 1 ? 84 : 84 / ar;
      c.drawImage(avatar, M + 42 - dw / 2, ay + 42 - dh / 2, dw, dh); c.restore();
    } else {
      c.fillStyle = C.accent; c.beginPath(); c.arc(M + 42, ay + 42, 42, 0, Math.PI * 2); c.fill();
      c.fillStyle = C.avText; setFont(c, 800, 34, SANS); c.textAlign = 'center'; c.textBaseline = 'middle';
      c.fillText(name.split(/\s+/).map(function (w) { return w.charAt(0); }).slice(0, 2).join('').toUpperCase(), M + 42, ay + 44);
      c.textAlign = 'left'; c.textBaseline = 'alphabetic';
    }
    var linkW = (function () { setFont(c, 600, 28, MONO); return c.measureText('Link in bio →').width; })();
    var tx = M + 84 + 20, maxName = W - M - linkW - 30 - tx;
    setFont(c, 800, 34, SANS); c.fillStyle = C.ink; c.fillText(fit(c, name, maxName), tx, ay + 38);
    if (hand) { setFont(c, 500, 24, MONO); c.fillStyle = C.lab; c.fillText(fit(c, hand, maxName), tx, ay + 72); }
    setFont(c, 600, 28, MONO); c.fillStyle = C.lab; c.textAlign = 'right'; c.fillText('Link in bio →', W - M, ay + 54); c.textAlign = 'left';
  }

  // ------------------------------------------------------------------ the rest
  function refresh() {
    var P = POSTS[st.post];
    var head = $('pp-head').value.trim(), open = $('pp-open').value.trim();
    var hitHead = blocked(head), hitOpen = blocked(open), hit = hitHead || hitOpen, s = $('pp-status');
    if (hit) {
      s.className = 'pwr-pp-status is-bad';
      s.textContent = 'Blocked: “' + hit + '” in the ' + (hitHead ? 'headline' : 'opening line') + ' makes a health or grade claim. Change it to continue.';
    } else {
      s.className = 'pwr-pp-status is-ok';
      s.textContent = 'Wording check passed. Image and caption are ready to use.';
    }
    cur.ok = !hit;
    var link = $('pp-link').value.trim(), tags = $('pp-tags').value.trim(), comm = $('pp-comm').checked, f = plan.foods[st.food];
    var extra = '';
    var mine = D.own;
    if (P.id === 'ten' && foodNames.length) { extra = (mine ? 'My ten: ' : 'The sample ten: ') + foodNames.join(', ') + '.'; }
    if (P.id === 'climb' && mine && plan.score > plan.start) { extra = 'Mine goes from ' + plan.start + ' to ' + plan.score + '.'; }
    if (P.id === 'food' && f) { extra = f.n + ' adds ' + f.adds + ' points to ' + (mine ? 'my' : 'this sample') + ' plan.'; }
    if (P.extra) { extra = P.extra(!!mine) || ''; }
    var capText = P.capFn ? P.capFn(!!mine) : (mine ? P.cap : (P.capS || P.cap));
    var cta = P.cta || 'Take the quiz yourself';
    var lines = [open, '', capText];
    if (extra) { lines.push('', extra); }
    lines.push('', cta + ': ' + (link || '[link]') + ' (link in bio).');
    if (comm) { lines.push('', 'Disclosure: I earn a commission if you sign up through my link.'); }
    lines.push('', 'General food guidance, not medical advice.');
    if (tags) { lines.push('', tags); }
    cur.text = lines.join('\n').replace(/\n{3,}/g, '\n\n'); cur.tags = tags;
    var shown = esc(link || '[link]');
    $('pp-caption').innerHTML = esc(cur.text)
      .replace(esc(cta) + ': ' + shown, esc(cta) + ': <span class="pwr-pp-tag">' + shown + '</span>')
      .replace(/(#\w+)/g, '<span class="pwr-pp-tag">$1</span>');
    $('pp-copy').disabled = !cur.ok; $('pp-download').disabled = !cur.ok; $('pp-share').disabled = !cur.ok;
    $('pp-food-wrap').hidden = P.id !== 'food';
    $('pp-ctl-wrap').hidden = !P.ctl;
    $('pp-sizehint').textContent = SIZES[st.size].hint;
    if (!queued) { queued = true; requestAnimationFrame(function () { queued = false; draw(); }); }
  }
  // The post picker: one row of pills, or (with Pro's extra posts) a labelled row for each group.
  function postPills() {
    var el = $('pp-posts'), groups = [];
    el.innerHTML = '';
    POSTS.forEach(function (p, i) { if (groups.indexOf(p.group) === -1) { groups.push(p.group); } });
    POSTS.forEach(function (p, i) {
      var host = el;
      if (groups.length > 1) {
        var gid = 'pp-grp-' + groups.indexOf(p.group), row = $(gid);
        if (!row) {
          var wrapEl = document.createElement('div'), lab = document.createElement('p');
          wrapEl.className = 'pwr-pp-grp'; lab.className = 'pwr-pp-glab'; lab.textContent = p.group;
          row = document.createElement('div'); row.id = gid; row.className = 'pwr-pp-row';
          wrapEl.appendChild(lab); wrapEl.appendChild(row); el.appendChild(wrapEl);
        }
        host = row;
      }
      var b = document.createElement('button');
      b.type = 'button'; b.className = 'pwr-pp-pill'; b.textContent = p.nav;
      b.setAttribute('aria-pressed', i === st.post ? 'true' : 'false');
      b.addEventListener('click', function () { pickPost(i); });
      host.appendChild(b);
    });
  }
  // Switching post: the headline, opening line, link and control all start from that post's own.
  function pickPost(i) {
    st.post = i;
    var P = POSTS[i];
    st.defHead = defHead(P); $('pp-head').value = st.defHead;
    st.defOpen = defOpen(P); $('pp-open').value = st.defOpen;
    $('pp-tags').value = P.tags || '#foodideas #weeklymealplan #simplefood';
    if (P.link) { setLinkById(P.link); }
    fillCtl(P);
    build();
  }
  function fillCtl(P) {
    var sel = $('pp-ctl');
    sel.innerHTML = '';
    if (!P.ctl) { return; }
    $('pp-ctl-lab').textContent = P.ctl.label;
    var opts = P.ctl.opts(), seen = {};
    opts.forEach(function (o) {
      var host = sel;
      if (o.g) {
        if (!seen[o.g]) { var og = document.createElement('optgroup'); og.label = o.g; sel.appendChild(og); seen[o.g] = og; }
        host = seen[o.g];
      }
      var op = document.createElement('option'); op.value = o.v; op.textContent = o.t; host.appendChild(op);
    });
    if (st.ctl[P.id] === undefined) { st.ctl[P.id] = P.ctl.def ? P.ctl.def() : (opts[0] ? opts[0].v : ''); }
    sel.value = String(st.ctl[P.id]);
    if (P.onCtl) { P.onCtl(st.ctl[P.id], true); }
  }
  function build() {
    postPills();
    pills($('pp-sizes'), SIZES, 'size', build);
    pills($('pp-cws'), CWS, 'cw', build);
    refresh();
  }
  function note(msg) { var el = $('pp-copied'); el.textContent = msg; setTimeout(function () { el.textContent = ''; }, 2500); }
  function selectCaption() {
    try { var r = document.createRange(); r.selectNodeContents($('pp-caption')); var sel = window.getSelection(); sel.removeAllRanges(); sel.addRange(r); } catch (e) { /* nothing to select */ }
    note('Select the caption text and copy it by hand.');
  }
  function copy(text, msg) {
    if (!text) { note('Nothing to copy.'); return; }
    if (navigator.clipboard && navigator.clipboard.writeText) { navigator.clipboard.writeText(text).then(function () { note(msg); }, selectCaption); } else { selectCaption(); }
  }
  function fileName() { return 'yourpwr-' + POSTS[st.post].id + '-' + SIZES[st.size].id + '.png'; }
  function withBlob(cb) {
    draw();
    try { $('pp-canvas').toBlob(function (b) { if (b) { cb(b); } else { note('The picture could not be made in this browser.'); } }, 'image/png'); }
    catch (e) { note('The picture could not be made in this browser. Your profile photo may be hosted elsewhere: try removing it.'); }
  }

  // ------------------------------------------------------------------ the plate posts
  // Drawn from plan.plate (PlatePosts.php): the plate as the report has it. Left out when a report has none.
  var PL = plan.plate || null;
  if (PL && PL.foods > 0) {
    (function () {
      var AREA = ['veg', 'fruit', 'starch', 'protein', 'dairy'];
      var FILL = { veg: '#1c7f5a', fruit: '#a8427a', starch: '#c98f1a', protein: '#c2562c', dairy: '#2f6fa3' };
      var ON = { veg: '#ffffff', fruit: '#ffffff', starch: '#2b1d04', protein: '#ffffff', dairy: '#ffffff' };
      var NAME = { veg: 'VEGETABLES', fruit: 'FRUIT', starch: 'STARCHY', protein: 'PROTEIN', dairy: 'DAIRY' };
      var INK = '#10241d', MUTE = '#566a62', TRACK = '#e6efe9';
      var perDay = Number(PL.perDay) || 0;
      function joinAnd(list) { return list.length < 2 ? (list[0] || '') : list.slice(0, -1).join(', ') + ' and ' + list[list.length - 1]; }
      function txt(c, s, x, y, weight, px, color, align, maxW) {
        setFont(c, weight, px, SANS); c.fillStyle = color; c.textAlign = align || 'left'; c.textBaseline = 'alphabetic';
        c.fillText(maxW ? fit(c, s, maxW) : s, x, y); c.textAlign = 'left';
      }
      function caps(c, s, x, y, px, align) {
        setFont(c, 600, px, MONO); spaced(c, 1.5); c.fillStyle = MUTE; c.textAlign = align || 'left'; c.textBaseline = 'alphabetic'; c.fillText(s, x, y); spaced(c, 0); c.textAlign = 'left';
      }
      function num1(v) { return (Math.round(v * 10) / 10).toFixed(1).replace(/\.0$/, ''); }

      // Degrees for each slice: sized by the servings in the plan, or the Eatwell Guide's proportions.
      function angles(mode) {
        var sv = PL.servings || {}, tot = 0, out = {};
        AREA.forEach(function (k) { tot += sv[k] || 0; });
        if (mode === 'eat') {
          var fv = (sv.veg || 0) + (sv.fruit || 0), share = fv > 0 ? (sv.veg || 0) / fv : 0.5;
          out = { veg: 40 * share / 99 * 360, fruit: 40 * (1 - share) / 99 * 360, starch: 38 / 99 * 360, protein: 12 / 99 * 360, dairy: 8 / 99 * 360 };
        } else {
          AREA.forEach(function (k) { out[k] = tot > 0 ? (sv[k] || 0) / tot * 360 : 0; });
        }
        return { deg: out, tot: tot };
      }
      // A ring of slices, clockwise from the top. The middle shows the 5-a-day figure (your plate) or a label (the guide).
      function donut(c, cx, cy, R, mode) {
        var A = angles(mode), r0 = R * 0.33, a0 = 0, mid = (R + r0) / 2;
        c.save(); c.fillStyle = '#ffffff'; c.beginPath(); c.arc(cx, cy, R + 6, 0, Math.PI * 2); c.fill();
        c.strokeStyle = '#d5e3dd'; c.lineWidth = 2; c.stroke(); c.restore();
        AREA.forEach(function (k) {
          var d = A.deg[k]; if (d < 0.05) { return; }
          var s = (a0 - 90) * Math.PI / 180, e = (a0 + d - 90) * Math.PI / 180;
          c.beginPath(); c.arc(cx, cy, R, s, e); c.arc(cx, cy, r0, e, s, true); c.closePath();
          c.fillStyle = FILL[k]; c.fill(); c.lineWidth = Math.max(3, R * 0.02); c.strokeStyle = '#ffffff'; c.lineJoin = 'round'; c.stroke();
          var m = (a0 + d / 2 - 90) * Math.PI / 180, lx = cx + Math.cos(m) * mid, ly = cy + Math.sin(m) * mid;
          var pct = mode === 'eat' ? (k === 'veg' || k === 'fruit' ? '' : Math.round({ starch: 38, protein: 12, dairy: 8 }[k]) + '%') : (A.tot > 0 ? Math.round(100 * (PL.servings[k] || 0) / A.tot) + '%' : '');
          if (d >= 14 && pct) {
            var big = d >= 26;
            txt(c, pct, lx, ly + (big ? -R * 0.02 : R * 0.06), 800, R * (big ? 0.15 : 0.11), ON[k], 'center');
            if (big) { txt(c, NAME[k], lx, ly + R * 0.1, 600, R * 0.075, ON[k], 'center'); }
          }
          a0 += d;
        });
        if (mode === 'eat') {
          // Fruit and veg together are 40% in the guide: one bracket and one label over both slices.
          var fvd = A.deg.veg + A.deg.fruit, fm = (fvd / 2 - 90) * Math.PI / 180;
          txt(c, '40%', cx + Math.cos(fm) * mid, cy + Math.sin(fm) * mid + R * 0.04, 800, R * 0.15, '#ffffff', 'center');
          txt(c, 'FRUIT + VEG', cx + Math.cos(fm) * mid, cy + Math.sin(fm) * mid + R * 0.16, 600, R * 0.07, '#ffffff', 'center');
        }
        c.fillStyle = '#08392f'; c.beginPath(); c.arc(cx, cy, r0 - R * 0.05, 0, Math.PI * 2); c.fill();
        if (mode === 'eat') {
          txt(c, 'Eatwell', cx, cy - R * 0.02, 800, R * 0.11, '#ffffff', 'center');
          txt(c, 'Guide', cx, cy + R * 0.11, 800, R * 0.11, '#e9a93a', 'center');
        } else {
          txt(c, num1(perDay), cx, cy + R * 0.06, 800, R * 0.2, '#ffffff', 'center');
          txt(c, 'a day', cx, cy + R * 0.2, 800, R * 0.1, '#e9a93a', 'center');
        }
      }

      PANELS.plate = function (c, x, y, w, h) {
        var pad = 36, lab = 44, d = Math.min(h - pad * 2 - lab, (w - pad * 2) / 2 - 20);
        var R = d / 2 - 6, top = y + (h - d - lab) / 2, cy = top + d / 2, c1 = x + w / 4, c2 = x + w * 3 / 4;
        donut(c, c1, cy, R, 'opt'); donut(c, c2, cy, R, 'eat');
        var ly = top + d + lab - 8;
        caps(c, 'YOUR PLATE', c1, ly, 22, 'center'); caps(c, 'EATWELL GUIDE (REFERENCE)', c2, ly, 20, 'center');
      };

      // Five rings for the day's 5 a day, filled to the average, and the foods that count.
      PANELS.fiveaday = function (c, x, y, w, h) {
        var pad = 40, bx = x + pad, bw = w - pad * 2, sc = Math.max(0.8, Math.min(h / 480, 1.15));
        var used = (118 + 38 + 86 + 46 + 6 + 2 * (26 * 1.9 + 12)) * sc, ny = y + Math.max(pad, (h - used) / 2) + 118 * sc;
        setFont(c, 800, 130 * sc, SANS); c.fillStyle = '#0b6b57'; c.textBaseline = 'alphabetic'; c.fillText(num1(perDay), bx, ny);
        var nw = c.measureText(num1(perDay)).width;
        txt(c, 'portions of fruit and veg', bx + nw + 22, ny - 52 * sc, 700, 32 * sc, INK, 'left', bw - nw - 22);
        txt(c, 'a day, on average across the week', bx + nw + 22, ny - 14 * sc, 400, 28 * sc, MUTE, 'left', bw - nw - 22);
        var dy = ny + 38 * sc, dd = Math.min(86 * sc, (bw - 4 * 14) / 5), fill = Math.max(0, Math.min(5, perDay));
        for (var i = 0; i < 5; i++) {
          var cx = bx + dd / 2 + i * (dd + 14), cy = dy + dd / 2, f = Math.max(0, Math.min(1, fill - i));
          c.fillStyle = TRACK; c.beginPath(); c.arc(cx, cy, dd / 2, 0, Math.PI * 2); c.fill();
          if (f > 0) {
            c.fillStyle = '#0b6b57'; c.beginPath();
            if (f >= 1) { c.arc(cx, cy, dd / 2, 0, Math.PI * 2); } else { c.moveTo(cx, cy); c.arc(cx, cy, dd / 2, -Math.PI / 2, -Math.PI / 2 + Math.PI * 2 * f); c.closePath(); }
            c.fill();
          }
          txt(c, String(i + 1), cx, cy + dd * 0.17, 800, dd * 0.42, f >= 1 ? '#ffffff' : INK, 'center');
        }
        // The foods that count.
        var cy2 = dy + dd + 46 * sc, chipPx = 26 * sc, chH = chipPx * 1.9, cx2 = bx, rowY = cy2;
        caps(c, 'FOODS ON YOUR PLATE THAT COUNT', bx, cy2 - 12 * sc, 20 * sc);
        rowY = cy2 + 6 * sc;
        var left = (y + h - pad) - rowY, rows = Math.max(1, Math.floor(left / (chH + 12 * sc))), r = 0, shown = 0;
        var items = PL.counts || [];
        for (var k = 0; k < items.length; k++) {
          var lbl = items[k][0] + (items[k][2] === 'p' ? ' (once a day)' : '');
          setFont(c, 700, chipPx, SANS);
          var cw = c.measureText(lbl).width + chipPx * 1.4;
          if (cx2 + cw > bx + bw) { r++; cx2 = bx; }
          if (r >= rows) { break; }
          var yy = rowY + r * (chH + 12 * sc);
          c.fillStyle = '#e8f3ee'; rrect(c, cx2, yy, cw, chH, chH / 2); c.fill();
          txt(c, lbl, cx2 + chipPx * 0.7, yy + chH / 2 + chipPx * 0.34, 700, chipPx, '#31554b');
          cx2 += cw + 10 * sc; shown++;
        }
        if (shown < items.length) { txt(c, '+' + (items.length - shown) + ' more', cx2, rowY + r * (chH + 12 * sc) + chH / 2 + chipPx * 0.34, 700, chipPx, MUTE); }
      };

      // Seven rows, Monday to Sunday: the foods that fall on the day, and its fruit and veg portions.
      PANELS.plateweek = function (c, x, y, w, h) {
        var pad = 30, rows = 7, rh = (h - pad * 2) / rows, bx = x + pad, bw = w - pad * 2;
        var dayW = 96, barW = Math.min(170, bw * 0.22), barX = x + w - pad - barW - 78, namePx = Math.min(30, rh * 0.46), two = rh >= 76, listPx = two ? namePx * 0.82 : namePx;
        (PL.dayNames || ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun']).forEach(function (dn, i) {
          var ry = y + pad + i * rh, cyy = ry + rh / 2;
          if (i % 2 === 0) { c.fillStyle = '#f3f8f5'; c.fillRect(x, ry, w, rh); }
          txt(c, dn.toUpperCase(), bx, cyy + namePx * 0.3, 800, namePx * 0.9, '#0b6b57');
          var names = (PL.week && PL.week[i]) || [];
          var nw = barX - (bx + dayW) - 24;
          if (two && names.length) {
            setFont(c, 500, listPx, SANS); c.fillStyle = INK; c.textBaseline = 'alphabetic';
            var nl = wrapText(c, names.join(', '), nw, 2);
            nl.forEach(function (t, k) { c.fillText(t, bx + dayW, cyy + listPx * 0.34 - (nl.length - 1) * listPx * 0.6 + k * listPx * 1.2); });
          } else {
            txt(c, names.join(', ') || 'Rest day', bx + dayW, cyy + namePx * 0.34, 500, namePx, names.length ? INK : MUTE, 'left', nw);
          }
          var v = (PL.days && PL.days[i]) || 0, bh = Math.min(22, rh * 0.3);
          c.fillStyle = TRACK; rrect(c, barX, cyy - bh / 2, barW, bh, bh / 2); c.fill();
          if (v > 0) { c.fillStyle = v >= 5 ? '#0b6b57' : '#7cc3ad'; rrect(c, barX, cyy - bh / 2, Math.max(bh, barW * Math.min(1, v / 5)), bh, bh / 2); c.fill(); }
          txt(c, num1(v), x + w - pad, cyy + namePx * 0.34, 800, namePx, INK, 'right');
        });
      };

      // A plate to print, and what to do with it.
      PANELS.plateadv = function (c, x, y, w, h) {
        var pad = 40, d = Math.min(h - pad * 2, w * 0.44), R = d / 2 - 6, cy = y + h / 2, cx = x + pad + d / 2;
        donut(c, cx, cy, R, 'opt');
        var tx = x + pad + d + 44, tw = x + w - pad - tx;
        var steps = ['Tick the foods you will eat', 'Choose how many days a week', 'Download or print the plate', 'Book time with me to talk it through'];
        var sc = Math.max(0.8, Math.min(h / 480, 1.1)), px = 31 * sc, dot = 54 * sc, rowH = Math.min(120 * sc, (h - pad * 2) / 4);
        steps.forEach(function (s, i) {
          var ry = y + h / 2 - rowH * 2 + i * rowH, yy = ry + rowH / 2;
          c.fillStyle = '#0b6b57'; c.beginPath(); c.arc(tx + dot / 2, yy, dot / 2, 0, Math.PI * 2); c.fill();
          txt(c, String(i + 1), tx + dot / 2, yy + dot * 0.18, 800, dot * 0.52, '#ffffff', 'center');
          setFont(c, 700, px, SANS); c.fillStyle = INK;
          var lines = wrapText(c, s, tw - dot - 20, 2);
          lines.forEach(function (t, k) { c.fillText(t, tx + dot + 20, yy - (lines.length - 1) * px * 0.6 + px * 0.34 + k * px * 1.2); });
        });
      };

      var mineOr = function (mine, a, b) { return mine ? a : b; };
      POSTS.push(
        { id: 'plate', group: 'From your report', src: true, maxPanel: 640, nav: 'Your plate', label: 'Your plate', link: 'full', tags: '#healthyplate #eatwellguide #foodideas',
          head: 'Your plan, drawn as a plate.', sub: 'Every slice is a food group, sized by what is in the plan.',
          open: function (m) { return mineOr(m, 'I put my foods on a plate to see what my week looks like. Here it is.', 'This is what a plate looks like when it is built from the foods the quiz picks. A sample.'); },
          cap: 'The slices are sized by the servings in each food group. The Eatwell Guide sits beside it for reference, not as a target.',
          capS: 'The slices are sized by the servings in each food group in this sample plan. The Eatwell Guide sits beside it for reference, not as a target.',
          cta: 'Make your own plate',
          extra: function (m) { return m ? 'There are ' + PL.foods + ' foods on mine.' : ''; } },
        { id: 'fiveaday', group: 'From your report', src: true, maxPanel: 560, nav: '5 a day', label: 'Your 5 a day', link: 'full', tags: '#5aday #fruitandveg #simplefood',
          head: 'How close is your plate to 5 a day?', sub: 'Fruit and veg portions, averaged across the week and counted the NHS way.',
          open: function (m) { return mineOr(m, 'I counted the fruit and veg on my plate to see how close I get to 5 a day.', 'This is how a plan counts towards 5 a day. A sample.'); },
          cap: 'Portions follow the NHS 5 A DAY rules: 80 g is one portion, beans and pulses count once a day however much you eat, dried fruit counts at 30 g, and potatoes do not count.',
          capS: 'Portions follow the NHS 5 A DAY rules: 80 g is one portion, beans and pulses count once a day however much you eat, dried fruit counts at 30 g, and potatoes do not count. This one is a sample.',
          cta: 'Count your own',
          extra: function (m) {
            var s = (m ? 'Mine averages ' : 'The sample averages ') + num1(perDay) + ' portions a day.';
            if (perDay < 5 && PL.ideas && PL.ideas.length) { s += ' Easy additions: ' + joinAnd(PL.ideas) + '.'; }
            return s;
          } },
        { id: 'plateweek', group: 'From your report', src: true, maxPanel: 700, nav: 'Plate week', label: 'Your week', link: 'full', tags: '#weeklymealplan #foodideas #simplefood',
          head: 'Your week, laid out day by day.', sub: 'Which foods fall on which days, with each day\'s fruit and veg portions.',
          open: function (m) { return mineOr(m, 'I spread my foods across the week so it is not all at once. Here is how it falls.', 'This is how a week can be laid out from the foods the quiz picks. A sample.'); },
          cap: 'Each food is spread across the days it suits, with a count of fruit and veg portions for each day. The bar fills towards 5.',
          capS: 'Each food is spread across the days it suits in this sample, with a count of fruit and veg portions for each day. The bar fills towards 5.',
          cta: 'Plan your own week' },
        { id: 'plateadv', group: 'From your report', src: true, maxPanel: 600, nav: 'Print and talk', label: 'A plate to talk through', link: 'full', tags: '#healthyeating #foodplan #nutritionsupport',
          head: 'A plate you can print and talk through.', sub: 'Tick the foods, pick the days, then bring it to our next chat.',
          open: function (m) { return mineOr(m, 'I use the plate with the people I work with. It prints well and gives us something to talk through. Here is mine.', 'I use a plate like this with the people I work with: it prints well and gives us something to talk through. This is a sample.'); },
          cap: 'The report has a plate to tick, a 5-a-day count and a week to plan. You can download it as a picture or print it, and bring it to a conversation.',
          capS: 'The report has a plate to tick, a 5-a-day count and a week to plan. You can download it as a picture or print it, and bring it to a conversation. This one is a sample.',
          cta: 'Make your own plate' }
      );
    })();
  }


  // Setup.
  $('pp-name').value = D.name || '';
  var pick = $('pp-link-pick');
  (D.links || []).forEach(function (l, i) { var o = document.createElement('option'); o.value = String(i); o.textContent = l.label; pick.appendChild(o); });
  function setLink() { var l = (D.links || [])[parseInt(pick.value, 10) || 0]; $('pp-link').value = l ? l.url : ''; }
  setLink();
  var foodSel = $('pp-food');
  plan.foods.forEach(function (f, i) { var o = document.createElement('option'); o.value = String(i); o.textContent = f.n + '  (+' + f.adds + ')'; foodSel.appendChild(o); });
  foodSel.value = String(st.food);
  st.defHead = defHead(POSTS[0]); $('pp-head').value = st.defHead;
  st.defOpen = defOpen(POSTS[0]); $('pp-open').value = st.defOpen;
  $('pp-tags').value = POSTS[0].tags || '#foodideas #weeklymealplan #simplefood';

  ['pp-name', 'pp-hand', 'pp-link', 'pp-head', 'pp-open', 'pp-tags'].forEach(function (id) { $(id).addEventListener('input', refresh); });
  $('pp-comm').addEventListener('change', refresh);
  pick.addEventListener('change', function () { setLink(); refresh(); });
  foodSel.addEventListener('change', function () { st.food = parseInt(foodSel.value, 10) || 0; refresh(); });
  $('pp-ctl').addEventListener('change', function () {
    var P = POSTS[st.post], v = $('pp-ctl').value;
    st.ctl[P.id] = v;
    if (P.onCtl) { P.onCtl(v, false); }
    refresh();
  });
  $('pp-copy').addEventListener('click', function () { copy(cur.text, 'Caption copied.'); });
  $('pp-copytags').addEventListener('click', function () { copy(cur.tags, 'Hashtags copied.'); });
  $('pp-download').addEventListener('click', function () {
    withBlob(function (b) {
      var a = document.createElement('a'), u = URL.createObjectURL(b);
      a.href = u; a.download = fileName(); document.body.appendChild(a); a.click(); document.body.removeChild(a);
      setTimeout(function () { URL.revokeObjectURL(u); }, 4000);
    });
  });
  if (navigator.share && navigator.canShare) {
    $('pp-share').hidden = false;
    $('pp-share').addEventListener('click', function () {
      withBlob(function (b) {
        var file = new File([b], fileName(), { type: 'image/png' });
        if (!navigator.canShare({ files: [file] })) { note('This browser cannot share a picture. Use Download instead.'); return; }
        navigator.share({ files: [file], text: cur.text }).catch(function () { /* cancelled */ });
      });
    });
  }
  if (D.image) {
    var im = new Image(); im.crossOrigin = 'anonymous';
    im.onload = function () { avatar = im; refresh(); };
    im.onerror = function () { avatar = null; };
    im.src = D.image;
  }
  build();
})();
