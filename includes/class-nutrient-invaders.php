<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * [yourpwr_nutrient_invaders] — "Nutrient Invaders," the fifth arcade game,
 * Simon's own concept (1 Oct 2026): a Space-Invaders spin where the player
 * hides behind vitamin/mineral shields while rows of junk food march down,
 * across 5 levels each styled after a different bad-food venue (burger
 * joint, sweet shop, soda fountain, donut shop, pizza parlor). Same
 * self-hosted, Pro-gated philosophy as YourPWR_Wellness_Maze/YourPWR_Trivia_Ladder/
 * YourPWR_Word_Search/YourPWR_Food_Fling/YourPWR_Stomach_Run — no external service,
 * everything built and served from here.
 *
 * Nutrient content (name/plainEnglish/primaryAction/evidenceSource and the
 * three strongest real food sources per nutrient) is pulled live from
 * knowledgebase/taxonomy/{vitamins,minerals,foods,food-nutrients}.json via
 * buildLevels(), the same strength-4 "strongest evidence tier" lookup
 * YourPWR_Food_Fling::buildLevels() already uses — kept dynamic/consistent
 * across both games rather than hand-typing the same facts twice. What
 * ISN'T in the taxonomy (the level's theme name, its two junk-food sprite
 * keys, and its background palette) is fixed per-nutrient design data in
 * LEVEL_DESIGN below, merged in alongside the live nutrient content.
 *
 * No physics engine, same reasoning as YourPWR_Stomach_Run: plain 2D canvas
 * drawing and arithmetic throughout (marching-formation offsets,
 * destructible-cell shields, bullet distance checks) — nothing here for a
 * WordPress "combine/optimize JS" filter to mangle the way it once did to
 * Food Fling's vendored Matter.js.
 *
 * Built and tuned as a standalone HTML prototype first (several rounds
 * with Simon: get the core shoot/dodge/shield-erosion feel right on one
 * level, then all 5 themed levels with real fact cards, then three visual
 * passes — a calmer non-checkerboard floor, shields reshaped into an
 * actual heater-shield silhouette with the level's own nutrient badge
 * emblazoned on each one's core, and the ship reskinned from a plain
 * triangle into a crossed knife & fork) before being ported into the
 * plugin's usual shortcode/instance-id/container-scoped-query structure
 * here, unchanged in substance from the prototype Simon approved.
 *
 * PRO GATING — identical reasoning and mechanism to YourPWR_Wellness_Maze,
 * YourPWR_Trivia_Ladder, YourPWR_Word_Search, YourPWR_Food_Fling and YourPWR_Stomach_Run
 * (see any of their docblocks).
 */
class YourPWR_Nutrient_Invaders
{

    /**
     * Same five nutrients, same order, as YourPWR_Food_Fling::LEVEL_NUTRIENT_IDS
     * — a deliberate reuse of an already-vetted set rather than inventing a
     * second list of "strong evidence" nutrients to maintain.
     */
    private const LEVEL_NUTRIENT_IDS = ['M005', 'M001', 'V010', 'V009', 'M006'];

    /** @see YourPWR_Food_Fling::LEVEL_BADGES — identical values, duplicated
     *  rather than shared since the two classes have no common base. */
    private const LEVEL_BADGES = [
        'M005' => 'Fe',
        'M001' => 'Ca',
        'V010' => 'Vit C',
        'V009' => 'B12',
        'M006' => 'Mg',
    ];

    private const FOODS_PER_LEVEL = 3;

    /**
     * The part of each level that has no home in the taxonomy: which venue
     * it's styled after, which two junk-food sprites (by key — see
     * DRAW_FNS in jsTemplate()) make up its invader rows, and its
     * background palette. Keyed by the same nutrient id as LEVEL_BADGES
     * above so buildLevels() can merge the two by a single foreach.
     */
    private const LEVEL_DESIGN = [
        'M005' => [
            'title' => 'Burger Joint',
            'drawTop' => 'fries',
            'drawBottom' => 'burger',
            'theme' => ['wallTop' => '#5A3A1E', 'wallBottom' => '#7A4E24', 'band' => '#C9402F', 'floorA' => '#EDE6DA', 'floorB' => '#B8341F'],
        ],
        'M001' => [
            'title' => 'Sweet Shop',
            'drawTop' => 'gumdrop',
            'drawBottom' => 'lollipop',
            'theme' => ['wallTop' => '#4A2A4E', 'wallBottom' => '#6B3D6F', 'band' => '#D15CA8', 'floorA' => '#F5E6F0', 'floorB' => '#B855A0'],
        ],
        'V010' => [
            'title' => 'Soda Fountain',
            'drawTop' => 'sodacup',
            'drawBottom' => 'icecream',
            'theme' => ['wallTop' => '#1E3A4E', 'wallBottom' => '#2C5270', 'band' => '#2F9C8F', 'floorA' => '#F2F2F2', 'floorB' => '#223A45'],
        ],
        'V009' => [
            'title' => 'Donut Shop',
            'drawTop' => 'donut',
            'drawBottom' => 'cupcake',
            'theme' => ['wallTop' => '#5E3340', 'wallBottom' => '#7E4A58', 'band' => '#F06FA0', 'floorA' => '#FBEAF0', 'floorB' => '#C9607F'],
        ],
        'M006' => [
            'title' => 'Pizza Parlor',
            'drawTop' => 'pizza',
            'drawBottom' => 'garlicbread',
            'theme' => ['wallTop' => '#3A2418', 'wallBottom' => '#5C3A24', 'band' => '#4F7A3D', 'floorA' => '#F2EDE3', 'floorB' => '#8F2A2A'],
        ],
    ];

    private static bool $assetsPrinted = false;
    private static int $instanceCount = 0;
    private static bool $playedLogged = false;
    private static ?array $levelsCache = null;

    public static function register(): void
    {
        add_shortcode('yourpwr_nutrient_invaders', [self::class, 'render']);
    }

    /**
     * @param array<string, mixed>|string $atts
     */
    public static function render($atts = []): string
    {
        if (!self::isProOrExempt()) {
            return '';
        }

        $levels = self::buildLevels();

        if (count($levels) < count(self::LEVEL_NUTRIENT_IDS)) {
            return '<p class="pwbni-empty">This game isn\'t available right now — please check back later.</p>';
        }

        if (!self::$playedLogged) {
            self::$playedLogged = true;
            YourPWR_Event_Repository::log('nutrient_invaders_played');
        }

        self::$instanceCount++;
        $instanceId = 'pwbni-' . self::$instanceCount;

        $html = self::assets();
        $html .= self::markup($instanceId);
        $html .= self::behaviourScript($instanceId, $levels);

        return $html;
    }

