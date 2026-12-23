<?php

declare(strict_types=1);

namespace YourPWR\Reports;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Stylised, icon-style "avatars" for the food information popup — NOT
 * photographs (none exist in this codebase for any food; see the
 * FD093-FD120 monograph "Hero:"/"Thumbnail:" lines, which have always
 * pointed at image files that were never actually added).
 *
 * Same design language as IconLibrary (original, hand-authored, stroke-
 * based, "currentColor" so it follows the active theme automatically) —
 * just a bigger canvas (0 0 100 100) with more room for a recognisable
 * silhouette, and food-specific rather than body-system/outcome-specific.
 *
 * Practical honesty about scale: this is ~30 hand-drawn SHAPE families
 * (berry cluster, citrus, leafy green, root, fish, grain ear, etc.), not
 * 120 bespoke individual illustrations — every food maps to whichever
 * shape best represents it via FOOD_SHAPES, so visually related foods
 * (Blueberries/Cranberries/Tart Cherries, or Salmon/Trout/Tuna) share a
 * family but aren't pixel-identical to each other in a way that would
 * misrepresent them. If Simon wants fully bespoke art per food later,
 * this mapping is the one place that would need revisiting food-by-food.
 */
final class FoodAvatars
{
    private const STROKE = 'fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"';

    public static function render(string $foodId, string $class = 'pwb-food-avatar'): string
    {
        $shapeKey = self::shapeKeyFor($foodId);
        $inner = self::shapes()[$shapeKey] ?? self::shapes()['generic'];

        return '<svg class="' . htmlspecialchars($class) . '" viewBox="0 0 100 100" ' . self::STROKE . ' aria-hidden="true">' . $inner . '</svg>';
    }

    /**
     * Exposes which of the ~30 shape families a food maps to, without a
     * caller needing its own copy of the 679-row FOOD_SHAPES table. Added
     * for YourPWR_Food_Fling, 1 Oct 2026 — it draws its own filled, shaded
     * silhouette per shape family (a leafy bunch, a bean pod, a berry
     * cluster, etc.) rather than just this class's own stroke-icon, and
     * needs to know which family a given food belongs to in order to
     * pick the right one. Returns 'generic' for an unmapped id, same
     * fallback render() itself already uses.
     */
    public static function shapeKeyFor(string $foodId): string
    {
        return self::FOOD_SHAPES[$foodId] ?? 'generic';
    }

    /**
     * The drawing for each of the given shape families, for the plate's own
     * drawing code in the browser (assets/js/pwr-plate.js), which draws the
     * icons on the plate and into the downloadable image. An unmapped key
     * falls back to the generic shape, as render() does.
     *
     * @param string[] $keys shape keys, from shapeKeyFor()
     * @return array<string,string> shape key => inner SVG markup
     */
    public static function shapeMarkup(array $keys): array
    {
        $all = self::shapes();
        $out = [];

        foreach ($keys as $key) {
            $out[$key] = $all[$key] ?? $all['generic'];
        }

        return $out;
    }

