<?php

declare(strict_types=1);

namespace YourPWR\Reports\Components;

use YourPWR\Knowledge\ScopeStats;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The "building your report" screen (Oct 2026).
 *
 * Generating a report takes a few seconds (scoring, choosing the ten foods, then the
 * report page, its PDF and the follow-up emails), and a blank, spinning browser tab for
 * that long feels broken. This is a full-screen overlay that appears the moment the
 * visitor presses the button and stays until the browser lands on the finished report.
 * It is a live animation, not a GIF: crisp on any screen, and the numbers on it are the
 * real counts from the dataset (see ScopeStats), so they stay true as the catalogue
 * grows.
 *
 * Used by the quiz's final "Generate My Wellness Report" button and by the admin Test
 * Generator. Self-contained (inline CSS and JS, no dependencies) so it works on a quiz
 * page and inside wp-admin alike. The stages are a timed presentation: they do not
 * report real progress, so the final line simply stays until the report appears.
 */
final class GeneratingOverlay
{
    /**
     * @param string $knowledgePath      knowledgebase directory (for the real counts)
     * @param string $triggerSelector    CSS selector of the link or form that starts generation
     * @param int    $answerCount        number of answers given, when known (0 leaves that line generic)
     */
    public static function render(string $knowledgePath, string $triggerSelector, int $answerCount = 0): string
    {
        $parts = self::parts($knowledgePath, $triggerSelector, $answerCount);

        return \YourPWR_Assets::stylesheet('yourpwr-generating-overlay', self::cssUrl()) . $parts['markup'] . \YourPWR_Assets::json($parts['json'], 'pwgConfig') . \YourPWR_Assets::script($parts['js'], ['id' => 'pwgScript']);
    }

    /**
     * Prints the overlay where it is called: the style and the scripts through WordPress's own printing
     * functions, the markup through YourPWR_Output::html() (which keeps only the plugin's own tags).
     */
    public static function output(string $knowledgePath, string $triggerSelector, int $answerCount = 0): void
    {
        $parts = self::parts($knowledgePath, $triggerSelector, $answerCount);

        \YourPWR_Assets::print_stylesheet('yourpwr-generating-overlay', self::cssUrl());
        \YourPWR_Output::html($parts['markup']);
        \YourPWR_Assets::print_json($parts['json'], 'pwgConfig');
        \YourPWR_Assets::print_script($parts['js'], ['id' => 'pwgScript']);
    }

    /** The overlay's stylesheet (engine/assets/css/pwg-overlay.css). */
    private static function cssUrl(): string
    {
        return (defined('YOURPWR_ASSETS_BASE_URL') ? YOURPWR_ASSETS_BASE_URL : '') . '/css/pwg-overlay.css';
    }

