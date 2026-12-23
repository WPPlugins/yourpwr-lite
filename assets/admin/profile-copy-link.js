(function () {
    var btn = document.getElementById('yourpwr_copy_prospect_link');
    if (!btn) { return; }
    btn.addEventListener('click', function () {
        var text = document.getElementById('yourpwr_prospect_link_text').textContent;
        var feedback = document.getElementById('yourpwr_copy_prospect_link_feedback');
        var showCopied = function () {
            feedback.style.display = 'inline';
            setTimeout(function () { feedback.style.display = 'none'; }, 2000);
        };
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(text).then(showCopied);
        } else {
            var tmp = document.createElement('textarea');
            tmp.value = text;
            tmp.style.position = 'fixed';
            tmp.style.opacity = '0';
            document.body.appendChild(tmp);
            tmp.focus();
            tmp.select();
            try { document.execCommand('copy'); showCopied(); } catch (e) {}
            document.body.removeChild(tmp);
        }
    });
})();
