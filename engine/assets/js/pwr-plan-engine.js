/* YourPWR plan engine: the browser twin of YourPWR\Scoring\PlanModel (and so of PwrScore, scale version 2).
 * Takes the plan model a report stores (PwrScore::exportModel()). Tested against PHP by engine/tests/plan-parity.
 * Same maths as the PHP: each mechanism counts at the strength of the best food
 * in the set that reaches it; body-system coverage is the weighted share of
 * mechanisms reached; the score is the priority-weighted mean coverage x 1000.
 * Pure, no DOM. */
(function (root) {
  'use strict';

  function bandOf(bands, p) { for (var i = 0; i < bands.length; i++) if (p >= bands[i][0]) return bands[i][1]; return 'Supportive'; }

  function Engine(data) {
    this.bands = data.bands;
    this.minGain = data.minGain;
    this.boostCount = data.boosts;
    this.sys = data.sys;
    this.mech = data.mech;
    this.foods = data.foods;              // rank order, strongest first
    this.nM = data.mech.length;
    this.byId = {};
    this.S = [];                          // dense strengths per food
    for (var i = 0; i < this.foods.length; i++) {
      var f = this.foods[i], v = new Float64Array(this.nM);
      for (var j = 0; j < f.s.length; j++) v[f.s[j][0]] = f.s[j][1];
      this.S.push(v);
      this.byId[f.id] = i;
    }
    this.sysTotal = this.sys.map(function (s) { var t = 0; for (var k = 0; k < s.w.length; k++) t += s.w[k][1]; return t; });
    this.prioSum = 0;
    for (var q = 0; q < this.sys.length; q++) this.prioSum += this.sys[q].p;
  }

  // best strength per mechanism for a set of food ids
  Engine.prototype.best = function (ids) {
    var b = new Float64Array(this.nM);
    for (var i = 0; i < ids.length; i++) {
      var v = this.S[this.byId[ids[i]]];
      for (var m = 0; m < this.nM; m++) if (v[m] > b[m]) b[m] = v[m];
    }
    return b;
  };

  // coverage 0-1 per body system (array parallel to this.sys)
  Engine.prototype.coverageFromBest = function (b) {
    var out = [];
    for (var i = 0; i < this.sys.length; i++) {
      var w = this.sys[i].w, total = this.sysTotal[i];
      if (total <= 0) { out.push(0); continue; }
      var got = 0;
      for (var k = 0; k < w.length; k++) got += w[k][1] * b[w[k][0]] / 5;
      out.push(got / total);
    }
    return out;
  };

  Engine.prototype.coverage = function (ids) { return this.coverageFromBest(this.best(ids)); };

  Engine.prototype.scoreFromCoverage = function (cov) {
    if (this.prioSum <= 0) return 0;
    var weighted = 0;
    for (var i = 0; i < this.sys.length; i++) weighted += this.sys[i].p * cov[i];
    return weighted / this.prioSum * 1000;
  };

  Engine.prototype.rawScore = function (ids) { return this.scoreFromCoverage(this.coverage(ids)); };
  Engine.prototype.score = function (ids) { return Math.round(this.rawScore(ids)); };

  function without(ids, id) { return ids.filter(function (x) { return x !== id; }); }

  // The three systems a change moves most (priority-weighted), signed.
  Engine.prototype.moves = function (covBefore, covAfter, n) {
    var rows = [];
    for (var i = 0; i < this.sys.length; i++) {
      var d = covAfter[i] - covBefore[i];
      if (Math.abs(d) > 0.005) rows.push({ id: this.sys[i].id, name: this.sys[i].n, from: Math.round(covBefore[i] * 100), to: Math.round(covAfter[i] * 100), w: this.sys[i].p * Math.abs(d) });
    }
    rows.sort(function (a, b) { return b.w - a.w; });
    return rows.slice(0, n || 3);
  };

  // Pathways a food reaches that nothing in `plan` reaches as well (PHP newPathways).
  Engine.prototype.newPathways = function (plan, foodId) {
    var rows = {}, v = this.S[this.byId[foodId]], b = this.best(plan);
    for (var i = 0; i < this.sys.length; i++) {
      var pr = this.sys[i].p; if (pr <= 0) continue;
      var w = this.sys[i].w, total = this.sysTotal[i];
      for (var k = 0; k < w.length; k++) {
        var m = w[k][0], nw = v[m]; if (nw <= 0) continue;
        var gain = nw - b[m]; if (gain <= 0) continue;
        var impact = pr * w[k][1] * gain / 5 / total;
        if (!rows[m] || impact > rows[m].impact) rows[m] = { impact: impact, sys: i, m: m };
      }
    }
    var list = Object.keys(rows).map(function (k) { return rows[k]; });
    // PHP uasort is stable on ties in mechanism insertion order; JS sort is stable too,
    // and Object.keys on integer keys is ascending, which only matters on exact ties.
    list.sort(function (a, b) { return b.impact - a.impact; });
    var self = this;
    return list.slice(0, 3).map(function (r) {
      var mm = self.mech[r.m];
      return { id: mm.id, name: mm.n, plain: mm.t, evidence: mm.e, systemId: self.sys[r.sys].id, systemName: self.sys[r.sys].n };
    });
  };

  // Greedy boosts for a plan. pool = rank-ordered boostable foods not in plan / not excluded.
  Engine.prototype.boosts = function (plan, exclude) {
    exclude = exclude || [];
    var inPlan = {}, ex = {}, i;
    for (i = 0; i < plan.length; i++) inPlan[plan[i]] = 1;
    for (i = 0; i < exclude.length; i++) ex[exclude[i]] = 1;
    var pool = [];
    for (i = 0; i < this.foods.length; i++) {
      var f = this.foods[i];
      if (inPlan[f.id] || ex[f.id]) continue;
      pool.push(f.id);
    }
    var current = plan.slice(), curBest = this.best(current), curCov = this.coverageFromBest(curBest), curScore = this.scoreFromCoverage(curCov);
    var out = [];
    for (var step = 0; step < this.boostCount; step++) {
      var bestId = null, bestScore = -1, bestCov = null, bestVec = null;
      for (var p = 0; p < pool.length; p++) {
        var id = pool[p];
        if (current.indexOf(id) >= 0) continue;
        var v = this.S[this.byId[id]], nb = new Float64Array(this.nM);
        for (var m = 0; m < this.nM; m++) nb[m] = v[m] > curBest[m] ? v[m] : curBest[m];
        var c = this.coverageFromBest(nb), s = this.scoreFromCoverage(c);
        if (s > bestScore) { bestScore = s; bestId = id; bestCov = c; bestVec = nb; }
      }
      if (bestId === null || Math.round(bestScore) - Math.round(curScore) < this.minGain) break;
      var before = Math.round(curScore), after = Math.round(bestScore);
      out.push({
        id: bestId, name: this.foods[this.byId[bestId]].n, gain: after - before, before: before, after: after,
        bandBefore: this.band(before), bandAfter: this.band(after), unlocks: this.band(after) !== this.band(before) ? this.band(after) : null,
        lifts: this.moves(curCov, bestCov, 3).filter(function (r) { return r.to > r.from; }),
        pathways: this.newPathways(current, bestId)
      });
      current.push(bestId); curBest = bestVec; curCov = bestCov; curScore = bestScore;
    }
    return { boosts: out, maxAfter: Math.round(curScore) };
  };

  // Full evaluation of a plan (explicit list of food ids).
  Engine.prototype.evaluate = function (plan, exclude) {
    var cov = this.coverage(plan), raw = this.scoreFromCoverage(cov), pts = Math.round(raw);
    var bo = this.boosts(plan, exclude);
    var systems = [];
    for (var i = 0; i < this.sys.length; i++) systems.push({ id: this.sys[i].id, name: this.sys[i].n, priority: Math.round(this.sys[i].p), coverage: Math.round(cov[i] * 100) });
    return { planScore: pts, band: this.band(pts), systems: systems, boosts: bo.boosts, maxAfter: bo.maxAfter };
  };

  // What each plan food adds on its own: score with it minus score without it,
  // and the body systems that lean on it most.
  Engine.prototype.contributions = function (plan) {
    var base = this.score(plan), baseCov = this.coverage(plan), out = {};
    for (var i = 0; i < plan.length; i++) {
      var rest = without(plan, plan[i]), c = this.coverage(rest);
      out[plan[i]] = { adds: base - Math.round(this.scoreFromCoverage(c)), carries: this.moves(c, baseCov, 2) };
    }
    return out;
  };

  // Swap options when a food is not wanted. Every candidate is scored as the plan with
  // that food replaced. Same food group first, then anything stronger from elsewhere.
  Engine.prototype.swaps = function (plan, foodId, exclude, opts) {
    opts = opts || {};
    var out = [], inPlan = {}, ex = {}, i;
    for (i = 0; i < plan.length; i++) inPlan[plan[i]] = 1;
    for (i = 0; i < (exclude || []).length; i++) ex[exclude[i]] = 1;
    var leaving = this.foods[this.byId[foodId]];
    var rest = without(plan, foodId), restBest = this.best(rest), baseCov = this.coverage(plan), baseScore = this.score(plan);
    var cands = [];
    for (i = 0; i < this.foods.length; i++) {
      var f = this.foods[i];
      if (inPlan[f.id] || ex[f.id]) continue;
      var v = this.S[this.byId[f.id]], nb = new Float64Array(this.nM);
      for (var m = 0; m < this.nM; m++) nb[m] = v[m] > restBest[m] ? v[m] : restBest[m];
      var c = this.coverageFromBest(nb), s = Math.round(this.scoreFromCoverage(c));
      cands.push({ id: f.id, name: f.n, group: f.g, score: s, delta: s - baseScore, same: f.g === leaving.g, moves: this.moves(baseCov, c, 2) });
    }
    cands.sort(function (a, b) { return b.score - a.score; });
    var same = cands.filter(function (c) { return c.same; }).slice(0, opts.same || 3);
    var other = cands.filter(function (c) { return !c.same; }).slice(0, opts.other || 2);
    // plain removal: the plan with nothing in its place
    var dropCov = this.coverageFromBest(restBest), dropScore = Math.round(this.scoreFromCoverage(dropCov));
    return { same: same, other: other, drop: { score: dropScore, delta: dropScore - baseScore, moves: this.moves(baseCov, dropCov, 2) } };
  };

  Engine.prototype.band = function (p) { return bandOf(this.bands, p); };
  root.PwrPlanEngine = Engine;
  if (typeof module !== 'undefined' && module.exports) module.exports = Engine;
})(typeof window !== 'undefined' ? window : globalThis);
