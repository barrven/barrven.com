// New course page: the "Have an AI write it" box. Fills the prompt with the title and
// description as they are typed, and copies it. Without JS the server-filled prompt
// still shows and can be selected by hand. The filling matches Modules\Quiz\CoursePrompt::fill().
(function () {
    'use strict';

    var box = document.querySelector('[data-course-prompt]');
    if (!box) {
        return;
    }
    var template = box.getAttribute('data-template') || '';
    var output = box.querySelector('textarea');
    var copy = box.querySelector('[data-course-prompt-copy]');
    var status = box.querySelector('[data-course-prompt-status]');
    var title = document.getElementById('title');
    var description = document.getElementById('description');

    function line(text) {
        return text.replace(/\s+/g, ' ').trim();
    }

    function render() {
        var values = {
            title: line(title ? title.value : '') || '(type the course title)',
            description: line(description ? description.value : '') || '(none given: work out the scope from the title)'
        };
        // One pass, so a title that contains "{{description}}" stays as typed.
        output.value = template.replace(/\{\{(title|description)\}\}/g, function (_, key) { return values[key]; });
        status.textContent = '';
    }

    function copied(ok) {
        status.textContent = ok ? 'Copied. Paste it into your AI chat.' : 'Couldn\u2019t copy: select the prompt and copy it by hand.';
    }

    [title, description].forEach(function (field) {
        if (field) {
            field.addEventListener('input', render);
        }
    });

    copy.hidden = false;
    copy.addEventListener('click', function () {
        render();
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(output.value).then(function () { copied(true); }, function () { fallback(); });
        } else {
            fallback();
        }
    });

    function fallback() {
        output.focus();
        output.select();
        var ok = false;
        try {
            ok = document.execCommand('copy');
        } catch (err) {
            ok = false;
        }
        copied(ok);
    }

    render();
}());
