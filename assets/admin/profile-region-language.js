(function () {
    var regionSelect = document.getElementById('yourpwr_shop_region');
    var languageRow = document.getElementById('yourpwr_shop_language_row');
    var languageSelect = document.getElementById('yourpwr_shop_language');
    if (!regionSelect || !languageRow || !languageSelect) { return; }

    var languageOptions = Array.prototype.slice.call(languageSelect.options);

    function refresh() {
        var region = regionSelect.value;
        var matching = languageOptions.filter(function (opt) { return opt.getAttribute('data-region') === region; });

        matching.forEach(function (opt) { opt.hidden = false; });
        languageOptions.forEach(function (opt) {
            if (opt.getAttribute('data-region') !== region) { opt.hidden = true; }
        });

        if (matching.length > 1) {
            languageRow.style.display = '';
            if (matching.indexOf(languageSelect.options[languageSelect.selectedIndex]) === -1) {
                languageSelect.value = matching[0].value;
            }
        } else {
            languageRow.style.display = 'none';
            if (matching.length === 1) {
                languageSelect.value = matching[0].value;
            }
        }
    }

    regionSelect.addEventListener('change', refresh);
    refresh();
})();
