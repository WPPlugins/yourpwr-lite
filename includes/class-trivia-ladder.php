<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * [yourpwr_trivia_ladder] — the Trivia Ladder game, self-hosted and rendered
 * entirely by this plugin, same philosophy as YourPWR_Wellness_Maze (see that
 * class's own docblock): the whole game (markup, styling, behaviour, and
 * the question bank it plays with) is built and served from here, no
 * external service involved at render time.
 *
 * Simon's brief, 30 Sep 2026: more games to keep consultants' prospects on
 * their own site longer, fun but genuinely educational, reusing the
 * knowledgebase already built for everything else. A "Who Wants to Be a
 * Millionaire"-style ladder was picked as the cheapest of the three ideas
 * discussed (trivia ladder / word search / Angry Birds clone) to build,
 * since it reuses the existing quiz UI conventions and the fully-
 * structured knowledgebase rather than needing new content or a
 * third-party game engine.
 *
 * Question bank (buildQuestionBank()) is generated fresh from the
 * knowledgebase on every render — never hand-authored trivia — so every
 * question is directly traceable to a real, already-vetted fact already
 * living in foods.json / vitamins.json / minerals.json / food-nutrients.json,
 * the same "don't state anything we haven't ourselves verified" standard
 * the rest of this plugin's content holds to. Three question types, one
 * per difficulty tier:
 *   tier 1 (easy)   — "Which food group does X belong to?"
 *   tier 2 (medium) — "Which of these is a well-established source of
 *                      {nutrient}?" (from food-nutrients.json's strength/
 *                      confidence links — a distractor is any food with
 *                      NO recorded link to that nutrient at all, not just
 *                      a weaker one, so every wrong answer is honestly
 *                      wrong, not just "less right")
 *   tier 3 (hard)   — "Which nutrient is this?" against a vitamin/
 *                      mineral's own plainEnglish blurb (e.g. Vitamin D's
 *                      "sunshine vitamin" line)
 *
 * The whole pool (currently several hundred questions) is embedded once
 * per page as JSON; the client picks a fresh random 12 (4 per tier) at the
 * start of every playthrough, including "Play Again" without a page
 * reload, so — Simon's own requirement — no two games ask the same
 * questions in the same order.
 *
 */
class YourPWR_Trivia_Ladder
{

    /**
     * Notional points only — never framed as money or a real prize
     * anywhere in the UI, purely a familiar escalating-stakes shape
     * borrowed from the format. Index 3 and 7 (levels 4 and 8) are the
     * two "safe haven" checkpoints: a wrong answer never drops the
     * player's score below the last checkpoint they passed.
     */
    private const LADDER = [100, 200, 300, 500, 1000, 2000, 4000, 8000, 16000, 32000, 64000, 150000];
    private const CHECKPOINT_LEVELS = [4, 8];
    private const QUESTIONS_PER_TIER = 4;

    private static bool $assetsPrinted = false;
    private static bool $sharedPrinted = false;
    private static int $instanceCount = 0;
    private static ?array $questionBankCache = null;

    // Statistics page event (YourPWR_Event_Repository) — one per page load, not
    // one per shortcode instance, same reasoning as the matching flag on
    // YourPWR_Wellness_Maze/YourPWR_Food_Reference/YourPWR_Evidence_Library/
    // YourPWR_Vitamin_Mineral_Reference.
    private static bool $playedLogged = false;

    public static function register(): void
    {
        add_shortcode('yourpwr_trivia_ladder', [self::class, 'render']);
    }

    /**
     * @param array<string, mixed>|string $atts
     */
    public static function render($atts = []): string
    {
        if (!self::isProOrExempt()) {
            return '';
        }

        $questions = self::buildQuestionBank();

        if (empty($questions['tier1']) || empty($questions['tier2']) || empty($questions['tier3'])) {
            return '<p class="pwbtl-empty">The Trivia Ladder isn\'t available right now — please check back later.</p>';
        }

        if (!self::$playedLogged) {
            self::$playedLogged = true;
            YourPWR_Event_Repository::log('trivia_ladder_played');
        }

        self::$instanceCount++;
        $instanceId = 'pwbtl-' . self::$instanceCount;

        $html = self::assets();

        if (!self::$sharedPrinted) {
            self::$sharedPrinted = true;
            $html .= self::dataScript($questions);
        }

        $html .= self::markup($instanceId);
        $html .= self::behaviourScript($instanceId);

        return $html;
    }

