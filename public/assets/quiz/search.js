// Course list search: filters the cards as you type. Without JS the form still works (GET /quiz?q=...).
(function () {
    'use strict';

    var form = document.querySelector('[data-quiz-search]');
    var list = document.querySelector('[data-quiz-courses]');
    var status = document.querySelector('[data-quiz-search-status]');
    if (!form || !list || !status) {
        return;
    }
    var input = form.querySelector('input[name="q"]');
    var cards = Array.prototype.slice.call(list.querySelectorAll('[data-search]'));

    function filter() {
        var words = input.value.toLowerCase().split(/\s+/).filter(Boolean).slice(0, 5);
        var shown = 0;
        cards.forEach(function (card) {
            var hay = card.getAttribute('data-search');
            var match = words.every(function (w) { return hay.indexOf(w) !== -1; });
            card.hidden = !match;
            if (match) {
                shown += 1;
            }
        });
        status.hidden = words.length === 0;
        status.textContent = words.length === 0 ? '' : shown + (shown === 1 ? ' course matches' : ' courses match') + ' "' + words.join(' ') + '".';
    }

    input.addEventListener('input', filter);
    form.addEventListener('submit', function (event) {
        event.preventDefault();
        filter();
    });
    filter();
})();
