/* "Your Plate" (PlateSection): the person's foods drawn as a plate, a running 5-a-day
 * count with ideas, their week, and an image of the plate to download or print.
 *
 * Reads the JSON block #pwr-plate-data (every food the plan model knows about with where
 * it sits on the plate and how it counts towards 5 a day, the plan's foods and boosts, any
 * saved choices, and where to save), and draws into #plRoot. PHP's PlateMap holds the same
 * rules and checks what is saved.
 *
 * Every plan gets the plate, the 5-a-day count, the week and the image. The Eatwell Guide
 * layout and the comparison with it are on whenever swaps are (D.pro, from the report
 * renderer's flag, which is on for every plan). Choices are saved to the report's
 * own link a moment after each change, unless the viewer is the advisor.
 */
(function () {
  'use strict';

  var dataNode = document.getElementById('pwr-plate-data');
  var rootEl = document.getElementById('plRoot');
  if (!dataNode || !rootEl) { return; }

  var D;
  try { D = JSON.parse(dataNode.textContent); } catch (e) { return; }
  if (!D || !D.foods || !D.foods.length) { return; }

  var G = {
    veg: { name: 'Vegetables', short: 'Vegetables' },
    fruit: { name: 'Fruit', short: 'Fruit' },
    starch: { name: 'Starchy foods', short: 'Starchy' },
    protein: { name: 'Protein foods', short: 'Protein' },
    dairy: { name: 'Dairy and alternatives', short: 'Dairy' },
    cook: { name: 'Cook with', sub: 'oils, herbs, spices' },
    drink: { name: 'Drink with', sub: 'teas and drinks' }
  };
  var PICK_ORDER = ['veg', 'fruit', 'protein', 'starch', 'dairy', 'cook', 'drink'];
  var ORD = ['veg', 'fruit', 'starch', 'protein', 'dairy', 'oils'];
  var GUIDE = { fv: 40, starch: 38, protein: 12, dairy: 8, oils: 1 };
  var DAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
  var SHAPES = D.shapes || {};
  var PRO = !!D.pro;
  var reduce = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;

  function $(id) { return document.getElementById(id); }
  function esc(s) { return String(s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function r1(x) { return Math.round(x * 10) / 10; }
  function icon(key, size, sw) {
    return '<svg viewBox="0 0 100 100" width="' + size + '" height="' + size + '" fill="none" stroke="currentColor" stroke-width="' + (sw || 4) + '" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + (SHAPES[key] || SHAPES.generic || '') + '</svg>';
  }

  /* ---------- foods and state ---------- */
  var FOODS = D.foods.map(function (f) {
    return { id: f.id, n: f.n, g: f.a, s: f.s, u: f.u, w0: f.w, w: f.w, e: f.e ? 1 : 0, p: f.p || 0, have: !!f.have,
      five: f.k ? { k: f.k, q: f.q } : null, am: f.am || null, on: 0, inList: 0, days: null, sug: false,
      bs: (D.work && D.work.by && D.work.by[f.id]) || '' };
  });
  var byId = {};
  FOODS.forEach(function (f) { byId[f.id] = f; });
  (D.boosts || []).forEach(function (id) { if (byId[id]) { byId[id].sug = true; } });

  var mode = 'opt';
  var ideaOffset = 0;
  var lastPlan = {};

  function resetToPlan() {
    FOODS.forEach(function (f) { f.on = 0; f.inList = 0; f.days = null; f.w = f.w0; });
    (D.plan || []).forEach(function (id) { if (byId[id]) { byId[id].on = 1; byId[id].inList = 1; } });
  }
  function applySaved(s) {
    if (!s || !s.list) { return false; }
    FOODS.forEach(function (f) { f.on = 0; f.inList = 0; f.days = null; f.w = f.w0; });
    s.list.forEach(function (id) { if (byId[id]) { byId[id].inList = 1; } });
    (s.on || []).forEach(function (id) { if (byId[id]) { byId[id].on = 1; byId[id].inList = 1; } });
    Object.keys(s.w || {}).forEach(function (id) { if (byId[id]) { byId[id].w = s.w[id]; } });
    Object.keys(s.days || {}).forEach(function (id) { if (byId[id] && s.days[id].length) { byId[id].days = s.days[id].slice(); byId[id].w = byId[id].days.length; } });
    if (PRO && s.layout === 'eat') { mode = 'eat'; }
    return true;
  }
  if (!applySaved(D.saved)) { resetToPlan(); }

  /* ---------- maths ---------- */
  function onFoods(g) { return FOODS.filter(function (f) { return f.on && (!g || f.g === g); }); }
  function serv(g) { return onFoods(g).reduce(function (a, f) { return a + f.w; }, 0); }
  function shares() {
    var s = { veg: serv('veg'), fruit: serv('fruit'), starch: serv('starch'), protein: serv('protein'), dairy: serv('dairy') };
    return { s: s, t: s.veg + s.fruit + s.starch + s.protein + s.dairy };
  }
  function targets() {
    var sh = shares(), s = sh.s, t = sh.t;
    if (mode === 'opt') { return t ? [s.veg, s.fruit, s.starch, s.protein, s.dairy, 0].map(function (x) { return x / t * 360; }) : [0, 0, 0, 0, 0, 0]; }
    var r = (s.veg + s.fruit) ? s.veg / (s.veg + s.fruit) : 0.5;
    return [GUIDE.fv * r, GUIDE.fv * (1 - r), GUIDE.starch, GUIDE.protein, GUIDE.dairy, GUIDE.oils].map(function (x) { return x / 99 * 360; });
  }
  function spreadDays(f) {
    var w = f.w, step = 7 / w, shift = ((FOODS.indexOf(f) * 0.618034) % 1) * step, ds = [], i;
    for (i = 0; i < w; i++) { ds.push(Math.min(6, Math.floor(i * step + shift))); }
    return ds;
  }
  function weekGrid() {
    var days = [], i;
    for (i = 0; i < 7; i++) { days.push({ foods: [], fv: 0, pulse: 0, v: 0 }); }
    var used = {}, plan = {}, on = onFoods();
    var pulses = on.filter(function (f) { return f.five && f.five.k === 'p'; });
    // pulses count once a day, so keep them on separate days where possible
    pulses.filter(function (f) { return f.days; }).forEach(function (f) { plan[f.id] = f.days.slice(); f.days.forEach(function (d) { used[d] = 1; }); });
    pulses.filter(function (f) { return !f.days; }).sort(function (a, b) { return b.w - a.w; }).forEach(function (f) {
      var chosen = {}, list = [];
      spreadDays(f).forEach(function (d) {
        var pick = d, o, c, k, cands;
        if (used[pick] || chosen[pick]) {
          search: for (o = 1; o < 7; o++) {
            cands = [d + o, d - o];
            for (k = 0; k < 2; k++) { c = cands[k]; if (c >= 0 && c < 7 && !used[c] && !chosen[c]) { pick = c; break search; } }
          }
        }
        while (chosen[pick]) { pick = (pick + 1) % 7; }
        chosen[pick] = 1; used[pick] = 1; list.push(pick);
      });
      plan[f.id] = list;
    });
    on.forEach(function (f) { if (!plan[f.id]) { plan[f.id] = f.days ? f.days.slice() : spreadDays(f); } });
    on.forEach(function (f) {
      plan[f.id].forEach(function (d) {
        days[d].foods.push(f);
        if (f.five) { if (f.five.k === 'f') { days[d].fv += f.five.q; } else { days[d].pulse = 1; } }
      });
    });
    days.forEach(function (d) { d.v = d.fv + d.pulse; d.foods.sort(function (a, b) { return FOODS.indexOf(a) - FOODS.indexOf(b); }); });
    lastPlan = plan;
    return days;
  }
  function fiveADay() {
    var weekly = weekGrid().reduce(function (a, d) { return a + d.v; }, 0);
    return { weekly: weekly, perDay: weekly / 7 };
  }

  /* ---------- plate ---------- */
  var C = 270, R = 190, RI = 62, cur = [0, 0, 0, 0, 0, 0], raf = 0;
  function pt(a, r) { var t = (a - 90) * Math.PI / 180; return [C + r * Math.cos(t), C + r * Math.sin(t)]; }
  function f1(n) { return n.toFixed(1); }
  function arc(a0, a1, r0, r1) {
    if (a1 - a0 >= 359.9) { a1 = a0 + 359.9; }
    var p0 = pt(a0, r1), p1 = pt(a1, r1), p2 = pt(a1, r0), p3 = pt(a0, r0), L = (a1 - a0) > 180 ? 1 : 0;
    return 'M' + f1(p3[0]) + ' ' + f1(p3[1]) + 'L' + f1(p0[0]) + ' ' + f1(p0[1]) + 'A' + r1 + ' ' + r1 + ' 0 ' + L + ' 1 ' + f1(p1[0]) + ' ' + f1(p1[1]) +
      'L' + f1(p2[0]) + ' ' + f1(p2[1]) + 'A' + r0 + ' ' + r0 + ' 0 ' + L + ' 0 ' + f1(p3[0]) + ' ' + f1(p3[1]) + 'Z';
  }
  function arcLine(a0, a1, r) {
    var p0 = pt(a0, r), p1 = pt(a1, r);
    return 'M' + f1(p0[0]) + ' ' + f1(p0[1]) + 'A' + r + ' ' + r + ' 0 ' + ((a1 - a0) > 180 ? 1 : 0) + ' 1 ' + f1(p1[0]) + ' ' + f1(p1[1]);
  }
  function drawPlate() {
    var sh = shares(), s = sh.s, t = sh.t, tot = cur.reduce(function (a, b) { return a + b; }, 0), pd = fiveADay().perDay;
    function pct(k) { return t ? Math.round(100 * s[k] / t) : 0; }
    var names = mode === 'opt' ? { veg: 'Vegetables', fruit: 'Fruit', starch: 'Starchy', protein: 'Protein', dairy: 'Dairy' } : { veg: 'Vegetables', fruit: 'Fruit', starch: 'Starchy', protein: 'Protein', dairy: 'Dairy', oils: 'Oils' };
    var out = '<circle cx="' + C + '" cy="' + C + '" r="' + (R + 6) + '" style="fill:var(--panel);stroke:var(--line)" stroke-width="2"/>';
    if (tot < 1) {
      out += '<circle cx="' + C + '" cy="' + C + '" r="' + ((R + RI) / 2) + '" fill="none" style="stroke:var(--line)" stroke-width="' + (R - RI) + '" stroke-dasharray="6 6"/>' +
        '<text x="' + C + '" y="' + (C - 92) + '" text-anchor="middle" style="fill:var(--ink2);font-size:15px">Tick some foods</text><text x="' + C + '" y="' + (C - 72) + '" text-anchor="middle" style="fill:var(--ink2);font-size:15px">to fill the plate</text>';
    } else {
      var a0 = 0, labels = '', icons = '';
      ORD.forEach(function (k, i) {
        var a = cur[i], a1 = a0 + a;
        if (a > 0.05) {
          var foodsOn = onFoods(k), solid = mode === 'opt' || foodsOn.length > 0 || k === 'oils';
          var path = arc(a0, a1, RI, R);
          if (solid) { out += '<path d="' + path + '" style="fill:var(--' + k + ');stroke:var(--panel)" stroke-width="4" stroke-linejoin="round"/>'; }
          else { out += '<path d="' + path + '" style="fill:var(--' + k + '-t);stroke:var(--' + k + ')" stroke-width="2" stroke-dasharray="5 4" stroke-linejoin="round"/>'; }
          var mid = (a0 + a1) / 2, tc = solid ? 'var(--on-' + k + ')' : 'var(--ink)';
          if (k !== 'oils' && a >= 14) {
            var lp = pt(mid, (R + RI) / 2 - 8), lx = lp[0], ly = lp[1];
            var p = mode === 'opt' ? pct(k) + '%' : (k === 'veg' || k === 'fruit' ? '' : GUIDE[k] + '%');
            var big = a >= 26;
            if (p) { labels += '<text x="' + f1(lx) + '" y="' + f1(ly - (big ? 2 : -5)) + '" text-anchor="middle" style="fill:' + tc + ';font-weight:700;font-size:' + (big ? 18 : 14) + 'px">' + p + '</text>'; }
            if (big) { labels += '<text x="' + f1(lx) + '" y="' + f1(ly + (p ? 14 : 4)) + '" text-anchor="middle" style="fill:' + tc + ';font:500 9.5px var(--f-mono);letter-spacing:.04em;text-transform:uppercase">' + names[k] + '</text>'; }
            if (!solid && a >= 40) { labels += '<text x="' + f1(lx) + '" y="' + f1(ly + 28) + '" text-anchor="middle" style="fill:var(--ink2);font:italic 11px var(--f-body)">nothing yet</text>'; }
          }
          if (solid && a >= 22 && k !== 'oils') {
            var cap = Math.max(1, Math.floor((a - 6) / 13)), n = Math.min(foodsOn.length, cap), j;
            for (j = 0; j < n; j++) {
              var ip = pt(mid + (j - (n - 1) / 2) * 13, R - 28);
              icons += '<svg x="' + f1(ip[0] - 15) + '" y="' + f1(ip[1] - 15) + '" width="30" height="30" viewBox="0 0 100 100" fill="none" stroke="currentColor" stroke-width="4.2" stroke-linecap="round" stroke-linejoin="round" style="color:var(--on-' + k + ')">' + (SHAPES[foodsOn[j].s] || '') + '</svg>';
            }
          }
        }
        a0 = a1;
      });
      out += icons + labels;
      var fvA = cur[0] + cur[1];
      if (fvA > 18) {
        var e = Math.min(fvA, 359) - 1.2, st = 1.2;
        out += '<path d="' + arcLine(st, e, R + 13) + '" fill="none" style="stroke:var(--ink2)" stroke-width="2" stroke-linecap="round"/>';
        if ((R + 19) * (e - st) * Math.PI / 180 > 150) {
          var fvTxt = mode === 'opt' ? (t ? Math.round(100 * (s.veg + s.fruit) / t) : 0) : GUIDE.fv;
          out += '<path id="plFvArc" d="' + arcLine(st, e, R + 19) + '" fill="none"/><text style="fill:var(--ink2);font:500 10px var(--f-mono);letter-spacing:.12em"><textPath href="#plFvArc" startOffset="50%" text-anchor="middle">FRUIT AND VEG ' + fvTxt + '%</textPath></text>';
        }
      }
    }
    out += '<circle cx="' + C + '" cy="' + C + '" r="' + (RI - 8) + '" style="fill:var(--hub)"/>' +
      '<text x="' + C + '" y="' + (C + 5) + '" text-anchor="middle" style="fill:var(--hub-ink);font-weight:700;font-size:38px">' + pd.toFixed(1) + '</text>' +
      '<text x="' + C + '" y="' + (C + 22) + '" text-anchor="middle" style="fill:#a9c7bd;font:500 10px var(--f-mono);letter-spacing:.04em">of your</text>' +
      '<text x="' + C + '" y="' + (C + 39) + '" text-anchor="middle" style="fill:var(--amber);font-weight:700;font-size:15px">5 a day</text>';
    var desc = mode === 'opt'
      ? 'Plate sized by weekly servings: ' + ['veg', 'fruit', 'starch', 'protein', 'dairy'].map(function (k) { return G[k].short + ' ' + pct(k) + '%'; }).join(', ')
      : 'Plate sized to the Eatwell Guide: fruit and veg 40%, starchy 38%, protein 12%, dairy 8%, oils 1%';
    $('plPlate').innerHTML = '<svg viewBox="30 28 480 484" role="img" aria-label="' + desc + '. ' + pd.toFixed(1) + ' of your 5 a day.">' + out + '</svg>';
  }
  function animate() {
    var to = targets(), from = cur.slice(), t0 = performance.now(), dur = reduce ? 0 : 480;
    cancelAnimationFrame(raf);
    function step(now) {
      var p = dur ? Math.min(1, (now - t0) / dur) : 1, e = 1 - Math.pow(1 - p, 3);
      cur = from.map(function (a, i) { return a + (to[i] - a) * e; });
      drawPlate();
      if (p < 1) { raf = requestAnimationFrame(step); }
    }
    raf = requestAnimationFrame(step);
  }

  /* ---------- skeleton ---------- */
  rootEl.insertAdjacentHTML('beforeend',
    '<section class="foods" aria-label="Choose your foods">' +
      '<div class="foods-head"><h2>Your foods</h2><button type="button" class="link" id="plReset">Start again</button></div>' +
      '<p class="hint">Tick a food to put it on the plate, and use + and &minus; for how many days a week. A <span class="b5" style="position:static;display:inline-block;vertical-align:-3px">5</span> marks foods that count towards 5 a day. The + numbers are points each food adds to your score.</p>' +
      '<div id="plFoodList"></div>' +
      '<details class="pl-more" id="plMore"><summary>Add more foods</summary><div class="pl-more-body" id="plMoreBody"></div></details>' +
    '</section>' +
    '<section class="plate-col" aria-label="Plate">' +
      '<div class="plate-card">' + (PRO ? '<div class="pl-top"><div class="seg" role="radiogroup" aria-label="Plate layout"><button type="button" role="radio" id="plModeOpt" aria-checked="true">Optimised for you</button><button type="button" role="radio" id="plModeEat" aria-checked="false">Eatwell Guide</button></div></div>' : '') +
        '<div class="pl-plate" id="plPlate"></div><div class="sides" id="plSides"></div>' +
        '<div class="actions"><button type="button" class="act" id="plDl">Download image</button><span class="pl-status" id="plStatus" role="status" aria-live="polite"></span></div></div>' +
      '<section class="card weekc" id="plWeek" aria-live="polite"></section>' +
    '</section>' +
    '<aside class="side"><section class="card" id="plFive" aria-live="polite"></section>' + (PRO ? '<section class="card" id="plCompare" aria-live="polite"></section>' : '') + (PRO && D.work ? '<section class="card" id="plWork" aria-live="polite"></section>' : '') + '</aside>');

  /* ---------- food list and picker ---------- */
  function foodRow(f) {
    var dayBtns = DAYS.map(function (d, i) { return '<button type="button" data-day="' + i + '" aria-pressed="false" aria-label="' + d + '">' + d.slice(0, 2) + '</button>'; }).join('');
    return '<li class="food" data-id="' + esc(f.id) + '">' +
      '<label class="pick"><input type="checkbox" data-act="toggle"><span class="ic">' + icon(f.s, 24) + (f.five ? '<i class="b5" title="Counts towards 5 a day">5</i>' : '') + '</span>' +
      '<span class="nm"><b>' + esc(f.n) + '</b>' + (f.have ? '<span class="have">in your routine</span>' : '') +
      '<small>' + esc(f.u) + ' &middot; <button type="button" class="wkbtn" data-act="days" aria-expanded="false" aria-label="Choose days for ' + esc(f.n) + '"><span class="wk"></span></button></small></span></label>' +
      '<span class="step"><button type="button" data-act="dec" aria-label="Fewer days a week for ' + esc(f.n) + '">&minus;</button><output class="n"></output><button type="button" data-act="inc" aria-label="More days a week for ' + esc(f.n) + '">+</button></span>' +
      '<span class="pts">' + (f.p ? '+' + f.p : '') + '</span>' +
      '<div class="dayrow" hidden role="group" aria-label="Days for ' + esc(f.n) + '">' + dayBtns + '</div></li>';
  }
  function buildFoods() {
    var host = $('plFoodList'), html = '';
    PICK_ORDER.forEach(function (gk) {
      var g = G[gk], items = FOODS.filter(function (f) { return f.g === gk && f.inList; });
      if (!items.length) { return; }
      html += '<details class="grp" open style="--gc:var(--' + gk + ');--gt:var(--' + gk + '-t);--go:var(--on-' + gk + ')"><summary><span class="dot"></span><span class="gname">' + g.name + '</span>' +
        (g.sub ? '<span class="gsub">' + g.sub + '</span>' : '') + '<span class="gcount" data-count="' + gk + '"></span></summary><ul>' + items.map(foodRow).join('') + '</ul></details>';
    });
    host.innerHTML = html || '<p class="hint">No foods yet. Add some below.</p>';
    FOODS.forEach(syncRow);
  }
  function syncRow(f) {
    var li = rootEl.querySelector('.food[data-id="' + f.id + '"]');
    if (!li) { return; }
    li.classList.toggle('on', !!f.on);
    li.querySelector('input').checked = !!f.on;
    var eff = (f.on && lastPlan[f.id]) ? lastPlan[f.id] : (f.days || spreadDays(f));
    li.querySelector('.wk').textContent = f.days ? (f.days.length === 7 ? 'every day' : f.days.slice().sort(function (a, b) { return a - b; }).map(function (d) { return DAYS[d]; }).join(' ')) : f.w + ' a week';
    li.querySelector('.n').textContent = f.w;
    var sb = li.querySelectorAll('.step button');
    sb[0].disabled = !f.on || f.w <= 1; sb[1].disabled = !f.on || f.w >= 7;
    li.querySelector('[data-act="days"]').disabled = !f.on;
    li.querySelectorAll('.dayrow button').forEach(function (b) { var d = +b.dataset.day; b.setAttribute('aria-pressed', eff.indexOf(d) > -1); b.disabled = !f.on; });
    if (!f.on) { li.querySelector('.dayrow').hidden = true; li.querySelector('[data-act="days"]').setAttribute('aria-expanded', 'false'); }
  }
  function syncCounts() {
    PICK_ORDER.forEach(function (gk) {
      var n = onFoods(gk).length, el = rootEl.querySelector('[data-count="' + gk + '"]');
      if (el) { el.textContent = n ? n + ' on the plate' : 'none yet'; }
    });
  }
  var poolGroup = 'veg', poolQuery = '', poolLimit = 25;
  function renderPool() {
    var body = $('plMoreBody');
    var q = poolQuery.toLowerCase();
    var list = FOODS.filter(function (f) { return !f.inList && f.g === poolGroup && (!q || f.n.toLowerCase().indexOf(q) > -1); });
    list.sort(function (a, b) { return (b.sug - a.sug) || (b.e - a.e) || a.n.localeCompare(b.n); });
    var shown = list.slice(0, poolLimit);
    body.innerHTML = '<div class="pl-more-tabs" role="group" aria-label="Food group">' + PICK_ORDER.map(function (k) {
      return '<button type="button" data-pool="' + k + '" aria-pressed="' + (k === poolGroup) + '">' + (G[k].short || G[k].name) + '</button>';
    }).join('') + '</div><input type="search" id="plPoolQ" placeholder="Search ' + esc(G[poolGroup].name.toLowerCase()) + '" value="' + esc(poolQuery) + '" aria-label="Search foods">' +
      '<ul class="pl-pool">' + (shown.map(function (f) {
        return '<li><span><b>' + esc(f.n) + '</b>' + (f.sug ? '<span class="pl-sug">suggested for you</span>' : '') + '<small>' + esc(f.u) + (f.five ? ' &middot; counts towards 5 a day' : '') + '</small></span><button type="button" class="add" data-add="' + esc(f.id) + '" aria-label="Add ' + esc(f.n) + ' to my plate">Add</button></li>';
      }).join('') || '<li><span>No foods to add here.</span></li>') + '</ul>' +
      (list.length > shown.length ? '<button type="button" class="link" id="plPoolMore">Show more (' + (list.length - shown.length) + ' left)</button>' : '') +
      '<p class="small">Everyday foods come first, then the rest, in alphabetical order.</p>';
    var qi = $('plPoolQ');
    if (qi && poolFocus) { qi.focus(); qi.setSelectionRange(qi.value.length, qi.value.length); }
  }
  var poolFocus = false;

  /* ---------- side panels ---------- */
  function ideaPool() {
    return FOODS.filter(function (f) { return f.five && !f.on && f.e; }).sort(function (a, b) { return (b.sug - a.sug) || (b.p - a.p) || a.n.localeCompare(b.n); });
  }
  function slotOf(f) { return f.g === 'fruit' ? 'Fruit' : f.g === 'veg' ? 'Vegetables' : 'Beans and pulses'; }
  function renderFive() {
    var fd = fiveADay(), weekly = fd.weekly, perDay = fd.perDay, gap = Math.max(0, 5 - perDay), dots = '', i;
    for (i = 0; i < 5; i++) { dots += '<span class="dotw" style="--f:' + Math.round(Math.max(0, Math.min(1, perDay - i)) * 100) + '%"></span>'; }
    var html = '<h2>Your 5-a-day</h2><div class="dots" role="img" aria-label="' + perDay.toFixed(1) + ' of 5 portions a day">' + dots + '</div>' +
      '<p class="big"><b>' + perDay.toFixed(1) + '</b>of 5 portions a day, on average</p>' +
      '<p class="small">' + r1(weekly) + ' portions a week from fruit, veg and pulses on your plate.</p>';
    if (gap < 0.05) {
      html += '<p class="ok"><b>You have reached 5 a day.</b> A mix of colours across the week gives the widest range of nutrients.</p>';
    } else {
      var pool = ideaPool(), count = Math.min(Math.ceil(gap - 0.001), 4, pool.length);
      html += '<p class="gap">You are about <b>' + gap.toFixed(1) + '</b> portions short of 5 a day.' + (count ? ' Each of these adds a portion or so:' : '') + '</p>';
      if (count) {
        html += '<ul class="ideas">';
        for (i = 0; i < count; i++) {
          var it = pool[(ideaOffset + i) % pool.length];
          html += '<li><span class="slot">' + slotOf(it) + '</span><p><b>' + esc(it.n) + '</b>: ' + esc(it.u) + '.</p><button type="button" class="add" data-idea="' + esc(it.id) + '" aria-label="Add ' + esc(it.n.toLowerCase()) + ' to my plate, 7 days a week">Add</button></li>';
        }
        html += '</ul>';
        if (pool.length > count) { html += '<button type="button" class="link moreideas" id="plMoreIdeas">Show different ideas</button>'; }
      } else { html += '<p class="small">Try raising the days a week on the fruit and veg already on your plate.</p>'; }
    }
    html += '<p class="tip">A small glass (150 ml) of juice, or 30 g of dried fruit with a meal, also counts as a portion, once a day. Beans and pulses count once a day however much you eat. Potatoes do not count.</p>';
    $('plFive').innerHTML = html;
  }
  function renderCompare() {
    var host = $('plCompare');
    if (!host) { return; }
    var sh = shares(), s = sh.s, t = sh.t;
    var rows = [
      { k: 'veg', name: 'Fruit and veg', you: t ? (s.veg + s.fruit) / t * 100 : 0, guide: GUIDE.fv },
      { k: 'starch', name: 'Starchy foods', you: t ? s.starch / t * 100 : 0, guide: GUIDE.starch },
      { k: 'protein', name: 'Protein foods', you: t ? s.protein / t * 100 : 0, guide: GUIDE.protein },
      { k: 'dairy', name: 'Dairy and alternatives', you: t ? s.dairy / t * 100 : 0, guide: GUIDE.dairy }
    ];
    var html = '<h2>Your plate and the Eatwell Guide</h2><div class="legend" style="margin-top:8px"><span><i style="width:14px;height:8px;background:var(--accent);border-radius:4px"></i>Your plan</span><span><i style="width:3px;height:12px;background:var(--ink);border-radius:2px"></i>Eatwell Guide</span></div><ul class="cmp">';
    rows.forEach(function (r) {
      html += '<li style="--gc:var(--' + r.k + ')"><div class="r1"><span>' + r.name + '</span><span>' + Math.round(r.you) + '% &middot; guide ' + r.guide + '%</span></div><div class="track"><div class="fill" style="width:' + Math.min(100, r.you) + '%"></div><div class="mark" style="left:' + r.guide + '%"></div></div></li>';
    });
    html += '</ul>';
    if (!t) { html += '<p class="sum">Tick some foods to compare.</p>'; }
    else {
      var more = [], less = [], none = [];
      rows.forEach(function (r) {
        var d = r.you - r.guide;
        if (r.you < 0.5) { none.push(r.name.toLowerCase()); } else if (d > 5) { more.push(r.name.toLowerCase()); } else if (d < -5) { less.push(r.name.toLowerCase()); }
      });
      var parts = [];
      if (more.length) { parts.push('more ' + more.join(' and ')); }
      if (less.length) { parts.push('less ' + less.join(' and ')); }
      if (none.length) { parts.push('nothing from ' + none.join(' or ')); }
      html += '<p class="sum">' + (parts.length ? 'Compared with the guide, your plate has ' + parts.join(', and ') + '.' : 'Your plate is close to the guide’s balance.') + '</p>';
    }
    html += '<p class="small">This counts weekly servings, while the guide shows a whole day’s food, so read it as a rough comparison. The Eatwell Guide is a reference, not a target your plan has to match.</p>';
    host.innerHTML = html;
  }
  /* What your foods work on: the body systems the plate's foods are linked to in the research,
     from D.work (PlateWorkOn). Each food has one digit per system, its strongest link out of 5 (0 = none
     of 4 or more). A system's bar adds up each food's link above 3, so a 5 counts double a 4. */
  function renderWork() {
    var host = $('plWork');
    if (!host || !D.work) { return; }
    var names = D.work.systems || [], on = onFoods().filter(function (f) { return f.bs; });
    var rows = names.map(function (n, i) {
      var foods = on.filter(function (f) { return +f.bs.charAt(i) > 0; })
        .sort(function (a, b) { return (+b.bs.charAt(i)) - (+a.bs.charAt(i)) || a.n.localeCompare(b.n); });
      return { n: n, foods: foods, score: foods.reduce(function (a, f) { return a + (+f.bs.charAt(i) - 3); }, 0), i: i };
    });
    var linked = rows.filter(function (r) { return r.foods.length; }).sort(function (a, b) { return b.score - a.score || a.i - b.i; });
    var bare = rows.filter(function (r) { return !r.foods.length; });
    var max = linked.length ? linked[0].score : 1;
    var html = '<h2>What your foods work on</h2><p class="small" style="margin-top:3px">The body systems the research links the foods on your plate to. A longer bar means more of your foods, or stronger links. It moves as you change your plate.</p>';
    if (!on.length) {
      host.innerHTML = html + '<p class="sum">Tick some foods to see what they work on.</p>';
      return;
    }
    html += '<ul class="wo">';
    linked.forEach(function (r) {
      html += '<li><div class="r1"><b>' + esc(r.n) + '</b><span>' + r.foods.length + (r.foods.length === 1 ? ' food' : ' foods') + '</span></div>' +
        '<div class="track"><div class="fill" style="width:' + Math.round(100 * r.score / max) + '%"></div></div>' +
        '<div class="wo-foods">' + r.foods.map(function (f) { return '<span class="chip' + (+f.bs.charAt(r.i) >= 5 ? ' st' : '') + '" style="--gc:var(--' + f.g + ');--gt:var(--' + f.g + '-t)">' + esc(f.n) + '</span>'; }).join('') + '</div></li>';
    });
    html += '</ul>';
    if (bare.length) {
      html += '<p class="sum">Nothing on your plate has a clear link to: ' + bare.map(function (r) { return esc(r.n.toLowerCase()); }).join(', ') + '. Adding a food from the list may change that.</p>';
    }
    var top = on.filter(function (f) { return D.work.top && D.work.top[f.id]; });
    if (top.length) {
      html += '<details class="wo-why"><summary>The pathways behind it</summary><ul>' + top.map(function (f) {
        return '<li><b>' + esc(f.n) + '</b>: ' + D.work.top[f.id].map(esc).join(', ') + '</li>';
      }).join('') + '</ul></details>';
    }
    html += '<p class="small">Only links rated 4 or 5 out of 5 are counted, and bold names have the strongest (5). Based on the evidence library behind the food pages. A guide to food choice, not a promise of results or medical advice.</p>';
    host.innerHTML = html;
  }
  function renderSides() {
    function row(k, label) {
      var on = onFoods(k);
      return '<div style="--gc:var(--' + k + ');--gt:var(--' + k + '-t)"><b>' + label + '</b>' + (on.length ? on.map(function (f) { return '<span class="chip">' + esc(f.n) + '</span>'; }).join('') : '<span class="chip none">nothing yet</span>') + '</div>';
    }
    $('plSides').innerHTML = row('cook', 'Cook with') + row('drink', 'Drink with');
  }
  function renderWeek() {
    var days = weekGrid();
    var html = '<h2>Your week</h2><p class="small" style="margin-top:3px">Foods are spread across the week, or on the days you pick: tap a food’s “a week” to choose its days. The number is portions of fruit, veg and pulses that day, and amber means 5 or more.</p><div class="week">';
    days.forEach(function (d, i) {
      var names = d.foods.map(function (f) { return f.n; }).join(', ') || 'nothing planned';
      html += '<div class="day"><span class="dn">' + DAYS[i] + '</span><ul aria-label="' + DAYS[i] + ': ' + esc(names) + '">' +
        d.foods.map(function (f) { return '<li title="' + esc(f.n) + '" style="--gc:var(--' + f.g + ');--go:var(--on-' + f.g + ')">' + icon(f.s, 15, 4.6) + '</li>'; }).join('') +
        '</ul><span class="dv' + (d.v >= 4.95 ? ' hit' : '') + '" title="Portions of fruit, veg and pulses">' + d.v.toFixed(1) + '</span></div>';
    });
    $('plWeek').innerHTML = html + '</div>';
  }
  function setModeButtons() {
    var a = $('plModeOpt'), b = $('plModeEat');
    if (a) { a.setAttribute('aria-checked', mode === 'opt'); b.setAttribute('aria-checked', mode === 'eat'); }
  }
  /* Tell the suggested weekly foods list (pwr-plan.js, which loads just after the plate) what is on the plate. */
  function announce() {
    var on = {};
    onFoods().forEach(function (f) {
      var o = { w: (lastPlan[f.id] || []).length || f.w };
      if (f.am) { o.g = f.am[0]; o.unit = f.am[1]; }
      on[f.id] = o;
    });
    window.pwrPlateOn = on; /* kept for the list, which loads after the plate and would miss the first announcement */
    try { window.dispatchEvent(new CustomEvent('pwr:plate', { detail: { on: on } })); } catch (e) { /* older browsers: the list just keeps the plan's amounts */ }
  }
  function refresh() {
    animate(); renderFive(); renderCompare(); renderWork(); renderWeek(); renderSides(); syncCounts(); FOODS.forEach(syncRow); announce(); scheduleSave();
  }

  /* ---------- saving ---------- */
  var saveTimer = null;
  function say(msg) { var m = $('plStatus'); if (m) { m.textContent = msg; setTimeout(function () { if (m.textContent === msg) { m.textContent = ''; } }, 4000); } }
  function payload() {
    var w = {}, days = {};
    FOODS.forEach(function (f) { if (f.inList) { w[f.id] = f.w; if (f.days) { days[f.id] = f.days; } } });
    return {
      plate: {
        list: FOODS.filter(function (f) { return f.inList; }).map(function (f) { return f.id; }),
        on: onFoods().map(function (f) { return f.id; }), w: w, days: days, layout: mode
      }
    };
  }
  var firstRender = true;
  function scheduleSave() {
    if (firstRender) { return; }
    if (!D.save || !D.save.enabled || typeof fetch !== 'function') { return; }
    clearTimeout(saveTimer);
    saveTimer = setTimeout(function () {
      fetch(D.save.url, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ guid: D.save.guid, state: payload() }), keepalive: true })
        .then(function (r) { say(r.ok ? 'Saved to your report link' : 'Could not save just now'); })
        .catch(function () { say('Could not save just now'); });
    }, 700);
  }

  /* ---------- image ---------- */
  var LIGHT = { bg: '#f4f8f6', panel: '#ffffff', ink: '#12211d', ink2: '#3d504a', mute: '#5f7269', line: '#d5e3dd', accent: '#0b6b57', accentInk: '#08392f', amber: '#e9a93a', onAmber: '#2b1d04', hub: '#08392f',
    veg: '#1c7f5a', fruit: '#a8427a', starch: '#c98f1a', protein: '#c2562c', dairy: '#2f6fa3', oils: '#3b6a82', cook: '#3b6a82', drink: '#2a7f86',
    on: { veg: '#ffffff', fruit: '#ffffff', starch: '#2b1d04', protein: '#ffffff', dairy: '#ffffff', oils: '#ffffff', cook: '#ffffff', drink: '#ffffff' },
    tint: { veg: '#e3f1ea', fruit: '#f4e3ed', starch: '#f8efd9', protein: '#f8e7de', dairy: '#e0ecf6', oils: '#e4edf2', cook: '#e4edf2', drink: '#e0f0f0' } };
  var iconCache = {};
  function iconImg(key, color) {
    var k = key + color;
    if (iconCache[k]) { return iconCache[k]; }
    var svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100" width="200" height="200" fill="none" stroke="' + color + '" stroke-width="4.2" stroke-linecap="round" stroke-linejoin="round">' + (SHAPES[key] || '').replace(/currentColor/g, color) + '</svg>';
    iconCache[k] = new Promise(function (res, rej) { var im = new Image(); im.onload = function () { res(im); }; im.onerror = rej; im.src = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(svg); });
    return iconCache[k];
  }
  function loadFonts() {
    if (!document.fonts || !document.fonts.load) { return Promise.resolve(); }
    return Promise.all(['700 24px "Bricolage Grotesque"', '500 14px "IBM Plex Mono"', '400 14px Literata'].map(function (f) { return document.fonts.load(f).catch(function () { return 0; }); }));
  }
  async function renderPlateImage() {
    await loadFonts();
    var W = 1600, H = 1060, S = 2, cv = document.createElement('canvas'); cv.width = W * S; cv.height = H * S;
    var x = cv.getContext('2d'); x.scale(S, S);
    var HEAD = '"Bricolage Grotesque", system-ui, sans-serif', BODY = 'Literata, Georgia, serif', MONO = '"IBM Plex Mono", ui-monospace, monospace', L = LIGHT, M = 56;
    function txt(s, px, py, font, col, al, ls) { x.font = font; x.fillStyle = col; x.textAlign = al || 'left'; x.textBaseline = 'alphabetic'; if ('letterSpacing' in x) { x.letterSpacing = ls || '0px'; } x.fillText(s, px, py); if ('letterSpacing' in x) { x.letterSpacing = '0px'; } }
    function rrect(px, py, w, h, r) { x.beginPath(); x.moveTo(px + r, py); x.arcTo(px + w, py, px + w, py + h, r); x.arcTo(px + w, py + h, px, py + h, r); x.arcTo(px, py + h, px, py, r); x.arcTo(px, py, px + w, py, r); x.closePath(); }
    function width(s, font) { x.font = font; return x.measureText(s).width; }
    function trunc(s, font, maxW) { x.font = font; if (x.measureText(s).width <= maxW) { return s; } while (s.length > 1 && x.measureText(s + '…').width > maxW) { s = s.slice(0, -1); } return s + '…'; }
    var jobs = [];
    x.fillStyle = L.bg; x.fillRect(0, 0, W, H);

    txt('YOUR PWR FOOD PLAN' + (D.person ? '  ·  ' + D.person.toUpperCase() : ''), M, 76, '500 15px ' + MONO, L.accent, 'left', '3px');
    txt('Your plate', M, 142, '700 62px ' + HEAD, L.accentInk);
    var modeTxt = mode === 'opt' ? 'Optimised for you' : 'Eatwell Guide layout';
    var mw = width(modeTxt, '700 20px ' + HEAD) + 44; rrect(W - M - mw, 60, mw, 44, 22); x.fillStyle = L.accent; x.fill();
    txt(modeTxt, W - M - mw / 2, 89, '700 20px ' + HEAD, '#ffffff', 'center');
    x.fillStyle = L.accent; x.fillRect(M, 164, W - 2 * M, 3);

    var to = targets(), sh = shares(), s = sh.s, t = sh.t, perDay = fiveADay().perDay;
    var cx = 392, cy = 548, k = 1.62, RR = 190 * k, RRI = 62 * k;
    function P(deg, r) { var a = (deg - 90) * Math.PI / 180; return [cx + r * Math.cos(a), cy + r * Math.sin(a)]; }
    x.beginPath(); x.arc(cx, cy, RR + 10, 0, Math.PI * 2); x.fillStyle = L.panel; x.fill(); x.lineWidth = 2; x.strokeStyle = L.line; x.stroke();
    var names = { veg: 'Vegetables', fruit: 'Fruit', starch: 'Starchy', protein: 'Protein', dairy: 'Dairy' };
    var tot = to.reduce(function (a, b) { return a + b; }, 0);
    if (tot < 1) { txt('Tick some foods to fill the plate', cx, cy - RR * 0.5, '500 20px ' + BODY, L.ink2, 'center'); }
    var a0 = 0;
    ORD.forEach(function (kk, i) {
      var a = to[i]; if (a <= 0.05) { a0 += a; return; }
      var a1 = a0 + a, foodsOn = onFoods(kk), solid = mode === 'opt' || foodsOn.length > 0 || kk === 'oils';
      var ra = (a0 - 90) * Math.PI / 180, rb = (a1 - 90) * Math.PI / 180;
      x.beginPath(); x.arc(cx, cy, RR, ra, rb); x.arc(cx, cy, RRI, rb, ra, true); x.closePath(); x.lineJoin = 'round';
      if (solid) { x.fillStyle = L[kk]; x.fill(); x.lineWidth = 6; x.strokeStyle = L.panel; x.stroke(); }
      else { x.fillStyle = L.tint[kk]; x.fill(); x.setLineDash([10, 8]); x.lineWidth = 3; x.strokeStyle = L[kk]; x.stroke(); x.setLineDash([]); }
      var mid = (a0 + a1) / 2, tc = solid ? L.on[kk] : L.ink;
      if (kk !== 'oils' && a >= 14) {
        var lp = P(mid, 118 * k), lx = lp[0], ly = lp[1], big = a >= 26;
        var p = mode === 'opt' ? (t ? Math.round(100 * s[kk] / t) + '%' : '') : (kk === 'veg' || kk === 'fruit' ? '' : GUIDE[kk] + '%');
        if (p) { txt(p, lx, ly - (big ? 2 : -5) * k * 0.6, '700 ' + (big ? 30 : 23) + 'px ' + HEAD, tc, 'center'); }
        if (big) { txt(names[kk].toUpperCase(), lx, ly + (p ? 22 : 6), '500 15px ' + MONO, tc, 'center', '1px'); }
        if (!solid && a >= 40) { txt('nothing yet', lx, ly + 48, 'italic 400 18px ' + BODY, L.ink2, 'center'); }
      }
      if (solid && a >= 22 && kk !== 'oils') {
        var cap = Math.max(1, Math.floor((a - 6) / 13)), n = Math.min(foodsOn.length, cap), j;
        for (j = 0; j < n; j++) { var ip = P(mid + (j - (n - 1) / 2) * 13, (190 - 28) * k); jobs.push({ key: foodsOn[j].s, col: L.on[kk], x: ip[0] - 15 * k, y: ip[1] - 15 * k, size: 30 * k }); }
      }
      a0 = a1;
    });
    for (var ji = 0; ji < jobs.length; ji++) { var im0 = await iconImg(jobs[ji].key, jobs[ji].col); x.drawImage(im0, jobs[ji].x, jobs[ji].y, jobs[ji].size, jobs[ji].size); }
    jobs = [];
    x.beginPath(); x.arc(cx, cy, 54 * k, 0, Math.PI * 2); x.fillStyle = L.hub; x.fill();
    txt(perDay.toFixed(1), cx, cy + 10, '700 ' + Math.round(38 * k) + 'px ' + HEAD, '#ffffff', 'center');
    txt('of your', cx, cy + 40, '500 15px ' + MONO, '#a9c7bd', 'center', '1px');
    txt('5 a day', cx, cy + 66, '700 22px ' + HEAD, L.amber, 'center');

    // food lists
    var X0 = 800, CW = 356, GAP = 44, TOP = 212, AVAIL = 640;
    var groups = PICK_ORDER.map(function (g) { return { g: g, items: onFoods(g) }; }).filter(function (o) { return o.items.length; });
    var tiers = [{ ih: 38, hh: 44, gg: 18, f1: 19, f2: 15 }, { ih: 33, hh: 38, gg: 12, f1: 17, f2: 14 }, { ih: 28, hh: 34, gg: 9, f1: 15, f2: 12 }, { ih: 22, hh: 30, gg: 6, f1: 13, f2: 11 }];
    var sz = tiers[0], cols = [[], []];
    for (var ti = 0; ti < tiers.length; ti++) {
      sz = tiers[ti];
      var hOf = function (o) { return sz.hh + o.items.length * sz.ih + sz.gg; };
      var total = groups.reduce(function (a, o) { return a + hOf(o); }, 0);
      cols = [[], []]; var cum = 0;
      groups.forEach(function (o) { (cum + hOf(o) / 2 <= total / 2 ? cols[0] : cols[1]).push(o); cum += hOf(o); });
      if (Math.max.apply(null, cols.map(function (c) { return c.reduce(function (a, o) { return a + hOf(o); }, 0); })) <= AVAIL) { break; }
    }
    var MAXROWS = Math.floor(AVAIL / sz.ih) - 4;
    cols.forEach(function (col, ci) {
      var y = TOP, cx0 = X0 + ci * (CW + GAP), rowsLeft = MAXROWS;
      col.forEach(function (o) {
        x.beginPath(); x.arc(cx0 + 9, y + sz.hh * 0.46, 8, 0, Math.PI * 2); x.fillStyle = L[o.g]; x.fill();
        txt(G[o.g].name + (G[o.g].sub ? '  ·  ' + G[o.g].sub : ''), cx0 + 26, y + sz.hh * 0.58, '700 ' + (sz.f1 + 3) + 'px ' + HEAD, L.ink);
        x.fillStyle = L.line; x.fillRect(cx0, y + sz.hh - 8, CW, 1.5);
        y += sz.hh;
        o.items.forEach(function (f) {
          var cyy = y + sz.ih / 2, r = sz.ih * 0.4;
          x.beginPath(); x.arc(cx0 + r, cyy, r, 0, Math.PI * 2); x.fillStyle = L[o.g]; x.fill();
          jobs.push({ key: f.s, col: L.on[o.g], x: cx0 + r - r * 0.68, y: cyy - r * 0.68, size: r * 1.36 });
          if (f.five) { x.beginPath(); x.arc(cx0 + r * 1.7, cyy + r * 0.75, 7.5, 0, Math.PI * 2); x.fillStyle = L.amber; x.fill(); x.lineWidth = 2; x.strokeStyle = L.bg; x.stroke(); txt('5', cx0 + r * 1.7, cyy + r * 0.75 + 3.6, '700 10px ' + MONO, L.onAmber, 'center'); }
          var nx = cx0 + 2 * r + 12, nf = '700 ' + sz.f1 + 'px ' + HEAD, nm = trunc(f.n, nf, CW - (2 * r + 12) - 70);
          txt(nm, nx, cyy + sz.f1 * 0.33, nf, L.ink);
          txt(f.w === 7 ? 'every day' : f.w + ' a week', nx + width(nm, nf) + 10, cyy + sz.f1 * 0.33, '400 ' + sz.f2 + 'px ' + BODY, L.ink2);
          y += sz.ih;
        });
        y += sz.gg;
      });
    });
    for (var jj = 0; jj < jobs.length; jj++) { var im1 = await iconImg(jobs[jj].key, jobs[jj].col); x.drawImage(im1, jobs[jj].x, jobs[jj].y, jobs[jj].size, jobs[jj].size); }

    // 5-a-day band
    var BY = H - 192, BH = 118; rrect(M, BY, W - 2 * M, BH, 16); x.fillStyle = L.panel; x.fill(); x.lineWidth = 2; x.strokeStyle = L.line; x.stroke();
    for (var di = 0; di < 5; di++) {
      var dx = M + 46 + di * 54, dy = BY + BH / 2, fr = Math.max(0, Math.min(1, perDay - di));
      x.save(); x.beginPath(); x.arc(dx, dy, 21, 0, Math.PI * 2); x.clip(); x.fillStyle = L.amber; x.fillRect(dx - 21, dy - 21, 42 * fr, 42); x.restore();
      x.beginPath(); x.arc(dx, dy, 21, 0, Math.PI * 2); x.lineWidth = 3; x.strokeStyle = L.amber; x.stroke();
    }
    var bx = M + 310;
    txt(perDay.toFixed(1), bx, BY + 62, '700 54px ' + HEAD, L.accentInk);
    txt('of your 5 a day, on average', bx + width(perDay.toFixed(1), '700 54px ' + HEAD) + 12, BY + 62, '500 19px ' + BODY, L.ink2);
    var gap = Math.max(0, 5 - perDay), pool = ideaPool(), eg = pool.length ? pool[0].n.toLowerCase() : '';
    var line2 = gap < 0.05 ? 'Reached 5 a day on average.' : 'About ' + gap.toFixed(1) + ' more portions a day would reach 5' + (eg ? '. For example, ' + eg + '.' : '.');
    txt(trunc(line2, '400 15px ' + BODY, 670), bx, BY + 92, '400 15px ' + BODY, L.ink2);
    if (PRO) {
      var cmpX = M + 1010, pc = function (v) { return t ? Math.round(100 * v / t) : 0; };
      txt('YOUR PLATE AND THE EATWELL GUIDE', cmpX, BY + 34, '500 13px ' + MONO, L.accent, 'left', '2px');
      txt('Fruit and veg ' + pc(s.veg + s.fruit) + '% (guide 40%)   Starchy ' + pc(s.starch) + '% (38%)', cmpX, BY + 64, '400 17px ' + BODY, L.ink);
      txt('Protein ' + pc(s.protein) + '% (12%)   Dairy ' + pc(s.dairy) + '% (8%)', cmpX, BY + 90, '400 17px ' + BODY, L.ink);
    }

    // footer: the advisor, then the standing note
    x.fillStyle = L.line; x.fillRect(M, H - 56, W - 2 * M, 1.5);
    txt('A guide to food choice, not a diagnosis or medical advice. Portions follow NHS 5 A DAY; layout reference: the Eatwell Guide (GOV.UK).', M, H - 28, '400 13px ' + BODY, L.mute);
    var right = D.advisor ? D.advisor : (D.poweredBy ? 'Made with YourPWR  ·  yourpwr.co.uk' : '');
    if (right) { txt(trunc(right, '400 13px ' + BODY, 560), W - M, H - 28, '400 13px ' + BODY, L.mute, 'right'); }
    return new Promise(function (res, rej) { cv.toBlob(function (b) { b ? res(b) : rej(new Error('no image')); }, 'image/png'); });
  }
  function downloadImage() {
    var btn = $('plDl'), st = $('plStatus');
    btn.disabled = true; st.textContent = 'Preparing image…';
    renderPlateImage().then(function (blob) {
      var a = document.createElement('a');
      a.href = URL.createObjectURL(blob);
      a.download = 'yourpwr-plate-' + (mode === 'opt' ? 'optimised' : 'eatwell') + '.png';
      document.body.appendChild(a); a.click();
      setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 4000);
      st.textContent = 'Saved to your downloads.';
    }).catch(function () { st.textContent = 'The image could not be made here.'; })
      .then(function () { btn.disabled = false; setTimeout(function () { st.textContent = ''; }, 4000); });
  }

  /* ---------- events ---------- */
  function setMode(m) { mode = m; setModeButtons(); refresh(); }
  function addFood(f, w) { f.inList = 1; f.on = 1; f.w = w || f.w0; f.days = null; }
  rootEl.addEventListener('change', function (e) {
    var li = e.target.closest('.food'); if (!li) { return; }
    byId[li.dataset.id].on = e.target.checked ? 1 : 0; refresh();
  });
  rootEl.addEventListener('click', function (e) {
    var t = e.target;
    var li = t.closest('.food');
    if (li) {
      var f = byId[li.dataset.id], dayBtn = t.closest('button[data-day]');
      if (dayBtn) {
        var d = +dayBtn.dataset.day, set = {}, base = lastPlan[f.id] || spreadDays(f);
        base.forEach(function (x) { set[x] = 1; });
        if (set[d]) { if (Object.keys(set).length <= 1) { return; } delete set[d]; } else { set[d] = 1; }
        f.days = Object.keys(set).map(Number).sort(function (a, b) { return a - b; }); f.w = f.days.length; refresh(); return;
      }
      var b = t.closest('button[data-act]');
      if (b) {
        if (b.dataset.act === 'days') { var row = li.querySelector('.dayrow'); row.hidden = !row.hidden; b.setAttribute('aria-expanded', !row.hidden); return; }
        f.days = null; f.w = Math.max(1, Math.min(7, f.w + (b.dataset.act === 'inc' ? 1 : -1))); refresh(); return;
      }
    }
    var idea = t.closest('[data-idea]');
    if (idea) { addFood(byId[idea.dataset.idea], 7); buildFoods(); renderPool(); refresh(); return; }
    var add = t.closest('[data-add]');
    if (add) { addFood(byId[add.dataset.add]); buildFoods(); renderPool(); refresh(); return; }
    var pg = t.closest('[data-pool]');
    if (pg) { poolGroup = pg.dataset.pool; poolLimit = 25; poolQuery = ''; poolFocus = false; renderPool(); return; }
    if (t.closest('#plPoolMore')) { poolLimit += 25; renderPool(); return; }
    if (t.closest('#plMoreIdeas')) { ideaOffset += 1; renderFive(); return; }
    if (t.closest('#plReset')) { resetToPlan(); ideaOffset = 0; buildFoods(); renderPool(); refresh(); return; }
    if (t.closest('#plDl')) { downloadImage(); return; }
    if (t.closest('#plModeOpt')) { setMode('opt'); return; }
    if (t.closest('#plModeEat')) { setMode('eat'); }
  });
  rootEl.addEventListener('input', function (e) {
    if (e.target.id === 'plPoolQ') { poolQuery = e.target.value; poolLimit = 25; poolFocus = true; renderPool(); }
  });
  rootEl.addEventListener('keydown', function (e) {
    if (PRO && e.target.closest && e.target.closest('.seg') && (e.key === 'ArrowRight' || e.key === 'ArrowLeft')) {
      var m = mode === 'opt' ? 'eat' : 'opt'; setMode(m); $(m === 'opt' ? 'plModeOpt' : 'plModeEat').focus();
    }
  });

  weekGrid(); buildFoods(); renderPool(); setModeButtons(); cur = targets(); drawPlate(); renderFive(); renderCompare(); renderWork(); renderWeek(); renderSides(); syncCounts(); announce();
  firstRender = false;

  // For the automated checks in engine/tests: the same sums, on a given set of foods and days.
  window.PwrPlate = { fiveADay: fiveADay, weekGrid: weekGrid, foods: FOODS, setOn: function (ids) { FOODS.forEach(function (f) { f.on = ids.indexOf(f.id) > -1 ? 1 : 0; if (f.on) { f.inList = 1; } }); refresh(); } };
})();