    /** @see YourPWR_Wellness_Maze::isProOrExempt() — identical mechanism. */
    public static function isProOrExempt(): bool
    {
        return YourPWR_Lite_Support::game_available('trivia_ladder');
    }

    /**
     * Builds the full question pool from the live knowledgebase, grouped
     * by tier. Cached per-request only (same tradeoff YourPWR_Wellness_Maze/
     * YourPWR_Food_Reference make for their own datasets) — simple, no
     * invalidation to get wrong.
     *
     * @return array{tier1: list<array>, tier2: list<array>, tier3: list<array>}
     */
    private static function buildQuestionBank(): array
    {
        if (self::$questionBankCache !== null) {
            return self::$questionBankCache;
        }

        $taxonomyPath = YOURPWR_PLUGIN_DIR . 'knowledgebase/taxonomy';

        $foods = self::loadTaxonomy($taxonomyPath . '/foods.json', 'foods');
        $vitamins = self::loadTaxonomy($taxonomyPath . '/vitamins.json', 'vitamins');
        $minerals = self::loadTaxonomy($taxonomyPath . '/minerals.json', 'minerals');
        $foodNutrientRels = self::loadTaxonomy($taxonomyPath . '/food-nutrients.json', 'relationships');

        $nutrients = array_merge($vitamins, $minerals);

        $bank = [
            'tier1' => self::buildFoodGroupQuestions($foods),
            'tier2' => self::buildNutrientSourceQuestions($foods, $nutrients, $foodNutrientRels),
            'tier3' => self::buildGuessNutrientQuestions($nutrients),
        ];

        self::$questionBankCache = $bank;

        return $bank;
    }

    /**
     * @return list<array>
     */
    private static function loadTaxonomy(string $file, string $key): array
    {
        if (!file_exists($file)) {
            return [];
        }

        $data = json_decode((string) file_get_contents($file), true);

        return is_array($data[$key] ?? null) ? $data[$key] : [];
    }

    /**
     * Tier 1 (easy) — "Which food group does {food} belong to?" foods.json
     * already carries foodGroupName directly on each entry, so no
     * cross-reference into food-groups.json is needed. Wrong answers are
     * 3 other real, distinct food-group names drawn at random.
     *
     * @param list<array> $foods
     * @return list<array>
     */
    private static function buildFoodGroupQuestions(array $foods): array
    {
        $allGroupNames = array_values(array_unique(array_filter(array_map(
            static fn(array $f) => $f['foodGroupName'] ?? null,
            $foods
        ))));

        $questions = [];

        foreach ($foods as $food) {
            $name = $food['name'] ?? null;
            $correct = $food['foodGroupName'] ?? null;

            if (!$name || !$correct) {
                continue;
            }

            $wrongPool = array_values(array_diff($allGroupNames, [$correct]));

            if (count($wrongPool) < 3) {
                continue;
            }

            shuffle($wrongPool);
            $options = array_merge([$correct], array_slice($wrongPool, 0, 3));
            shuffle($options);

            $questions[] = [
                'tier'         => 1,
                'prompt'       => 'Which food group does ' . $name . ' belong to?',
                'options'      => array_values($options),
                'correctIndex' => array_search($correct, $options, true),
            ];
        }

        return $questions;
    }