    /** @see YourPWR_Wellness_Maze::isProOrExempt() — identical mechanism. */
    public static function isProOrExempt(): bool
    {
        return YourPWR_Lite_Support::game_available('nutrient_invaders');
    }

    /**
     * Real nutrient content straight from minerals.json/vitamins.json, plus
     * each nutrient's three strongest (strength 4) real food sources from
     * food-nutrients.json — the exact same lookup YourPWR_Food_Fling::
     * buildLevels() runs, duplicated rather than shared (no common base
     * class in this codebase) but deliberately kept in lockstep with it:
     * same five nutrients, same order, same "strength 4" bar. The static
     * LEVEL_DESIGN half (theme/sprites) is merged in per nutrient id.
     * Cached per-request only, same tradeoff as the other games' datasets.
     *
     * @return list<array{id: string, title: string, badge: string, name: string, plainEnglish: string, primaryAction: string, evidenceSource: string, foods: list<string>, drawTop: string, drawBottom: string, theme: array<string, string>}>
     */
    private static function buildLevels(): array
    {
        if (self::$levelsCache !== null) {
            return self::$levelsCache;
        }

        $foodsFile = YOURPWR_PLUGIN_DIR . 'knowledgebase/taxonomy/foods.json';
        $vitaminsFile = YOURPWR_PLUGIN_DIR . 'knowledgebase/taxonomy/vitamins.json';
        $mineralsFile = YOURPWR_PLUGIN_DIR . 'knowledgebase/taxonomy/minerals.json';
        $relsFile = YOURPWR_PLUGIN_DIR . 'knowledgebase/taxonomy/food-nutrients.json';

        if (!file_exists($foodsFile) || !file_exists($vitaminsFile) || !file_exists($mineralsFile) || !file_exists($relsFile)) {
            self::$levelsCache = [];

            return [];
        }

        $foods = self::loadTaxonomy($foodsFile, 'foods');
        $vitamins = self::loadTaxonomy($vitaminsFile, 'vitamins');
        $minerals = self::loadTaxonomy($mineralsFile, 'minerals');
        $rels = self::loadTaxonomy($relsFile, 'relationships');

        $foodNames = array_column($foods, 'name', 'id');

        $nutrientsById = [];
        foreach (array_merge($vitamins, $minerals) as $nut) {
            if (!empty($nut['id'])) {
                $nutrientsById[$nut['id']] = $nut;
            }
        }

        $strongFoodsByNutrient = [];
        foreach ($rels as $rel) {
            $foodId = $rel['foodId'] ?? null;

            if (!$foodId || empty($rel['nutrients']) || !is_array($rel['nutrients'])) {
                continue;
            }

            foreach ($rel['nutrients'] as $n) {
                $nid = $n['id'] ?? null;

                if ($nid && (int) ($n['strength'] ?? 0) === 4) {
                    $strongFoodsByNutrient[$nid][] = $foodId;
                }
            }
        }

        $levels = [];

        foreach (self::LEVEL_NUTRIENT_IDS as $nid) {
            $nut = $nutrientsById[$nid] ?? null;
            $design = self::LEVEL_DESIGN[$nid] ?? null;

            if (!$nut || !$design || empty($nut['plainEnglish']) || empty($nut['primaryAction'])) {
                continue;
            }

            $foodIds = array_slice($strongFoodsByNutrient[$nid] ?? [], 0, self::FOODS_PER_LEVEL);
            $names = array_values(array_filter(array_map(
                static fn(string $fid) => $foodNames[$fid] ?? null,
                $foodIds
            )));

            if (count($names) < self::FOODS_PER_LEVEL) {
                continue;
            }

            $levels[] = [
                'id' => $nid,
                'title' => $design['title'],
                'badge' => self::LEVEL_BADGES[$nid] ?? substr((string) $nut['name'], 0, 2),
                'name' => $nut['name'],
                'plainEnglish' => $nut['plainEnglish'],
                'primaryAction' => $nut['primaryAction'],
                'evidenceSource' => $nut['evidenceSource'] ?? 'EFSA',
                'foods' => $names,
                'drawTop' => $design['drawTop'],
                'drawBottom' => $design['drawBottom'],
                'theme' => $design['theme'],
            ];
        }

        self::$levelsCache = $levels;

        return $levels;
    }

    private static function loadTaxonomy(string $file, string $key): array
    {
        $data = json_decode((string) file_get_contents($file), true);

        return is_array($data[$key] ?? null) ? $data[$key] : [];
    }

    private static function assets(): string
    {
        if (self::$assetsPrinted) {
            return '';
        }

        self::$assetsPrinted = true;

        $fonts = YourPWR_Fonts::stylesheet_tag();

        return $fonts . YourPWR_Assets::css_file('nutrient-invaders');
    }

