// Course page: this course's saved stats and its questions flagged for review.
// Data comes from stats.js (localStorage); nothing here talks to the server.
(function () {
    'use strict';

    var stats = window.quizStats;
    var course = document.getElementById('quiz-course').dataset.course;   // slug
    var panel = document.getElementById('quizStats');
    var grid = document.getElementById('statsGrid');
    var resetButton = document.getElementById('statsReset');
    var review = document.getElementById('reviewList');
    var reviewItems = document.getElementById('reviewItems');

    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) { node.className = className; }
        if (text !== undefined) { node.textContent = text; }
        return node;
    }

    // A box in the stats panel. With href it is a link (the Flagged box jumps to the review list).
    function tile(label, value, href) {
        var t = el(href ? 'a' : 'div', 'quiz-stat');
        if (href) { t.href = href; }
        t.appendChild(el('div', 'quiz-stat-value', String(value)));
        t.appendChild(el('div', 'quiz-stat-label', label));
        return t;
    }

    function renderStats() {
        var s = stats.courseSummary(course);
        var hasAnything = s.answered > 0 || s.up > 0 || s.down > 0 || s.flagged > 0;
        panel.hidden = !hasAnything;
        grid.textContent = '';
        if (!hasAnything) { return; }

        grid.appendChild(tile('Quizzes', s.quizzes));
        grid.appendChild(tile('Answered', s.answered));
        grid.appendChild(tile('Correct', s.answered ? s.correct + ' (' + s.percent + '%)' : '0'));
        grid.appendChild(tile('👍 Good', s.up));
        grid.appendChild(tile('👎 Bad', s.down));
        grid.appendChild(s.flagged > 0 ? tile('⚑ Flagged ↓', s.flagged, '#reviewList') : tile('⚑ Flagged', 0));
    }

    // course and lesson are slugs (stats.js drops entries with anything else), so this stays under /quiz/.
    function lessonUrl(q) {
        return '/quiz/' + encodeURIComponent(q.course) + '/' + encodeURIComponent(q.lesson);
    }

    function reviewItem(q) {
        var details = el('details', 'card review-item');
        var summary = el('summary', 'review-question', q.questionText);
        details.appendChild(summary);

        var meta = [q.section, q.title].filter(Boolean).join(' · ');
        if (q.result) { meta += ' · you answered ' + q.result; }
        if (q.rating === 'up') { meta += ' · 👍'; }
        if (q.rating === 'down') { meta += ' · 👎'; }
        details.appendChild(el('p', 'muted review-meta', meta));

        var list = el('ul', 'review-options');
        q.options.forEach(function (o) {
            var right = Number(o.id) === Number(q.correct_answer);
            list.appendChild(el('li', right ? 'review-correct' : '', (right ? '✓ ' : '') + o.id + '. ' + o.optionText));
        });
        details.appendChild(list);
        details.appendChild(el('p', 'review-explanation', q.answerExplanationText));

        var actions = el('p', 'btn-row');
        var open = el('a', 'card-link', 'Open lesson →');
        open.href = lessonUrl(q);
        open.target = '_blank';
        open.rel = 'noopener';
        var unflag = el('button', 'btn btn-secondary btn-sm', 'Unflag');
        unflag.type = 'button';
        unflag.addEventListener('click', function () {
            stats.unflag(q.id);
            render();
        });
        actions.appendChild(unflag);
        actions.appendChild(open);
        details.appendChild(actions);
        return details;
    }

    function renderReview() {
        var flagged = stats.flagged(course);
        review.hidden = flagged.length === 0;
        reviewItems.textContent = '';
        flagged.forEach(function (q) { reviewItems.appendChild(reviewItem(q)); });
        review.querySelector('h2').textContent = 'Flagged for review (' + flagged.length + ')';
    }

    function render() {
        renderStats();
        renderReview();
    }

    // Two clicks to reset, so a stray click can't wipe the stats. Only this course's.
    var armed = null;
    resetButton.addEventListener('click', function () {
        if (armed === null) {
            resetButton.textContent = "Click again to erase this course's stats and flags";
            armed = setTimeout(function () {
                armed = null;
                resetButton.textContent = 'Reset stats';
            }, 5000);
            return;
        }
        clearTimeout(armed);
        armed = null;
        resetButton.textContent = 'Reset stats';
        stats.resetCourse(course);
        render();
    });

    // Lessons open in other tabs, so refresh when stats change elsewhere or this tab regains focus.
    window.addEventListener('storage', function (event) {
        if (event.key === stats.KEY || event.key === null) { render(); }
    });
    document.addEventListener('visibilitychange', function () {
        if (!document.hidden) { render(); }
    });

    render();
})();