    /**
     * Tier 2 (medium) — "Which of these is a well-established source of
     * {nutrient}?" Correct answer is a food with the strongest recorded
     * link to that nutrient (strength 4, falling back to 3 if no food
     * reaches 4). Distractors are foods with NO recorded link to that
     * nutrient at all — never merely a weaker one — so every wrong option
     * is honestly wrong rather than just "less right", matching the same
     * evidence-honesty standard the rest of the knowledgebase holds to.
     *
     * @param list<array> $foods
     * @param list<array> $nutrients
     * @param list<array> $foodNutrientRels
     * @return list<array>
     */
    private static function buildNutrientSourceQuestions(array $foods, array $nutrients, array $foodNutrientRels): array
    {
        $foodsById = [];
        foreach ($foods as $f) {
            if (!empty($f['id'])) {
                $foodsById[$f['id']] = $f;
            }
        }

        // nutrientId => [foodId => strength], and a separate "linked at
        // all" set per nutrient (any strength) so distractors can exclude
        // every food with even a weak/emerging link, not just the
        // strongest ones.
        $strengthByNutrient = [];
        $anyLinkByNutrient = [];

        foreach ($foodNutrientRels as $rel) {
            $foodId = $rel['foodId'] ?? null;

            if (!$foodId || empty($rel['nutrients']) || !is_array($rel['nutrients'])) {
                continue;
            }

            foreach ($rel['nutrients'] as $n) {
                $nid = $n['id'] ?? null;
                $strength = $n['strength'] ?? 0;

                if (!$nid) {
                    continue;
                }

                $strengthByNutrient[$nid][$foodId] = $strength;
                $anyLinkByNutrient[$nid][$foodId] = true;
            }
        }

        $allFoodNames = array_column($foods, 'name', 'id');
        $questions = [];

        foreach ($nutrients as $nut) {
            $nid = $nut['id'] ?? null;
            $nutName = $nut['name'] ?? null;

            if (!$nid || !$nutName || empty($strengthByNutrient[$nid])) {
                continue;
            }

            $strengths = $strengthByNutrient[$nid];
            $topFoodIds = array_keys(array_filter($strengths, static fn($s) => $s >= 4));

            if (empty($topFoodIds)) {
                $topFoodIds = array_keys(array_filter($strengths, static fn($s) => $s >= 3));
            }

            if (empty($topFoodIds)) {
                continue;
            }

            $correctFoodId = $topFoodIds[array_rand($topFoodIds)];
            $correctName = $allFoodNames[$correctFoodId] ?? null;

            if (!$correctName) {
                continue;
            }

            $excluded = $anyLinkByNutrient[$nid] ?? [];
            $distractorPool = [];

            foreach ($foods as $f) {
                if (($f['id'] ?? null) === $correctFoodId) {
                    continue;
                }
                if (isset($excluded[$f['id'] ?? null])) {
                    continue;
                }
                if (!empty($f['name'])) {
                    $distractorPool[] = $f['name'];
                }
            }

            if (count($distractorPool) < 3) {
                continue;
            }

            shuffle($distractorPool);
            $options = array_merge([$correctName], array_slice($distractorPool, 0, 3));
            shuffle($options);

            $questions[] = [
                'tier'         => 2,
                'prompt'       => 'Which of these is a well-established source of ' . $nutName . '?',
                'options'      => array_values($options),
                'correctIndex' => array_search($correctName, $options, true),
            ];
        }

        return $questions;
    }

    /**
     * Tier 3 (hard) — "Which nutrient is this?" against a vitamin or
     * mineral's own plainEnglish blurb (e.g. "The mineral most people
     * associate with strong bones and teeth" -> Calcium). Wrong answers
     * are 3 other real nutrient names.
     *
     * @param list<array> $nutrients
     * @return list<array>
     */
    private static function buildGuessNutrientQuestions(array $nutrients): array
    {
        $allNames = array_values(array_filter(array_map(
            static fn(array $n) => $n['name'] ?? null,
            $nutrients
        )));

        $questions = [];

        foreach ($nutrients as $nut) {
            $correct = $nut['name'] ?? null;
            $blurb = $nut['plainEnglish'] ?? null;

            if (!$correct || !$blurb) {
                continue;
            }

            $wrongPool = array_values(array_diff($allNames, [$correct]));

            if (count($wrongPool) < 3) {
                continue;
            }

            shuffle($wrongPool);
            $options = array_merge([$correct], array_slice($wrongPool, 0, 3));
            shuffle($options);

            $questions[] = [
                'tier'         => 3,
                'prompt'       => 'Which nutrient is this? "' . $blurb . '"',
                'options'      => array_values($options),
                'correctIndex' => array_search($correct, $options, true),
            ];
        }

        return $questions;
    }

    private static function assets(): string
    {
        if (self::$assetsPrinted) {
            return '';
        }

        self::$assetsPrinted = true;

        // Same three font families as YourPWR_Wellness_Maze, for a consistent
        // look across this plugin's self-hosted, standalone pages/games.
        $fonts = YourPWR_Fonts::stylesheet_tag();

        return $fonts . YourPWR_Assets::css_file('trivia-ladder');
    }