        private static function markup(string $instanceId): string
    {
        $quizUrl = esc_url(home_url('/yourpwr/quiz/'));

        return '
<div class="pwbni-root pwbni-app" id="' . esc_attr($instanceId) . '">
  <header class="pwbni-topbar">
    <div class="pwbni-brand">
      <span class="pwbni-brand-mark" aria-hidden="true">PWR</span>
      <span class="pwbni-brand-name">Nutrient Invaders</span>
    </div>
  </header>

  <main>
    <div class="pwbni-stage-wrap" data-el="stage-wrap">
      <canvas class="pwbni-canvas" data-el="canvas" width="720" height="520"></canvas>

      <div class="pwbni-hud">
        <div class="pwbni-hud-hearts" data-el="hearts"></div>
        <div class="pwbni-hud-level" data-el="level-label">Level 1 of 5</div>
        <div class="pwbni-hud-count" data-el="count">0 left</div>
      </div>

      <div class="pwbni-overlay" data-el="start-overlay">
        <div class="pwbni-card">
          <h2>Nutrient Invaders</h2>
          <p>Drag to move your shield generator, tap/click to fire. Each level&rsquo;s shields are built from a different vitamin or mineral &mdash; keep them standing, or at least keep yourself standing, until every invader is cleared. If the invaders reach your line, it&rsquo;s over.</p>
          <button class="pwbni-btn-primary" data-action="start" type="button">Start</button>
        </div>
      </div>

      <div class="pwbni-overlay" data-el="over-overlay" hidden>
        <div class="pwbni-card">
          <h2>Overrun!</h2>
          <p data-el="over-stats"></p>
          <button class="pwbni-btn-primary" data-action="retry-level" type="button">Try again</button>
        </div>
      </div>

      <div class="pwbni-overlay" data-el="win-overlay" hidden>
        <div class="pwbni-card">
          <span class="pwbni-badge-lg" data-el="win-badge"></span>
          <h2 data-el="win-title"></h2>
          <p data-el="win-plain"></p>
          <p data-el="win-action"></p>
          <p class="pwbni-evidence" data-el="win-evidence"></p>
          <button class="pwbni-btn-primary" data-action="next-level" type="button">Next level</button>
        </div>
      </div>

      <div class="pwbni-overlay" data-el="complete-overlay" hidden>
        <div class="pwbni-card">
          <h2>All 5 levels cleared!</h2>
          <p>You fought off burgers, sweets, fizzy drinks, donuts and pizza &mdash; and the vitamins and minerals you hid behind the whole way through are the real foundation of a decent diet.</p>
          <button class="pwbni-btn-primary" data-action="play-again" type="button">Play again</button>
        </div>
      </div>
    </div>
    <p class="pwbni-help">Drag or tap over the stage to steer your shield generator and fire &mdash; clear every invader before they reach your line.</p>
  </main>

  <footer class="pwbni-footer">
    <p class="pwbni-cta">Curious what this looks like for you personally? <a href="' . $quizUrl . '">Take the free wellness quiz</a>.</p>
    <p class="pwbni-disclaimer">For general interest only &mdash; not medical advice.</p>
  </footer>
</div>';
    }

    private static function behaviourScript(string $instanceId, array $levels): string
    {
        $js = self::jsTemplate();

        $levelsJson = YourPWR_Assets::js_json($levels, '[]');

        $js = str_replace('__LEVELS_JSON__', $levelsJson, $js);

        return "\n" . YourPWR_Assets::script(
            "(function(){\n" . str_replace('__INSTANCE_ID__', esc_js($instanceId), $js) . "\n})();",
            ['id' => $instanceId . '-behaviour']
        ) . "\n";
    }

