(function () {
    var all = document.getElementById('yourpwr_weekly_food_all');
    var box = document.getElementById('yourpwr_weekly_food_groups');
    if (!all || !box) { return; }
    var off = box.getAttribute('data-weekly-off') === '1';
    function sync() {
        var inputs = box.querySelectorAll('input[type=checkbox]');
        for (var i = 0; i < inputs.length; i++) { inputs[i].disabled = all.checked || off; }
        box.style.opacity = all.checked ? '0.5' : '1';
    }
    all.addEventListener('change', sync);
    sync();
})();
