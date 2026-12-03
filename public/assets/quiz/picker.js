// Course picker: choose a course, expand a section, open a lesson's quiz in a new tab.
(function () {
    'use strict';

    var main = document.getElementById('quiz-picker');
    var select = document.getElementById('courseSelect');
    var sectionsEl = document.getElementById('sections');
    var titleEl = document.getElementById('sectionTitle');
    var courses = JSON.parse(main.dataset.courses || '[]');

    // "Section 2: Book Chapter 1 - Safety" -> "Section 2: Safety"
    function formatSectionTitle(str) {
        return str.replace(/Book Chapter \d+ - /, '');
    }

    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) { node.className = className; }
        if (text !== undefined) { node.textContent = text; }
        return node;
    }

    function currentCourse() {
        return new URLSearchParams(window.location.search).get('course') || '';
    }

    function lessonUrl(course, detail) {
        var params = new URLSearchParams({ course: course, detail: detail });
        return '/quiz/lesson?' + params.toString();
    }

    function subSection(course, name) {
        var p = el('p');
        var link = el('a', 'ss-button');
        link.href = lessonUrl(course, name);
        link.target = '_blank';
        link.rel = 'noopener';
        link.appendChild(el('span', '', name));
        link.appendChild(el('span', 'icon', '→'));
        p.appendChild(link);
        return p;
    }

    function sectionItem(course, section) {
        var item = el('li', 'section-item');
        var button = el('button', 'section-button');
        button.type = 'button';
        button.setAttribute('aria-expanded', 'false');
        button.appendChild(el('span', '', formatSectionTitle(section.title || '')));
        button.appendChild(el('span', 'icon', '▾'));

        var body = el('div', 'section-div');
        body.hidden = true;
        (section.subSections || []).forEach(function (name) {
            body.appendChild(subSection(course, name));
        });

        button.addEventListener('click', function () {
            body.hidden = !body.hidden;
            button.setAttribute('aria-expanded', String(!body.hidden));
        });

        item.appendChild(button);
        item.appendChild(body);
        return item;
    }

    function render() {
        var folder = currentCourse();
        sectionsEl.textContent = '';
        titleEl.textContent = '';

        var course = courses.filter(function (c) { return c.folder === folder; })[0];
        var sections = course ? course.sections : [];

        if (sections.length) {
            titleEl.textContent = 'Sections';
        } else if (folder) {
            titleEl.textContent = 'No sections in this course';
        }
        sections.forEach(function (section) {
            sectionsEl.appendChild(sectionItem(folder, section));
        });
    }

    select.addEventListener('change', function () {
        var url = new URL(window.location.href);
        if (select.value) {
            url.searchParams.set('course', select.value);
        } else {
            url.searchParams.delete('course');
        }
        window.history.pushState({}, '', url.href);
        render();
    });

    window.addEventListener('popstate', function () {
        select.value = currentCourse();
        render();
    });

    select.value = currentCourse();
    render();
})();