    /**
     * @return array<string,string> shape key => inner SVG markup
     */
    private static function shapes(): array
    {
        return [
            // A round berry/fruit cluster of three overlapping circles with tiny stems.
            'berry' => '<circle cx="38" cy="55" r="17"/><circle cx="62" cy="55" r="17"/><circle cx="50" cy="35" r="17"/><path d="M50 18v8"/><path d="M46 18l4-6 4 6"/>',

            // A citrus half: outer circle, inner segment lines.
            'citrus' => '<circle cx="50" cy="52" r="30"/><path d="M50 22v60"/><path d="M22 52h56"/><path d="M29 31l42 42"/><path d="M71 31l-42 42"/>',

            // A pome/round fruit (apple/pear-ish) with a leaf.
            'pome' => '<path d="M50 30c16 0 26 14 26 30s-12 26-26 26-26-12-26-26 10-30 26-30Z"/><path d="M50 30v-9"/><path d="M50 22c4-6 12-6 15-2"/>',

            // A bunch of grapes / small cluster.
            'cluster' => '<circle cx="42" cy="42" r="9"/><circle cx="58" cy="42" r="9"/><circle cx="34" cy="58" r="9"/><circle cx="50" cy="58" r="9"/><circle cx="66" cy="58" r="9"/><circle cx="42" cy="74" r="9"/><circle cx="58" cy="74" r="9"/><path d="M50 28v6"/>',

            // A leafy green (spinach/kale/watercress) — a few overlapping leaf shapes on stems.
            'leafy-green' => '<path d="M50 82V45"/><path d="M50 45c-14 0-24-10-24-24 14 0 24 10 24 24Z"/><path d="M50 55c14 0 24-10 24-24-14 0-24 10-24 24Z"/>',

            // A cruciferous floret (broccoli/cauliflower-style) — a cloud of small bumps on a stem.
            'floret' => '<path d="M50 84V56"/><circle cx="50" cy="40" r="10"/><circle cx="36" cy="48" r="9"/><circle cx="64" cy="48" r="9"/><circle cx="42" cy="32" r="8"/><circle cx="58" cy="32" r="8"/>',

            // A round root vegetable (beetroot/radish) with a leafy top.
            'round-root' => '<path d="M50 46c14 0 20 12 20 24s-9 18-20 18-20-8-20-18 6-24 20-24Z"/><path d="M50 46V22"/><path d="M50 30c-5-6-13-6-17-2"/><path d="M50 30c5-6 13-6 17-2"/>',

            // A long root vegetable (carrot/parsnip) — a tapered shape with leafy top.
            'long-root' => '<path d="M50 30c10 0 14 20 8 40-3 10-8 16-8 16s-5-6-8-16c-6-20-2-40 8-40Z"/><path d="M50 30v-8"/><path d="M50 24c-4-5-11-5-14-1"/><path d="M50 24c4-5 11-5 14-1"/>',

            // A bulb (onion/garlic) with a small top shoot.
            'bulb' => '<path d="M50 40c14 0 20 14 20 26 0 12-9 18-20 18s-20-6-20-18c0-12 6-26 20-26Z"/><path d="M50 40v-14"/><path d="M44 26h12"/>',

            // A pepper/chilli — elongated curved shape with a stem.
            'pepper' => '<path d="M50 26v8"/><path d="M46 24h8"/><path d="M54 34c14 4 18 20 12 34-5 12-16 18-16 18"/><path d="M50 34c-14 4-18 20-12 34"/>',

            // A pod (peas/beans/edamame) — an elongated pod shape with visible bumps.
            'pod' => '<path d="M28 50c0-14 10-24 24-24s24 10 24 24-10 24-24 24-24-10-24-24Z" transform="rotate(-20 50 50)"/><circle cx="38" cy="46" r="5"/><circle cx="50" cy="50" r="5"/><circle cx="62" cy="54" r="5"/>',

            // A round bean/pulse.
            'bean' => '<ellipse cx="50" cy="50" rx="26" ry="18"/><path d="M50 32c-8 8-8 28 0 36"/>',

            // A grain ear (wheat/rye/rice-style) — a stalk with alternating grains.
            'grain-ear' => '<path d="M50 86V30"/><path d="M50 34l-9-6"/><path d="M50 42l9-6"/><path d="M50 50l-9-6"/><path d="M50 58l9-6"/><path d="M50 66l-9-6"/><path d="M50 74l9-6"/>',

            // A tree nut — a rounded shell shape with a seam.
            'nut' => '<path d="M50 24c16 0 24 14 24 30 0 18-11 26-24 26s-24-8-24-26c0-16 8-30 24-30Z"/><path d="M50 24v18"/><path d="M42 42c4 4 12 4 16 0"/>',

            // A scattering of small seeds.
            'seed' => '<ellipse cx="34" cy="40" rx="7" ry="10" transform="rotate(-20 34 40)"/><ellipse cx="58" cy="34" rx="7" ry="10" transform="rotate(10 58 34)"/><ellipse cx="66" cy="58" rx="7" ry="10" transform="rotate(-15 66 58)"/><ellipse cx="42" cy="64" rx="7" ry="10" transform="rotate(20 42 64)"/><ellipse cx="50" cy="48" rx="7" ry="10"/>',

            // A fish — simple body + tail + eye.
            'fish' => '<path d="M20 50c10-16 30-22 44-14 8 5 12 10 16 14-4 4-8 9-16 14-14 8-34 2-44-14Z"/><path d="M80 50l10-10v20Z"/><circle cx="34" cy="46" r="2.4" fill="currentColor" stroke="none"/>',

            // A shellfish/mollusc — a scalloped shell shape.
            'shell' => '<path d="M50 24c18 8 30 26 30 46H20c0-20 12-38 30-46Z"/><path d="M50 24v46"/><path d="M35 30c4 12 4 28 0 40"/><path d="M65 30c-4 12-4 28 0 40"/>',

            // A mushroom — cap and stem.
            'mushroom' => '<path d="M26 46c0-14 11-22 24-22s24 8 24 22H26Z"/><path d="M40 46v22a10 10 0 0 0 20 0V46"/>',

            // A drumstick / poultry.
            'poultry' => '<path d="M42 30c10-6 22-2 24 10 2 10-4 18-14 22l-8 18-10-4 6-16c-8-6-10-16-6-24 2-4 4-4 8-6Z"/>',

            // A cut of red meat — a rounded steak-like shape with marbling lines.
            'meat' => '<path d="M26 44c4-10 16-16 30-14 14 2 22 12 20 24-2 10-12 18-26 18s-26-10-24-28Z"/><path d="M36 44c6 4 8 10 6 16"/><path d="M52 42c6 4 8 12 4 18"/>',

            // An egg.
            'egg' => '<path d="M50 20c14 12 22 32 22 46a22 22 0 0 1-44 0c0-14 8-34 22-46Z"/>',

            // A wedge of cheese.
            'cheese' => '<path d="M20 70l24-42 36 20-8 22H20Z"/><circle cx="34" cy="60" r="3" fill="currentColor" stroke="none"/><circle cx="48" cy="52" r="2.4" fill="currentColor" stroke="none"/>',

            // A glass/carton of milk.
            'dairy' => '<path d="M40 24h20l4 12v40a4 4 0 0 1-4 4H40a4 4 0 0 1-4-4V36Z"/><path d="M36 44h28"/>',

            // A pot with a spoon (yoghurt/fermented pastes).
            'pot' => '<path d="M32 40h36l-4 34a6 6 0 0 1-6 6H42a6 6 0 0 1-6-6Z"/><path d="M30 40h40"/><path d="M60 30v-8"/>',

            // A tea leaf / cup with steam (beverages, hot).
            'cup' => '<path d="M28 44h36v20a14 14 0 0 1-14 14H42a14 14 0 0 1-14-14Z"/><path d="M64 48h6a8 8 0 0 1 0 16h-4"/><path d="M38 32c2-4 0-6-2-9"/><path d="M50 32c2-4 0-6-2-9"/>',

            // A herb sprig — a stem with small leaves.
            'herb' => '<path d="M50 84V32"/><path d="M50 38c-8-6-16-4-20 2 8 4 16 2 20-2Z"/><path d="M50 50c8-6 16-4 20 2-8 4-16 2-20-2Z"/><path d="M50 62c-8-6-16-4-20 2 8 4 16 2 20-2Z"/>',

            // A bottle of oil with a drop.
            'oil' => '<path d="M44 24h12v10l6 8v34a6 6 0 0 1-6 6H44a6 6 0 0 1-6-6V42l6-8Z"/><path d="M50 50a5 5 0 1 1 0 10 5 5 0 0 1 0-10Z" fill="currentColor" stroke="none"/>',

            // A frond of sea vegetable.
            'sea-vegetable' => '<path d="M50 84c-4-20 6-24 2-40-4-14 6-18 2-30"/><path d="M50 84c4-20-6-24-2-40 4-14-6-18-2-30" transform="translate(6 0)"/>',

            // A pineapple — barrel body with chevron "skin" texture and a
            // spiky leaf crown. Added 23 Sep 2026 (Simon's call): none of
            // the round-fruit families above actually read as a pineapple
            // (berry/citrus/pome/cluster are all round with a plain stem,
            // and a pineapple's whole silhouette is the tall barrel body
            // + spiky crown), so FD148 sat on the 'generic' leaf fallback
            // rather than being forced into a shape that misrepresents it.
            'pineapple' => '<path d="M32 46c0-8 8-14 18-14s18 6 18 14v32c0 10-8 16-18 16s-18-6-18-16Z"/><path d="M35 53l15 8 15-8"/><path d="M35 64l15 8 15-8"/><path d="M35 75l15 8 15-8"/><path d="M50 32V10"/><path d="M50 28l-9-12"/><path d="M50 28l9-12"/><path d="M46 30l-15-8"/><path d="M54 30l15-8"/>',

            // A generic fallback: a simple leaf.
            'generic' => '<path d="M50 82V40"/><path d="M50 40c-16 0-28-12-28-28 16 0 28 12 28 28Z"/><path d="M50 40c16 0 28-12 28-28-16 0-28 12-28 28Z"/>',
        ];
    }

