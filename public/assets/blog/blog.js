// Adds a "Copy" button to code blocks in a blog post.
(function () {
    'use strict';

    document.querySelectorAll('.prose pre').forEach(function (pre) {
        var code = pre.querySelector('code');
        if (!code || !navigator.clipboard) return;

        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'copy-btn';
        btn.textContent = 'Copy';
        btn.addEventListener('click', function () {
            navigator.clipboard.writeText(code.textContent || '').then(function () {
                btn.textContent = 'Copied';
                setTimeout(function () { btn.textContent = 'Copy'; }, 1500);
            });
        });
        pre.appendChild(btn);
    });
})();
