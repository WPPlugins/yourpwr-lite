<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * What the public body-system, pathway and compound pages are built from (Nov 2026).
 *
 * Every fact on those pages comes from the curated taxonomy the plugin already holds:
 *   body-systems.json / body-systems-mechanisms.json   the ten systems and the pathways behind each,
 *                                                       ranked by curated weight
 *   mechanisms.json + mechanism-content.json           the 125 pathways, their plain-English line,
 *                                                       evidence grade, source and citations
 *   bioactives.json                                    the 177 compounds
 *   bioactive-mechanisms.json, food-bioactives.json,
 *   food-mechanisms.json                               which compound drives which pathway and which
 *                                                       foods supply them, with a strength 1 to 5
 *
 * food-mechanisms.json is about 6 MB, far too much to read on every page view, so the links a page
 * needs (the strongest foods and compounds for each pathway, the strongest pathways and foods for each
 * compound and system, and every address) are boiled down once into
 * knowledgebase/reference-pages/index.json. build_index() makes that file; tools/build-reference-index.php
 * rewrites it, and the test suite rebuilds it in memory and fails if the file has drifted from the
 * taxonomy, so it can never quietly go stale.
 *
 * Drafted wording that is not a plain restatement of the data lives in
 * knowledgebase/reference-pages/copy.json. A field with a "check" note against it is shown to
 * administrators only, highlighted, until someone removes the note (see copy_field()).
 */
final class YourPWR_Reference_Data
{
    public const INDEX_VERSION = 1;

    /** Foods and compounds kept per entry in the index (the page shows fewer; "N in all" uses the full count). */
    private const KEEP_FOODS = 30;
    private const KEEP_COMPOUNDS = 24;
    private const KEEP_SYSTEM_FOODS = 16;

    /** A food counts as strongly linked to a pathway from this strength upwards (1 to 5 scale). */
    public const STRONG = 4;

    public const STRENGTH_WORDS = [1 => 'Minimal', 2 => 'Modest', 3 => 'Moderate', 4 => 'Strong', 5 => 'Very strong'];

    private static ?array $index = null;
    private static ?array $systems = null;
    private static ?array $copy = null;
    private static array $rows = [];
    private static array $slugMaps = [];

    // ------------------------------------------------------------------
    // Reading files
    // ------------------------------------------------------------------

    public static function taxonomy_dir(): string
    {
        return YOURPWR_PLUGIN_DIR . 'knowledgebase/taxonomy';
    }

    public static function index_file(): string
    {
        return YOURPWR_PLUGIN_DIR . 'knowledgebase/reference-pages/index.json';
    }

    public static function copy_file(): string
    {
        return YOURPWR_PLUGIN_DIR . 'knowledgebase/reference-pages/copy.json';
    }

    /** @return array<string,mixed> */
    private static function read_json(string $path): array
    {
        if (!is_readable($path)) {
            return [];
        }
        $decoded = json_decode((string) file_get_contents($path), true);

        return is_array($decoded) ? $decoded : [];
    }

    /** Lower-case ASCII address part: "Skin, Hair & Nails" => "skin-hair-and-nails". */
    public static function slugify(string $name): string
    {
        $s = strtolower(str_replace('&', ' and ', $name));
        $s = (string) preg_replace('/[^a-z0-9]+/', '-', $s);

        return trim($s, '-');
    }

    // ------------------------------------------------------------------
    // The index (see the class note)
    // ------------------------------------------------------------------