    private static function jsTemplate(): string
    {
        return '"use strict";

var container = document.getElementById(\'__INSTANCE_ID__\');
if (!container) { return; }

function $(sel, root) { return (root || container).querySelector(sel); }

var canvas = $(\'[data-el="canvas"]\');
var ctx = canvas.getContext(\'2d\');
var W = canvas.width, H = canvas.height;

var MAX_LIVES = 3;
var PLAYER_Y = H - 36;
var PLAYER_HALF_W = 18;
var INVADER_LOSE_Y = H - 130;

// ---- junk-food invader sprites (one pair per level) ---------------------
function drawBurger(ctx, r){
  var hw = r, hh = r*0.78;
  ctx.fillStyle = \'#E8BE7E\'; ctx.strokeStyle = \'#9C6F33\'; ctx.lineWidth = 1.5;
  ctx.beginPath(); ctx.moveTo(-hw*0.82,-hh*0.1); ctx.quadraticCurveTo(-hw*0.82,-hh,0,-hh); ctx.quadraticCurveTo(hw*0.82,-hh,hw*0.82,-hh*0.1); ctx.closePath(); ctx.fill(); ctx.stroke();
  ctx.fillStyle = \'#7A4A30\'; ctx.fillRect(-hw*0.85, -hh*0.1, hw*1.7, hh*0.28);
  ctx.fillStyle = \'#F2C94C\'; ctx.beginPath(); ctx.moveTo(-hw*0.8,0.18*hh); ctx.lineTo(hw*0.8,0.18*hh); ctx.lineTo(hw*0.55,0.4*hh); ctx.lineTo(-hw*0.55,0.4*hh); ctx.closePath(); ctx.fill();
  ctx.fillStyle = \'#D9A563\'; ctx.strokeStyle = \'#9C6F33\';
  ctx.beginPath(); ctx.moveTo(-hw*0.85,0.42*hh); ctx.quadraticCurveTo(-hw*0.85,hh,0,hh); ctx.quadraticCurveTo(hw*0.85,hh,hw*0.85,0.42*hh); ctx.closePath(); ctx.fill(); ctx.stroke();
}
function drawFries(ctx, r){
  var hw = r*0.8, hh = r;
  ctx.fillStyle = \'#D64545\'; ctx.strokeStyle = \'#8F2A2A\'; ctx.lineWidth = 1.5;
  ctx.beginPath(); ctx.moveTo(-hw,-hh*0.3); ctx.lineTo(hw,-hh*0.3); ctx.lineTo(hw*0.75,hh); ctx.lineTo(-hw*0.75,hh); ctx.closePath(); ctx.fill(); ctx.stroke();
  ctx.fillStyle = \'#F2C45C\';
  for (var i=-2;i<=2;i++){ ctx.fillRect(i*hw*0.28 - hw*0.05, -hh*1.15, hw*0.16, hh*0.9); }
}
function drawLollipop(ctx, r){
  ctx.strokeStyle = \'#E8D8CC\'; ctx.lineWidth = 3;
  ctx.beginPath(); ctx.moveTo(0, r*0.3); ctx.lineTo(0, r*1.3); ctx.stroke();
  var g = ctx.createRadialGradient(-r*0.2,-r*0.2,2,0,0,r);
  g.addColorStop(0, \'#FF8FB3\'); g.addColorStop(0.5, \'#FF5C8A\'); g.addColorStop(1, \'#C2316A\');
  ctx.fillStyle = g; ctx.strokeStyle = \'#8F1D4C\'; ctx.lineWidth = 1.5;
  ctx.beginPath(); ctx.arc(0,0,r*0.72,0,Math.PI*2); ctx.fill(); ctx.stroke();
  ctx.strokeStyle = \'rgba(255,255,255,0.55)\'; ctx.lineWidth = 2;
  ctx.beginPath(); ctx.arc(0,0,r*0.5,0.3,2.6); ctx.stroke();
  ctx.beginPath(); ctx.arc(0,0,r*0.28,0.3,2.6); ctx.stroke();
}
function drawGumdrop(ctx, r){
  var hw = r*0.78, hh = r;
  var g = ctx.createLinearGradient(0,-hh,0,hh*0.6);
  g.addColorStop(0, \'#9BE89B\'); g.addColorStop(1, \'#3FAE5C\');
  ctx.fillStyle = g; ctx.strokeStyle = \'#2A7A3E\'; ctx.lineWidth = 1.5;
  ctx.beginPath();
  ctx.moveTo(-hw, hh*0.6);
  ctx.quadraticCurveTo(-hw, -hh, 0, -hh);
  ctx.quadraticCurveTo(hw, -hh, hw, hh*0.6);
  ctx.quadraticCurveTo(hw, hh, 0, hh);
  ctx.quadraticCurveTo(-hw, hh, -hw, hh*0.6);
  ctx.closePath(); ctx.fill(); ctx.stroke();
  ctx.fillStyle = \'rgba(255,255,255,0.65)\';
  ctx.beginPath(); ctx.ellipse(-hw*0.3, -hh*0.3, hw*0.22, hh*0.16, -0.4, 0, Math.PI*2); ctx.fill();
  ctx.fillStyle = \'#2A7A3E\';
  for (var i=0;i<3;i++){ ctx.beginPath(); ctx.arc(-hw*0.4 + i*hw*0.4, hh*0.05, 1.6, 0, Math.PI*2); ctx.fill(); }
}
function drawSodaCup(ctx, r){
  var hw = r*0.62, hh = r;
  ctx.fillStyle = \'#F2EFE9\'; ctx.strokeStyle = \'#B8B2A6\'; ctx.lineWidth = 1.5;
  ctx.beginPath(); ctx.moveTo(-hw,-hh*0.7); ctx.lineTo(hw,-hh*0.7); ctx.lineTo(hw*0.78,hh); ctx.lineTo(-hw*0.78,hh); ctx.closePath(); ctx.fill(); ctx.stroke();
  ctx.fillStyle = \'#E0473B\';
  ctx.beginPath(); ctx.moveTo(-hw,-hh*0.7); ctx.lineTo(hw,-hh*0.7); ctx.lineTo(hw*0.9,-hh*0.25); ctx.lineTo(-hw*0.9,-hh*0.25); ctx.closePath(); ctx.fill();
  ctx.strokeStyle = \'#D6433F\'; ctx.lineWidth = 2;
  ctx.beginPath(); ctx.moveTo(hw*0.35,-hh*0.9); ctx.lineTo(hw*0.1,-hh*1.5); ctx.stroke();
  ctx.fillStyle = \'#B8341F\';
  ctx.font = \'bold \' + Math.round(r*0.5) + \'px sans-serif\'; ctx.textAlign=\'center\';
  ctx.fillText(\'V\', 0, hh*0.25);
}
function drawIceCream(ctx, r){
  var hw = r*0.55;
  ctx.fillStyle = \'#E8BE7E\'; ctx.strokeStyle = \'#9C6F33\'; ctx.lineWidth = 1.5;
  ctx.beginPath(); ctx.moveTo(-hw*0.7, 0); ctx.lineTo(hw*0.7, 0); ctx.lineTo(0, r*1.3); ctx.closePath(); ctx.fill(); ctx.stroke();
  var scoops = [{dx:-hw*0.45, dy:-hw*0.3, c:\'#FFD9E8\'}, {dx:hw*0.45, dy:-hw*0.3, c:\'#FFF2C2\'}, {dx:0, dy:-hw*0.95, c:\'#F7B6C2\'}];
  scoops.forEach(function(s){
    ctx.fillStyle = s.c; ctx.strokeStyle = \'rgba(0,0,0,0.15)\'; ctx.lineWidth = 1;
    ctx.beginPath(); ctx.arc(s.dx, s.dy, hw*0.6, 0, Math.PI*2); ctx.fill(); ctx.stroke();
  });
}
function drawDonut(ctx, r){
  var g = ctx.createRadialGradient(0,0,r*0.2,0,0,r);
  g.addColorStop(0, \'#E8BE7E\'); g.addColorStop(1, \'#C9924B\');
  ctx.fillStyle = g; ctx.strokeStyle = \'#9C6F33\'; ctx.lineWidth = 1.5;
  ctx.beginPath(); ctx.arc(0,0,r*0.95,0,Math.PI*2); ctx.fill(); ctx.stroke();
  ctx.fillStyle = \'#F06FA0\'; ctx.beginPath(); ctx.arc(0,-r*0.08,r*0.78,0,Math.PI*2); ctx.fill();
  // Donut hole: punch through to the current theme\'s wall colour rather
  // than a hardcoded background, so it reads correctly on every level\'s
  // palette (this sprite is reused across all 5 themes, not just Donut Shop).
  ctx.fillStyle = LEVELS[levelIndex].theme.wallTop;
  ctx.beginPath(); ctx.arc(0,0,r*0.32,0,Math.PI*2); ctx.fill();
  ctx.fillStyle = \'#fff\';
  var sprinkleColors = [\'#5CC9E8\',\'#FFE35C\',\'#7CE88A\',\'#fff\'];
  for (var i=0;i<7;i++){
    var ang = (i/7)*Math.PI*2 + 0.3;
    var sx = Math.cos(ang)*r*0.58, sy = Math.sin(ang)*r*0.58 - r*0.08;
    ctx.fillStyle = sprinkleColors[i % sprinkleColors.length];
    ctx.save(); ctx.translate(sx,sy); ctx.rotate(ang); ctx.fillRect(-1.5,-3,3,6); ctx.restore();
  }
}
function drawCupcake(ctx, r){
  var hw = r*0.62, hh = r*0.55;
  ctx.fillStyle = \'#E0473B\'; ctx.strokeStyle = \'#A32A22\'; ctx.lineWidth = 1.5;
  ctx.beginPath(); ctx.moveTo(-hw*0.85, hh); ctx.lineTo(hw*0.85, hh); ctx.lineTo(hw*0.6, -hh*0.05); ctx.lineTo(-hw*0.6,-hh*0.05); ctx.closePath(); ctx.fill(); ctx.stroke();
  for (var i=-2;i<=2;i++){ ctx.beginPath(); ctx.moveTo(i*hw*0.3, hh); ctx.lineTo(i*hw*0.22, -hh*0.05); ctx.strokeStyle=\'rgba(0,0,0,0.12)\'; ctx.stroke(); }
  var g = ctx.createLinearGradient(0,-r*1.2,0,-hh*0.05);
  g.addColorStop(0, \'#FFE3F0\'); g.addColorStop(1, \'#FFADD1\');
  ctx.fillStyle = g; ctx.strokeStyle = \'#E88CB0\';
  ctx.beginPath();
  ctx.moveTo(-hw*0.6,-hh*0.05);
  ctx.quadraticCurveTo(-hw*0.5,-r*0.6,-hw*0.1,-r*0.55);
  ctx.quadraticCurveTo(0,-r*1.2,hw*0.15,-r*0.6);
  ctx.quadraticCurveTo(hw*0.55,-r*0.65,hw*0.6,-hh*0.05);
  ctx.closePath(); ctx.fill(); ctx.stroke();
  ctx.fillStyle = \'#D6433F\'; ctx.beginPath(); ctx.arc(0,-r*1.15,r*0.14,0,Math.PI*2); ctx.fill();
}
function drawPizza(ctx, r){
  ctx.fillStyle = \'#F2C45C\'; ctx.strokeStyle = \'#C9924B\'; ctx.lineWidth = 1.5;
  ctx.beginPath(); ctx.moveTo(0,-r); ctx.lineTo(-r*0.85, r*0.7); ctx.lineTo(r*0.85, r*0.7); ctx.closePath(); ctx.fill(); ctx.stroke();
  ctx.fillStyle = \'#D6433F\';
  ctx.beginPath(); ctx.moveTo(0,-r*0.82); ctx.lineTo(-r*0.68, r*0.56); ctx.lineTo(r*0.68, r*0.56); ctx.closePath(); ctx.fill();
  ctx.fillStyle = \'#8F2A2A\';
  [[0,-r*0.35],[-r*0.22,r*0.05],[r*0.22,r*0.05],[0,r*0.35]].forEach(function(p){
    ctx.beginPath(); ctx.arc(p[0],p[1],r*0.14,0,Math.PI*2); ctx.fill();
  });
}
function drawGarlicBread(ctx, r){
  var hw = r, hh = r*0.5;
  var g = ctx.createLinearGradient(0,-hh,0,hh);
  g.addColorStop(0, \'#F2C45C\'); g.addColorStop(1, \'#C9924B\');
  ctx.fillStyle = g; ctx.strokeStyle = \'#9C6F33\'; ctx.lineWidth = 1.5;
  ctx.beginPath();
  ctx.moveTo(-hw, 0);
  ctx.quadraticCurveTo(-hw, -hh, -hw*0.4, -hh);
  ctx.lineTo(hw*0.4, -hh);
  ctx.quadraticCurveTo(hw, -hh, hw, 0);
  ctx.quadraticCurveTo(hw, hh, hw*0.4, hh);
  ctx.lineTo(-hw*0.4, hh);
  ctx.quadraticCurveTo(-hw, hh, -hw, 0);
  ctx.closePath(); ctx.fill(); ctx.stroke();
  ctx.strokeStyle = \'rgba(159,99,24,0.6)\'; ctx.lineWidth = 1.5;
  for (var i=-1;i<=1;i++){ ctx.beginPath(); ctx.moveTo(i*hw*0.5, -hh*0.7); ctx.lineTo(i*hw*0.5, hh*0.7); ctx.stroke(); }
  ctx.fillStyle = \'#7FAE5C\';
  [[-hw*0.25,0],[hw*0.25,-hh*0.3]].forEach(function(p){ ctx.beginPath(); ctx.ellipse(p[0],p[1],2.4,1.2,0.4,0,Math.PI*2); ctx.fill(); });
}

// Maps the string keys PHP\'s buildLevels() sends (drawTop/drawBottom)
// to the actual sprite-drawing functions above — functions can\'t survive
// json_encode(), so the server sends names and the client resolves them.
var DRAW_FNS = {
  fries: drawFries, burger: drawBurger,
  gumdrop: drawGumdrop, lollipop: drawLollipop,
  sodacup: drawSodaCup, icecream: drawIceCream,
  donut: drawDonut, cupcake: drawCupcake,
  pizza: drawPizza, garlicbread: drawGarlicBread
};

// ---- 5-level data ---------------------------------------------------------
// Real nutrient copy + real food sources come from the server (PHP\'s
// buildLevels(), pulled from knowledgebase/taxonomy/{vitamins,minerals,
// food-nutrients}.json — the same lookup YourPWR_Food_Fling::buildLevels()
// uses for Nutrient Knockdown, kept consistent rather than inventing a
// second copy of the same facts). Only the sprite function references are
// resolved here client-side, since JSON can\'t carry functions.
var LEVELS = (__LEVELS_JSON__).map(function(lvl){
  lvl.drawTop = DRAW_FNS[lvl.drawTop];
  lvl.drawBottom = DRAW_FNS[lvl.drawBottom];
  return lvl;
});
var levelIndex = 0;

// ---- player -----------------------------------------------------------
var player = { x: W/2, targetX: W/2, fireCooldown: 0, invuln: 0 };

function setXFromPoint(clientX){
  var rect = canvas.getBoundingClientRect();
  var scaleX = W / rect.width;
  var x = (clientX - rect.left) * scaleX;
  player.targetX = Math.max(PLAYER_HALF_W + 4, Math.min(W - PLAYER_HALF_W - 4, x));
}

var FIRE_COOLDOWN = 360;
canvas.addEventListener(\'pointerdown\', function(e){
  setXFromPoint(e.clientX);
  tryFire();
  try{canvas.setPointerCapture(e.pointerId);}catch(err){}
});
canvas.addEventListener(\'pointermove\', function(e){
  if (e.pressure > 0 || e.buttons > 0) setXFromPoint(e.clientX);
});
canvas.addEventListener(\'mousemove\', function(e){ setXFromPoint(e.clientX); });

function tryFire(){
  if (gameOver) return;
  if (player.fireCooldown > 0) return;
  player.fireCooldown = FIRE_COOLDOWN;
  playerBullets.push({ x: player.x, y: PLAYER_Y - 18 });
}

// ---- invaders -----------------------------------------------------------
var INVADER_R = 20;
var COLS = 6, ROWS = 2;
var COL_SPACING = 86, ROW_SPACING = 56;
var GRID_LEFT = (W - (COLS-1)*COL_SPACING) / 2;
var GRID_TOP = 56;

var invaders = [];
var formation = { offsetX: 0, offsetY: 0, dir: 1, speed: 36 };
var invaderBullets = [];
var playerBullets = [];
var fireTimer = 0;

function buildInvaders(){
  var lvl = LEVELS[levelIndex];
  invaders = [];
  for (var r = 0; r < ROWS; r++){
    for (var c = 0; c < COLS; c++){
      invaders.push({
        col: c, row: r,
        baseX: GRID_LEFT + c*COL_SPACING,
        baseY: GRID_TOP + r*ROW_SPACING,
        alive: true,
        draw: r === 0 ? lvl.drawTop : lvl.drawBottom
      });
    }
  }
}

function aliveCount(){ return invaders.reduce(function(n,i){return n+(i.alive?1:0);},0); }

function invaderScreenX(inv){ return inv.baseX + formation.offsetX; }
function invaderScreenY(inv){ return inv.baseY + formation.offsetY; }

// ---- shields --------------------------------------------------------------
// A heater-shield silhouette (flat rounded top, tapering to a point at the
// bottom) traced out of a destructible-cell grid, so damage still erodes
// cell-by-cell but the object reads as armour, not a brick wall.
var SHIELD_CELL = 11;
var SHIELD_COLS = 7, SHIELD_ROWS = 7;

var shields = [];

function shieldFootprint(col, row){
  var center = (SHIELD_COLS - 1) / 2;
  var rowFrac = row / (SHIELD_ROWS - 1);
  var widthFrac;
  if (rowFrac < 0.5) {
    widthFrac = 1;
    // nick off the very top corners so the top edge reads as rounded,
    // not a hard rectangle
    if (row === 0 && Math.abs(col - center) > center - 1) return false;
  } else {
    var taper = (rowFrac - 0.5) / 0.5; // 0 at the waist, 1 at the bottom point
    widthFrac = 1 - taper;
  }
  return Math.abs(col - center) <= (center * widthFrac) + 0.001;
}

function buildShields(){
  shields = [];
  var centers = [W*0.22, W*0.5, W*0.78];
  var badge = LEVELS[levelIndex].badge;
  var coreRow = 2; // just below the "waist" — stays inside the shield body for every row\'s width
  var coreCol = (SHIELD_COLS - 1) / 2;
  centers.forEach(function(cx){
    var cells = [];
    var left = cx - (SHIELD_COLS*SHIELD_CELL)/2;
    var top = H - 150;
    var core = null;
    for (var r = 0; r < SHIELD_ROWS; r++){
      for (var c = 0; c < SHIELD_COLS; c++){
        if (!shieldFootprint(c, r)) continue;
        var cell = { x: left + c*SHIELD_CELL, y: top + r*SHIELD_CELL, alive: true };
        cells.push(cell);
        if (r === coreRow && c === Math.round(coreCol)) core = cell;
      }
    }
    // Fixed footprint for the backing plate below, computed once from the
    // full (undamaged) layout rather than from currently-alive cells, so
    // the plate doesn\'t shrink as the shield takes damage.
    shields.push({
      cells: cells,
      core: core,
      badge: badge,
      plate: { x: left - 4, y: top - 4, w: SHIELD_COLS*SHIELD_CELL + 8, h: SHIELD_ROWS*SHIELD_CELL + 8 },
      badgeX: cx,
      badgeY: top + coreRow*SHIELD_CELL + SHIELD_CELL/2
    });
  });
}

function drawShields(){
  // A dark contact-shadow "plate" behind each shield (from its fixed
  // original footprint, so it doesn\'t shrink as cells are destroyed) for a
  // solid silhouette against any floor; cells render in the game\'s own
  // nutrient-teal like metal shield plating; the level\'s own nutrient
  // badge (Fe/Ca/Vit C/B12/Mg) is emblazoned on each shield\'s core while
  // that core cell survives, so it visibly reads as "this vitamin/mineral
  // is what\'s defending you" — and disappears once the core is breached,
  // same logic as a cracked shield losing its crest.
  shields.forEach(function(shield){
    var p = shield.plate;
    ctx.fillStyle = \'rgba(0,0,0,0.38)\';
    ctx.beginPath();
    if (ctx.roundRect) { ctx.roundRect(p.x, p.y, p.w, p.h, 6); } else { ctx.rect(p.x, p.y, p.w, p.h); }
    ctx.fill();
  });
  shields.forEach(function(shield){
    shield.cells.forEach(function(cell){
      if (!cell.alive) return;
      var g = ctx.createLinearGradient(cell.x, cell.y, cell.x, cell.y + SHIELD_CELL);
      g.addColorStop(0, \'#8FE8DC\');
      g.addColorStop(0.55, \'#2F9C8F\');
      g.addColorStop(1, \'#1D6358\');
      ctx.fillStyle = g;
      ctx.strokeStyle = \'rgba(10,30,28,0.6)\';
      ctx.lineWidth = 1;
      ctx.fillRect(cell.x, cell.y, SHIELD_CELL - 1.5, SHIELD_CELL - 1.5);
      ctx.strokeRect(cell.x + 0.5, cell.y + 0.5, SHIELD_CELL - 2.5, SHIELD_CELL - 2.5);
    });
    if (shield.core && shield.core.alive){
      ctx.save();
      ctx.font = \'bold 11px -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif\';
      ctx.textAlign = \'center\';
      ctx.textBaseline = \'middle\';
      ctx.fillStyle = \'rgba(0,0,0,0.45)\';
      ctx.fillText(shield.badge, shield.badgeX + 0.6, shield.badgeY + 0.6);
      ctx.fillStyle = \'#EAFBF8\';
      ctx.fillText(shield.badge, shield.badgeX, shield.badgeY);
      ctx.restore();
    }
  });
}

function hitShieldAt(x, y){
  for (var s = 0; s < shields.length; s++){
    var cells = shields[s].cells;
    for (var i = 0; i < cells.length; i++){
      var c = cells[i];
      if (!c.alive) continue;
      if (x >= c.x && x <= c.x + SHIELD_CELL && y >= c.y && y <= c.y + SHIELD_CELL){
        c.alive = false;
        return true;
      }
    }
  }
  return false;
}

// ---- state --------------------------------------------------------------
var lives = MAX_LIVES;
var gameOver = true;
var won = false;
var elapsed = 0;

function renderHearts(){
  var el = $(\'[data-el="hearts"]\');
  el.innerHTML = \'\';
  for (var j = 0; j < MAX_LIVES; j++){
    var span = document.createElement(\'span\');
    span.textContent = j < lives ? \'❤️\' : \'🖤\';
    el.appendChild(span);
  }
}
function updateCount(){
  $(\'[data-el="count"]\').textContent = aliveCount() + \' left\';
}
function updateLevelLabel(){
  $(\'[data-el="level-label"]\').textContent = \'Level \' + (levelIndex+1) + \' of \' + LEVELS.length + \' — \' + LEVELS[levelIndex].title;
}

function startLevel(){
  buildInvaders();
  buildShields();
  formation = { offsetX: 0, offsetY: 0, dir: 1, speed: 36 };
  invaderBullets = [];
  playerBullets = [];
  fireTimer = 0;
  player.x = player.targetX = W/2;
  player.invuln = 0;
  lives = MAX_LIVES;
  elapsed = 0;
  gameOver = false;
  won = false;
  renderHearts();
  updateCount();
  updateLevelLabel();
}

function loseLife(){
  lives -= 1;
  player.invuln = 1200;
  renderHearts();
  if (lives <= 0) endGame(false, \'Your shield generator took one hit too many.\');
}

function endGame(didWin, reason){
  gameOver = true;
  won = didWin;
  if (didWin){
    var lvl = LEVELS[levelIndex];
    $(\'[data-el="win-badge"]\').textContent = lvl.badge;
    $(\'[data-el="win-title"]\').textContent = \'Shields held — level clear!\';
    $(\'[data-el="win-plain"]\').textContent = \'Your shields were built from \' + lvl.name + \'. \' + lvl.plainEnglish;
    $(\'[data-el="win-action"]\').textContent = lvl.primaryAction;
    $(\'[data-el="win-evidence"]\').textContent = \'Strong real sources: \' + lvl.foods.join(\', \') + \'. Evidence: \' + lvl.evidenceSource + \'.\';
    $(\'[data-action="next-level"]\').textContent = (levelIndex === LEVELS.length - 1) ? \'See results\' : \'Next level\';
    $(\'[data-el="win-overlay"]\').hidden = false;
  } else {
    $(\'[data-el="over-stats"]\').textContent = reason;
    $(\'[data-el="over-overlay"]\').hidden = false;
  }
}

// ---- update ---------------------------------------------------------------
function update(dt){
  elapsed += dt;
  player.x += (player.targetX - player.x) * Math.min(1, dt/60);
  if (player.fireCooldown > 0) player.fireCooldown -= dt;
  if (player.invuln > 0) player.invuln -= dt;

  var alive = aliveCount();
  if (alive === 0){ endGame(true); return; }
  var total = COLS*ROWS;
  var speed = formation.speed * (1 + (total - alive) / total * 1.8);
  formation.offsetX += formation.dir * speed * (dt/1000);

  var minX = Infinity, maxX = -Infinity, maxY = -Infinity;
  invaders.forEach(function(inv){
    if (!inv.alive) return;
    var x = invaderScreenX(inv);
    if (x < minX) minX = x;
    if (x > maxX) maxX = x;
    var y = invaderScreenY(inv);
    if (y > maxY) maxY = y;
  });
  if (minX <= INVADER_R + 8 || maxX >= W - INVADER_R - 8){
    formation.dir *= -1;
    formation.offsetX += formation.dir * speed * (dt/1000) * 2;
    formation.offsetY += 16;
  }
  if (maxY >= INVADER_LOSE_Y){ endGame(false, \'The invaders reached your line.\'); return; }

  fireTimer += dt;
  var fireInterval = Math.max(260, 900 - (total - alive) * 30);
  if (fireTimer > fireInterval){
    fireTimer = 0;
    var cols = {};
    invaders.forEach(function(inv){ if (inv.alive) cols[inv.col] = inv; });
    var keys = Object.keys(cols);
    if (keys.length){
      var pick = cols[keys[(Math.random()*keys.length)|0]];
      invaderBullets.push({ x: invaderScreenX(pick), y: invaderScreenY(pick) + INVADER_R });
    }
  }

  for (var i = playerBullets.length - 1; i >= 0; i--){
    var pb = playerBullets[i];
    pb.y -= 420 * (dt/1000);
    var removed = false;
    if (hitShieldAt(pb.x, pb.y)){ playerBullets.splice(i,1); removed = true; }
    if (!removed){
      for (var j = 0; j < invaders.length; j++){
        var inv = invaders[j];
        if (!inv.alive) continue;
        var ix = invaderScreenX(inv), iy = invaderScreenY(inv);
        if (Math.hypot(pb.x-ix, pb.y-iy) < INVADER_R*0.8){
          inv.alive = false;
          playerBullets.splice(i,1);
          removed = true;
          updateCount();
          break;
        }
      }
    }
    if (!removed && pb.y < -10) playerBullets.splice(i,1);
  }

  for (var k = invaderBullets.length - 1; k >= 0; k--){
    var ib = invaderBullets[k];
    ib.y += 260 * (dt/1000);
    if (hitShieldAt(ib.x, ib.y)){ invaderBullets.splice(k,1); continue; }
    if (player.invuln <= 0 && Math.abs(ib.x-player.x) < PLAYER_HALF_W && Math.abs(ib.y-PLAYER_Y) < 14){
      invaderBullets.splice(k,1);
      loseLife();
      continue;
    }
    if (ib.y > H + 10) invaderBullets.splice(k,1);
  }
}

// ---- drawing ---------------------------------------------------------------
function drawBackground(){
  var theme = LEVELS[levelIndex].theme;
  var wall = ctx.createLinearGradient(0,0,0,H);
  wall.addColorStop(0, theme.wallTop);
  wall.addColorStop(0.62, theme.wallBottom);
  ctx.fillStyle = wall;
  ctx.fillRect(0,0,W,H);

  [0.2,0.5,0.8].forEach(function(f){
    var x = W*f, topY = 0;
    ctx.strokeStyle = \'rgba(0,0,0,0.35)\'; ctx.lineWidth = 2;
    ctx.beginPath(); ctx.moveTo(x, topY); ctx.lineTo(x, 26); ctx.stroke();
    var g = ctx.createRadialGradient(x,34,2,x,34,26);
    g.addColorStop(0,\'rgba(255,224,150,0.9)\'); g.addColorStop(1,\'rgba(255,224,150,0)\');
    ctx.fillStyle = g; ctx.beginPath(); ctx.arc(x,34,26,0,Math.PI*2); ctx.fill();
    ctx.fillStyle = \'#2B1C10\'; ctx.beginPath(); ctx.moveTo(x-10,26); ctx.lineTo(x+10,26); ctx.lineTo(x+14,34); ctx.lineTo(x-14,34); ctx.closePath(); ctx.fill();
  });

  ctx.fillStyle = theme.band;
  ctx.fillRect(0, H*0.6, W, 10);

  var floorTop = H*0.62;
  var sq = 30;
  ctx.save();
  ctx.beginPath(); ctx.rect(0, floorTop, W, H-floorTop); ctx.clip();
  // A calm solid floor with faint tile-grout lines, not a high-contrast
  // alternating checkerboard — the shields (which get their own contact
  // shadow in drawShields()) need to read clearly against it.
  var floorGrad = ctx.createLinearGradient(0, floorTop, 0, H);
  floorGrad.addColorStop(0, theme.floorA);
  floorGrad.addColorStop(1, theme.floorB);
  ctx.fillStyle = floorGrad;
  ctx.fillRect(0, floorTop, W, H-floorTop);
  ctx.strokeStyle = \'rgba(0,0,0,0.12)\';
  ctx.lineWidth = 1;
  for (var gx = 0; gx <= W; gx += sq){
    ctx.beginPath(); ctx.moveTo(gx, floorTop); ctx.lineTo(gx, H); ctx.stroke();
  }
  for (var gy = floorTop - (floorTop % sq); gy <= H; gy += sq){
    ctx.beginPath(); ctx.moveTo(0, gy); ctx.lineTo(W, gy); ctx.stroke();
  }
  ctx.restore();

  var vg = ctx.createRadialGradient(W/2,H*0.4,40,W/2,H*0.4,W*0.75);
  vg.addColorStop(0,\'rgba(0,0,0,0)\');
  vg.addColorStop(1,\'rgba(0,0,0,0.45)\');
  ctx.fillStyle = vg;
  ctx.fillRect(0,0,W,H);
}

function drawInvaders(){
  invaders.forEach(function(inv){
    if (!inv.alive) return;
    ctx.save();
    ctx.translate(invaderScreenX(inv), invaderScreenY(inv));
    inv.draw(ctx, INVADER_R);
    ctx.restore();
  });
}

function drawBullets(){
  playerBullets.forEach(function(b){
    var g = ctx.createRadialGradient(b.x,b.y,0,b.x,b.y,8);
    g.addColorStop(0,\'#EAFBF8\'); g.addColorStop(1,\'#2F9C8F\');
    ctx.fillStyle = g;
    ctx.beginPath(); ctx.ellipse(b.x,b.y,3.5,9,0,0,Math.PI*2); ctx.fill();
  });
  invaderBullets.forEach(function(b){
    var g = ctx.createRadialGradient(b.x,b.y,0,b.x,b.y,8);
    g.addColorStop(0,\'#FFE3B0\'); g.addColorStop(1,\'#D6433F\');
    ctx.fillStyle = g;
    ctx.beginPath(); ctx.ellipse(b.x,b.y,3.5,9,0,0,Math.PI*2); ctx.fill();
  });
}

// Drawn pointing straight up, handle at the bottom (local y=0) tapering to
// its business end at the top (negative y) — drawPlayer() below rotates a
// fork to the left and a knife to the right so together they form a
// crossed place-setting "X", Simon\'s reskin of the old plain triangle ship.
function drawFork(ctx){
  ctx.beginPath();
  ctx.moveTo(-1.8, 14); ctx.lineTo(1.8, 14);
  ctx.lineTo(1.8, -2); ctx.lineTo(5, -8); ctx.lineTo(5, -12);
  ctx.lineTo(2.6, -12); ctx.lineTo(2.6, -22);
  ctx.lineTo(0.9, -22); ctx.lineTo(0.9, -12);
  ctx.lineTo(-0.9, -12); ctx.lineTo(-0.9, -22);
  ctx.lineTo(-2.6, -22); ctx.lineTo(-2.6, -12);
  ctx.lineTo(-5, -12); ctx.lineTo(-5, -8); ctx.lineTo(-1.8, -2);
  ctx.closePath();
  ctx.fill(); ctx.stroke();
}
function drawKnife(ctx){
  ctx.beginPath();
  ctx.moveTo(-1.8, 14); ctx.lineTo(1.8, 14);
  ctx.lineTo(1.8, -6);
  ctx.lineTo(4.4, -14);
  ctx.quadraticCurveTo(4.4, -22, -1, -22);
  ctx.lineTo(-1.8, -6);
  ctx.closePath();
  ctx.fill(); ctx.stroke();
}

function drawPlayer(){
  var flash = player.invuln > 0 && Math.floor(player.invuln / 90) % 2 === 0;
  ctx.save();
  ctx.translate(player.x, PLAYER_Y);
  var g = ctx.createLinearGradient(0,-22,0,14);
  g.addColorStop(0, flash ? \'#FFDDE0\' : \'#EAFBF8\');
  g.addColorStop(1, flash ? \'#E0472F\' : \'#2F9C8F\');
  ctx.fillStyle = g;
  ctx.strokeStyle = \'#17514A\'; ctx.lineWidth = 1.4;

  ctx.save();
  ctx.translate(-6, 2);
  ctx.rotate(-0.3);
  drawFork(ctx);
  ctx.restore();

  ctx.save();
  ctx.translate(6, 2);
  ctx.rotate(0.3);
  drawKnife(ctx);
  ctx.restore();

  ctx.restore();
}

var lastT = null;
function frame(t){
  if (lastT === null) lastT = t;
  var dt = Math.min(48, t - lastT);
  lastT = t;

  if (!gameOver) update(dt);

  drawBackground();
  drawShields();
  drawInvaders();
  drawBullets();
  drawPlayer();

  requestAnimationFrame(frame);
}

$(\'[data-action="start"]\').addEventListener(\'click\', function(){
  $(\'[data-el="start-overlay"]\').hidden = true;
  levelIndex = 0;
  startLevel();
});
$(\'[data-action="retry-level"]\').addEventListener(\'click\', function(){
  $(\'[data-el="over-overlay"]\').hidden = true;
  startLevel();
});
$(\'[data-action="next-level"]\').addEventListener(\'click\', function(){
  $(\'[data-el="win-overlay"]\').hidden = true;
  if (levelIndex === LEVELS.length - 1){
    $(\'[data-el="complete-overlay"]\').hidden = false;
  } else {
    levelIndex += 1;
    startLevel();
  }
});
$(\'[data-action="play-again"]\').addEventListener(\'click\', function(){
  $(\'[data-el="complete-overlay"]\').hidden = true;
  levelIndex = 0;
  startLevel();
});

renderHearts();
requestAnimationFrame(frame);';
    }
}
