<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Sends the two follow-up emails once a report is generated: one to the
 * prospect with their PDF summary attached and a link to their full
 * report, and — when the report belongs to a consultant with an email
 * address on file — one to that consultant flagging that a prospect has
 * just completed their Report, with the same PDF attached and a link
 * to view the report.
 *
 * Uses wp_mail() rather than any direct SMTP/mail-library integration of
 * its own — whatever mail transport the site is already configured with
 * (an SMTP plugin, in Simon's case) is what these emails go through, the
 * same as every other WordPress notification email. If wp_mail() isn't
 * reliably configured on a given site, that's a hosting/mail-plugin
 * concern, not something this class can fix from inside a single send
 * call.
 *
 * Every failure here is swallowed rather than surfaced to the person
 * completing the quiz — this runs right before they're redirected to
 * their own report, and a flaky mail send is never a reason to block
 * that. Errors are logged instead, so mail delivery can be debugged
 * without ever costing the prospect their report.
 *
 * Neither send carries a Bcc any more (removed 22 Sep 2026) — both
 * emails used to Bcc Simon's own address while this feature was new, so
 * he could see real sends land without needing access to a prospect's or
 * consultant's own inbox. That Bcc address happened to share an inbox
 * view with a test prospect address he was using, which made a single,
 * correctly-sent email look like two identical ones landing together —
 * confirmed via YourPWR_Logger showing exactly one wp_mail() call for that
 * send. YourPWR_Logger (the wp-admin Debug Log) now serves the original
 * "let me see what's happening" purpose properly, without silently
 * copying every real prospect's report to Simon's personal inbox.
 *
 * Everything about either email (the PDF attachment, the report URL, the
 * consultant contact paragraph, the disclaimer) is fixed wording.
 */
class YourPWR_Report_Mailer
{
    /**
     * @param array<string, mixed> $reportData Live-refreshed (see
     *                                          YourPWR_Report_Live_Data) so
     *                                          the PDF's pricing/shop
     *                                          links are accurate as of
     *                                          right now, at generation
     *                                          time.
     */
    public static function send(
        array $reportData,
        string $guid,
        ?array $consultant,
        ?string $personName,
        ?string $personEmail
    ): void {
        $reportUrl = home_url('/yourpwr/r/' . $guid . '/');

        $hasConsultantEmail = $consultant !== null && !empty($consultant['email']);

        // Two distinct PDFs, not one shared file: the prospect's copy stays
        // the clean, "keep it premium" summary, while the Wellness
        // Advisor's copy gets an extra "Answers Submitted" appendix at the
        // end (Simon, 21 Sep 2026) — advisors don't have wp-admin access,
        // so this is their only way to refer back to what a prospect
        // actually answered when following up. Only rendered when there's
        // actually a consultant to send it to, so the common no-consultant
        // case still renders exactly one PDF, same as before.
        $prospectPdfPath = null;
        $consultantPdfPath = null;
        // The second document, "Your PWR Food Plan" (ten foods, week, suggested weekly foods list):
        // one render, attached to both emails under each recipient's own file name.
        $planBytes = null;
        $prospectPlanPath = null;
        $consultantPlanPath = null;
        $clientSlug = trim(sanitize_file_name(trim(($reportData['client']['firstName'] ?? '') . ' ' . ($reportData['client']['lastName'] ?? ''))), '-_.');
        $clientSlug = $clientSlug !== '' ? $clientSlug : 'Client';

        YourPWR_Logger::log('mailer.start', [
            'guid' => $guid,
            'personEmail' => $personEmail,
            'hasConsultant' => $consultant !== null,
            'consultantEmail' => $consultant['email'] ?? null,
            'sameAddress' => $hasConsultantEmail && $personEmail && strtolower((string) $personEmail) === strtolower((string) ($consultant['email'] ?? '')),
        ]);

        add_filter('wp_mail_content_type', [self::class, 'html_content_type']);

        if ($personEmail) {
            $sent = self::send_prospect_email($reportData, $reportUrl, $consultant, $personName, $personEmail, $prospectPdfPath, $prospectPlanPath);
            YourPWR_Logger::log('mailer.prospect_email_sent', ['guid' => $guid, 'to' => $personEmail, 'wpMailResult' => $sent]);
        }

        if ($hasConsultantEmail) {
            $sent = self::send_consultant_email($reportData, $reportUrl, $consultant, $personName, $personEmail, $consultantPdfPath, $consultantPlanPath);
            YourPWR_Logger::log('mailer.consultant_email_sent', ['guid' => $guid, 'to' => $consultant['email'], 'wpMailResult' => $sent]);
        }

        remove_filter('wp_mail_content_type', [self::class, 'html_content_type']);

        foreach (array_unique(array_filter([$prospectPdfPath, $consultantPdfPath, $prospectPlanPath, $consultantPlanPath])) as $tmp) {
            self::removeTempPdf($tmp);
        }
    }

    public static function html_content_type(): string
    {
        return 'text/html';
    }


    /**
     * wp_mail()'s attachments parameter takes file paths, not raw bytes, so a
     * freshly rendered PDF has to land on disk first. Each one goes in its own
     * private scratch folder under the temp directory so the attachment keeps a
     * real, readable name ("Your-PWR-Food-Plan.pdf") rather than a random temp
     * name: PHPMailer shows recipients the file's on-disk name, and a ".tmp"
     * extension (what wp_tempnam() gives) is blocked outright by Outlook. The
     * folder is removed by removeTempPdf() once both emails have been attempted.
     */
    private static function writeBytesToTempFile(string $bytes, string $filename): string
    {
        $dir = trailingslashit(get_temp_dir()) . 'yourpwr-' . wp_generate_password(12, false);
        wp_mkdir_p($dir);
        $path = trailingslashit($dir) . sanitize_file_name($filename);
        file_put_contents($path, $bytes);

        return $path;
    }

    private static function removeTempPdf(string $path): void
    {
        if (file_exists($path)) {
            wp_delete_file($path);
        }
        $dir = dirname($path);
        if (strpos(basename($dir), 'pwb-') === 0 && is_dir($dir)) {
            global $wp_filesystem;

            if (empty($wp_filesystem)) {
                require_once ABSPATH . 'wp-admin/includes/file.php';
                WP_Filesystem();
            }

            if (!empty($wp_filesystem)) {
                $wp_filesystem->rmdir($dir);
            }
        }
    }

    /** "You can delete your report and details…" with its link; '' when self-service deleting is off. */
    private static function delete_paragraph(string $reportUrl): string
    {
        $url = YourPWR_Data_Deletion::report_url_from_report_link($reportUrl);

        return $url !== ''
            ? '<p style="color:#52606d;font-size:13px;">You can <a href="' . esc_url($url) . '">delete your report and details</a> from this website at any time.</p>'
            : '';
    }

    private static function send_prospect_email(
        array $reportData,
        string $reportUrl,
        ?array $consultant,
        ?string $personName,
        string $personEmail,
        ?string $pdfPath,
        ?string $planPdfPath = null
    ): bool {
        $firstName = $reportData['client']['firstName'] ?? '';
        $greetingName = $firstName !== '' ? esc_html($firstName) : 'there';

        $consultantParagraph = '';

        if ($consultant !== null && !empty($consultant['name'])) {
            $contactBits = array_filter([
                !empty($consultant['email']) && \YourPWR\Reports\Components\AdvisorContact::allows($consultant, 'email') ? esc_html($consultant['email']) : null,
                !empty($consultant['phone']) && \YourPWR\Reports\Components\AdvisorContact::allows($consultant, 'phone') ? esc_html($consultant['phone']) : null,
            ]);

            $consultantParagraph = ('<p>Your ' . esc_html(YourPWR_Advisor_Title::lower()) . ', <strong>') . esc_html($consultant['name']) . '</strong>, ' . \YourPWR\Reports\ReportStyle::text('email.advisor')
                . ($contactBits ? ' — you can reach them at ' . implode(' or ', $contactBits) : '')
                . '.</p>';

            // The advisor's own link (a Lite feature), if they've set one.
            $ownUrl = trim((string) ($consultant['linkUrl'] ?? ''));
            if ($ownUrl !== '' && preg_match('#^https?://#i', $ownUrl) && \YourPWR\Reports\Components\AdvisorContact::allows($consultant, 'website')) {
                $ownLabel = trim((string) ($consultant['linkLabel'] ?? '')) ?: YourPWR_Wellness_Advisor::LINK_LABEL_DEFAULT;
                $consultantParagraph .= '<p><a href="' . esc_url($ownUrl) . '">' . esc_html($ownLabel) . '</a></p>';
            }
        }

        // The Creator style's one button, in the site's own words, under the advisor line.
        $creatorCta = \YourPWR\Reports\ReportStyle::cta();
        if ($creatorCta !== null) {
            $consultantParagraph .= '<p><a href="' . esc_url($creatorCta['url']) . '">' . esc_html($creatorCta['text']) . '</a></p>';
        }

        $subject = 'Your Personal Wellness Report is ready';

        // The attachment sentence only appears when a PDF really is attached
        // (a Lite site, or a rendering failure, sends the link alone, worded so
        // it reads as complete rather than as a PDF that went missing).
        $fullReport = \YourPWR\Reports\ReportStyle::text('email.online');
        $prospectIntro = $pdfPath !== null
            ? ($planPdfPath !== null
                ? 'We\'ve attached two PDFs: <strong>Your PWR Results</strong>, a summary of your report, and <strong>Your PWR Food Plan</strong>, a practical guide to your ten foods with a week-by-week plan and a suggested weekly foods list. If you swap foods on your report, you can download an updated food plan there. Your full, interactive report' . $fullReport
                : 'We\'ve attached a summary as a PDF, and your full, interactive report' . $fullReport)
            : \YourPWR\Reports\ReportStyle::text('email.nopdf');

        $body = '
<p>Hi ' . $greetingName . ',</p>
<p>Thank you for completing your Personal Wellness Report. ' . $prospectIntro . '</p>
<p><a href="' . esc_url($reportUrl) . '">' . esc_html($reportUrl) . '</a></p>
' . $consultantParagraph . self::delete_paragraph($reportUrl) . '
<p style="color:#52606d;font-size:12px;">This report is generated for educational and informational purposes only, based on the answers provided. It is not a substitute for professional medical advice, diagnosis, or treatment. Always consult a GP or another qualified healthcare professional before making changes to diet or lifestyle.</p>
';

        $attachments = array_values(array_filter([$pdfPath, $planPdfPath]));
        $headers = [];

        // The prospect's email should visibly look like it's from their own
        // Wellness Advisor, not "WordPress" or a generic site sender — but
        // the actual FROM ADDRESS has to stay on this site's own verified
        // sending domain (whatever the site's mail transport already sends
        // as); an advisor's own inbox address is never going to pass SPF/
        // DKIM checks for this domain, and setting it as the From address
        // would just get the email flagged as spam or rejected outright.
        // So only the display NAME changes, via a filter scoped to just
        // this one send; the From address itself is left alone, and a
        // Reply-To header pointing at the advisor's real inbox is what
        // actually routes a reply to them.
        $consultantName = $consultant['name'] ?? null;
        $consultantEmail = $consultant['email'] ?? null;

        $fromNameFilter = null;

        if ($consultantName) {
            $fromNameFilter = fn () => $consultantName;
            add_filter('wp_mail_from_name', $fromNameFilter);
        }

        if ($consultantEmail) {
            $replyToLabel = $consultantName
                ? $consultantName . ' <' . $consultantEmail . '>'
                : $consultantEmail;
            $headers[] = 'Reply-To: ' . $replyToLabel;
        }

        $sent = wp_mail($personEmail, $subject, $body, $headers, $attachments);

        if ($fromNameFilter !== null) {
            remove_filter('wp_mail_from_name', $fromNameFilter);
        }

        return $sent;
    }

    private static function send_consultant_email(
        array $reportData,
        string $reportUrl,
        array $consultant,
        ?string $personName,
        ?string $personEmail,
        ?string $pdfPath,
        ?string $planPdfPath = null
    ): bool {
        $displayName = $personName ?: 'A prospect';
        $emailLine = $personEmail ? ' (' . esc_html($personEmail) . ')' : '';

        $subject = $displayName . ' just completed their Wellness Report';

        $consultantIntro = $pdfPath !== null
            ? ($planPdfPath !== null
                ? 'We\'ve attached their two PDFs, Your PWR Results and Your PWR Food Plan, and you can view their full report — the same one they received — at:'
                : 'We\'ve attached a PDF summary, and you can view their full report — the same one they received — at:')
            : 'Their full report — the same one they received — is ready to view at:';

        // With no PDF to keep, point the advisor at the portal, where every
        // report from their link is listed in one place.
        $portalParagraph = $pdfPath === null
            ? '<p>You can also find all of your prospects\' reports in <a href="' . esc_url(home_url('/yourpwr/portal/')) . '">your portal</a>.</p>'
            : '';

        $body = '
<p>Hi ' . esc_html($consultant['name'] ?? '') . ',</p>
<p><strong>' . esc_html($displayName) . '</strong>' . $emailLine . ' just completed their Personal Wellness Report through your prospect link. ' . $consultantIntro . '</p>
<p><a href="' . esc_url($reportUrl) . '">' . esc_html($reportUrl) . '</a></p>
' . $portalParagraph . '
<p>' . \YourPWR\Reports\ReportStyle::text('email.followup') . '</p>
';

        $attachments = array_values(array_filter([$pdfPath, $planPdfPath]));

        return wp_mail($consultant['email'], $subject, $body, [], $attachments);
    }
}