    /**
     * Builds the index from the taxonomy. Pure: reads files only, no WordPress needed, so the
     * command-line tool and the test suite can both call it.
     *
     * @return array<string,mixed>
     */
    public static function build_index(string $dir): array
    {
        $dir = rtrim($dir, '/');

        $systemRows = self::read_json($dir . '/body-systems.json')['bodySystems'] ?? [];
        $bsm = self::read_json($dir . '/body-systems-mechanisms.json')['bodySystems'] ?? [];
        $mechRows = self::read_json($dir . '/mechanisms.json')['mechanisms'] ?? [];
        $bioRows = self::read_json($dir . '/bioactives.json')['bioactives'] ?? [];
        $foodRows = self::read_json($dir . '/foods.json')['foods'] ?? [];
        $bioMech = self::read_json($dir . '/bioactive-mechanisms.json')['relationships'] ?? [];
        $foodBio = self::read_json($dir . '/food-bioactives.json')['relationships'] ?? [];
        $foodMech = self::read_json($dir . '/food-mechanisms.json')['relationships'] ?? [];
        $nutrientMech = self::read_json($dir . '/nutrient-mechanisms.json')['relationships'] ?? [];

        // Body systems. "Digestive System" is addressed as /digestive/: the page says "system" anyway.
        $systems = [];
        $systemSlugs = [];
        foreach ($systemRows as $i => $row) {
            $id = (string) ($row['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $name = (string) ($row['name'] ?? $id);
            $slug = self::slugify((string) preg_replace('/\s+System$/i', '', $name));
            if ($slug === '' || isset($systemSlugs[$slug])) {
                $slug = trim($slug . '-' . strtolower($id), '-');
            }
            $systemSlugs[$slug] = true;
            $systems[$id] = ['slug' => $slug, 'name' => $name, 'order' => $i + 1];
        }

        // Pathways and compounds. A name used twice puts the id on every one of them.
        $pathways = self::slug_entries($mechRows);
        $compounds = self::slug_entries($bioRows);

        $foods = [];
        foreach ($foodRows as $f) {
            $id = (string) ($f['id'] ?? '');
            if ($id !== '') {
                $foods[$id] = [(string) ($f['name'] ?? ''), (string) ($f['slug'] ?? self::slugify((string) ($f['name'] ?? $id))), (string) ($f['foodGroupName'] ?? '')];
            }
        }

        // Strongest foods per pathway (food-mechanisms) and per compound (food-bioactives).
        $mechFoods = [];
        foreach ($foodMech as $row) {
            $f = (string) ($row['foodId'] ?? '');
            if (!isset($foods[$f])) {
                continue;
            }
            foreach ($row['mechanisms'] ?? [] as $m) {
                $mid = (string) ($m['id'] ?? '');
                $st = (int) ($m['strength'] ?? 0);
                if ($mid !== '' && $st > 0) {
                    $mechFoods[$mid][$f] = max($mechFoods[$mid][$f] ?? 0, $st);
                }
            }
        }
        $bioFoods = [];
        foreach ($foodBio as $rel) {
            $f = (string) ($rel['food'] ?? '');
            $b = (string) ($rel['bioactive'] ?? '');
            $st = (int) ($rel['strength'] ?? 0);
            if (isset($foods[$f]) && $b !== '' && $st > 0) {
                $bioFoods[$b][$f] = max($bioFoods[$b][$f] ?? 0, $st);
            }
        }

        // Compound <-> pathway links.
        $compoundsOf = [];
        $pathwaysOf = [];
        foreach ($bioMech as $rel) {
            $b = (string) ($rel['bioactive'] ?? '');
            $m = (string) ($rel['mechanism'] ?? '');
            $st = (int) ($rel['strength'] ?? 0);
            if ($b === '' || $m === '' || $st < 1 || !isset($compounds[$b]) || !isset($pathways[$m])) {
                continue;
            }
            $compoundsOf[$m][$b] = max($compoundsOf[$m][$b] ?? 0, $st);
            $pathwaysOf[$b][$m] = max($pathwaysOf[$b][$m] ?? 0, $st);
        }

        // Vitamins and minerals linked to a pathway (a few pathways, such as iron and oxygen transport,
        // rest on a nutrient rather than a plant compound).
        $nutrientsOf = [];
        foreach ($nutrientMech as $rel) {
            $m = (string) ($rel['mechanismId'] ?? $rel['mechanism'] ?? '');
            $name = (string) ($rel['nutrient'] ?? '');
            $st = (int) ($rel['strength'] ?? 0);
            if ($m !== '' && $name !== '' && $st > 0 && isset($pathways[$m])) {
                $nutrientsOf[$m][$name] = max($nutrientsOf[$m][$name] ?? 0, $st);
            }
        }

        $usedFoods = [];
        $top = static function (array $byId, int $limit, array $names) use (&$usedFoods): array {
            // strongest first; ties by name so the order never depends on file order
            uksort($byId, static function ($a, $b) use ($byId, $names): int {
                return [$byId[$b], $names[$a] ?? $a] <=> [$byId[$a], $names[$b] ?? $b] ?: strcmp((string) $a, (string) $b);
            });

            return array_slice($byId, 0, $limit, true);
        };
        $foodNames = array_map(static fn ($f) => $f[0], $foods);
        $pathNames = array_map(static fn ($p) => $p['name'], $pathways);
        $compNames = array_map(static fn ($c) => $c['name'], $compounds);

        $pathwayOut = [];
        foreach ($pathways as $id => $p) {
            $byFood = $mechFoods[$id] ?? [];
            $keep = $top($byFood, self::KEEP_FOODS, $foodNames);
            $comp = $top($compoundsOf[$id] ?? [], self::KEEP_COMPOUNDS, $compNames);
            foreach ($keep as $f => $_) {
                $usedFoods[$f] = true;
            }
            $pathwayOut[$id] = $p + [
                'foods'         => self::pairs($keep),
                'foodCount'     => count($byFood),
                'strongFoods'   => count(array_filter($byFood, static fn ($s) => $s >= self::STRONG)),
                'compounds'     => self::pairs($comp),
                'compoundCount' => count($compoundsOf[$id] ?? []),
                'nutrients'     => self::pairs($top($nutrientsOf[$id] ?? [], 12, [])),
                'systems'       => [],
            ];
        }

        $compoundOut = [];
        foreach ($compounds as $id => $c) {
            $byFood = $bioFoods[$id] ?? [];
            $keep = $top($byFood, self::KEEP_FOODS, $foodNames);
            foreach ($keep as $f => $_) {
                $usedFoods[$f] = true;
            }
            $compoundOut[$id] = $c + [
                'category'  => (string) ($c['category'] ?? ''),
                'foods'     => self::pairs($keep),
                'foodCount' => count($byFood),
                'pathways'  => self::pairs($top($pathwaysOf[$id] ?? [], 12, $pathNames)),
            ];
        }

        // Each system's pathways (curated weight, strongest first) and the foods that reach most of them.
        $systemOut = [];
        foreach ($bsm as $row) {
            $sid = (string) ($row['id'] ?? '');
            if (!isset($systems[$sid])) {
                continue;
            }
            $items = [];
            foreach ($row['mechanisms'] ?? [] as $m) {
                $mid = (string) ($m['id'] ?? '');
                if (isset($pathways[$mid])) {
                    $items[] = [$mid, (int) ($m['weight'] ?? 0)];
                    $pathwayOut[$mid]['systems'][] = [$sid, (int) ($m['weight'] ?? 0)];
                }
            }
            usort($items, static function (array $a, array $b) use ($pathNames): int {
                return [$b[1], $pathNames[$a[0]] ?? ''] <=> [$a[1], $pathNames[$b[0]] ?? ''] ?: strcmp($a[0], $b[0]);
            });

            $reach = [];
            $sum = [];
            foreach ($items as [$mid]) {
                foreach ($mechFoods[$mid] ?? [] as $f => $st) {
                    $sum[$f] = ($sum[$f] ?? 0) + $st;
                    if ($st >= self::STRONG) {
                        $reach[$f] = ($reach[$f] ?? 0) + 1;
                    }
                }
            }
            $ranked = array_keys($reach);
            usort($ranked, static function ($a, $b) use ($reach, $sum, $foodNames): int {
                return [$reach[$b], $sum[$b], $foodNames[$a] ?? ''] <=> [$reach[$a], $sum[$a], $foodNames[$b] ?? ''] ?: strcmp($a, $b);
            });
            $systemFoods = [];
            foreach (array_slice($ranked, 0, self::KEEP_SYSTEM_FOODS) as $f) {
                $systemFoods[] = [$f, $reach[$f]];
                $usedFoods[$f] = true;
            }

            $systemOut[$sid] = $systems[$sid] + ['pathways' => $items, 'foods' => $systemFoods];
        }
        foreach ($systems as $sid => $s) {
            if (!isset($systemOut[$sid])) {
                $systemOut[$sid] = $s + ['pathways' => [], 'foods' => []];
            }
        }

        // Every pathway lists its systems strongest first.
        foreach ($pathwayOut as $id => $p) {
            usort($pathwayOut[$id]['systems'], static fn (array $a, array $b): int => [$b[1], $a[0]] <=> [$a[1], $b[0]]);
        }

        ksort($usedFoods);
        $foodsOut = [];
        foreach (array_keys($usedFoods) as $f) {
            $foodsOut[$f] = $foods[$f];
        }

        return [
            'v'         => self::INDEX_VERSION,
            'systems'   => $systemOut,
            'pathways'  => $pathwayOut,
            'compounds' => $compoundOut,
            'foods'     => $foodsOut,
        ];
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return array<string,array{name:string,slug:string,category:string,plain:string,evidence:string}> id => its list details and address part
     */
    private static function slug_entries(array $rows): array
    {
        $count = [];
        foreach ($rows as $r) {
            $base = self::slugify((string) ($r['name'] ?? ''));
            $count[$base] = ($count[$base] ?? 0) + 1;
        }

        $out = [];
        foreach ($rows as $r) {
            $id = (string) ($r['id'] ?? '');
            $name = (string) ($r['name'] ?? '');
            if ($id === '' || $name === '') {
                continue;
            }
            $base = self::slugify($name);
            $slug = ($base === '' || $count[$base] > 1) ? trim($base . '-' . strtolower($id), '-') : $base;
            $out[$id] = [
                'name'     => $name,
                'slug'     => $slug,
                'category' => (string) ($r['category'] ?? ''),
                'plain'    => trim((string) ($r['plainEnglish'] ?? '')),
                'evidence' => (string) ($r['evidence'] ?? ''),
            ];
        }
        ksort($out);

        return $out;
    }

    /**
     * @param array<string,int> $byId
     * @return list<array{0:string,1:int}>
     */
    private static function pairs(array $byId): array
    {
        $out = [];
        foreach ($byId as $id => $n) {
            $out[] = [(string) $id, (int) $n];
        }

        return $out;
    }

    /** The committed index (see the class note). */
    public static function index(): array
    {
        if (self::$index === null) {
            $idx = self::read_json(self::index_file());
            self::$index = (($idx['v'] ?? 0) === self::INDEX_VERSION) ? $idx : self::build_index(self::taxonomy_dir());
        }

        return self::$index;
    }

    // ------------------------------------------------------------------
    // Addresses: slug <-> id
    // ------------------------------------------------------------------

    /** @return array<string,string> slug => id for 'system', 'pathway' or 'compound' */
    public static function slugs(string $kind): array
    {
        if (!isset(self::$slugMaps[$kind])) {
            $key = ['system' => 'systems', 'pathway' => 'pathways', 'compound' => 'compounds'][$kind] ?? '';
            $map = [];
            foreach ((array) (self::index()[$key] ?? []) as $id => $row) {
                $map[(string) $row['slug']] = (string) $id;
            }
            self::$slugMaps[$kind] = $map;
        }

        return self::$slugMaps[$kind];
    }

    public static function slug_of(string $kind, string $id): string
    {
        $key = ['system' => 'systems', 'pathway' => 'pathways', 'compound' => 'compounds'][$kind] ?? '';

        return (string) (self::index()[$key][$id]['slug'] ?? '');
    }

    public static function name_of(string $kind, string $id): string
    {
        $key = ['system' => 'systems', 'pathway' => 'pathways', 'compound' => 'compounds'][$kind] ?? '';

        return (string) (self::index()[$key][$id]['name'] ?? '');
    }

    // ------------------------------------------------------------------
    // Foods
    // ------------------------------------------------------------------

    /** @return array{id:string,name:string,slug:string,group:string}|null */
    public static function food(string $id): ?array
    {
        $f = self::index()['foods'][$id] ?? null;

        return is_array($f) ? ['id' => $id, 'name' => (string) $f[0], 'slug' => (string) $f[1], 'group' => (string) $f[2]] : null;
    }

    /** @var array<string,string>|null nutrient name => id (V001, M004...) */
    private static $nutrientIds = null;

    /** The id of a vitamin or mineral by the name the pathway data uses ('Vitamin A' => 'V001'), or ''. */
    public static function nutrient_id(string $name): string
    {
        if (self::$nutrientIds === null) {
            self::$nutrientIds = [];
            foreach ([['vitamins.json', 'vitamins'], ['minerals.json', 'minerals']] as [$file, $key]) {
                foreach (self::rows($file, $key) as $row) {
                    if (!empty($row['id']) && !empty($row['name'])) {
                        self::$nutrientIds[strtolower((string) $row['name'])] = (string) $row['id'];
                    }
                }
            }
        }

        return self::$nutrientIds[strtolower(trim($name))] ?? '';
    }

    /** @var array<string,array{pathways:array<string,int>,compounds:array<string,int>}>|null */
    private static $foodLinks = null;

    /**
     * The pathways and compounds that list this food among their best sources, strongest first.
     *
     * @return array{pathways:list<string>,compounds:list<string>} ids
     */
    public static function links_for_food(string $foodId, int $limit = 6): array
    {
        if (self::$foodLinks === null) {
            self::$foodLinks = [];
            foreach (['pathways', 'compounds'] as $kind) {
                foreach (self::index()[$kind] as $id => $row) {
                    foreach ((array) ($row['foods'] ?? []) as $pair) {
                        self::$foodLinks[(string) $pair[0]][$kind][(string) $id] = (int) $pair[1];
                    }
                }
            }
        }
        $found = self::$foodLinks[$foodId] ?? [];
        $out = ['pathways' => [], 'compounds' => []];
        foreach ($out as $kind => $_) {
            $ids = $found[$kind] ?? [];
            arsort($ids);
            $out[$kind] = array_slice(array_map('strval', array_keys($ids)), 0, $limit);
        }

        return $out;
    }

    /**
     * Foods as the page shows them: name, strength word and, where this site has a page for the food,
     * its address.
     *
     * @param list<array{0:string,1:int}> $pairs
     * @return list<array{id:string,name:string,slug:string,group:string,strength:int,word:string,url:string}>
     */
    public static function foods_of(array $pairs, int $limit = 0): array
    {
        $out = [];
        foreach ($pairs as [$id, $n]) {
            $f = self::food((string) $id);
            if ($f === null) {
                continue;
            }
            $url = function_exists('apply_filters') ? (string) apply_filters('yourpwr_food_page_url', '', $id) : '';
            // No page of its own for the food: open it in the site's Food Reference page, when there is one.
            if ($url === '' && class_exists('YourPWR_Settings') && method_exists('YourPWR_Settings', 'food_reference_url')) {
                $ref = YourPWR_Settings::food_reference_url();
                $url = $ref !== '' ? $ref . '#food-' . $id : '';
            }
            $out[] = $f + ['strength' => (int) $n, 'word' => self::STRENGTH_WORDS[(int) $n] ?? '', 'url' => $url];
            if ($limit > 0 && count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------
    // Body systems
    // ------------------------------------------------------------------

    /** Evidence grades in the order they are shown. */
    public const GRADES = ['High', 'Moderate', 'Low'];

    /**
     * The ten systems, in their own order.
     *
     * @return array<string,array<string,mixed>> slug => system. Each has id, name, slug, n (1 to 10),
     *   summary (the report's line), description, pathways (id, name, slug, weight, evidence, source),
     *   grades (grade => count), source (the source most of its ratings draw on), foods (id, reach)
     */
    public static function systems(): array
    {
        if (self::$systems !== null) {
            return self::$systems;
        }

        $dir = self::taxonomy_dir();
        $summary = [];
        foreach (self::read_json($dir . '/body-systems.json')['bodySystems'] ?? [] as $row) {
            $summary[(string) $row['id']] = (string) ($row['reportSummary'] ?? '');
        }
        $bsm = [];
        foreach (self::read_json($dir . '/body-systems-mechanisms.json')['bodySystems'] ?? [] as $row) {
            $bsm[(string) $row['id']] = $row;
        }

        $out = [];
        foreach ((array) (self::index()['systems'] ?? []) as $id => $row) {
            $items = [];
            $grades = [];
            $sources = [];
            $curated = [];
            foreach ($bsm[$id]['mechanisms'] ?? [] as $m) {
                $curated[(string) $m['id']] = $m;
            }
            foreach ((array) $row['pathways'] as [$mid, $weight]) {
                $c = $curated[$mid] ?? [];
                $evidence = (string) ($c['evidence'] ?? '');
                $source = (string) ($c['evidenceSource'] ?? '');
                $items[] = [
                    'id'       => (string) $mid,
                    'name'     => self::name_of('pathway', (string) $mid),
                    'slug'     => self::slug_of('pathway', (string) $mid),
                    'weight'   => (int) $weight,
                    'evidence' => $evidence,
                    'source'   => $source,
                ];
                if ($evidence !== '') {
                    $grades[$evidence] = ($grades[$evidence] ?? 0) + 1;
                }
                if ($source !== '') {
                    $sources[$source] = ($sources[$source] ?? 0) + 1;
                }
            }
            arsort($sources);
            $top = array_key_first($sources);

            $out[(string) $row['slug']] = [
                'id'          => (string) $id,
                'name'        => (string) $row['name'],
                'slug'        => (string) $row['slug'],
                'n'           => (int) $row['order'],
                'summary'     => $summary[$id] ?? '',
                'description' => (string) ($bsm[$id]['description'] ?? ''),
                'pathways'    => $items,
                'grades'      => $grades,
                'source'      => $top !== null ? (string) $top : '',
                'foods'       => (array) $row['foods'],
            ];
        }
        uasort($out, static fn ($a, $b) => $a['n'] <=> $b['n']);

        return self::$systems = $out;
    }

    // ------------------------------------------------------------------
    // Pathways and compounds (the full row, read only when a page needs it)
    // ------------------------------------------------------------------

    /** @return array<string,array<string,mixed>> id => row from mechanisms.json / bioactives.json */
    private static function rows(string $file, string $key): array
    {
        if (!isset(self::$rows[$file])) {
            $by = [];
            foreach (self::read_json(self::taxonomy_dir() . '/' . $file)[$key] ?? [] as $row) {
                if (isset($row['id'])) {
                    $by[(string) $row['id']] = $row;
                }
            }
            self::$rows[$file] = $by;
        }

        return self::$rows[$file];
    }

    /** @return array<string,array{tooltip:string,whyItMatters:string}> */
    private static function mechanism_content(): array
    {
        $c = self::read_json(self::taxonomy_dir() . '/mechanism-content.json');

        return (array) ($c['mechanisms'] ?? []);
    }

    /**
     * Wording the curators left in a few descriptions as a note to themselves ("distinct from the
     * general energy entries already listed"). It is meaningless to a reader, so a description that
     * has it is not shown at all (its pathway gets a drafted line instead, see copy.json), and a
     * "why it matters" line has just that sentence taken out.
     */
    private const CURATION_NOTE = '/\b(already (covered|represented|listed|captured)|mechanistically distinct|covered elsewhere|distinct from|(is|are) separate from|rather than introducing)/i';

    public static function has_curation_note(string $text): bool
    {
        return preg_match(self::CURATION_NOTE, $text) === 1;
    }

    /** Compound text that points at "the catalogue" (the curators' own list) reads fine without the pointer. */
    public static function without_catalogue_pointers(string $text): string
    {
        return trim((string) preg_replace('/\s+already (?:in|listed in) (?:this|the) catalogue/i', '', $text));
    }

    /** The text without any sentence that is a curator's note. */
    public static function without_curation_notes(string $text): string
    {
        // Split after a full stop, but not after "e.g." or "i.e.".
        $sentences = preg_split('/(?<!e\.g)(?<!i\.e)(?<=[.!?])\s+/', trim($text)) ?: [];
        $keep = array_filter($sentences, static fn ($x) => !self::has_curation_note((string) $x));

        return implode(' ', $keep);
    }

    /**
     * One pathway, whole.
     *
     * @return array<string,mixed>|null
     */
    public static function pathway(string $slug): ?array
    {
        $id = self::slugs('pathway')[$slug] ?? null;
        if ($id === null) {
            return null;
        }

        $row = self::rows('mechanisms.json', 'mechanisms')[$id] ?? null;
        $ix = self::index()['pathways'][$id] ?? null;
        if ($row === null || $ix === null) {
            return null;
        }

        $content = self::mechanism_content()[$id] ?? [];
        $systems = [];
        foreach ((array) $ix['systems'] as [$sid, $weight]) {
            $name = self::name_of('system', (string) $sid);
            if ($name !== '') {
                $systems[] = ['id' => (string) $sid, 'name' => $name, 'slug' => self::slug_of('system', (string) $sid), 'weight' => (int) $weight];
            }
        }

        $compounds = [];
        foreach ((array) $ix['compounds'] as [$cid, $st]) {
            $compounds[] = ['id' => (string) $cid, 'name' => self::name_of('compound', (string) $cid), 'slug' => self::slug_of('compound', (string) $cid), 'strength' => (int) $st];
        }

        return [
            'id'            => $id,
            'slug'          => $slug,
            'name'          => (string) $row['name'],
            'category'      => (string) ($row['category'] ?? ''),
            'plain'         => trim((string) ($row['plainEnglish'] ?? '')),
            'description'   => self::has_curation_note(trim((string) ($row['description'] ?? ''))) ? '' : trim((string) ($row['description'] ?? '')),
            'why'           => self::without_curation_notes(trim((string) ($content['whyItMatters'] ?? ''))),
            'evidence'      => (string) ($row['evidence'] ?? ''),
            'source'        => (string) ($row['evidenceSource'] ?? ''),
            'maturity'      => (string) ($row['maturity'] ?? ''),
            'citations'     => array_values((array) ($row['citations'] ?? [])),
            'systems'       => $systems,
            'compounds'     => $compounds,
            'compoundCount' => (int) $ix['compoundCount'],
            'nutrients'     => array_map(static fn ($n) => ['name' => (string) $n[0], 'strength' => (int) $n[1]], (array) ($ix['nutrients'] ?? [])),
            'foods'         => (array) $ix['foods'],
            'foodCount'     => (int) $ix['foodCount'],
            'strongFoods'   => (int) $ix['strongFoods'],
        ];
    }

    /**
     * One compound, whole.
     *
     * @return array<string,mixed>|null
     */
    public static function compound(string $slug): ?array
    {
        $id = self::slugs('compound')[$slug] ?? null;
        if ($id === null) {
            return null;
        }

        $row = self::rows('bioactives.json', 'bioactives')[$id] ?? null;
        $ix = self::index()['compounds'][$id] ?? null;
        if ($row === null || $ix === null) {
            return null;
        }

        $pathways = [];
        foreach ((array) $ix['pathways'] as [$mid, $st]) {
            $pathways[] = ['id' => (string) $mid, 'name' => self::name_of('pathway', (string) $mid), 'slug' => self::slug_of('pathway', (string) $mid), 'strength' => (int) $st];
        }

        return [
            'id'          => $id,
            'slug'        => $slug,
            'name'        => (string) $row['name'],
            'aliases'     => array_values(array_filter(array_map('strval', (array) ($row['aliases'] ?? [])))),
            'category'    => (string) ($row['category'] ?? ''),
            'subcategory' => (string) ($row['subcategory'] ?? ''),
            'plain'       => self::without_catalogue_pointers(trim((string) ($row['plainEnglish'] ?? ''))),
            'action'      => self::without_catalogue_pointers(trim((string) ($row['primaryAction'] ?? ''))),
            'description' => self::without_catalogue_pointers(trim((string) ($row['description'] ?? ''))),
            'evidence'    => (string) ($row['evidence'] ?? ''),
            'source'      => (string) ($row['evidenceSource'] ?? ''),
            'maturity'    => (string) ($row['maturity'] ?? ''),
            'citations'   => array_values((array) ($row['citations'] ?? [])),
            'pathways'    => $pathways,
            'foods'       => (array) $ix['foods'],
            'foodCount'   => (int) $ix['foodCount'],
        ];
    }

    /**
     * Compounds in the same category, as sensible "related" links.
     *
     * @return list<array{id:string,name:string,slug:string}>
     */
    public static function related_compounds(string $id, int $limit = 6): array
    {
        $ix = self::index()['compounds'];
        $mine = $ix[$id]['category'] ?? '';
        $out = [];
        foreach ($ix as $cid => $c) {
            if ($cid !== $id && $mine !== '' && ($c['category'] ?? '') === $mine) {
                $out[] = ['id' => (string) $cid, 'name' => (string) $c['name'], 'slug' => (string) $c['slug']];
            }
        }

        return array_slice($out, 0, $limit);
    }

    /**
     * The other pathways that sit in a pathway's main body system, nearest in weight first.
     *
     * @return list<array{id:string,name:string,slug:string,evidence:string}>
     */
    public static function related_pathways(string $id, int $limit = 4): array
    {
        $ix = self::index();
        $home = $ix['pathways'][$id]['systems'][0][0] ?? null;
        if ($home === null || !isset($ix['systems'][$home])) {
            return [];
        }

        $items = $ix['systems'][$home]['pathways'];
        $mine = null;
        foreach ($items as $i => [$mid]) {
            if ($mid === $id) {
                $mine = $i;
                break;
            }
        }

        $sys = null;
        foreach (self::systems() as $s) {
            if ($s['id'] === $home) {
                $sys = $s;
                break;
            }
        }
        $byId = [];
        foreach ($sys['pathways'] ?? [] as $p) {
            $byId[$p['id']] = $p;
        }

        // Neighbours in the ranked list: the ones just above and below this pathway.
        $order = [];
        foreach ($items as $i => [$mid]) {
            if ($mid !== $id) {
                $order[$mid] = $mine === null ? $i : abs($i - $mine);
            }
        }
        asort($order);

        $out = [];
        foreach (array_keys($order) as $mid) {
            $p = $byId[$mid] ?? null;
            if ($p !== null) {
                $out[] = ['id' => $mid, 'name' => $p['name'], 'slug' => $p['slug'], 'evidence' => $p['evidence']];
            }
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------
    // Drafted copy
    // ------------------------------------------------------------------

    /** @return array<string,array<string,array<string,mixed>>> */
    public static function copy(): array
    {
        if (self::$copy === null) {
            $c = self::read_json(self::copy_file());
            self::$copy = [
                'system'   => (array) ($c['systems'] ?? []),
                'pathway'  => (array) ($c['pathways'] ?? []),
                'compound' => (array) ($c['compounds'] ?? []),
            ];
        }

        return self::$copy;
    }

    /**
     * One drafted field for an entry.
     *
     * @return array{text:string,check:string} text is '' when there is none. check is the reviewer's
     *   note when the wording still needs looking at, else ''. The page shows such text to
     *   administrators only, highlighted, so nothing unchecked reaches a visitor.
     */
    public static function copy_field(string $kind, string $id, string $field): array
    {
        $entry = self::copy()[$kind][$id] ?? [];
        $text = $entry[$field] ?? '';
        $text = is_array($text) ? '' : trim((string) $text);

        return ['text' => $text, 'check' => trim((string) ($entry['check'][$field] ?? ''))];
    }

    /**
     * A drafted list for an entry (such as the tips on a system page), with the same check rule.
     *
     * @return array{items:list<string>,check:string}
     */
    public static function copy_list(string $kind, string $id, string $field): array
    {
        $entry = self::copy()[$kind][$id] ?? [];
        $items = array_values(array_filter(array_map(static fn ($v) => trim((string) $v), (array) ($entry[$field] ?? []))));

        return ['items' => $items, 'check' => trim((string) ($entry['check'][$field] ?? ''))];
    }

    /** Clears the in-memory caches (the tests change the data between checks). */
    public static function reset(): void
    {
        self::$index = null;
        self::$systems = null;
        self::$foodLinks = null;
        self::$nutrientIds = null;
        self::$copy = null;
        self::$rows = [];
        self::$slugMaps = [];
    }
}
