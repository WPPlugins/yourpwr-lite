<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * A thin wrapper around the vendored kazuhikoarase/qrcode-generator
 * library (vendor/qrcode-generator/qrcode.php — MIT licensed, single
 * file, no Composer/Imagick/network dependency, same "just copy the file
 * in" vendoring approach already used for Dompdf — see vendor/autoload.php's
 * own docblock for why that's the house style here).
 *
 * Used for exactly one thing: encoding a report's own permanent
 * /yourpwr/r/{guid}/ URL as a scannable QR code, for the PDF (see
 * YourPWR_Pdf_Renderer) and the notification email (see YourPWR_Report_Mailer),
 * always alongside the plain text URL, never instead of it.
 */
class YourPWR_Qr_Code
{
    /**
     * Renders a QR code encoding $data as a self-contained inline SVG
     * string — works equally well embedded directly into Dompdf's HTML
     * (which renders inline <svg> via the vendored php-svg-lib) and into
     * an HTML email (every mainstream email client supports inline SVG;
     * YourPWR_Report_Mailer can swap this for a PNG data URI later if a
     * client turns out not to).
     *
     * @param string $data    The text to encode — always a full https://
     *                        URL for this plugin's one use case.
     * @param int    $moduleSize Pixels per QR module before scaling via
     *                        the SVG's own width/height attributes.
     * @param int    $quietZone  Modules of white space around the code —
     *                        the QR spec calls for at least 4, which is
     *                        what actually makes it reliably scannable.
     * @param string $color   Colour of the dark modules, #rrggbb (the report
     *                        green by default; the business card passes a
     *                        near-black for the best scan reliability).
     * @param string $label   Accessible name of the image.
     * @param bool   $compact Draw each horizontal run of dark modules as one
     *                        shape instead of one square per module: roughly a
     *                        fifth of the size, for pages that show the code inline.
     */
    public static function svg(string $data, int $moduleSize = 6, int $quietZone = 4, string $color = '#14532d', string $label = 'QR code linking to this report', bool $compact = false): string
    {
        $color = preg_match('/^#[0-9a-fA-F]{6}$/', $color) ? $color : '#14532d';

        require_once __DIR__ . '/../vendor/qrcode-generator/qrcode.php';

        // Medium error correction (~15% recovery) — the standard default
        // for a URL that will realistically be printed/photographed
        // rather than displayed pixel-perfect on screen, without wasting
        // module density the way High correction would for a plain URL.
        $qr = YourPWR_QRCode::getMinimumQRCode($data, YOURPWR_QR_ERROR_CORRECT_LEVEL_M);

        $moduleCount = $qr->getModuleCount();
        $size = ($moduleCount + $quietZone * 2) * $moduleSize;

        $rects = '';

        if ($compact) {
            $d = '';

            for ($row = 0; $row < $moduleCount; $row++) {
                $col = 0;

                while ($col < $moduleCount) {
                    if (!$qr->isDark($row, $col)) {
                        $col++;
                        continue;
                    }

                    $start = $col;

                    while ($col < $moduleCount && $qr->isDark($row, $col)) {
                        $col++;
                    }

                    $d .= 'M' . (($start + $quietZone) * $moduleSize) . ' ' . (($row + $quietZone) * $moduleSize) . 'h' . (($col - $start) * $moduleSize) . 'v' . $moduleSize . 'h-' . (($col - $start) * $moduleSize) . 'z';
                }
            }

            return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $size . ' ' . $size . '" width="' . $size . '" height="' . $size . '" role="img" aria-label="' . htmlspecialchars($label, ENT_QUOTES) . '" shape-rendering="crispEdges">'
                . '<path fill="' . $color . '" d="' . $d . '"/></svg>';
        }

        for ($row = 0; $row < $moduleCount; $row++) {
            for ($col = 0; $col < $moduleCount; $col++) {

                if (!$qr->isDark($row, $col)) {
                    continue;
                }

                $x = ($col + $quietZone) * $moduleSize;
                $y = ($row + $quietZone) * $moduleSize;

                $rects .= '<rect x="' . $x . '" y="' . $y . '" width="' . $moduleSize . '" height="' . $moduleSize . '"/>';
            }
        }

        // Dark modules only, no background rect — a transparent QR code
        // that inherits whatever card/page background it's placed on,
        // rather than forcing its own white box.
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $size . ' ' . $size . '" width="' . $size . '" height="' . $size . '" role="img" aria-label="' . htmlspecialchars($label, ENT_QUOTES) . '">'
            . '<g fill="' . $color . '">' . $rects . '</g>'
            . '</svg>';
    }

    /**
     * The same SVG as svg(), wrapped as a base64 data: URI for use as an
     * <img src="..."> — Dompdf's HTML/CSS renderer has no support for a
     * raw inline <svg> tag typed directly into the page (its vendored
     * php-svg-lib only ever runs against an image source, whether a
     * .svg file or a data: URI like this one), so this is the form
     * YourPWR_Pdf_Renderer actually needs. A real browser (the notification
     * email) is happy with either form; svg() stays available for that.
     */
    public static function dataUri(string $data, int $moduleSize = 6, int $quietZone = 4): string
    {
        return 'data:image/svg+xml;base64,' . base64_encode(self::svg($data, $moduleSize, $quietZone));
    }

    /**
     * PNG version (via GD, bundled with the vendored library) for
     * contexts an inline SVG isn't safe to assume for — e.g. attaching a
     * standalone image file, or an email client with unreliable inline-
     * SVG support. Returns raw PNG bytes; the caller decides whether to
     * write them to a file or base64-embed them as a data: URI.
     */
    public static function png(string $data, int $moduleSize = 6, int $quietZone = 16, string $color = '#14532d'): string
    {
        $rgb = preg_match('/^#[0-9a-fA-F]{6}$/', $color) ? (int) hexdec(substr($color, 1)) : 0x14532D;

        require_once __DIR__ . '/../vendor/qrcode-generator/qrcode.php';

        $qr = YourPWR_QRCode::getMinimumQRCode($data, YOURPWR_QR_ERROR_CORRECT_LEVEL_M);

        $image = $qr->createImage($moduleSize, $quietZone, $rgb, 0xFFFFFF, false);

        ob_start();
        imagepng($image);
        $bytes = ob_get_clean();
        imagedestroy($image);

        return (string) $bytes;
    }
}
