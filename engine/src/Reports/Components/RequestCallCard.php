<?php

declare(strict_types=1);

namespace YourPWR\Reports\Components;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * "Prefer a call?" (7 Oct 2026): a small form near the end of the report where
 * the prospect leaves a phone number and, if they like, a best time and a
 * message. It posts to the plugin's own endpoint, which emails the advisor and
 * records the request on that prospect in the advisor's list.
 *
 * The plugin sets $reportData['requestCall'] only when the site and this
 * advisor have the form switched on and the advisor has an email address to
 * receive it; the standalone engine never sets it, so there it renders
 * nothing.
 *
 * Shape: ['url' => REST endpoint, 'guid' => report guid, 'phone' => optional
 * number to prefill from the quiz].
 *
 * Nothing leaves the page except the form's own post to this site, and the
 * form never asks for more than a phone number.
 */
final class RequestCallCard
{
    public const ANCHOR = 'request-call';

    public static function enabled(array $reportData): bool
    {
        $rc = $reportData['requestCall'] ?? null;

        return is_array($rc)
            && !empty($rc['url'])
            && preg_match('/^[a-f0-9]{32}$/', (string) ($rc['guid'] ?? '')) === 1
            && is_array($reportData['consultant'] ?? null)
            && !empty($reportData['consultant']['name']);
    }

    public static function render(array $reportData): string
    {
        if (!self::enabled($reportData)) {
            return '';
        }

        $rc = $reportData['requestCall'];
        $first = AdvisorContact::firstName($reportData['consultant']);
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES);

        $js = '    (function(){
        var card=document.currentScript.parentNode, form=card.querySelector("form"), msg=card.querySelector(".pwb-call-msg"), btn=form.querySelector("button");
        form.addEventListener("submit",function(ev){
            ev.preventDefault();
            var phone=form.phone.value.trim();
            function show(t,bad){msg.hidden=false;msg.textContent=t;msg.className="pwb-call-msg"+(bad?" is-bad":" is-ok");}
            if(phone.replace(/\\D+/g,"").length<7){show("Please enter a phone number we can call you on.",true);form.phone.focus();return;}
            btn.disabled=true;
            fetch(card.getAttribute("data-url"),{method:"POST",headers:{"Content-Type":"application/json"},credentials:"omit",
                body:JSON.stringify({guid:card.getAttribute("data-guid"),phone:phone,time:form.time.value,note:form.note.value,website:form.website.value})})
            .then(function(r){return r.json().then(function(j){return {ok:r.ok&&j.ok,msg:j.message};});})
            .then(function(res){
                if(res.ok){form.querySelectorAll(".pwb-call-row,button,.pwb-call-fine").forEach(function(n){n.hidden=true;});show(res.msg||"Thank you. We will be in touch.",false);}
                else{btn.disabled=false;show(res.msg||"Sorry, that did not send. Please try again.",true);}
            })
            .catch(function(){btn.disabled=false;show("Sorry, that did not send. Please try again.",true);});
        });
    })();';

        return '
<section class="pwb-call-card" id="' . self::ANCHOR . '" data-url="' . $e((string) $rc['url']) . '" data-guid="' . $e((string) $rc['guid']) . '">
    <div class="pwb-call-kicker">' . \YourPWR\Reports\ReportStyle::text('call.kicker') . '</div>
    <h2 class="pwb-call-title">Would you like ' . $e($first) . ' to call you?</h2>
    <p class="pwb-call-text">Leave a number and ' . $e($first) . ' will get in touch to go through your report with you. No obligation.</p>
    <form class="pwb-call-form" novalidate>
        <div class="pwb-call-row">
            <label for="pwb-call-phone">Your phone number</label>
            <input type="tel" id="pwb-call-phone" name="phone" autocomplete="tel" inputmode="tel" maxlength="30" required value="' . $e((string) ($rc['phone'] ?? '')) . '" placeholder="07700 900123">
        </div>
        <div class="pwb-call-row">
            <label for="pwb-call-time">Best time</label>
            <select id="pwb-call-time" name="time">
                <option value="">No preference</option>
                <option value="morning">Morning</option>
                <option value="afternoon">Afternoon</option>
                <option value="evening">Evening</option>
            </select>
        </div>
        <div class="pwb-call-row">
            <label for="pwb-call-note">Anything you would like to ask? (optional)</label>
            <textarea id="pwb-call-note" name="note" rows="2" maxlength="300"></textarea>
        </div>
        <div class="pwb-call-hp" aria-hidden="true"><label>Leave this empty<input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
        <button type="submit" class="ap-btn ap-btn--primary">Request a call</button>
        <p class="pwb-call-fine">We share your number only with ' . $e($first) . ', to arrange this call.</p>
        <p class="pwb-call-msg" role="status" aria-live="polite" hidden></p>
    </form>
    ' . \YourPWR_Assets::script($js) . '
</section>';
    }
}
