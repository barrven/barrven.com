// Quiz page: fetch a question, let the user answer, show the explanation, repeat.
// Answers, thumbs up/down and review flags are recorded with stats.js (localStorage).
// Thumbs and flags are also sent to the site (POST .../rating, .../flag), which keeps them with
// the saved question. Comments on the question load once it has been answered.
(function () {
    'use strict';

    var main = document.getElementById('quiz-lesson');
    var apiUrl = main.dataset.api;
    var ratingUrl = main.dataset.rating;
    var flagUrl = main.dataset.flag;
    var questionsUrl = main.dataset.questions;   // + "<id>/comments", "<id>/compare"
    var loginUrl = main.dataset.login;           // '' when signed in
    var maxComment = Number(main.dataset.maxComment);
    var course = main.dataset.course;   // slugs
    var lesson = main.dataset.lesson;
    var title = main.dataset.title;     // display text
    var section = main.dataset.section;
    var inputGroup = document.getElementById('inputGroup');
    var commentsBox = document.getElementById('comments');   // below Next, so a long thread never pushes it away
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

    // Best effort: the server answers 204 whatever happens. Skipped, like
    // visit.js, for automated browsers.
    function report(url, data) {
        if (navigator.webdriver) { return; }
        site.fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(data)
        }).catch(function () { /* never bother the reader about this */ });
    }

    // A rating change (null = removed). It is always kept with the question; the
    // visitor stats leave out a browser excluded with the button on /admin.
    function reportRating(rating) {
        var counted = true;
        try {
            counted = localStorage.getItem('barrven:exclude-stats') !== '1';
        } catch (e) { /* storage blocked: report as normal */ }
        report(ratingUrl, { id: question.id, question: question.questionText, rating: rating, stats: counted });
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
            reportRating(rating);
            refresh();
        }

        up.addEventListener('click', function () { rate('up'); });
        down.addEventListener('click', function () { rate('down'); });
        flag.addEventListener('click', function () {
            var saved = stats.getQuestion(course, lesson, question.questionText);
            var flagged = !(saved && saved.flagged);
            stats.setFlag(snapshot(), flagged);
            report(flagUrl, { id: question.id, flagged: flagged });
            refresh();
        });

        row.appendChild(up);
        row.appendChild(down);
        row.appendChild(flag);
        refresh();
        return row;
    }

    // ---- comments (after answering) ----

    function renderComments() {
        if (!question.id) { return; }   // it couldn't be saved, so there is nothing to comment on
        var url = questionsUrl + question.id + '/comments';
        var box = el('section', 'quiz-comments');
        var heading = el('h2', 'quiz-comments-title', 'Comments');
        var list = el('div', 'quiz-comments-list');
        var status = el('p', 'error-msg');
        status.setAttribute('role', 'alert');
        status.hidden = true;
        box.appendChild(heading);
        box.appendChild(list);

        function fail(err) {
            status.textContent = err.message || 'Something went wrong. Try again.';
            status.hidden = false;
        }

        function show(body) {
            status.hidden = true;
            list.textContent = '';
            heading.textContent = body.comments.length ? 'Comments (' + body.comments.length + ')' : 'Comments';
            if (!body.comments.length) { list.appendChild(el('p', 'muted', 'No comments on this question yet.')); }
            body.comments.forEach(function (c) {
                var item = el('article', 'quiz-comment');
                var meta = el('p', 'muted quiz-comment-meta');
                meta.appendChild(el('strong', '', c.author));
                meta.appendChild(document.createTextNode(' · ' + c.date + (c.reworded ? ' · on another wording of this question' : '')));
                if (c.mine) {
                    var remove = el('button', 'quiz-link-button', 'Delete');
                    remove.type = 'button';
                    remove.addEventListener('click', function () {
                        remove.disabled = true;
                        site.postJson(url + '/' + c.id + '/delete', {}).then(show, function (err) {
                            remove.disabled = false;
                            fail(err);
                        });
                    });
                    meta.appendChild(document.createTextNode(' · '));
                    meta.appendChild(remove);
                }
                item.appendChild(meta);
                item.appendChild(el('p', 'quiz-comment-text', c.text));
                list.appendChild(item);
            });
        }

        if (loginUrl) {
            var note = el('p', 'muted');
            var link = el('a', '', 'Log in');
            link.href = loginUrl;
            note.appendChild(link);
            note.appendChild(document.createTextNode(' to leave a comment.'));
            box.appendChild(note);
        } else {
            var form = el('form', 'quiz-comment-form');
            var label = el('label', '', 'Add a comment');
            var input = el('textarea', 'input');
            input.id = 'quizComment';
            label.htmlFor = input.id;
            input.rows = 3;
            input.maxLength = maxComment;
            input.required = true;
            var hint = el('p', 'muted quiz-comment-hint', 'Public, with your username.');
            var post = el('button', 'btn btn-secondary btn-sm', 'Post comment');
            post.type = 'submit';
            form.addEventListener('submit', function (event) {
                event.preventDefault();
                post.disabled = true;
                site.postJson(url, { text: input.value }).then(function (body) {
                    input.value = '';
                    show(body);
                }).catch(fail).then(function () { post.disabled = false; });
            });
            [label, input, hint, post].forEach(function (node) { form.appendChild(node); });
            box.appendChild(form);
        }
        box.appendChild(status);
        commentsBox.appendChild(box);

        site.fetch(url).then(function (response) { return response.json(); }).then(show).catch(fail);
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
        commentsBox.textContent = '';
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
            // Have the server compare it with earlier questions while the visitor reads.
            if (question.id) { report(questionsUrl + question.id + '/compare', {}); }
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
        renderComments();
        btnSubmit.hidden = true;
    }

    btnSubmit.addEventListener('click', submit);
    btnNext.addEventListener('click', loadQuestion);

    renderLessonStats();
    loadQuestion();
})();