    /**
     * Every food (FD001-FD120) mapped to its closest-fit shape family.
     * See the class docblock for why this is a many-to-one mapping rather
     * than 120 unique drawings.
     *
     * @var array<string,string>
     */
    private const FOOD_SHAPES = [
        'FD001' => 'grain-ear', // Oats
        'FD002' => 'berry', // Blueberries
        'FD003' => 'berry', // Blackberries
        'FD004' => 'berry', // Strawberries
        'FD005' => 'berry', // Raspberries
        'FD006' => 'leafy-green', // Spinach
        'FD007' => 'leafy-green', // Kale
        'FD008' => 'leafy-green', // Watercress
        'FD009' => 'leafy-green', // Swiss Chard
        'FD010' => 'floret', // Broccoli
        'FD011' => 'floret', // Brussels Sprouts
        'FD012' => 'floret', // Cauliflower
        'FD013' => 'round-root', // Cabbage
        'FD014' => 'bean', // Lentils
        'FD015' => 'bean', // Chickpeas
        'FD016' => 'bean', // Black Beans
        'FD017' => 'bean', // Kidney Beans
        'FD018' => 'nut', // Walnuts
        'FD019' => 'nut', // Almonds
        'FD020' => 'seed', // Pumpkin Seeds
        'FD021' => 'seed', // Chia Seeds
        'FD022' => 'seed', // Flaxseed
        'FD023' => 'nut', // Brazil Nuts
        'FD024' => 'oil', // Extra Virgin Olive Oil
        'FD025' => 'bulb', // Garlic
        'FD026' => 'bulb', // Onions
        'FD027' => 'round-root', // Tomatoes
        'FD028' => 'pome', // Avocados
        'FD029' => 'mushroom', // Mushrooms
        'FD030' => 'fish', // Salmon
        'FD031' => 'fish', // Sardines
        'FD032' => 'fish', // Mackerel
        'FD033' => 'fish', // Herring
        'FD034' => 'cup', // Kefir
        'FD035' => 'pot', // Live Yoghurt
        'FD036' => 'leafy-green', // Sauerkraut
        'FD037' => 'leafy-green', // Kimchi
        'FD038' => 'long-root', // Turmeric
        'FD039' => 'long-root', // Ginger
        'FD040' => 'herb', // Cinnamon
        'FD041' => 'herb', // Rosemary
        'FD042' => 'herb', // Oregano
        'FD043' => 'cup', // Green Tea
        'FD044' => 'cup', // Black Tea
        'FD045' => 'cup', // Coffee
        'FD046' => 'cup', // Cocoa
        'FD047' => 'berry', // Olives
        'FD048' => 'long-root', // Chicory Root
        'FD049' => 'sea-vegetable', // Spirulina
        'FD050' => 'round-root', // Beetroot
        'FD051' => 'berry', // Schisandra
        'FD052' => 'long-root', // Rhodiola Root
        'FD053' => 'long-root', // Carrots
        'FD054' => 'citrus', // Grapefruit
        'FD055' => 'seed', // Black Pepper
        'FD056' => 'pepper', // Chilli Peppers
        'FD057' => 'cluster', // Grapes
        'FD058' => 'citrus', // Oranges
        'FD059' => 'citrus', // Lemons
        'FD060' => 'citrus', // Mandarins
        'FD061' => 'egg', // Eggs
        'FD062' => 'citrus', // Pomegranate
        'FD063' => 'sea-vegetable', // Seaweed
        'FD064' => 'floret', // Artichoke
        'FD065' => 'seed', // Sesame Seeds
        'FD066' => 'oil', // Sesame Oil
        'FD067' => 'bean', // Soybeans
        'FD068' => 'bean', // Tofu
        'FD069' => 'bean', // Tempeh
        'FD070' => 'poultry', // Chicken Breast
        'FD071' => 'poultry', // Turkey
        'FD072' => 'meat', // Lean Beef
        'FD073' => 'dairy', // Milk
        'FD074' => 'cheese', // Cheddar Cheese
        'FD075' => 'pot', // Cottage Cheese
        'FD076' => 'dairy', // Oat Milk
        'FD077' => 'dairy', // Almond Milk
        'FD078' => 'dairy', // Soy Milk
        'FD079' => 'grain-ear', // Brown Rice
        'FD080' => 'grain-ear', // Quinoa
        'FD081' => 'grain-ear', // Barley
        'FD082' => 'grain-ear', // Buckwheat
        'FD083' => 'nut', // Peanuts
        'FD084' => 'pome', // Apples
        'FD085' => 'pome', // Bananas
        'FD086' => 'pome', // Pears
        'FD087' => 'pome', // Mango
        'FD088' => 'long-root', // Sweet Potato
        'FD089' => 'round-root', // Potato
        'FD090' => 'pepper', // Bell Peppers
        'FD091' => 'long-root', // Cucumber
        'FD092' => 'pod', // Peas
        'FD093' => 'berry', // Tart Cherries
        'FD094' => 'pome', // Kiwi
        'FD095' => 'berry', // Cranberries
        'FD096' => 'pod', // Dates
        'FD097' => 'pome', // Figs
        'FD098' => 'long-root', // Asparagus
        'FD099' => 'bulb', // Leeks
        'FD100' => 'long-root', // Celery
        'FD101' => 'round-root', // Radishes
        'FD102' => 'round-root', // Pumpkin
        'FD103' => 'fish', // Tuna
        'FD104' => 'fish', // Trout
        'FD105' => 'shell', // Oysters
        'FD106' => 'mushroom', // Shiitake
        'FD107' => 'mushroom', // Reishi
        'FD108' => 'pod', // Edamame
        'FD109' => 'bean', // Split Peas
        'FD110' => 'grain-ear', // Rye
        'FD111' => 'grain-ear', // Millet
        'FD112' => 'nut', // Cashews
        'FD113' => 'nut', // Pistachios
        'FD114' => 'seed', // Hemp Seeds
        'FD115' => 'seed', // Fenugreek
        'FD116' => 'herb', // Parsley
        'FD117' => 'pepper', // Cayenne Pepper
        'FD118' => 'pot', // Miso
        'FD119' => 'mushroom', // Lion's Mane
        'FD120' => 'oil', // Coconut Oil
        'FD121' => 'fish', // Cod
        'FD122' => 'shell', // Prawns
        'FD123' => 'fish', // Anchovies
        'FD124' => 'fish', // Halibut
        'FD125' => 'poultry', // Duck
        'FD126' => 'meat', // Pork Loin
        'FD127' => 'meat', // Liver (Beef)
        'FD128' => 'pot', // Greek Yoghurt
        'FD129' => 'cheese', // Feta Cheese
        'FD130' => 'cheese', // Parmesan Cheese
        'FD131' => 'sea-vegetable', // Nori
        'FD132' => 'sea-vegetable', // Chlorella
        'FD133' => 'cup', // Kombucha
        'FD134' => 'cup', // Bone Broth
        'FD135' => 'bean', // Natto
        'FD136' => 'dairy', // Coconut Milk
        'FD137' => 'dairy', // Cashew Milk
        'FD138' => 'seed', // Cardamom
        'FD139' => 'seed', // Fennel Seeds
        'FD140' => 'herb', // Mint
        'FD141' => 'seed', // Cloves
        'FD142' => 'pod', // Okra
        'FD143' => 'long-root', // Courgette
        'FD144' => 'bulb', // Fennel Bulb
        'FD145' => 'leafy-green', // Bok Choy
        'FD146' => 'pod', // Green Beans
        'FD147' => 'pome', // Papaya
        'FD148' => 'pineapple', // Pineapple
        'FD149' => 'berry', // Passionfruit
        'FD150' => 'nut', // Macadamia Nuts
        'FD151' => 'seed', // Sunflower Seeds
        'FD152' => 'grain-ear', // Spelt
        'FD153' => 'egg', // Egg Whites
        'FD154' => 'leafy-green', // Wheatgrass
        'FD155' => 'leafy-green', // Moringa
        'FD156' => 'sea-vegetable', // Kelp
        'FD157' => 'sea-vegetable', // Wakame
        'FD158' => 'oil', // Avocado Oil
        'FD159' => 'oil', // Ghee
        'FD160' => 'cheese', // Butter — a solid block shape, closer to the cheese family than a liquid dairy shape
        'FD161' => 'cheese', // Ricotta Cheese
        'FD162' => 'dairy', // Rice Milk
        'FD163' => 'cup', // Chamomile Tea
        'FD164' => 'cup', // Rooibos Tea
        'FD165' => 'meat', // Lamb
        'FD166' => 'meat', // Venison
        'FD167' => 'meat', // Chicken Liver
        'FD168' => 'shell', // Crab
        'FD169' => 'shell', // Scallops
        'FD170' => 'shell', // Mussels
        'FD171' => 'shell', // Squid — no dedicated cephalopod shape; closest tracked seafood-non-fish family
        'FD172' => 'pome', // Watermelon
        'FD173' => 'pome', // Guava
        'FD174' => 'berry', // Apricots
        'FD175' => 'berry', // Plums
        'FD176' => 'round-root', // Turnips
        'FD177' => 'long-root', // Parsnips
        'FD178' => 'round-root', // Swede
        'FD179' => 'grain-ear', // Farro
        'FD180' => 'grain-ear', // Amaranth
        'FD181' => 'nut', // Pine Nuts
        'FD182' => 'herb', // Basil
        'FD183' => 'herb', // Thyme
        'FD184' => 'meat', // Goat
        'FD185' => 'meat', // Rabbit
        'FD186' => 'poultry', // Quail
        'FD187' => 'egg', // Duck Eggs
        'FD188' => 'fish', // Haddock
        'FD189' => 'fish', // Plaice
        'FD190' => 'fish', // Sea Bass
        'FD191' => 'fish', // Sea Bream
        'FD192' => 'fish', // Swordfish
        'FD193' => 'bean', // Mung Beans
        'FD194' => 'bean', // Fava Beans
        'FD195' => 'bean', // Black-Eyed Peas
        'FD196' => 'bean', // Pinto Beans
        'FD197' => 'bean', // Cannellini Beans
        'FD198' => 'bean', // Lima Beans
        'FD199' => 'nut', // Chestnuts
        'FD200' => 'nut', // Pecans
        'FD201' => 'cheese', // Mozzarella Cheese
        'FD202' => 'cheese', // Halloumi Cheese
        'FD203' => 'pot', // Quark
        'FD204' => 'cup', // Buttermilk
        'FD205' => 'dairy', // Hemp Milk
        'FD206' => 'long-root', // Maca
        'FD207' => 'berry', // Goji Berries
        'FD208' => 'pepper', // Aubergine
        'FD209' => 'round-root', // Butternut Squash
        'FD210' => 'leafy-green', // Rocket
        'FD211' => 'round-root', // Radicchio
        'FD212' => 'round-root', // Kohlrabi
        'FD213' => 'leafy-green', // Romaine Lettuce
        'FD214' => 'berry', // Nectarines
        'FD215' => 'berry', // Cherries
        'FD216' => 'pome', // Persimmon
        'FD217' => 'berry', // Lychee
        'FD218' => 'berry', // Elderberries
        'FD219' => 'berry', // Blackcurrants
        'FD220' => 'pod', // Adzuki Beans
        'FD221' => 'grain-ear', // Bulgur Wheat
        'FD222' => 'grain-ear', // Wild Rice
        'FD223' => 'grain-ear', // Teff
        'FD224' => 'nut', // Hazelnuts
        'FD225' => 'seed', // Poppy Seeds
        'FD226' => 'seed', // Nutmeg
        'FD227' => 'herb', // Saffron
        'FD228' => 'pepper', // Paprika
        'FD229' => 'herb', // Dill
        'FD230' => 'herb', // Sage
        'FD231' => 'pot', // Skyr
        'FD232' => 'shell', // Lobster
        'FD233' => 'shell', // Clams
        'FD234' => 'shell', // Octopus
        'FD235' => 'fish', // Monkfish
        'FD236' => 'meat', // Bison
        'FD237' => 'meat', // Veal
        'FD238' => 'round-root', // Celeriac
        'FD239' => 'long-root', // Samphire
        'FD240' => 'bulb', // Spring Onions
        'FD241' => 'long-root', // Rhubarb
        'FD242' => 'pome', // Quince
        'FD243' => 'pome', // Star Fruit
        'FD244' => 'pome', // Dragon Fruit
        'FD245' => 'berry', // Redcurrants
        'FD246' => 'grain-ear', // Polenta
        'FD247' => 'grain-ear', // Sorghum
        'FD248' => 'grain-ear', // Freekeh
        'FD249' => 'nut', // Tiger Nuts
        'FD250' => 'seed', // Star Anise
        'FD251' => 'seed', // Allspice
        'FD252' => 'herb', // Vanilla
        'FD253' => 'seed', // Mustard Seeds
        'FD254' => 'cup', // Oat Cream
        'FD255' => 'sea-vegetable', // Dulse
        'FD256' => 'long-root', // Jerusalem Artichoke
        'FD257' => 'leafy-green', // Mustard Greens
        'FD258' => 'leafy-green', // Collard Greens
        'FD259' => 'herb', // Chives
        'FD260' => 'herb', // Bay Leaves
        'FD261' => 'seed', // Cumin
        'FD262' => 'seed', // Coriander Seeds
        'FD263' => 'herb', // Tarragon
        'FD264' => 'pome', // Loquat
        'FD265' => 'berry', // Mulberries
        'FD266' => 'berry', // Physalis
        'FD267' => 'berry', // Prunes
        'FD268' => 'cluster', // Sultanas
        'FD269' => 'grain-ear', // Couscous
        'FD270' => 'grain-ear', // Semolina
        'FD271' => 'bean', // Black Soybeans
        'FD272' => 'bean', // Borlotti Beans
        'FD273' => 'cheese', // Paneer
        'FD274' => 'pot', // Mascarpone
        'FD275' => 'pot', // Clotted Cream
        'FD276' => 'fish', // Whitebait
        'FD277' => 'fish', // Eel
        'FD278' => 'cup', // Matcha
        'FD279' => 'cup', // Hibiscus Tea
        'FD280' => 'grain-ear', // Sweetcorn
        'FD281' => 'pome', // Jackfruit
        'FD282' => 'pome', // Custard Apple
        'FD283' => 'grain-ear', // Kamut
        'FD284' => 'grain-ear', // Sourdough Bread
        'FD285' => 'nut', // Peanut Butter
        'FD286' => 'meat', // Ostrich
        'FD287' => 'meat', // Chorizo
        'FD288' => 'meat', // Prosciutto
        'FD289' => 'egg', // Caviar
        'FD290' => 'pot', // Labneh
        'FD291' => 'dairy', // Pea Milk
        'FD292' => 'long-root', // Wasabi
        'FD293' => 'long-root', // Horseradish
        'FD294' => 'seed', // Sumac
        'FD295' => 'herb', // Curry Leaves
        'FD296' => 'sea-vegetable', // Agar Agar
        'FD297' => 'pot', // Gochujang
        'FD298' => 'cup', // Peppermint Tea
        'FD299' => 'long-root', // Yam
        'FD300' => 'citrus', // Pomelo

        // FD301-FD664: added to close the gap where 360 foods had no
        // FOOD_SHAPES entry and were silently falling back to 'generic'
        // (a plain leaf), including ~99 animal-product foods that looked
        // wrong next to a leaf icon (e.g. FD592 Biltong, FD593 Bresaola).
        'FD301' => 'sea-vegetable', // Hijiki
        'FD302' => 'sea-vegetable', // Sea Lettuce
        'FD303' => 'sea-vegetable', // Irish Moss
        'FD304' => 'seed', // Bee Pollen
        'FD305' => 'long-root', // Ashwagandha
        'FD306' => 'leafy-green', // Barley Grass
        'FD307' => 'oil', // Flaxseed Oil
        'FD308' => 'oil', // Rapeseed Oil
        'FD309' => 'oil', // MCT Oil
        'FD310' => 'oil', // Sunflower Oil
        'FD311' => 'egg', // Quail Eggs
        'FD312' => 'dairy', // Quinoa Milk
        'FD313' => 'bean', // Aquafaba
        'FD314' => 'cup', // White Tea
        'FD315' => 'cup', // Oolong Tea
        'FD316' => 'cup', // Yerba Mate
        'FD317' => 'cup', // Coconut Water
        'FD318' => 'dairy', // Goat's Milk
        'FD319' => 'cheese', // Brie
        'FD320' => 'cheese', // Blue Cheese
        'FD321' => 'cup', // Kvass
        'FD322' => 'cup', // Water Kefir
        'FD323' => 'fish', // Tilapia
        'FD324' => 'fish', // Snapper
        'FD325' => 'fish', // Arctic Char
        'FD326' => 'shell', // Cockles
        'FD327' => 'shell', // Langoustine
        'FD328' => 'meat', // Beef Heart
        'FD329' => 'meat', // Beef Kidney
        'FD330' => 'poultry', // Goose
        'FD331' => 'poultry', // Guinea Fowl
        'FD332' => 'grain-ear', // Black Rice
        'FD333' => 'grain-ear', // Wheat Bran
        'FD334' => 'grain-ear', // Wheat Germ
        'FD335' => 'grain-ear', // Job's Tears
        'FD336' => 'long-root', // Daikon Radish
        'FD337' => 'round-root', // Napa Cabbage
        'FD338' => 'round-root', // Water Chestnuts
        'FD339' => 'long-root', // Cassava
        'FD340' => 'leafy-green', // Purslane
        'FD341' => 'pome', // Cantaloupe
        'FD342' => 'pome', // Honeydew Melon
        'FD343' => 'citrus', // Kumquat
        'FD344' => 'pod', // Tamarind
        'FD345' => 'berry', // Jujube
        'FD346' => 'herb', // Lemongrass
        'FD347' => 'long-root', // Galangal
        'FD348' => 'berry', // Juniper Berries
        'FD349' => 'herb', // Marjoram
        'FD350' => 'seed', // Caraway Seeds
        'FD351' => 'egg', // Goose Eggs
        'FD352' => 'egg', // Century Egg
        'FD354' => 'mushroom', // Chaga Mushroom
        'FD356' => 'pod', // Baobab Powder
        'FD357' => 'oil', // Walnut Oil
        'FD358' => 'oil', // Cod Liver Oil
        'FD359' => 'oil', // Grapeseed Oil
        'FD360' => 'sea-vegetable', // Bladderwrack
        'FD361' => 'sea-vegetable', // Sea Grapes
        'FD363' => 'pot', // Doenjang
        'FD364' => 'cup', // Tepache
        'FD365' => 'dairy', // Tigernut Milk
        'FD366' => 'grain-ear', // Seitan
        'FD368' => 'bean', // Urad Dal
        'FD369' => 'pod', // Yardlong Beans
        'FD370' => 'nut', // Bambara Groundnut
        'FD371' => 'cheese', // Gruyere Cheese
        'FD372' => 'cheese', // Camembert
        'FD373' => 'cheese', // Gouda
        'FD374' => 'seed', // Nigella Seeds
        'FD375' => 'seed', // Perilla Seeds
        'FD376' => 'nut', // Candlenuts
        'FD377' => 'poultry', // Partridge
        'FD378' => 'meat', // Wild Boar
        'FD379' => 'egg', // Turkey Eggs
        'FD380' => 'sea-vegetable', // Mozuku
        'FD381' => 'sea-vegetable', // Ogonori
        'FD382' => 'oil', // Peanut Oil
        'FD383' => 'oil', // Palm Oil
        'FD384' => 'oil', // Pumpkin Seed Oil
        'FD385' => 'mushroom', // Cordyceps
        'FD386' => 'sea-vegetable', // Blue-Green Algae (AFA)
        'FD387' => 'grain-ear', // Injera
        'FD388' => 'pot', // Doubanjiang
        'FD389' => 'pot', // Nata de Coco
        'FD390' => 'dairy', // Walnut Milk
        'FD391' => 'dairy', // Macadamia Milk
        'FD392' => 'cup', // Barley Tea
        'FD393' => 'bean', // Lupini Beans
        'FD394' => 'bean', // Pigeon Peas
        'FD395' => 'pod', // Winged Beans
        'FD396' => 'cheese', // Provolone
        'FD397' => 'seed', // Watermelon Seeds
        'FD398' => 'poultry', // Pheasant
        'FD399' => 'meat', // Emu
        'FD400' => 'grain-ear', // Fonio
        'FD401' => 'grain-ear', // Triticale
        'FD402' => 'fish', // Pollock
        'FD403' => 'fish', // Turbot
        'FD404' => 'seed', // Asafoetida
        'FD405' => 'seed', // Sichuan Pepper
        'FD406' => 'pome', // Medlar
        'FD407' => 'pome', // Feijoa
        'FD408' => 'long-root', // Salsify
        'FD409' => 'pome', // Chayote
        'FD410' => 'egg', // Pheasant Eggs
        'FD411' => 'long-root', // Astragalus Root
        'FD412' => 'berry', // Camu Camu Powder
        'FD413' => 'berry', // Acai Berry Powder
        'FD414' => 'sea-vegetable', // Sea Spaghetti
        'FD415' => 'sea-vegetable', // Channelled Wrack
        'FD416' => 'oil', // Rice Bran Oil
        'FD417' => 'oil', // Camelina Oil
        'FD418' => 'oil', // Fish Sauce
        'FD419' => 'cup', // Amazake
        'FD420' => 'pot', // Coconut Yoghurt
        'FD421' => 'cup', // Dandelion Root Coffee
        'FD422' => 'cup', // Tulsi Tea
        'FD423' => 'bean', // Moth Beans
        'FD424' => 'bean', // Rice Beans
        'FD425' => 'cheese', // Emmental Cheese
        'FD426' => 'cheese', // Stracciatella Cheese
        'FD427' => 'seed', // Lotus Seeds
        'FD428' => 'nut', // Ginkgo Nuts
        'FD429' => 'poultry', // Squab (Pigeon)
        'FD430' => 'meat', // Kangaroo
        'FD431' => 'grain-ear', // Einkorn Wheat
        'FD432' => 'grain-ear', // Kaniwa
        'FD433' => 'fish', // Sablefish
        'FD434' => 'fish', // Barramundi
        'FD435' => 'seed', // Long Pepper
        'FD436' => 'seed', // Grains of Paradise
        'FD437' => 'citrus', // Ugli Fruit
        'FD438' => 'pod', // Ackee
        'FD439' => 'round-root', // Taro
        'FD440' => 'round-root', // Malanga
        'FD441' => 'egg', // Emu Eggs
        'FD442' => 'leafy-green', // Nettle Leaf
        'FD443' => 'sea-vegetable', // Arame
        'FD444' => 'oil', // Safflower Oil
        'FD445' => 'oil', // Corn Oil
        'FD446' => 'oil', // Apple Cider Vinegar
        'FD447' => 'cup', // Kanji
        'FD448' => 'dairy', // Coconut Cream
        'FD449' => 'cup', // Lemon Balm Tea
        'FD450' => 'cheese', // Cream Cheese
        'FD451' => 'cheese', // Burrata
        'FD452' => 'nut', // Almond Butter
        'FD453' => 'nut', // Cashew Butter
        'FD454' => 'meat', // Elk
        'FD455' => 'poultry', // Grouse
        'FD456' => 'grain-ear', // Emmer Wheat
        'FD457' => 'grain-ear', // Camargue Red Rice
        'FD458' => 'fish', // Grouper
        'FD459' => 'fish', // John Dory
        'FD460' => 'herb', // Epazote
        'FD461' => 'herb', // Lovage
        'FD462' => 'berry', // Rambutan
        'FD463' => 'berry', // Salak (Snake Fruit)
        'FD464' => 'long-root', // Yacon
        'FD465' => 'round-root', // Jicama
        'FD466' => 'egg', // Salted Duck Eggs
        'FD467' => 'pot', // Bee Propolis
        'FD468' => 'pot', // Royal Jelly
        'FD469' => 'sea-vegetable', // Bull Kelp
        'FD470' => 'oil', // Hemp Seed Oil
        'FD471' => 'oil', // Argan Oil
        'FD472' => 'cup', // Rejuvelac
        'FD473' => 'dairy', // Hazelnut Milk
        'FD474' => 'dairy', // Brazil Nut Milk
        'FD475' => 'cup', // Butterfly Pea Flower Tea
        'FD476' => 'cup', // Lemon Verbena Tea
        'FD477' => 'bean', // Velvet Beans
        'FD478' => 'bean', // Horse Gram
        'FD479' => 'cheese', // Queso Fresco
        'FD480' => 'pot', // Kefir Cheese
        'FD481' => 'nut', // Baru Nuts
        'FD482' => 'nut', // Pili Nuts
        'FD483' => 'meat', // Camel Meat
        'FD484' => 'meat', // Alligator
        'FD485' => 'grain-ear', // Purple Corn
        'FD486' => 'grain-ear', // Popcorn
        'FD487' => 'fish', // Whiting
        'FD488' => 'fish', // Dab
        'FD489' => 'long-root', // Angelica Root
        'FD490' => 'leafy-green', // Sorrel
        'FD491' => 'berry', // Longan
        'FD492' => 'pome', // Soursop
        'FD493' => 'leafy-green', // Sea Kale
        'FD494' => 'floret', // Romanesco
        'FD495' => 'egg', // Gull Eggs
        'FD496' => 'berry', // Triphala
        'FD497' => 'sea-vegetable', // Codium (Sea Fingers)
        'FD498' => 'dairy', // Sunflower Seed Milk
        'FD499' => 'citrus', // Preserved Lemons
        'FD500' => 'oil', // Tea Seed Oil (Camellia Oil)
        'FD501' => 'cup', // Chrysanthemum Tea
        'FD502' => 'bean', // Tepary Beans
        'FD503' => 'pod', // Guar Beans (Cluster Beans)
        'FD504' => 'cheese', // Manchego Cheese
        'FD505' => 'cheese', // Roquefort
        'FD506' => 'seed', // Sacha Inchi Seeds
        'FD507' => 'nut', // Hickory Nuts
        'FD508' => 'meat', // Mutton
        'FD509' => 'poultry', // Capon
        'FD510' => 'grain-ear', // Hominy
        'FD511' => 'fish', // Hake
        'FD512' => 'fish', // Gurnard
        'FD513' => 'herb', // Hyssop
        'FD514' => 'herb', // Winter Savory
        'FD515' => 'pome', // Cherimoya
        'FD516' => 'pome', // Mangosteen
        'FD517' => 'floret', // Broccolini
        'FD518' => 'round-root', // Tomatillo
        'FD519' => 'egg', // Ostrich Eggs
        'FD520' => 'seed', // Milk Thistle Seed
        'FD521' => 'sea-vegetable', // Funori
        'FD522' => 'dairy', // Chestnut Milk
        'FD523' => 'leafy-green', // Curtido
        'FD524' => 'cheese', // Beef Tallow
        'FD525' => 'cup', // Pu-erh Tea
        'FD526' => 'bean', // Scarlet Runner Beans
        'FD527' => 'bean', // Marrowfat Peas
        'FD528' => 'cheese', // Cotija Cheese
        'FD529' => 'cheese', // Taleggio
        'FD530' => 'nut', // Beechnuts
        'FD531' => 'nut', // Water Caltrop (Ling Nut)
        'FD532' => 'meat', // Yak Meat
        'FD533' => 'meat', // Springbok
        'FD534' => 'grain-ear', // Basmati Rice
        'FD535' => 'grain-ear', // Jasmine Rice
        'FD536' => 'fish', // Skate
        'FD537' => 'fish', // Dover Sole
        'FD538' => 'herb', // Sweet Cicely
        'FD539' => 'herb', // Borage
        'FD540' => 'berry', // Miracle Fruit
        'FD541' => 'pome', // Durian
        'FD542' => 'leafy-green', // Fiddlehead Ferns
        'FD543' => 'leafy-green', // Good King Henry
        'FD544' => 'long-root', // Ginseng Root
        'FD545' => 'long-root', // Eleuthero (Siberian Ginseng)
        'FD546' => 'sea-vegetable', // Laverbread
        'FD547' => 'dairy', // Pistachio Milk
        'FD548' => 'oil', // Rice Vinegar
        'FD549' => 'pot', // Tempoyak
        'FD550' => 'oil', // Mustard Oil
        'FD551' => 'cup', // Horchata
        'FD552' => 'pod', // Sugar Snap Peas
        'FD553' => 'bean', // Chana Dal
        'FD554' => 'pot', // Fromage Frais
        'FD555' => 'pot', // Crème Fraîche
        'FD556' => 'seed', // Pumpkin Seed Butter
        'FD557' => 'seed', // Sunflower Seed Butter
        'FD558' => 'meat', // Reindeer Meat
        'FD559' => 'meat', // Duck Liver
        'FD560' => 'fish', // Basa (Pangasius)
        'FD561' => 'fish', // Catfish
        'FD562' => 'herb', // Kaffir Lime Leaves
        'FD563' => 'herb', // Pandan Leaf
        'FD564' => 'citrus', // Lulo (Naranjilla)
        'FD565' => 'pome', // Sapodilla
        'FD566' => 'floret', // Chinese Broccoli (Gai Lan)
        'FD567' => 'long-root', // Bitter Melon (Bitter Gourd)
        'FD568' => 'round-root', // Kabocha Squash
        'FD569' => 'leafy-green', // Nopal Cactus Pads
        'FD570' => 'mushroom', // Porcini Mushroom
        'FD571' => 'mushroom', // Matsutake Mushroom
        'FD572' => 'mushroom', // Enoki Mushroom
        'FD573' => 'mushroom', // Wood Ear Mushroom
        'FD574' => 'berry', // Sea Buckthorn Berries
        'FD575' => 'pome', // White Sapote
        'FD576' => 'pome', // Pawpaw (American)
        'FD577' => 'berry', // Quandong (Native Peach)
        'FD578' => 'berry', // Damson Plums
        'FD579' => 'pome', // Black Sapote (Chocolate Pudding Fruit)
        'FD580' => 'pome', // Lucuma
        'FD581' => 'pome', // Noni Fruit
        'FD582' => 'bean', // Grass Pea
        'FD583' => 'bean', // Marama Bean
        'FD584' => 'seed', // Cubeb Pepper
        'FD585' => 'seed', // Mahlab
        'FD586' => 'seed', // Tonka Bean
        'FD587' => 'shell', // Sea Urchin (Uni)
        'FD588' => 'shell', // Abalone
        'FD589' => 'shell', // Sea Cucumber
        'FD590' => 'shell', // Geoduck
        'FD591' => 'shell', // Periwinkles
        'FD592' => 'meat', // Biltong
        'FD593' => 'meat', // Bresaola
        'FD594' => 'meat', // Guanciale
        'FD595' => 'long-root', // Konjac (Konnyaku)
        'FD596' => 'mushroom', // Maitake Mushroom
        'FD597' => 'mushroom', // Turkey Tail Mushroom
        'FD598' => 'sea-vegetable', // Euglena
        'FD599' => 'citrus', // Finger Lime
        'FD600' => 'berry', // Davidson's Plum
        'FD601' => 'berry', // Kakadu Plum
        'FD602' => 'berry', // Muntries
        'FD603' => 'pepper', // Gochugaru
        'FD604' => 'pepper', // Aleppo Pepper
        'FD605' => 'herb', // Za'atar
        'FD606' => 'seed', // Wattleseed
        'FD607' => 'seed', // Native Pepperberry (Akudjura)
        'FD608' => 'pod', // Carob
        'FD609' => 'egg', // Lumpfish Roe
        'FD610' => 'egg', // Tobiko
        'FD611' => 'egg', // Ikura
        'FD612' => 'egg', // Bottarga
        'FD613' => 'pot', // Shrimp Paste (Belachan)
        'FD614' => 'egg', // Guinea Fowl Eggs
        'FD615' => 'berry', // Umeboshi
        'FD616' => 'leafy-green', // Gundruk
        'FD617' => 'oil', // Soy Sauce
        'FD618' => 'pot', // Marmite
        'FD619' => 'seed', // Nutritional Yeast
        'FD620' => 'bulb', // Black Garlic
        'FD621' => 'cup', // Coconut Kefir
        'FD622' => 'oil', // Perilla Oil
        'FD623' => 'oil', // Black Seed Oil (Nigella Oil)
        'FD624' => 'oil', // Evening Primrose Oil
        'FD625' => 'oil', // Borage Seed Oil
        'FD626' => 'oil', // Wheat Germ Oil
        'FD627' => 'cheese', // Cashew Cheese
        'FD628' => 'pot', // Almond Yoghurt
        'FD629' => 'sea-vegetable', // Kombu
        'FD630' => 'cup', // Guayusa
        'FD631' => 'grain-ear', // Foxtail Millet
        'FD632' => 'grain-ear', // Finger Millet (Ragi)
        'FD633' => 'bean', // Puy Lentils
        'FD634' => 'bean', // Beluga Lentils
        'FD635' => 'bean', // Yellow Split Peas
        'FD636' => 'seed', // Celery Seeds
        'FD637' => 'nut', // Kola Nut
        'FD638' => 'nut', // Black Walnuts
        'FD639' => 'meat', // Bone Marrow
        'FD640' => 'meat', // Tripe
        'FD641' => 'meat', // Sweetbreads
        'FD642' => 'meat', // Black Pudding
        'FD643' => 'meat', // Haggis
        'FD644' => 'dairy', // Sheep's Milk
        'FD645' => 'dairy', // Buffalo Milk
        'FD646' => 'cheese', // Gorgonzola
        'FD647' => 'cheese', // Stilton
        'FD648' => 'cheese', // Pecorino
        'FD649' => 'cheese', // Boursin
        'FD650' => 'cheese', // Neufchâtel
        'FD651' => 'cup', // Lassi
        'FD652' => 'cup', // Chaas
        'FD653' => 'mushroom', // Mycoprotein
        'FD654' => 'bean', // Textured Vegetable Protein (TVP)
        'FD655' => 'bean', // Pea Protein
        'FD656' => 'grain-ear', // Vital Wheat Gluten
        'FD657' => 'seed', // Coconut Bacon
        'FD658' => 'fish', // Red Salmon (Sockeye)
        'FD659' => 'long-root', // Valerian Root
        'FD660' => 'herb', // Passionflower
        'FD661' => 'cluster', // Hops
        'FD662' => 'poultry', // Chicken Feet
        'FD663' => 'meat', // Pork Trotters
        'FD664' => 'fish', // Salmon Skin

        // FD665-FD683: added after the 30 Sep 2026 QA pass flagged these 19
        // foods were falling back to 'generic' (a plain leaf) because they
        // were added to foods.json after the FD301-FD664 pass above.
        'FD665' => 'mushroom', // King Trumpet Mushroom
        'FD666' => 'mushroom', // Chanterelle Mushroom
        'FD667' => 'mushroom', // Morel Mushroom
        'FD668' => 'mushroom', // Black Trumpet Mushroom
        'FD669' => 'mushroom', // Beech Mushroom
        'FD670' => 'mushroom', // Tremella Mushroom
        'FD671' => 'mushroom', // Cauliflower Mushroom
        'FD672' => 'mushroom', // Agaricus Blazei Mushroom
        'FD673' => 'sea-vegetable', // Astaxanthin Algae
        'FD674' => 'oil', // Algal DHA Oil
        'FD675' => 'berry', // Amla (Indian Gooseberry)
        'FD676' => 'seed', // Kokum
        'FD677' => 'citrus', // Loomi (Persian Black Lime)
        'FD678' => 'bean', // Douchi (Fermented Black Beans)
        'FD679' => 'bean', // Iru (Dawadawa / Fermented Locust Bean)
        'FD680' => 'cup', // Pulque
        'FD681' => 'seed', // Camelina Seeds (Gold of Pleasure)
        'FD682' => 'seed', // Grains of Selim (African Pepper)
        'FD683' => 'herb', // Fenugreek Leaves (Methi)
        'FD684' => 'berry', // Lingonberries
        'FD685' => 'berry', // Bilberries
        'FD686' => 'berry', // Gooseberries
        'FD687' => 'citrus', // Limes
        'FD688' => 'berry', // Rosehips
        'FD689' => 'leafy-green', // Dandelion Leaves
        'FD690' => 'seed', // Tahini
        'FD691' => 'leafy-green', // Spring Greens
        'FD692' => 'meat', // Oxtail
        'FD693' => 'meat', // Ham Hock
        'FD694' => 'pot', // Gelatine
    ];
}
