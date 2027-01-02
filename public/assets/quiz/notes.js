// Notes on a lesson's reading page (decisions.md D31). The server puts a [data-note] box under each
// heading, with the saved note in it; this adds the buttons and the editor, and saves with site.postJson().
(function () {
    'use strict';

    var study = document.getElementById('quiz-study');
    if (!study || !study.dataset.noteUrl) { return; }
    var editing = [];   // one function per open editor: has it unsaved text?

    function el(tag, className, text) {
        var node = document.createElement(tag);
        node.className = className;
        if (text) { node.textContent = text; }
        if (tag === 'button') { node.type = 'button'; }
        return node;
    }

    study.querySelectorAll('[data-note]').forEach(function (box) {
        var part = box.dataset.note;
        var name = part === '' ? 'the whole lesson' : part;
        var text = box.querySelector('[data-note-text]');
        var open = el('button', 'quiz-link-button');
        box.appendChild(open);

        function show() {
            var has = text.textContent !== '';
            text.hidden = !has;
            box.classList.toggle('quiz-note-empty', !has);
            open.textContent = has ? 'Edit note' : (part === '' ? '+ Add a note on the whole lesson' : '+ Add a note');
            open.setAttribute('aria-label', (has ? 'Edit note on ' : 'Add a note on ') + name);
            open.hidden = false;
        }

        open.addEventListener('click', function () {
            var form = el('form', 'quiz-note-form');
            var input = el('textarea', 'input');
            var status = el('p', 'hint');
            var row = el('p', 'btn-row');
            var save = el('button', 'btn btn-sm', 'Save note');
            var cancel = el('button', 'btn btn-secondary btn-sm', 'Cancel');
            var dirty = function () { return input.value !== text.textContent; };
            save.type = 'submit';
            input.value = text.textContent;
            input.rows = 4;
            input.maxLength = Number(study.dataset.noteMax);
            input.setAttribute('aria-label', 'Note on ' + name);
            status.setAttribute('role', 'status');
            if (text.textContent !== '') { status.textContent = 'Clear the text and save to delete this note.'; }
            row.append(save, cancel);
            form.append(input, status, row);
            text.hidden = open.hidden = true;
            box.classList.remove('quiz-note-empty');
            box.appendChild(form);
            editing.push(dirty);
            input.focus();

            function close() {
                editing.splice(editing.indexOf(dirty), 1);
                form.remove();
                show();
                open.focus();
            }

            cancel.addEventListener('click', close);
            form.addEventListener('submit', function (event) {
                event.preventDefault();
                save.disabled = cancel.disabled = input.readOnly = true;
                status.textContent = 'Saving…';
                site.postJson(study.dataset.noteUrl, { part: part, text: input.value }).then(function (reply) {
                    text.textContent = reply.text;
                    close();
                }).catch(function (error) {
                    save.disabled = cancel.disabled = input.readOnly = false;
                    status.textContent = 'Not saved. ' + (error.message || 'Please try again.');
                });
            });
        });
        show();
    });

    window.addEventListener('beforeunload', function (event) {
        if (editing.some(function (dirty) { return dirty(); })) { event.preventDefault(); }
    });
})();
