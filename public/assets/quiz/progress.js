// Which lessons this browser has marked as read (decisions.md D28). localStorage only, in a
// key of its own, so the stats (stats.js) keep their shape and resetting them keeps this.
//   study page:  the "Mark as read" button
//   course page: a tick beside each read lesson, and how many are read
(function () {
    'use strict';

    var KEY = 'quiz.read.v1';   // {"<course>/<lesson>": time marked}
    var memory = {};            // used when storage is blocked

    function load() {
        try {
            var data = JSON.parse(localStorage.getItem(KEY) || '{}');
            return data && typeof data === 'object' && !Array.isArray(data) ? data : {};
        } catch (e) {
            return memory;
        }
    }

    function isRead(key) {
        return Object.prototype.hasOwnProperty.call(load(), key);
    }

    function setRead(key, read) {
        var data = load();   // re-read, so two tabs can't overwrite each other
        if (read) { data[key] = Date.now(); } else { delete data[key]; }
        memory = data;
        try { localStorage.setItem(KEY, JSON.stringify(data)); } catch (e) { /* kept for this page view */ }
    }

    var study = document.getElementById('quiz-study');
    var course = document.getElementById('quiz-course');

    function renderStudy() {
        var button = study.querySelector('[data-mark-read]');
        var read = isRead(study.dataset.course + '/' + study.dataset.lesson);
        button.hidden = false;
        button.setAttribute('aria-pressed', String(read));
        button.textContent = read ? '✓ Read' : 'Mark as read';
    }

    function renderCourse() {
        var links = course.querySelectorAll('[data-study-lesson]');
        var count = 0;
        links.forEach(function (link) {
            var read = isRead(course.dataset.course + '/' + link.dataset.studyLesson);
            if (read) { count++; }
            link.querySelector('[data-read-mark]').hidden = !read;
        });
        var status = course.querySelector('[data-read-count]');
        if (status) {
            status.hidden = count === 0;
            status.textContent = count + ' of ' + links.length + ' lessons read.';
        }
    }

    function render() {
        if (study) { renderStudy(); }
        if (course) { renderCourse(); }
    }

    if (study) {
        study.querySelector('[data-mark-read]').addEventListener('click', function () {
            var key = study.dataset.course + '/' + study.dataset.lesson;
            setRead(key, !isRead(key));
            render();
        });
    }
    window.addEventListener('storage', render);
    window.addEventListener('pageshow', render);   // also when coming back with the Back button
    render();
})();
