<?php

declare(strict_types=1);

namespace YourPWR\Reports\Components;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * "Know someone who'd like their own?" (7 Oct 2026): a small card near the end
 * of the report that makes it easy to pass the quiz on. The link is the
 * advisor's own quiz link when the report has an advisor (so the friend's
 * report also lists them), otherwise the site's general quiz page; the plugin
 * sets $reportData['shareQuizUrl'] (absent in the standalone engine, in which
 * case this renders nothing).
 *
 * No tracking and no data leaves the page: the share buttons just open the
 * visitor's own WhatsApp / email / share sheet with a pre-written message, and
 * only the quiz link is shared, never any of the report's contents.
 */
final class ShareQuizCard
{
    public static function render(array $reportData): string
    {
        $url = trim((string) ($reportData['shareQuizUrl'] ?? ''));

        if ($url === '' || !preg_match('#^https?://#i', $url)) {
            return '';
        }

        $advisorName = trim((string) ($reportData['consultant']['name'] ?? ''));
        $message = "I just did this free wellness quiz and got a personalised food report. Have a go: " . $url;

        $whatsapp = 'https://wa.me/?text=' . rawurlencode($message);
        $email = 'mailto:?subject=' . rawurlencode('A free wellness quiz you might like') . '&body=' . rawurlencode($message);

        $safeUrl = htmlspecialchars($url, ENT_QUOTES);
        $safeMessage = htmlspecialchars($message, ENT_QUOTES);

        $js = '    (function(){
        var card=document.currentScript.parentNode;
        var url=card.getAttribute("data-share-url"), text=card.getAttribute("data-share-text");
        var native=card.querySelector(".pwb-share-native"), copy=card.querySelector(".pwb-share-copy");
        if(navigator.share){
            native.hidden=false;
            card.querySelector(".pwb-share-wa").classList.replace("ap-btn--primary","ap-btn--secondary");
            native.addEventListener("click",function(){navigator.share({title:"YourPWR",text:text,url:url}).catch(function(){});});
        }
        copy.addEventListener("click",function(){
            var done=function(){copy.textContent="Link copied";setTimeout(function(){copy.textContent="Copy link";},2500);};
            if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(url).then(done,function(){window.prompt("Copy this link",url);});}
            else{window.prompt("Copy this link",url);}
        });
    })();';

        return '
<section class="pwb-share-card" data-share-url="' . $safeUrl . '" data-share-text="' . $safeMessage . '">
    <div class="pwb-share-body">
        <div class="pwb-share-kicker">Share it</div>
        <h2 class="pwb-share-title">Know someone who would like their own?</h2>
        <p class="pwb-share-text">Send them the quiz. It takes a few minutes, it&rsquo;s free, and they get a personal report of their own'
            . ($advisorName !== '' ? ', with ' . htmlspecialchars($advisorName) . ' on hand to talk it through' : '') . '.</p>
        <div class="pwb-share-actions">
            <button type="button" class="ap-btn ap-btn--primary pwb-share-native" hidden>Share</button>
            <a class="ap-btn ap-btn--primary pwb-share-wa" href="' . htmlspecialchars($whatsapp, ENT_QUOTES) . '" target="_blank" rel="noopener">WhatsApp</a>
            <a class="ap-btn ap-btn--secondary" href="' . htmlspecialchars($email, ENT_QUOTES) . '">Email</a>
            <button type="button" class="ap-btn ap-btn--secondary pwb-share-copy">Copy link</button>
        </div>
    </div>
    ' . \YourPWR_Assets::script($js) . '
</section>';
    }
}