    /** @return array{markup: string, json: string, js: string} */
    private static function parts(string $knowledgePath, string $triggerSelector, int $answerCount): array
    {
        $scope = [];
        $stars = 0;

        try {
            $scope = ScopeStats::compute($knowledgePath);
            $starFile = rtrim($knowledgePath, '/') . '/taxonomy/food-stars.json';
            if (is_file($starFile)) {
                $decoded = json_decode((string) file_get_contents($starFile), true);
                $stars = is_array($decoded) ? (int) ($decoded['total'] ?? 0) : 0;
            }
        } catch (\Throwable $e) {
            $scope = [];
        }

        $config = [
            'trigger' => $triggerSelector,
            'answers' => $answerCount,
            'bodySystems' => (int) ($scope['bodySystems'] ?? 0),
            'foods' => (int) ($scope['foods'] ?? 0),
            'foodPathways' => (int) ($scope['foodPathways'] ?? 0),
            'mechanisms' => (int) ($scope['mechanisms'] ?? 0),
            'relationships' => (int) ($scope['relationships'] ?? 0),
            'nutrients' => (int) ($scope['nutrients'] ?? 0),
            'bioactives' => (int) ($scope['bioactives'] ?? 0),
            'stars' => $stars,
        ];

        $json = json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?: '{}';

        // Ten nodes in a ring: one per body system.
        $ring = '';
        for ($i = 0; $i < 10; $i++) {
            $a = deg2rad($i * 36 - 90);
            $x = round(100 + 70 * cos($a), 1);
            $y = round(100 + 70 * sin($a), 1);
            $ring .= '<line class="pwg-spoke" x1="100" y1="100" x2="' . $x . '" y2="' . $y . '" style="--i:' . $i . '"/>'
                . '<circle class="pwg-node" cx="' . $x . '" cy="' . $y . '" r="6.5" style="--i:' . $i . '"/>';
        }

        $markup = '<div class="pwg" id="pwgOverlay" role="dialog" aria-modal="true" aria-labelledby="pwgTitle" aria-describedby="pwgStatus">'
            . '<div class="pwg-card">'
            . '<div class="pwg-art" aria-hidden="true"><svg viewBox="0 0 200 200">'
            . '<circle class="pwg-ring" cx="100" cy="100" r="70"/>' . $ring
            . '<circle class="pwg-hub" cx="100" cy="100" r="9"/>'
            . '<g class="pwg-orbit"><circle cx="100" cy="22" r="4"/></g>'
            . '</svg></div>'
            . '<h2 id="pwgTitle">Building your Personal Wellness Report</h2>'
            . '<p class="pwg-sub">Working through your answers and our evidence base.</p>'
            . '<ul class="pwg-stages" id="pwgStages"></ul>'
            . '<p class="pwg-fact" id="pwgFact" aria-hidden="true"></p>'
            . '<p class="pwg-note" id="pwgStatus" role="status" aria-live="polite">This usually takes a few seconds. Please keep this page open.</p>'
            . '<p class="pwg-fine">The figures above are real counts from our dataset.</p>'
            . '</div></div>';

        $js = '(function () {
  var cfg = JSON.parse(document.getElementById(\'pwgConfig\').textContent);
  var overlay = document.getElementById(\'pwgOverlay\');
  var listEl = document.getElementById(\'pwgStages\');
  var factEl = document.getElementById(\'pwgFact\');
  var statusEl = document.getElementById(\'pwgStatus\');
  if (!overlay || !listEl) { return; }
  var reduce = window.matchMedia && window.matchMedia(\'(prefers-reduced-motion: reduce)\').matches;
  var fmt = function (n) { try { return n.toLocaleString(\'en-GB\'); } catch (e) { return String(n); } };

  var stages = [];
  if (cfg.answers > 0) { stages.push([\'Reading your {n} answers\', cfg.answers]); } else { stages.push([\'Reading your answers\', 0]); }
  if (cfg.bodySystems) { stages.push([\'Scoring {n} body systems against your answers\', cfg.bodySystems]); }
  if (cfg.foods) { stages.push([\'Screening {n} foods\', cfg.foods]); }
  if (cfg.foodPathways) { stages.push([\'Following {n} food-to-pathway routes\', cfg.foodPathways]); }
  if (cfg.mechanisms) { stages.push([\'Weighing {n} nutritional pathways\', cfg.mechanisms]); }
  if (cfg.relationships) { stages.push([\'Checking {n} scored relationships in the evidence base\', cfg.relationships]); }
  if (cfg.nutrients) { stages.push([\'Matching {n} vitamins and minerals\', cfg.nutrients]); }
  stages.push([\'Choosing ten foods that work well together\', 0]);
  stages.push([\'Writing your report\', 0]);

  var facts = [];
  if (cfg.stars && cfg.foods) { facts.push(\'Only \' + cfg.stars + \' of our \' + fmt(cfg.foods) + \' foods earn Star PWR status on their own.\'); }
  facts.push(\'Your ten foods are chosen to work as a team, not just as ten individual favourites.\');
  if (cfg.bioactives) { facts.push(fmt(cfg.bioactives) + \' bioactive compounds are traced from the food on your plate to the body system they help.\'); }
  facts.push(\'Every pathway in your report links back to a named source in our evidence library.\');
  if (cfg.relationships) { facts.push(\'Behind your report sit \' + fmt(cfg.relationships) + \' individually scored relationships, each one a clinical judgement, not a guess.\'); }

  var built = false, timers = [], factIdx = 0;

  function build() {
    if (built) { return; }
    built = true;
    stages.forEach(function (s, i) {
      var li = document.createElement(\'li\');
      li.setAttribute(\'data-i\', i);
      li.innerHTML = \'<span class="pwg-mark" aria-hidden="true"></span><span class="pwg-text"></span>\';
      listEl.appendChild(li);
      setText(li, s, s[1] > 0 ? (reduce ? s[1] : 0) : null);
    });
  }

  function setText(li, s, n) {
    var t = s[0];
    var html = n === null ? t : t.replace(\'{n}\', \'<span class="pwg-num">\' + fmt(n) + \'</span>\');
    li.querySelector(\'.pwg-text\').innerHTML = html;
  }

  function countUp(li, s, ms) {
    if (!(s[1] > 0) || reduce) { return; }
    var start = null;
    function step(ts) {
      if (start === null) { start = ts; }
      var p = Math.min(1, (ts - start) / ms);
      var eased = 1 - Math.pow(1 - p, 3);
      setText(li, s, Math.round(s[1] * eased));
      if (p < 1 && overlay.classList.contains(\'is-on\')) { requestAnimationFrame(step); }
    }
    requestAnimationFrame(step);
  }

  function runStages() {
    var items = listEl.children, i = 0;
    function next() {
      if (!overlay.classList.contains(\'is-on\')) { return; }
      if (i > 0) { items[i - 1].classList.remove(\'is-active\'); items[i - 1].classList.add(\'is-done\'); }
      if (i >= items.length) { return; }
      var li = items[i];
      li.classList.add(\'is-shown\', \'is-active\');
      countUp(li, stages[i], 1100);
      i++;
      // The last stage stays active until the report appears.
      if (i < items.length) { timers.push(setTimeout(next, 1250)); }
    }
    next();
  }

  function rotateFacts() {
    if (!facts.length) { return; }
    factEl.textContent = facts[0];
    if (reduce) { return; }
    timers.push(setInterval(function () {
      factEl.classList.add(\'is-fading\');
      setTimeout(function () {
        factIdx = (factIdx + 1) % facts.length;
        factEl.textContent = facts[factIdx];
        factEl.classList.remove(\'is-fading\');
      }, 400);
    }, 4200));
  }

  function show() {
    if (overlay.classList.contains(\'is-on\')) { return; }
    build();
    overlay.classList.add(\'is-on\');
    document.documentElement.style.overflow = \'hidden\';
    if (reduce) {
      [].forEach.call(listEl.children, function (li) { li.classList.add(\'is-shown\', \'is-done\'); });
    } else {
      runStages();
    }
    rotateFacts();
    timers.push(setTimeout(function () {
      statusEl.textContent = \'Still working. Larger reports take a little longer, please keep this page open.\';
    }, 30000));
  }

  function hide() {
    overlay.classList.remove(\'is-on\');
    document.documentElement.style.overflow = \'\';
    timers.forEach(function (t) { clearTimeout(t); clearInterval(t); });
    timers = [];
    listEl.innerHTML = \'\';
    built = false;
  }

  document.addEventListener(\'click\', function (e) {
    var el = e.target.closest ? e.target.closest(cfg.trigger) : null;
    if (!el || el.tagName !== \'A\') { return; }
    if (e.defaultPrevented || e.metaKey || e.ctrlKey || e.shiftKey || e.button > 0) { return; }
    e.preventDefault();
    show();
    // Let the overlay paint before the browser starts waiting on the server.
    setTimeout(function () { window.location.href = el.href; }, 150);
  });

  document.addEventListener(\'submit\', function (e) {
    var f = e.target;
    if (f && f.matches && f.matches(cfg.trigger)) { show(); }
  });

  // Coming back with the Back button should not show a stale overlay.
  window.addEventListener(\'pageshow\', function (e) { if (e.persisted) { hide(); } });
})();';

        return ['markup' => $markup, 'json' => $json, 'js' => $js];
    }
}