        private static function dataScript(array $questions): string
    {
        $json = YourPWR_Assets::js_json($questions, '{"tier1":[],"tier2":[],"tier3":[]}');

        // Same public, unauthenticated statistics endpoint YourPWR_Wellness_
        // Maze's own completeMaze() posts to — see that class's dataScript()
        // docblock for why this must be resolved server-side. Harmless to
        // redeclare if a page also has [yourpwr_wellness_maze] on it: same URL.
        $eventEndpoint = YourPWR_Assets::js_json(rest_url('yourpwr/v1/event'));

        $ladder = YourPWR_Assets::js_json(self::LADDER, '[]');
        $checkpoints = YourPWR_Assets::js_json(self::CHECKPOINT_LEVELS, '[]');

        // id + data-no-optimize/-noptimize/-cfasync: see the matching
        // comment on YourPWR_Food_Fling::markup() for why every inline
        // script element these game classes print carries them
        // (YourPWR_Assets::script() adds them).
        return "\n" . YourPWR_Assets::script(
            "window.YOURPWR_TRIVIA_DATA = {$json}; window.YOURPWR_TRIVIA_LADDER = {$ladder}; window.YOURPWR_TRIVIA_CHECKPOINTS = {$checkpoints}; window.YOURPWR_EVENT_ENDPOINT = {$eventEndpoint};",
            ['id' => 'pwbtl-data']
        ) . "\n";
    }

    private static function markup(string $instanceId): string
    {
        $quizUrl = esc_url(home_url('/yourpwr/quiz/'));

        return '
<div class="pwbtl-root pwbtl-app" id="' . esc_attr($instanceId) . '">
  <header class="pwbtl-topbar">
    <div class="pwbtl-brand">
      <span class="pwbtl-brand-mark" aria-hidden="true">PWR</span>
      <span class="pwbtl-brand-name">Trivia Ladder</span>
    </div>
  </header>

  <main>
    <section class="pwbtl-view" data-view-panel="intro">
      <div class="pwbtl-intro">
        <h1>How far up the ladder can you climb?</h1>
        <p class="pwbtl-lede">12 questions on foods, vitamins and minerals &mdash; starting easy, getting harder. Bank your points whenever you like, or keep climbing. One 50:50 lifeline per game. Every question is drawn straight from our evidence library, so you might learn something new either way.</p>
        <button class="pwbtl-btn-primary" data-action="start" type="button">Start the climb</button>
      </div>
    </section>

    <section class="pwbtl-view" data-view-panel="play" hidden>
      <div class="pwbtl-play-layout">
        <div>
          <div class="pwbtl-question-card">
            <div class="pwbtl-q-meta">
              <span data-el="level-label">Level 1 of 12</span>
              <span data-el="level-points" class="pwbtl-mono"></span>
            </div>
            <p class="pwbtl-q-prompt" data-el="prompt"></p>
            <div class="pwbtl-options" data-el="options"></div>
            <div class="pwbtl-q-actions" data-el="q-actions">
              <button class="pwbtl-btn-ghost" data-action="fifty-fifty" type="button">Use 50:50</button>
            </div>
          </div>
        </div>
        <aside class="pwbtl-ladder" data-el="ladder"></aside>
      </div>
    </section>

    <section class="pwbtl-view" data-view-panel="end" hidden>
      <div class="pwbtl-end-card">
        <h2 data-el="end-title"></h2>
        <div class="pwbtl-end-score" data-el="end-score"></div>
        <p class="pwbtl-end-message" data-el="end-message"></p>
        <button class="pwbtl-btn-primary" data-action="restart" type="button">Play again</button>
      </div>
    </section>
  </main>

  <footer class="pwbtl-footer">
    <p class="pwbtl-cta">Curious what this looks like for you personally? <a href="' . $quizUrl . '">Take the free wellness quiz</a>.</p>
    <p class="pwbtl-disclaimer">For general interest only &mdash; not medical advice.</p>
  </footer>
</div>';
    }

    private static function behaviourScript(string $instanceId): string
    {
        $js = self::jsTemplate();

        return "\n" . YourPWR_Assets::script(
            "(function(){\n" . str_replace('__INSTANCE_ID__', esc_js($instanceId), $js) . "\n})();",
            ['id' => $instanceId . '-behaviour']
        ) . "\n";
    }

