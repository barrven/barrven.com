// Quiz page: fetch a question, let the user answer, show the explanation, repeat.
// Answers, thumbs up/down and review flags are recorded with stats.js (localStorage).
// Thumbs up/down are also reported to the site's visitor stats (POST .../rating).
(function () {
    'use strict';

    var main = document.getElementById('quiz-lesson');
    var apiUrl = main.dataset.api;
    var ratingUrl = main.dataset.rating;
    var course = main.dataset.course;   // slugs
    var lesson = main.dataset.lesson;
    var title = main.dataset.title;     // display text
    var section = main.dataset.section;
    var inputGroup = document.getElementById('inputGroup');
    var btnGroup = document.getElementById('btnGroup');
    var btnSubmit = document.getElementById('btnSubmit');
    var btnNext = document.getElementById('btnNext');
    var lessonStats = document.getElementById('lessonStats');
    var stats = window.quizStats;

    var question = null;
    var result = null;       // 'correct' | 'incorrect' once the current question is submitted
    var visitCounted = false; // a quiz = one visit with at least one answer

    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) { node.className = className; }
        if (text !== undefined) { node.textContent = text; }
        return node;
    }

    function showLoading() {
        inputGroup.textContent = '';
        var container = el('div', 'loader-container');
        var bar = el('div', 'progress-bar');
        bar.appendChild(el('div', 'progress'));
        container.appendChild(bar);
        inputGroup.appendChild(container);
        btnGroup.hidden = true;
    }

    function showError(message) {
        inputGroup.textContent = '';
        inputGroup.appendChild(el('p', 'error-msg', message));
        // Leave Next available so a failed request can be retried.
        btnSubmit.hidden = true;
        btnGroup.hidden = false;
    }

    function selectedOption() {
        return inputGroup.querySelector('input[name="options"]:checked');
    }

    // ---- stats line ----

    function renderLessonStats() {
        var s = stats.lessonSummary(course, lesson);
        lessonStats.textContent = s.answered === 0
            ? ''
            : 'This lesson: ' + s.answered + ' answered · ' + s.correct + ' correct (' + s.percent + '%)';
    }

    // ---- thumbs and flag ----

    // Tell the visitor stats about a rating change (null = removed). Best effort:
    // the server answers 204 whatever happens. Skipped, like visit.js, for
    // automated browsers and for a browser excluded with the button on /admin.
    function reportRating(text, rating) {
        if (navigator.webdriver) { return; }
        try {
            if (localStorage.getItem('barrven:exclude-stats') === '1') { return; }
        } catch (e) { /* storage blocked: report as normal */ }
        site.fetch(ratingUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ question: text, rating: rating })
        }).catch(function () { /* never bother the reader about stats */ });
    }

    function snapshot() {
        return {
            course: course,
            lesson: lesson,
            title: title,
            section: section,
            questionText: question.questionText,
            options: question.options,
            correct_answer: question.correct_answer,
            answerExplanationText: question.answerExplanationText,
            result: result
        };
    }

    function actionButton(label, title) {
        var button = el('button', 'quiz-action', label);
        button.type = 'button';
        button.title = title;
        button.setAttribute('aria-label', title);
        return button;
    }

    function renderActions() {
        var row = el('div', 'quiz-actions');
        var up = actionButton('👍', 'Good question');
        var down = actionButton('👎', 'Bad question');
        var flag = actionButton('⚑ Flag for review', 'Flag this question to review later');

        function refresh() {
            var saved = stats.getQuestion(course, lesson, question.questionText);
            var rating = saved ? saved.rating : null;
            var flagged = saved ? saved.flagged : false;
            up.setAttribute('aria-pressed', String(rating === 'up'));
            down.setAttribute('aria-pressed', String(rating === 'down'));
            flag.setAttribute('aria-pressed', String(flagged));
            flag.textContent = flagged ? '⚑ Flagged for review' : '⚑ Flag for review';
        }

        function rate(value) {
            var saved = stats.getQuestion(course, lesson, question.questionText);
            var rating = saved && saved.rating === value ? null : value;   // click again to clear
            stats.setRating(snapshot(), rating);
            reportRating(question.questionText, rating);
            refresh();
        }

        up.addEventListener('click', function () { rate('up'); });
        down.addEventListener('click', function () { rate('down'); });
        flag.addEventListener('click', function () {
            var saved = stats.getQuestion(course, lesson, question.questionText);
            stats.setFlag(snapshot(), !(saved && saved.flagged));
            refresh();
        });

        row.appendChild(up);
        row.appendChild(down);
        row.appendChild(flag);
        refresh();
        return row;
    }

    // ---- question flow ----

    function renderQuestion() {
        inputGroup.textContent = '';
        inputGroup.appendChild(el('h5', 'mt-3 mb-3', question.questionText));

        question.options.forEach(function (option) {
            var label = el('label', 'rdoInput-label', option.id + '. ' + option.optionText + ' ');
            var radio = el('input');
            radio.type = 'radio';
            radio.name = 'options';
            radio.value = String(option.id);
            radio.hidden = true;
            radio.addEventListener('change', function () {
                inputGroup.querySelectorAll('input[name="options"]').forEach(function (r) {
                    r.parentElement.classList.toggle('rdoInput-label-selected', r.checked);
                });
            });
            label.appendChild(radio);
            inputGroup.appendChild(label);
        });

        inputGroup.appendChild(renderActions());

        btnSubmit.hidden = false;
        btnGroup.hidden = false;
    }

    async function loadQuestion() {
        question = null;
        result = null;
        showLoading();
        try {
            // site.postJson adds the CSRF token and throws Error(server message) on non-2xx.
            // The server remembers the questions already asked (in the session), so none are sent.
            var body = await site.postJson(apiUrl, {});
            if (!body || !body.questionText) {
                showError('The server returned an unexpected response.');
                return;
            }
            question = body;
            renderQuestion();
        } catch (err) {
            console.error(err);
            showError(err.message || 'Could not load a question. Try again.');
        }
    }

    function submit() {
        var chosen = selectedOption();
        if (!chosen || !question || result !== null) { return; }

        var correct = Number(chosen.value) === Number(question.correct_answer);
        result = correct ? 'correct' : 'incorrect';

        stats.recordAnswer({
            course: course,
            lesson: lesson,
            correct: correct,
            newQuiz: !visitCounted,
            questionId: stats.questionId(course, lesson, question.questionText)
        });
        visitCounted = true;
        renderLessonStats();

        inputGroup.appendChild(el('p', 'result-text mt-3 text-center ' + (correct ? 'text-success' : 'text-danger'),
            correct ? 'Correct!' : 'Incorrect.'));
        inputGroup.appendChild(el('p', 'mt-3', question.answerExplanationText));
        btnSubmit.hidden = true;
    }

    btnSubmit.addEventListener('click', submit);
    btnNext.addEventListener('click', loadQuestion);

    renderLessonStats();
    loadQuestion();
})();
