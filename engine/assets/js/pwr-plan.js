/* The report's interactive ten-food plan (PlanFoodsSection).
 *
 * Reads the JSON block #pwr-plan-data (the report's stored plan model, any saved
 * ticks and swaps, and where to save), runs the plan maths in the browser with
 * PwrPlanEngine (pwr-plan-engine.js, the twin of PHP's PlanModel) and redraws:
 * the ten food cards, the Today / plan / boosts climb, the coverage rows and
 * score in the report's score card, the boosts and the suggested weekly foods list.
 *
 * Ticks and swaps ("Not for me") are on for every plan. If the page says swaps are
 * off, those buttons are simply not drawn. Changes are saved to the report's own
 * link a moment after each change, unless the viewer is the advisor.
 */
(function () {
  'use strict';

  var node = document.getElementById('pwr-plan-data');
  if (!node || typeof window.PwrPlanEngine !== 'function') { return; }

  var D;
  try { D = JSON.parse(node.textContent); } catch (e) { return; }
  if (!D || !D.model || !D.model.foods) { return; }

  var E = new window.PwrPlanEngine(D.model);
  var SWAPS = !!(D.save && D.save.swaps);
  var MINUS = '−';

  function $(id) { return document.getElementById(id); }
  function food(id) { return E.foods[E.byId[id]]; }
  function esc(s) { return String(s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function sg(n) { return n > 0 ? '+' + n : (n < 0 ? MINUS + Math.abs(n) : '0'); }
  function cls(n) { return n > 0 ? 'is-up' : (n < 0 ? 'is-down' : ''); }
  function list(a) { return a.length < 2 ? a.join('') : a.slice(0, -1).join(', ') + ' and ' + a[a.length - 1]; }
  function words(n) { return ['No', 'One', 'Two', 'Three', 'Four', 'Five'][n] || String(n); }
  function freq(n) { return n >= 7 ? 'every day' : n === 1 ? 'once a week' : n === 2 ? 'twice a week' : n + ' times a week'; }
  function amount(g, unit) {
    if (g >= 1000) {
      var big = Math.round(g / 100) / 10;
      return unit === 'ml' ? big + ' litres' : big + ' k' + unit;
    }
    return g + ' ' + unit;
  }
  function starBadge(f, small) {
    if (!f.st) { return ''; }
    return '<button type="button" class="pwr-star' + (small ? ' pwr-star--sm' : '') + '" data-pwr="star" data-id="' + esc(f.id) + '" data-focus="star-' + esc(f.id) + '" aria-haspopup="dialog" aria-label="Star PWR food: why ' + esc(f.n) + ' is a Star"><span aria-hidden="true">&#9733;</span> ' + (small ? 'Star' : 'Star PWR') + '</button>';
  }
  function foodButton(id, text) { return '<button type="button" class="pwr-ten-name" data-pwb-food-info="' + esc(id) + '">' + esc(text) + '</button>'; }

  function serving(f) {
    var sv = f.sv;
    if (!sv) { return null; }
    var o = { label: sv[0], g: sv[1], unit: sv[2], wk: sv[3] };
    if (f.nu && o.g >= 20) {
      o.kcal = Math.round((f.nu[0] || 0) * o.g / 100);
      o.protein = Math.round((f.nu[1] || 0) * o.g / 100);
      o.fibre = Math.round((f.nu[2] || 0) * o.g / 100);
    }
    return o;
  }
  function servingLine(f, short) {
    var v = serving(f);
    if (!v) { return ''; }
    return '<p class="pwr-ten-serve"><b>A serving:</b> ' + esc(v.label) + ' (' + v.g + ' ' + v.unit + '), ' + freq(v.wk) + '.' +
      (!short && v.kcal !== undefined ? ' <span>About ' + v.kcal + ' kcal, ' + v.protein + 'g protein, ' + v.fibre + 'g fibre per serving.</span>' : '') + '</p>';
  }

  // How much each pathway is worth to this person, used only to describe how two foods overlap.
  var MW = new Float64Array(E.nM);
  E.sys.forEach(function (s, i) { s.w.forEach(function (p) { MW[p[0]] += s.p * p[1] / E.sysTotal[i]; }); });
  function overlap(a, b) {
    var A = E.S[E.byId[a]], B = E.S[E.byId[b]], n = 0, d = 0, m;
    for (m = 0; m < E.nM; m++) { if (!MW[m]) { continue; } d += MW[m] * A[m]; n += MW[m] * Math.min(A[m], B[m]); }
    return d ? n / d : 0;
  }

  /* ---------- foods for each priority on its own ("your map") ----------
   * The foods that, by themselves, cover most of one body system. These are a different
   * question from the ten-food plan (the best foods TOGETHER for overall coverage), so the
   * page labels the two apart and marks the foods that are on both lists. */
  var sysIdx = {};
  E.sys.forEach(function (s, i) { sysIdx[s.id] = i; });
  var singleCache = {}, EX = [];
  function singleFor(sysId) {
    if (singleCache[sysId]) { return singleCache[sysId]; }
    var k = sysIdx[sysId], out = [];
    if (k === undefined) { return (singleCache[sysId] = []); }
    E.foods.forEach(function (f) { out.push([f.id, E.coverage([f.id])[k]]); });
    out.sort(function (a, b) { return b[1] - a[1]; });
    return (singleCache[sysId] = out);
  }
  function topFor(sysId, n) {
    return singleFor(sysId).filter(function (r) { return EX.indexOf(r[0]) < 0; }).slice(0, n);
  }
  function shortName(n) { return String(n).replace(/ System$/, ''); }
  var TOP3 = E.sys.map(function (s, i) { return { s: s, i: i }; }).sort(function (a, b) { return (b.s.p - a.s.p) || (a.i - b.i); }).slice(0, 3).map(function (x) { return x.s; });
  function alsoNote(id) {
    var names = TOP3.filter(function (s) { return topFor(s.id, 4).some(function (r) { return r[0] === id; }); }).map(function (s) { return shortName(s.n); });
    return names.length ? '<p class="pwr-ten-note pwr-ten-also">Also one of the best foods for your ' + esc(list(names)) + ' ' + (names.length === 1 ? 'priority' : 'priorities') + '.</p>' : '';
  }
  function drawMap(C) {
    EX = C.ex;
    var boxes = document.querySelectorAll('[data-pwr-sysfoods]'), i;
    for (i = 0; i < boxes.length; i++) {
      var id = boxes[i].getAttribute('data-pwr-sysfoods'), n = parseInt(boxes[i].getAttribute('data-pwr-n'), 10) || 4;
      if (sysIdx[id] === undefined) { continue; }
      var sysName = shortName(E.sys[sysIdx[id]].n);
      var rows = topFor(id, n);
      if (!rows.length) { continue; }
      boxes[i].innerHTML = rows.map(function (r) {
        var f = food(r[0]), inPlan = C.ids.indexOf(r[0]) >= 0, pct = Math.round(r[1] * 100);
        return '<button type="button" class="body-food-chip body-food-chip-clickable pwr-sysfood' + (S.eaten[r[0]] ? ' is-eaten' : '') + '" data-pwb-food-info="' + esc(r[0]) + '" title="On its own, ' + esc(f.n) + ' covers ' + pct + ' per cent of your ' + esc(sysName) + ' pathways">' +
          esc(f.n) + '<span class="pwr-sysfood-pct">' + pct + '%</span>' + (inPlan ? '<span class="pwr-sysfood-tag">in your ten</span>' : '') + '</button>';
      }).join('');
    }
  }


  /* ---------- the picture on each priority card ----------
   * Body system -> the pathways behind it -> the foods that supply them. The lines are the
   * model's own food-to-pathway strengths (the same numbers that make the score), so nothing is
   * decorative: a line from a pathway to a food exists only where that food supplies the pathway,
   * and it is thicker when the link is stronger. Foods the person ticks light their lines up,
   * and each pathway's small bar fills with how much of it their ticked foods reach. */
  var mechIdx = {};
  E.mech.forEach(function (m, i) { mechIdx[m.id] = i; });
  var SVGNS = 'http://www.w3.org/2000/svg', flowRO = null;

  function layoutFlow(box) {
    var cols = box.querySelector('.pwr-flow-cols'), svg = box.querySelector('.pwr-flow-svg');
    if (!cols || !svg || !box._edges) { return; }
    var cr = cols.getBoundingClientRect();
    if (!cr.width) { return; }
    svg.setAttribute('viewBox', '0 0 ' + Math.round(cr.width) + ' ' + Math.round(cr.height));
    svg.setAttribute('width', Math.round(cr.width));
    svg.setAttribute('height', Math.round(cr.height));
    box._edges.forEach(function (e) {
      var a = e.a.getBoundingClientRect(), b = e.b.getBoundingClientRect(), d;
      var y2 = b.top + b.height / 2 - cr.top;
      if (e.kind === 'sys') {
        // a tidy bracket down the left of the pathway column
        var x0 = 10, y0 = a.bottom - cr.top, x2 = b.left - cr.left;
        d = 'M' + x0 + ' ' + y0 + 'V' + Math.max(y0, y2 - 9) + 'Q' + x0 + ' ' + y2 + ' ' + (x0 + 9) + ' ' + y2 + 'H' + x2;
      } else {
        var xa = a.right - cr.left, ya = a.top + a.height / 2 - cr.top, xb = b.left - cr.left, mx = (xa + xb) / 2;
        d = 'M' + xa + ' ' + ya + 'C' + mx + ' ' + ya + ' ' + mx + ' ' + y2 + ' ' + xb + ' ' + y2;
      }
      e.path.setAttribute('d', d);
    });
  }

  function buildFlow(box, sid, ms, rows) {
    var k = sysIdx[sid], fi = rows.map(function (r) { return E.byId[r[0]]; });
    var html = '<div class="pwr-flow-cols">' +
      '<div class="pwr-flow-node pwr-flow-sys"><span class="pwr-flow-name">' + esc(shortName(E.sys[k].n)) + '</span><b class="pwr-flow-pct">0%</b></div>' +
      '<span class="pwr-flow-head pwr-flow-head--m">Pathways in your body</span><span class="pwr-flow-head pwr-flow-head--f">Foods that supply them</span>' +
      '<div class="pwr-flow-col pwr-flow-col--m">' + ms.map(function (m) {
        return '<div class="pwr-flow-node pwr-flow-mech" data-mi="' + m + '"><span class="pwr-flow-name">' + esc(E.mech[m].n) + '</span><span class="pwr-flow-lit"><i style="width:0"></i></span></div>';
      }).join('') + '</div>' +
      '<div class="pwr-flow-col pwr-flow-col--f">' + rows.map(function (r) {
        var f = food(r[0]);
        return '<button type="button" class="pwr-flow-node pwr-flow-food" data-pwb-food-info="' + esc(r[0]) + '" data-fid="' + esc(r[0]) + '" title="On its own, ' + esc(f.n) + ' covers ' + Math.round(r[1] * 100) + ' per cent of your ' + esc(shortName(E.sys[k].n)) + ' pathways"><span class="pwr-flow-name">' + esc(f.n) + '</span><span class="pwr-flow-tick" aria-hidden="true">&#10003;</span></button>';
      }).join('') + '</div>' +
      '<svg class="pwr-flow-svg" aria-hidden="true" focusable="false"></svg></div>' +
      '<p class="pwr-flow-note" data-pwr-flownote></p>';
    box.innerHTML = html;
    var cols = box.querySelector('.pwr-flow-cols'), svg = box.querySelector('.pwr-flow-svg'), edges = [];
    function mk(kind, a, b, extra) {
      var p = document.createElementNS(SVGNS, 'path');
      p.setAttribute('class', 'pwr-flow-edge pwr-flow-edge--' + kind);
      p.setAttribute('pathLength', '1');
      svg.appendChild(p);
      var e = { kind: kind, a: a, b: b, path: p };
      for (var key in extra) { if (extra.hasOwnProperty(key)) { e[key] = extra[key]; } }
      edges.push(e);
    }
    var sysEl = cols.querySelector('.pwr-flow-sys');
    // To keep the picture readable a line is drawn for a link of moderate strength or better,
    // and always for a food's strongest pathway here, so no food is left unconnected.
    var peak = fi.map(function (x) { var top = 0; ms.forEach(function (m) { top = Math.max(top, E.S[x][m]); }); return top; });
    ms.forEach(function (m) {
      var mEl = cols.querySelector('[data-mi="' + m + '"]');
      mk('sys', sysEl, mEl, { m: m });
      rows.forEach(function (r, j) {
        var str = E.S[fi[j]][m];
        if (str > 0 && (str >= 3 || str === peak[j])) {
          var fEl = cols.querySelector('[data-fid="' + r[0] + '"]');
          mk('food', mEl, fEl, { m: m, fid: r[0], str: str });
          edges[edges.length - 1].path.style.strokeWidth = (1.2 + str * 0.55).toFixed(2);
        }
      });
    });
    box._edges = edges;
    box._ms = ms;
    if (window.ResizeObserver) {
      if (!flowRO) { flowRO = new ResizeObserver(function (list) { list.forEach(function (en) { layoutFlow(en.target); }); }); }
      flowRO.observe(box);
    }
  }

  function drawFlows(C) {
    var boxes = document.querySelectorAll('[data-pwr-flow]'), i;
    var eat = eatenIds(), shown = S.preview ? E.best(C.ids) : (eat.length ? E.best(eat) : null);
    for (i = 0; i < boxes.length; i++) {
      var box = boxes[i], sid = box.getAttribute('data-pwr-flow'), k = sysIdx[sid];
      if (k === undefined) { continue; }
      var ms = (box.getAttribute('data-pwr-mechs') || '').split(',').map(function (id) { return mechIdx[id]; }).filter(function (x) { return x !== undefined; });
      var rows = topFor(sid, 4);
      if (!ms.length || !rows.length) { continue; }
      var sig = sid + '|' + ms.join(',') + '|' + rows.map(function (r) { return r[0]; }).join(',');
      var first = box._sig === undefined;
      if (box._sig !== sig) {
        if (box._ms && flowRO) { flowRO.unobserve(box); }
        buildFlow(box, sid, ms, rows);
        box._sig = sig;
        box.hidden = false;
        var card = box.closest ? box.closest('.pwr-map-card') : null;
        if (card) {
          card.classList.add('is-flow');
          // The wordy version stays one tap away. In the Practitioner style it leads with the formal
          // names and research ratings, so it stays open there.
          var words = card.querySelector('.pwr-map-words');
          if (words && first && !words.querySelector('.pwr-map-path--lead')) { words.open = false; }
        }
      }
      var pct = Math.round((S.preview ? C.cov[k] : C.covToday[k]) * 100), pEl = box.querySelector('.pwr-flow-pct');
      if (pEl.textContent !== pct + '%') { pEl.textContent = pct + '%'; pEl.classList.remove('pwr-bump'); void pEl.offsetWidth; pEl.classList.add('pwr-bump'); }
      ms.forEach(function (m) {
        var el = box.querySelector('[data-mi="' + m + '"]'), lit = shown ? Math.round(shown[m] / 5 * 100) : 0;
        el.querySelector('.pwr-flow-lit i').style.width = lit + '%';
        el.classList.toggle('is-lit', lit > 0);
      });
      var anyOn = false;
      rows.forEach(function (r) {
        var on = S.preview ? C.ids.indexOf(r[0]) >= 0 : !!S.eaten[r[0]];
        if (on) { anyOn = true; }
        var el = box.querySelector('[data-fid="' + r[0] + '"]');
        el.classList.toggle('is-eaten', on);
        el.setAttribute('aria-label', food(r[0]).n + (on ? (S.preview ? ', in your plan' : ', you already eat this') : '') + '. Press for details.');
      });
      box._edges.forEach(function (e) {
        var on = e.kind === 'food' ? (S.preview ? C.ids.indexOf(e.fid) >= 0 : !!S.eaten[e.fid]) : !!(shown && shown[e.m] > 0);
        e.path.classList.toggle('is-on', on);
      });
      var note = box.querySelector('[data-pwr-flownote]');
      note.textContent = S.preview ? 'Preview: the highlighted lines show where your whole plan reaches this priority.' :
        (anyOn ? 'The highlighted lines are foods you already eat. A thicker line is a stronger link; each small bar shows how much of that pathway your foods reach.' :
          'Each line joins a food to a pathway it supplies; thicker is a stronger link. Tick the foods you already eat, further down, and the lines light up.');
      layoutFlow(box);
    }
    mapLive(eat.length);
  }

  // One line above the three maps that says what they follow, so it is clear that ticking foods
  // further down changes them (the highlighted lines, the ticks and the percentages).
  function mapLive(n) {
    var el = document.querySelector('[data-pwr-maplive]');
    if (!el) { return; }
    var h = document.querySelector('#pwr-score h2'), where = h ? h.textContent.trim() : 'the plan below';
    var lead = S.preview ? 'Previewing your ten foods: the highlighted lines and percentages show where your whole plan reaches each priority.' :
      (n ? 'Showing the ' + n + (n === 1 ? ' food' : ' foods') + ' you have ticked: the highlighted lines and percentages show where ' + (n === 1 ? 'it reaches' : 'they reach') + ' each priority today. Untick one and the maps change back.' :
        'These maps are live. Tick the foods you already eat, in \u201c' + where + '\u201d further down, and the lines, ticks and percentages here update to match.');
    var key = lead + '|' + where;
    if (el._key === key) { return; }
    el._key = key;
    el.textContent = lead + ' ';
    var a = document.createElement('a');
    a.href = '#pwr-score'; a.textContent = 'Go to ' + where + ' \u2193';
    el.appendChild(a);
    el.hidden = false;
  }

  /* ---------- state ---------- */
  var START = D.model.plan.slice();
  var S = { slots: [], declined: [], eaten: {}, open: null, preview: false, more: false };

  function fresh() {
    S.slots = START.map(function (id) { return { id: id, rej: [], out: 0 }; });
    S.declined = [];
    S.eaten = {};
    S.open = null;
    S.preview = false;
  }
  function restore(saved) {
    fresh();
    if (!saved) { return; }
    var ok = function (id) { return typeof id === 'string' && E.byId[id] !== undefined; };
    if (saved.eaten && saved.eaten.length) {
      saved.eaten.forEach(function (id) { if (ok(id)) { S.eaten[id] = 1; } });
    }
    if (SWAPS && saved.slots && saved.slots.length === START.length) {
      var good = saved.slots.every(function (s) { return s && ok(s.id); });
      if (good) {
        S.slots = saved.slots.map(function (s) {
          return { id: s.id, rej: (s.rej || []).filter(ok), out: s.out ? 1 : 0 };
        });
        S.declined = (saved.declined || []).filter(ok);
      }
    }
  }

  function active() { return S.slots.filter(function (s) { return !s.out; }).map(function (s) { return s.id; }); }
  function excluded() {
    var ex = S.declined.slice();
    S.slots.forEach(function (s) { ex = ex.concat(s.rej); if (s.out) { ex.push(s.id); } });
    return ex;
  }
  function eatenIds() { var ex = excluded(); return Object.keys(S.eaten).filter(function (id) { return ex.indexOf(id) < 0; }); }
  function slotOf(id) { return S.slots.filter(function (s) { return s.id === id; })[0]; }

  /* ---------- the maths for the current state ---------- */
  function compute() {
    var ids = active(), ex = excluded(), ev = E.evaluate(ids, ex), eat = eatenIds();
    var today = eat.length ? E.score(eat) : 0;
    var order = {}, base = eat.slice(), left = ids.filter(function (id) { return !S.eaten[id]; }), n = 0;
    while (left.length && n < 3) {
      var bi = -1, bv = -1, cur = E.rawScore(base);
      left.forEach(function (id, i) { var v = E.rawScore(base.concat([id])) - cur; if (v > bv) { bv = v; bi = i; } });
      var pick = left.splice(bi, 1)[0], before = E.score(base);
      base.push(pick);
      order[pick] = { n: n + 1, gain: E.score(base) - before };
      n++;
    }
    return {
      ids: ids, ex: ex, ev: ev, today: today, eatCount: eat.length, order: order,
      contrib: E.contributions(ids), cov: E.coverage(ids), covToday: eat.length ? E.coverage(eat) : E.sys.map(function () { return 0; }),
      covBoost: E.coverage(ids.concat(ev.boosts.map(function (b) { return b.id; })))
    };
  }

  /* ---------- drawing ---------- */
  var prev = {};
  function flash(el, val) {
    var key = el.id || el.getAttribute('data-flash') || '';
    if (key && prev[key] !== undefined && prev[key] !== String(val)) { el.classList.remove('pwr-flash'); void el.offsetWidth; el.classList.add('pwr-flash'); }
    if (key) { prev[key] = String(val); }
  }

  function updateScoreCard(C) {
    var ev = C.ev, N = C.ids.length, nWord = N === 10 ? 'ten' : String(N), i;
    // The headline is where the person is TODAY (zero until they tick what they eat);
    // the projected score for the whole plan sits beside it and can be previewed.
    // No grade or band word anywhere: it is advice, not judgement.
    var shown = S.preview ? ev.planScore : C.today;
    var nodes = document.querySelectorAll('[data-pwr-live="score"]');
    for (i = 0; i < nodes.length; i++) { nodes[i].textContent = shown; }
    nodes = document.querySelectorAll('[data-pwr-live="eyebrow"]');
    for (i = 0; i < nodes.length; i++) { nodes[i].textContent = S.preview ? 'Preview: your score if you ate all ' + nWord + ' foods' : 'Your PWR Score today'; }
    nodes = document.querySelectorAll('[data-pwr-live="meter"]');
    for (i = 0; i < nodes.length; i++) { nodes[i].style.width = Math.max(0, Math.min(100, shown / 10)) + '%'; }
    nodes = document.querySelectorAll('[data-pwr-live="ghost"]');
    for (i = 0; i < nodes.length; i++) { nodes[i].style.width = Math.max(0, Math.min(100, ev.planScore / 10)) + '%'; }
    nodes = document.querySelectorAll('[data-pwr-live="basis"]');
    var basis = S.preview ? 'This is a preview. It is the score you would reach by eating all ' + nWord + ' foods regularly.' :
      (C.eatCount ? 'Based on the ' + C.eatCount + (C.eatCount === 1 ? ' food' : ' foods') + ' you already eat, against your ' + E.sys.length + ' body-system priorities.' :
        'You have not ticked any foods yet. Tick the foods you already eat to start your score, or preview all ' + nWord + '.');
    for (i = 0; i < nodes.length; i++) { nodes[i].textContent = basis; }
    nodes = document.querySelectorAll('[data-pwr-live="projected"]');
    for (i = 0; i < nodes.length; i++) { nodes[i].textContent = ev.planScore; }
    nodes = document.querySelectorAll('[data-pwr-live="projected-box"]');
    for (i = 0; i < nodes.length; i++) { nodes[i].hidden = false; }
    nodes = document.querySelectorAll('[data-pwr="preview"]');
    for (i = 0; i < nodes.length; i++) { nodes[i].textContent = S.preview ? 'Back to my score' : 'Preview all ' + nWord; nodes[i].setAttribute('aria-pressed', S.preview ? 'true' : 'false'); }
    E.sys.forEach(function (s, k) {
      var plan = Math.round(C.cov[k] * 100), now = Math.round(C.covToday[k] * 100), pct = S.preview ? plan : now;
      var rows = document.querySelectorAll('[data-pwr-sys="' + s.id + '"]'), j;
      for (j = 0; j < rows.length; j++) {
        var f = rows[j].querySelector('.pwr-coverage-fill'), t = rows[j].querySelector('.pwr-coverage-pct'), g = rows[j].querySelector('.pwr-coverage-ghost');
        if (f) { f.style.width = pct + '%'; }
        if (g) { g.style.width = plan + '%'; }
        if (t) { t.textContent = pct + '%'; }
      }
    });
  }

  function drawClimb(C) {
    var ev = C.ev, N = C.ids.length, nWord = N === 10 ? 'ten' : String(N);
    var rows = [{ k: 'today', l: 'Today', sub: C.eatCount ? C.eatCount + (C.eatCount === 1 ? ' food' : ' foods') + ' you already eat' : 'Tick the foods you already eat', v: C.today },
                { k: 'plan', l: 'Projected: your ' + nWord + ' foods', v: ev.planScore }];
    ev.boosts.forEach(function (b) { rows.push({ k: 'boost', l: 'Add ' + b.name, v: b.after, d: b.gain }); });
    $('pwrClimb').innerHTML = '<div class="pwr-eyebrow">The climb</div><div class="pwr-chart"><div class="pwr-chart-rows">' +
      rows.map(function (r) {
        return '<div class="pwr-crow"><div class="pwr-crow-l">' + esc(r.l) + (r.sub ? '<small>' + esc(r.sub) + '</small>' : '') + '</div><div class="pwr-crow-t"><div class="pwr-crow-f pwr-crow-f--' + r.k + '" style="width:' + (r.v / 10) + '%"></div></div><div class="pwr-crow-v">' + r.v + (r.d ? '<em>' + sg(r.d) + '</em>' : '') + '</div></div>';
      }).join('') + '</div></div><p class="pwr-chart-bands">The scale runs from 0 to 1000. The first bar is where you are today; the others are where each step could take you.</p>';
  }

  /* "Body systems covered": built once, then updated in place so the bars glide and a small
   * "+8" appears beside a percentage when a tick moves it. (It used to be rebuilt on every
   * change, which is why it never animated.) The panel sits beside the food cards and stays
   * on screen while the person ticks; on a phone it shrinks to the three biggest priorities. */
  var sysLast = {};
  function drawSystems(C, nWord) {
    var host = $('pwrSystems');
    if (!host) { return; }
    var sig = C.ev.systems.map(function (s) { return s.id; }).join('|') + '#' + nWord, fresh = host.getAttribute('data-sig') !== sig;
    if (fresh) {
      host.setAttribute('data-sig', sig);
      sysLast = {};
      var rows = C.ev.systems.map(function (s) {
        var top = TOP3.some(function (t) { return t.id === s.id; });
        return '<li class="pwr-sysrow' + (top ? ' is-top' : '') + '" data-sid="' + esc(s.id) + '"><span class="pwr-sysrow-n">' + esc(shortName(s.name)) + '</span><span class="pwr-sysrow-t" role="img"><span class="pwr-sysrow-a" style="width:0"></span><span class="pwr-sysrow-m" style="width:0"></span><span class="pwr-sysrow-b" style="width:0"></span></span><span class="pwr-sysrow-p"><b></b><em class="pwr-sysrow-d" aria-hidden="true"></em></span></li>';
      }).join('');
      host.innerHTML = '<div class="pwr-sys-head"><div class="pwr-eyebrow">Body systems covered</div><div class="pwr-sys-score"><span>Score today</span><b data-pwr-live="score">0</b></div></div>' +
        '<ul class="pwr-sysrows">' + rows + '</ul>' +
        '<div class="pwr-legend"><span><i class="pwr-key pwr-key--a"></i>What you eat now</span><span><i class="pwr-key pwr-key--m"></i>Added by the rest of your ' + nWord + '</span><span><i class="pwr-key pwr-key--b"></i>Added by the boosts</span></div>' +
        '<p class="pwr-sys-hint" data-pwr-live="syshint"></p>';
      void host.offsetWidth; // start the bars from empty so the first draw glides in
    }
    C.ev.systems.forEach(function (s) {
      var idx = E.sys.findIndex(function (x) { return x.id === s.id; }), row = host.querySelector('[data-sid="' + s.id + '"]');
      if (!row || idx < 0) { return; }
      var now = Math.round(C.covToday[idx] * 100), plan = Math.round(C.cov[idx] * 100), full = Math.round(C.covBoost[idx] * 100);
      var t = row.querySelector('.pwr-sysrow-t');
      t.setAttribute('aria-label', s.name + ': ' + (C.eatCount ? 'now ' + now + ' per cent, with your foods ' + plan + ' per cent' : plan + ' per cent with your foods'));
      row.querySelector('.pwr-sysrow-a').style.width = now + '%';
      row.querySelector('.pwr-sysrow-m').style.width = Math.max(0, plan - now) + '%';
      row.querySelector('.pwr-sysrow-b').style.width = Math.max(0, full - plan) + '%';
      row.querySelector('.pwr-sysrow-p b').textContent = C.eatCount ? now + '%' : plan + '%';
      row.classList.toggle('is-projected', !C.eatCount);
      var before = sysLast[s.id];
      if (before !== undefined && before !== now) {
        var d = row.querySelector('.pwr-sysrow-d');
        d.textContent = sg(now - before);
        d.className = 'pwr-sysrow-d is-show ' + cls(now - before);
        row.classList.remove('pwr-bump'); void row.offsetWidth; row.classList.add('pwr-bump');
        clearTimeout(row._dt);
        row._dt = setTimeout(function () { d.classList.remove('is-show'); }, 2200);
      }
      sysLast[s.id] = now;
    });
    var hint = host.querySelector('[data-pwr-live="syshint"]');
    if (hint) { hint.textContent = C.eatCount ? 'The bars move as you tick. Solid is what you eat now; the pale section is what the rest of your plan would add.' : 'Nothing ticked yet, so these show what your plan would reach. Tick the foods you already eat and watch them fill.'; }
  }

  var shopText = '';
  /* What the person has on their plate (pwr-plate.js sends it every time the plate changes):
   * id => { w: servings a week, g: grams or ml in a serving when the plate counts it differently
   * (dried fruit at 30 g), unit }. The list below follows the plate's days, and foods added on
   * the plate that are not in the plan are listed as their own group. */
  var PLATE = window.pwrPlateOn || null, lastC = null; /* the plate loads first and has already announced once */
  window.addEventListener('pwr:plate', function (ev) {
    PLATE = (ev.detail && ev.detail.on) || null;
    if (lastC) { drawShop(lastC); }
  });
  function plateServing(f, v) {
    var p = PLATE && PLATE[f.id];
    if (!p || !v) { return v; }
    var o = { label: v.label, g: v.g, unit: v.unit, wk: v.wk };
    if (p.w) { o.wk = p.w; }
    if (p.g) { o.g = p.g; o.unit = p.unit || v.unit; }
    return o;
  }
  function drawShop(C) {
    lastC = C;
    var ids = C.ids, buy = ids.filter(function (id) { return !S.eaten[id]; }), have = ids.filter(function (id) { return S.eaten[id]; });
    var boosts = C.ev.boosts.map(function (b) { return b.id; }), total = 0, lines = [];
    var extras = PLATE ? Object.keys(PLATE).filter(function (id) { return E.byId[id] !== undefined && ids.indexOf(id) < 0 && boosts.indexOf(id) < 0 && !S.eaten[id]; }) : [];
    ids.forEach(function (id) { var v = serving(food(id)); if (v) { total += v.wk; } });
    $('pwrShopIntro').textContent = 'The ' + (ids.length === 10 ? 'ten' : ids.length) + ' foods come to about ' + total + ' servings a week, roughly ' + (Math.round(total / 7 * 10) / 10) + ' a day. Foods you already eat are not on the list.';
    function groups(list) {
      var by = {};
      list.forEach(function (id) { var f = food(id); (by[f.g] = by[f.g] || []).push(f); });
      return Object.keys(by).sort().map(function (g) {
        lines.push(g.toUpperCase());
        return '<div class="pwr-aisle"><h4>' + esc(g) + '</h4><ul>' + by[g].map(function (f) {
          var v = plateServing(f, serving(f)); if (!v) { lines.push('- ' + f.n); return '<li><span class="pwr-aisle-n">' + foodButton(f.id, f.n) + '</span></li>'; }
          var wk = v.g * v.wk;
          lines.push('- ' + f.n + ': ' + v.label + ' (' + v.g + ' ' + v.unit + '), ' + freq(v.wk) + ', about ' + amount(wk, v.unit) + ' a week');
          return '<li><span class="pwr-aisle-n">' + foodButton(f.id, f.n) + starBadge(f, true) + '</span><span class="pwr-aisle-d">' + esc(v.label) + ', ' + freq(v.wk) + '</span><span class="pwr-aisle-w">about ' + amount(wk, v.unit) + ' a week</span></li>';
        }).join('') + '</ul></div>';
      }).join('');
    }
    lines.push('SUGGESTED THINGS TO ADD TO MY WEEKLY FOODS LIST');
    var h = '<div class="pwr-shopcol"><h3>Suggested for your plan</h3>' + (buy.length ? groups(buy) : '<p class="pwr-ten-note">You already eat all of these foods.</p>') + '</div>';
    if (extras.length) { lines.push('', 'FROM MY PLATE'); h += '<div class="pwr-shopcol"><h3>From your plate</h3><p class="pwr-ten-note">Foods you added on your plate.</p>' + groups(extras) + '</div>'; }
    if (boosts.length) { lines.push('', 'OPTIONAL BOOSTS'); h += '<div class="pwr-shopcol"><h3>Optional boosts</h3>' + groups(boosts) + '</div>'; }
    if (have.length) {
      var names = have.map(function (id) { return food(id).n; });
      lines.push('', 'ALREADY IN MY ROUTINE: ' + names.join(', '));
      h += '<p class="pwr-ten-note">Already in your routine: ' + esc(names.join(', ')) + '.</p>';
    }
    h += '<div class="pwr-ten-acts"><button type="button" class="pwr-btn" data-pwr="copy" id="pwrCopy">Copy the list</button><span class="pwr-ten-note" id="pwrCopyMsg" role="status"></span></div><textarea id="pwrCopyBox" class="pwr-copybox" readonly hidden aria-label="Suggested weekly foods list text"></textarea>';
    shopText = lines.join('\n');
    $('pwrShop').innerHTML = h;
  }

  function foodCard(sl, C, maxAdd) {
    var f = food(sl.id), id = sl.id;
    if (sl.out) {
      return '<article class="pwr-ten-card is-out"><div class="pwr-ten-head"><h3>' + esc(f.n) + '</h3><span class="pwr-ten-grp">Left out</span></div><p class="pwr-ten-note">Your plan now has ' + C.ids.length + ' foods. The score reflects the foods that are left.</p><div class="pwr-ten-acts"><button type="button" class="pwr-btn" data-pwr="undo" data-id="' + id + '" data-focus="undo-' + id + '">Put it back</button></div></article>';
    }
    var c = C.contrib[id], ord = C.order[id], eaten = !!S.eaten[id], note = '';
    if (c.adds <= 2) {
      var ov = C.ids.filter(function (o) { return o !== id; }).map(function (o) { return [o, overlap(id, o)]; }).sort(function (a, b) { return b[1] - a[1]; }).slice(0, 2).map(function (x) { return esc(food(x[0]).n); });
      if (ord && !eaten) {
        // One of the first foods to eat (it builds Today fastest) that the rest of the plan largely covers: say both, not "swap it".
        note = '<p class="pwr-ten-note">Strong on its own, so a good first food. Once the others are in, they cover much of the same ground' + (ov.length ? ', mainly ' + list(ov) : '') + ', so it adds little on top.</p>';
      } else {
        note = '<p class="pwr-ten-note is-warn">Adds little on top of the others' + (ov.length ? ', which already cover much of the same ground, mainly ' + list(ov) : '') + '.' + (SWAPS ? ' A good one to swap.' : '') + '</p>';
      }
    } else if (c.carries.length) {
      note = '<p class="pwr-ten-note">Carries the most weight for ' + esc(list(c.carries.map(function (x) { return x.name; }))) + '.</p>';
    }
    var also = alsoNote(id);
    var undo = sl.rej.length ? '<p class="pwr-ten-note">Swapped in for ' + esc(food(sl.rej[sl.rej.length - 1]).n) + '. <button type="button" class="pwr-link" data-pwr="undo" data-id="' + id + '">Undo</button></p>' : '';
    var h = '<article class="pwr-ten-card' + (eaten ? ' is-eaten' : '') + '" data-id="' + id + '"><div class="pwr-ten-head">' + '<h3>' + foodButton(id, f.n) + '</h3><span class="pwr-ten-grp">' + esc(f.g) + '</span>' + starBadge(f) + '</div>' +
      (ord && !eaten ? '<span class="pwr-ten-order">' + (ord.n === 1 ? 'Start here' : 'Then ' + ord.n) + ' &middot; ' + sg(ord.gain) + (ord.n === 1 ? ' on your score' : ' more') + '</span>' : '') +
      servingLine(f) + also +
      '<div class="pwr-ten-adds"><div class="pwr-ten-adds-l"><span>Adds on top of the others</span><span>' + (c.adds > 0 ? sg(c.adds) : '0') + ' points</span></div><div class="pwr-ten-bar"><div class="pwr-ten-bar-f" style="width:' + (c.adds / maxAdd * 100) + '%"></div></div></div>' + note + undo +
      '<div class="pwr-ten-acts"><button type="button" class="pwr-btn pwr-btn--toggle" aria-pressed="' + eaten + '" data-pwr="eat" data-id="' + id + '" data-focus="eat-' + id + '">I already eat this</button>' +
      (SWAPS ? '<button type="button" class="pwr-btn pwr-btn--quiet" aria-expanded="' + (S.open === id) + '" aria-controls="pwr-sw-' + id + '" data-pwr="open" data-id="' + id + '" data-focus="open-' + id + '">Not for me</button>' : '') + '</div>';
    if (SWAPS && S.open === id) { h += swapPanel(id, C); }
    return h + '</article>';
  }

  function moves(ms) { return ms.length ? ms.map(function (m) { return esc(m.name) + ' ' + m.from + '% → ' + m.to + '%'; }).join(', ') : 'No change to any body system'; }
  function swapPanel(id, C) {
    var f = food(id), s = E.swaps(C.ids, id, C.ex);
    function opt(c) {
      return '<li class="pwr-opt"><div class="pwr-opt-n">' + esc(c.name) + '<small>' + esc(c.group) + '</small></div><div class="pwr-opt-s">' + C.ev.planScore + ' → ' + c.score + ' <span class="' + cls(c.delta) + '">(' + sg(c.delta) + ')</span></div><div class="pwr-opt-m">' + moves(c.moves) + '</div><button type="button" class="pwr-btn pwr-btn--go" data-pwr="swapin" data-id="' + id + '" data-in="' + c.id + '">Swap in</button></li>';
    }
    var h = '<div class="pwr-swap" id="pwr-sw-' + id + '"><div><h4>Instead of ' + esc(f.n) + ', the same kind of food</h4><ul>' + (s.same.length ? s.same.map(opt).join('') : '<li class="pwr-ten-note">Nothing else in this group suits the rest of your plan as well.</li>') + '</ul></div>';
    if (s.other.length) { h += '<div><h4>Higher scoring, from elsewhere</h4><ul>' + s.other.map(opt).join('') + '</ul></div>'; }
    h += '<div><h4>Or leave it out</h4><ul><li class="pwr-opt is-plain"><div class="pwr-opt-n">Leave out ' + esc(f.n) + '</div><div class="pwr-opt-s">' + C.ev.planScore + ' → ' + s.drop.score + ' <span class="' + cls(s.drop.delta) + '">(' + sg(s.drop.delta) + ')</span></div><div class="pwr-opt-m">' + moves(s.drop.moves) + '</div><button type="button" class="pwr-btn pwr-btn--go" data-pwr="leave" data-id="' + id + '">Leave out</button></li></ul></div>' +
      '<div class="pwr-ten-acts"><button type="button" class="pwr-btn pwr-btn--quiet" data-pwr="open" data-id="' + id + '">Close</button></div></div>';
    return h;
  }

  function boostCard(b, i) {
    var lifts = b.lifts.map(function (l) { return '<li><span>' + esc(l.name) + '</span><span class="pwr-lift-change">' + l.from + '% to ' + l.to + '%</span></li>'; }).join('');
    var paths = b.pathways.map(function (p) {
      var ev = (p.evidence ? 'Research strength: ' + p.evidence : '');
      return '<li class="pwr-pathway"><div class="pwr-pathway-name">' + esc(p.name) + '</div>' + (p.plain ? '<div class="pwr-pathway-text">' + esc(p.plain) + '</div>' : '') + '<div class="pwr-pathway-meta">' + esc(p.systemName) + (ev ? ' &middot; ' + esc(ev) : '') + '</div></li>';
    }).join('');
    var f = food(b.id);
    return '<article class="dashboard-card pwr-boost-card"><div class="pwr-boost-head"><span class="pwr-boost-gain">' + sg(b.gain) + '</span><div><div class="pwr-boost-title">' + (i === 0 ? 'Add ' : 'Then ') + foodButton(b.id, b.name) + '</div><div class="pwr-boost-sub">Score ' + b.before + ' to ' + b.after + '' + '</div></div></div>' +
      servingLine(f, true) +
      (lifts ? '<div class="pwr-boost-label">Coverage it lifts</div><ul class="pwr-lifts">' + lifts + '</ul>' : '') +
      (paths ? '<details class="pwr-pathways-details"><summary>New pathways it adds</summary><ul class="pwr-pathways">' + paths + '</ul></details>' : '') +
      (SWAPS ? '<div class="pwr-ten-acts"><button type="button" class="pwr-btn pwr-btn--quiet" data-pwr="decline" data-id="' + b.id + '">Not for me</button></div>' : '') + '</article>';
  }

  window.addEventListener('resize', function () { var b = document.querySelectorAll('[data-pwr-flow]'), i; for (i = 0; i < b.length; i++) { layoutFlow(b[i]); } });

  var focusKey = null;
  function render() {
    var C = compute(), ev = C.ev, N = C.ids.length, nWord = N === 10 ? 'ten' : String(N);
    var tiny = (ev.maxAfter - ev.planScore) < 40;

    updateScoreCard(C);
    drawMap(C);
    drawFlows(C);
    drawClimb(C);
    drawSystems(C, nWord);

    var st = $('pwrStrip'), changed = ev.planScore - START_SCORE;
    st.innerHTML = '<span>Today<b>' + C.today + '</b></span><span>Projected: your ' + nWord + ' foods<b id="pwrStripPlan">' + ev.planScore + '</b>' + (changed ? '<span class="pwr-strip-d ' + cls(changed) + '">' + sg(changed) + '</span>' : '') + '</span><span>Projected: with extras<b>' + ev.maxAfter + '</b></span>';
    flash($('pwrStripPlan'), ev.planScore);
    // the live systems panel rides just under this strip while the person scrolls
    document.documentElement.style.setProperty('--pwr-strip-h', st.offsetHeight + 'px');

    $('pwrCardsIntro').textContent = N + ' foods, picked so that together they cover as much of everything as possible. Each card shows what that food adds to your score. Tick the ones you already eat' + (SWAPS ? ', or press “Not for me” to see swaps.' : '.');
    var maxAdd = Math.max(1, Math.max.apply(null, C.ids.map(function (id) { return C.contrib[id].adds; })));
    // On a phone the ten cards are a very long scroll: show the first four and keep the rest one tap away.
    // The score, the climb and the suggested foods list always use all of them. A card that is open or ticked stays visible.
    var narrow = !!(window.matchMedia && window.matchMedia('(max-width: 640px)').matches), SHOWN = 4;
    var hide = narrow && !S.more && S.slots.length > SHOWN + 1;
    var cardsHtml = S.slots.map(function (sl, i) {
      if (hide && i >= SHOWN && S.open !== sl.id && !S.eaten[sl.id]) { return ''; }
      return foodCard(sl, C, maxAdd);
    }).join('');
    if (hide) {
      var hiddenN = S.slots.filter(function (sl, i) { return i >= SHOWN && S.open !== sl.id && !S.eaten[sl.id]; }).length;
      if (hiddenN) { cardsHtml += '<button type="button" class="pwr-btn pwr-more" data-pwr="more">Show the other ' + hiddenN + ' foods</button>'; }
    } else if (narrow && S.more && S.slots.length > SHOWN + 1) {
      cardsHtml += '<button type="button" class="pwr-btn pwr-btn--quiet pwr-more" data-pwr="less">Show fewer foods</button>';
    }
    $('pwrCards').innerHTML = cardsHtml;

    $('pwrAside').innerHTML = S.declined.length ? '<span>Set aside from the boosts:</span>' + S.declined.map(function (id) {
      return '<span class="pwr-chip">' + esc(food(id).n) + '<button type="button" data-pwr="restore" data-id="' + id + '">Bring back</button></span>';
    }).join('') : '';

    $('pwrBoostTitle').textContent = tiny ? 'A little more' : 'What your ' + nWord + ' do not cover';
    $('pwrBoostIntro').textContent = !ev.boosts.length ? 'Your ' + nWord + ' foods already cover the pathways that matter to this profile, so no single extra food adds five points or more.' :
      (tiny ? 'Your ' + nWord + ' already cover most of what matters to this profile. These foods add a little more, if you want them. Each reaches pathways that nothing in your ' + nWord + ' reaches as well.' :
        'Each of these adds pathways nothing in your ' + nWord + ' reaches as well. Add the first and the score becomes ' + ev.boosts[0].after + '; add all ' + words(ev.boosts.length).toLowerCase() + ' and it reaches ' + ev.maxAfter + '. They are worked out again every time you change the list above.');
    $('pwrBoosts').innerHTML = ev.boosts.map(boostCard).join('');

    drawShop(C);
    $('pwrLive').textContent = 'Plan score ' + ev.planScore + '. With boosts ' + ev.maxAfter + '.';
    if (focusKey) { var el = document.querySelector('[data-focus="' + focusKey + '"]'); if (el) { el.focus(); } }
  }

  /* ---------- Star PWR popup ---------- */
  var starLast = null;
  function closeStar() {
    var m = $('pwrStarModal');
    if (m) { m.parentNode.removeChild(m); }
    document.removeEventListener('keydown', starKeys, true);
    if (starLast && document.body.contains(starLast)) { starLast.focus(); }
  }
  function starKeys(e) {
    var m = $('pwrStarModal');
    if (!m) { return; }
    if (e.key === 'Escape') { e.preventDefault(); closeStar(); return; }
    if (e.key === 'Tab') {
      var f = m.querySelectorAll('button, [href]');
      if (!f.length) { return; }
      var first = f[0], last = f[f.length - 1];
      if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
      else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
    }
  }
  function openStar(id, opener) {
    var f = food(id);
    if (!f || !f.st) { return; }
    var st = f.st, stars = D.model.stars || {}, C = compute();
    var rows = st[2].map(function (r) {
      return '<li><span class="pwr-star-n">' + esc(r[1]) + '</span><span class="pwr-star-t" role="img" aria-label="' + esc(r[1]) + ': ' + r[2] + ' per cent"><span class="pwr-star-f" style="width:' + r[2] + '%"></span></span><span class="pwr-star-p">' + r[2] + '%</span></li>';
    }).join('');
    var inPlan = C.contrib[id], mine = '';
    if (inPlan) {
      mine = inPlan.adds <= 2
        ? '<p class="pwr-star-mine">In your plan the other foods already cover much of the same ground, so it adds little on top of them. It is still one of the strongest single foods you can eat.</p>'
        : '<p class="pwr-star-mine">In your plan it adds ' + (inPlan.adds > 0 ? '+' + inPlan.adds : '0') + ' points on top of the other foods' + (inPlan.carries.length ? ' and carries the most weight for ' + esc(list(inPlan.carries.map(function (x) { return x.name; }))) : '') + '.</p>';
    }
    var top = st[2].slice(0, 3).map(function (r) { return r[1]; });
    starLast = opener || null;
    var el = document.createElement('div');
    el.id = 'pwrStarModal';
    el.className = 'pwr-modal';
    el.innerHTML = '<div class="pwr-modal-bg" data-pwr-close="1"></div><div class="pwr-modal-box" role="dialog" aria-modal="true" aria-labelledby="pwrStarH"><button type="button" class="pwr-modal-x" data-pwr-close="1" aria-label="Close">&times;</button>' +
      '<div class="pwr-star pwr-star--lg"><span aria-hidden="true">&#9733;</span> Star PWR food</div>' +
      '<h3 id="pwrStarH">Why ' + esc(f.n) + ' is a Star</h3>' +
      '<p class="pwr-star-lead">On its own, ' + esc(f.n) + ' scores <b>' + st[0] + ' out of 1000</b>, counting all ten body systems equally. It reaches <b>' + st[1] + '</b> biological pathways, most strongly for ' + esc(list(top)) + '. Only ' + (stars.total || 'a few') + ' foods in our catalogue score ' + (stars.min || 300) + ' or more on their own, which is why it keeps appearing in plans.</p>' +
      '<h4>How much of each body system it covers on its own</h4><ul class="pwr-star-rows">' + rows + '</ul>' + mine +
      '<p class="pwr-small-print">General food guidance based on published nutrition research, not medical advice. This does not depend on your answers: every client sees the same Stars.</p>' +
      '<div class="pwr-ten-acts"><button type="button" class="pwr-btn" data-pwr-close="1" id="pwrStarClose">Close</button></div></div>';
    document.body.appendChild(el);
    document.addEventListener('keydown', starKeys, true);
    var cb = $('pwrStarClose'); if (cb) { cb.focus(); }
  }
  document.addEventListener('click', function (e) {
    if (e.target.closest('[data-pwr-close]') && $('pwrStarModal')) { closeStar(); }
  });

  /* ---------- saving ---------- */
  var saveTimer = null;
  function say(msg) { var m = $('pwrSaved'); if (m) { m.textContent = msg; } }
  function payload() {
    return { eaten: Object.keys(S.eaten), slots: S.slots.map(function (s) { return { id: s.id, rej: s.rej, out: s.out }; }), declined: S.declined };
  }
  function scheduleSave() {
    if (!D.save || !D.save.enabled) { return; }
    clearTimeout(saveTimer);
    saveTimer = setTimeout(function () {
      if (typeof fetch !== 'function') { return; }
      fetch(D.save.url, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ guid: D.save.guid, state: payload() }), keepalive: true })
        .then(function (r) { say(r.ok ? 'Saved to your report link' : 'Could not save just now'); })
        .catch(function () { say('Could not save just now'); });
    }, 700);
  }

  /* ---------- Your PWR Food Plan PDF, with the current ticks and swaps ---------- */
  function saveNow() {
    clearTimeout(saveTimer);
    if (!D.save || !D.save.enabled || typeof fetch !== 'function') { return Promise.resolve(); }
    return fetch(D.save.url, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ guid: D.save.guid, state: payload() }) }).catch(function () {});
  }
  function getPdf(btn) {
    if (!D.pdf || btn.disabled || typeof fetch !== 'function') { return; }
    var label = btn.textContent;
    btn.disabled = true;
    btn.textContent = 'Preparing your food plan...';
    say('Preparing your food plan. This takes a moment.');
    function done(msg) { btn.disabled = false; btn.textContent = label; say(msg); }
    saveNow().then(function () {
      return fetch(D.pdf.url + '?guid=' + encodeURIComponent(D.pdf.guid));
    }).then(function (r) {
      if (!r.ok) { throw new Error('status ' + r.status); }
      return r.blob();
    }).then(function (blob) {
      var a = document.createElement('a');
      a.href = URL.createObjectURL(blob);
      a.download = 'Your-PWR-Food-Plan.pdf';
      document.body.appendChild(a);
      a.click();
      setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 4000);
      done('Your updated food plan is ready and should be in your downloads.');
    }).catch(function () {
      done('Could not make your food plan just now. Please try again in a minute.');
    });
  }

  // The "how it works" steps open on a big screen and start closed on a phone, to keep the page short.
  (function () {
    var how = document.querySelector('.pwr-how');
    if (how && window.matchMedia && window.matchMedia('(max-width: 640px)').matches) { how.removeAttribute('open'); }
  }());

  /* ---------- events ---------- */
  document.addEventListener('click', function (e) {
    var t = e.target.closest('[data-pwr]');
    if (!t || !node.parentNode) { return; }
    var act = t.getAttribute('data-pwr'), id = t.getAttribute('data-id'), sl;
    focusKey = t.getAttribute('data-focus');
    if (act === 'star') { openStar(id, t); return; }
    if (act === 'pdf') { getPdf(t); return; }
    if (act === 'preview') { S.preview = !S.preview; focusKey = null; render(); return; }
    if (act === 'eat') { S.preview = false; if (S.eaten[id]) { delete S.eaten[id]; } else { S.eaten[id] = 1; } }
    else if (act === 'more') { S.more = true; }
    else if (act === 'less') { S.more = false; }
    else if (act === 'open' && SWAPS) { S.open = (S.open === id) ? null : id; if (S.open === null) { focusKey = 'open-' + id; } }
    else if (act === 'swapin' && SWAPS) { sl = slotOf(id); var nid = t.getAttribute('data-in'); delete S.eaten[id]; sl.rej.push(id); sl.id = nid; S.open = null; focusKey = 'open-' + nid; }
    else if (act === 'leave' && SWAPS) { sl = slotOf(id); sl.out = 1; delete S.eaten[id]; S.open = null; focusKey = 'undo-' + id; }
    else if (act === 'undo' && SWAPS) { sl = slotOf(id); if (sl.out) { sl.out = 0; focusKey = 'open-' + id; } else { var back = sl.rej.pop(); sl.id = back; focusKey = 'open-' + back; } }
    else if (act === 'decline' && SWAPS) { S.declined.push(id); }
    else if (act === 'restore' && SWAPS) { S.declined = S.declined.filter(function (x) { return x !== id; }); }
    else if (act === 'reset') { fresh(); focusKey = null; }
    else if (act === 'copy') {
      var done = function (m) { $('pwrCopyMsg').textContent = m; };
      var fallback = function () { var b = $('pwrCopyBox'); b.hidden = false; b.value = shopText; b.rows = Math.min(14, shopText.split('\n').length + 1); b.focus(); b.select(); done('Select and copy the text below.'); };
      try { navigator.clipboard.writeText(shopText).then(function () { done('Copied.'); }, fallback); } catch (err) { fallback(); }
      return;
    } else { return; }
    render();
    scheduleSave();
  });

  /* ---------- start ---------- */
  restore(D.state);
  var START_SCORE = E.evaluate(START, []).planScore;
  // The page's own numbers were worked out in PHP when the report was made. If the
  // browser does not reproduce them the model and page have drifted apart: leave the
  // static report as it is rather than show different numbers.
  if (D.expect && D.expect.score !== undefined && E.evaluate(START, []).planScore !== D.expect.score) {
    if (window.console && console.warn) { console.warn('PWR plan: browser and report disagree, interactive plan switched off.'); }
    return;
  }
  document.documentElement.classList.add('pwr-plan-live');
  if (D.save && !D.save.enabled) { say('Viewing as an advisor: changes here are not saved.'); }
  render();
})();
