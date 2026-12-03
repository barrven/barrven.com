// Quiz page: fetch a question, let the user answer, show the explanation, repeat.
(function () {
    'use strict';

    var main = document.getElementById('quiz-lesson');
    var apiUrl = main.dataset.api;
    var inputGroup = document.getElementById('inputGroup');
    var btnGroup = document.getElementById('btnGroup');
    var btnSubmit = document.getElementById('btnSubmit');
    var btnNext = document.getElementById('btnNext');

    var history = [];   // question texts shown so far, sent so the model doesn't repeat them
    var question = null;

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

        btnSubmit.hidden = false;
        btnGroup.hidden = false;
    }

    async function loadQuestion() {
        question = null;
        showLoading();
        try {
            // site.postJson adds the CSRF token and throws Error(server message) on non-2xx.
            var body = await site.postJson(apiUrl, { history: history });
            if (!body || !body.questionText) {
                showError('The server returned an unexpected response.');
                return;
            }
            question = body;
            history.push(body.questionText);
            renderQuestion();
        } catch (err) {
            console.error(err);
            showError(err.message || 'Could not load a question. Try again.');
        }
    }

    function submit() {
        var chosen = selectedOption();
        if (!chosen || !question) { return; }

        var correct = Number(chosen.value) === Number(question.correct_answer);
        var result = el('p', 'result-text mt-3 text-center ' + (correct ? 'text-success' : 'text-danger'),
            correct ? 'Correct!' : 'Incorrect.');
        inputGroup.appendChild(result);
        inputGroup.appendChild(el('p', 'mt-3', question.answerExplanationText));
        btnSubmit.hidden = true;
    }

    btnSubmit.addEventListener('click', submit);
    btnNext.addEventListener('click', loadQuestion);

    loadQuestion();
})();