    private static function jsTemplate(): string
    {
        return '"use strict";

var LETTERS = [\'A\', \'B\', \'C\', \'D\'];

var container = document.getElementById(\'__INSTANCE_ID__\');
if (!container) { return; }

var bank = window.YOURPWR_TRIVIA_DATA || {tier1: [], tier2: [], tier3: []};
var LADDER = window.YOURPWR_TRIVIA_LADDER || [];
var CHECKPOINTS = window.YOURPWR_TRIVIA_CHECKPOINTS || [];
var QUESTIONS_PER_TIER = 4;

var state = null;

function $(sel, root) { return (root || container).querySelector(sel); }
function $all(sel, root) { return Array.prototype.slice.call((root || container).querySelectorAll(sel)); }

function shuffle(arr) {
  var a = arr.slice();
  for (var i = a.length - 1; i > 0; i--) {
    var j = Math.floor(Math.random() * (i + 1));
    var tmp = a[i]; a[i] = a[j]; a[j] = tmp;
  }
  return a;
}

function pickN(list, n) {
  return shuffle(list).slice(0, Math.min(n, list.length));
}

function buildRun() {
  var t1 = pickN(bank.tier1 || [], QUESTIONS_PER_TIER);
  var t2 = pickN(bank.tier2 || [], QUESTIONS_PER_TIER);
  var t3 = pickN(bank.tier3 || [], QUESTIONS_PER_TIER);
  return t1.concat(t2).concat(t3);
}

function switchView(name) {
  $all(\'.pwbtl-view\').forEach(function (el) {
    el.hidden = el.getAttribute(\'data-view-panel\') !== name;
  });
}

function lastCheckpointScore(levelReached) {
  var score = 0;
  for (var i = 0; i < CHECKPOINTS.length; i++) {
    if (levelReached > CHECKPOINTS[i]) {
      score = LADDER[CHECKPOINTS[i] - 1];
    }
  }
  return score;
}

function postEvent(eventType) {
  // Fire-and-forget — see YourPWR_Wellness_Maze\'s own postEvent() docblock:
  // a visitor finishing a game must never wait on, or fail over, a stats
  // call. Endpoint missing or unreachable both silently no-op.
  if (!window.YOURPWR_EVENT_ENDPOINT) { return; }
  try {
    fetch(window.YOURPWR_EVENT_ENDPOINT, {
      method: \'POST\',
      headers: {\'Content-Type\': \'application/json\'},
      body: JSON.stringify({event_type: eventType}),
      keepalive: true
    }).catch(function () {});
  } catch (e) {}
}

function escapeHtml(text) {
  return String(text).replace(/[&<>"\']/g, function (ch) {
    return {\'&\': \'&amp;\', \'<\': \'&lt;\', \'>\': \'&gt;\', \'"\': \'&quot;\', "\'": \'&#39;\'}[ch];
  });
}

function renderLadder() {
  var ladderEl = $(\'[data-el="ladder"]\');
  var rows = \'\';
  for (var lvl = LADDER.length; lvl >= 1; lvl--) {
    var cls = \'pwbtl-rung\';
    if (lvl === state.level) { cls += \' is-current\'; }
    else if (lvl < state.level) { cls += \' is-passed\'; }
    if (CHECKPOINTS.indexOf(lvl) !== -1) { cls += \' is-checkpoint\'; }
    rows += \'<div class="\' + cls + \'"><span>\' + lvl + \'</span><span>\' + LADDER[lvl - 1].toLocaleString() + \'</span></div>\';
  }
  ladderEl.innerHTML = rows;
}

function renderQuestion() {
  var q = state.run[state.level - 1];
  $(\'[data-el="level-label"]\').textContent = \'Level \' + state.level + \' of \' + state.run.length;
  $(\'[data-el="level-points"]\').textContent = LADDER[state.level - 1].toLocaleString() + \' pts\';
  $(\'[data-el="prompt"]\').textContent = q.prompt;

  var optsHtml = \'\';
  q.options.forEach(function (opt, i) {
    optsHtml += \'<button class="pwbtl-option" data-index="\' + i + \'" type="button">\' +
      \'<span class="pwbtl-opt-letter">\' + escapeHtml(LETTERS[i]) + \'</span><span>\' + escapeHtml(opt) + \'</span></button>\';
  });
  $(\'[data-el="options"]\').innerHTML = optsHtml;

  var fiftyBtn = $(\'[data-action="fifty-fifty"]\');
  fiftyBtn.hidden = state.usedFiftyFifty;
  fiftyBtn.disabled = false;

  $all(\'.pwbtl-option\').forEach(function (btn) {
    btn.addEventListener(\'click\', onAnswer);
  });

  renderLadder();
}

function onAnswer(e) {
  var chosen = parseInt(e.currentTarget.getAttribute(\'data-index\'), 10);
  var q = state.run[state.level - 1];

  $all(\'.pwbtl-option\').forEach(function (btn) {
    btn.disabled = true;
    btn.removeEventListener(\'click\', onAnswer);
  });
  $(\'[data-action="fifty-fifty"]\').disabled = true;

  var correctBtn = $(\'.pwbtl-option[data-index="\' + q.correctIndex + \'"]\');
  if (correctBtn) { correctBtn.classList.add(\'is-correct\'); }

  if (chosen === q.correctIndex) {
    if (state.level === state.run.length) {
      setTimeout(function () { endGame(true, LADDER[state.level - 1]); }, 900);
      return;
    }
    showContinuePrompt();
  } else {
    var wrongBtn = $(\'.pwbtl-option[data-index="\' + chosen + \'"]\');
    if (wrongBtn) { wrongBtn.classList.add(\'is-wrong\'); }
    setTimeout(function () { endGame(false, lastCheckpointScore(state.level)); }, 1400);
  }
}

function showContinuePrompt() {
  var actions = $(\'[data-el="q-actions"]\');
  actions.innerHTML =
    \'<button class="pwbtl-btn-primary" data-action="continue" type="button">Continue climbing</button>\' +
    \'<button class="pwbtl-btn-ghost" data-action="walk-away" type="button">Walk away with \' + LADDER[state.level - 1].toLocaleString() + \' pts</button>\';

  $(\'[data-action="continue"]\').addEventListener(\'click\', function () {
    state.level++;
    var actionsEl = $(\'[data-el="q-actions"]\');
    actionsEl.innerHTML = \'<button class="pwbtl-btn-ghost" data-action="fifty-fifty" type="button">Use 50:50</button>\';
    renderQuestion();
  });
  $(\'[data-action="walk-away"]\').addEventListener(\'click\', function () {
    endGame(null, LADDER[state.level - 1]);
  });
}

function onFiftyFifty() {
  if (state.usedFiftyFifty) { return; }
  state.usedFiftyFifty = true;

  var q = state.run[state.level - 1];
  var wrongIndexes = [0, 1, 2, 3].filter(function (i) { return i !== q.correctIndex; });
  var toRemove = shuffle(wrongIndexes).slice(0, 2);

  toRemove.forEach(function (i) {
    var btn = $(\'.pwbtl-option[data-index="\' + i + \'"]\');
    if (btn) { btn.classList.add(\'is-removed\'); }
  });

  $(\'[data-action="fifty-fifty"]\').hidden = true;
}

function endGame(won, score) {
  postEvent(\'trivia_ladder_completed\');

  var title, message;
  if (won === true) {
    title = \'Wellness Champion!\';
    message = "You\'ve climbed every rung of the ladder — a genuinely strong grasp of the evidence behind everyday food.";
  } else if (won === false) {
    title = \'That one got you\';
    message = \'The correct answer is highlighted above. You banked your last checkpoint score.\';
  } else {
    title = \'Smart move\';
    message = "You walked away with your points banked rather than risk it on the next question.";
  }

  $(\'[data-el="end-title"]\').textContent = title;
  $(\'[data-el="end-score"]\').textContent = score.toLocaleString() + \' pts\';
  $(\'[data-el="end-message"]\').textContent = message;

  switchView(\'end\');
}

function startGame() {
  state = {
    run: buildRun(),
    level: 1,
    usedFiftyFifty: false
  };
  switchView(\'play\');
  renderQuestion();
}

$(\'[data-action="start"]\').addEventListener(\'click\', startGame);
$(\'[data-action="restart"]\').addEventListener(\'click\', startGame);
container.addEventListener(\'click\', function (e) {
  if (e.target.closest && e.target.closest(\'[data-action="fifty-fifty"]\')) {
    onFiftyFifty();
  }
});';
    }
}
