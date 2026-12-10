// Tier List Maker: uploads a big pick of files in several requests, so a few hundred photos or videos
// don't have to fit in one. Used by the dashboard (new list) and the editor (add files).
//
//   var result = await tierUpload.run(files, {
//       first: function (batch) { return Promise.resolve({ uploaded: [...], skipped: [...] }); },  // first request
//       next:  function (batch, first) { ... },                                                  // the others; `first` is the first result
//       progress: function (sent, total) { ... }                                                  // after each request
//   });
//
// It resolves to { uploaded: [...], skipped: [...] } across every request. If a request fails it rejects with an Error
// that carries `uploaded` and `skipped` so far, and `sent` (files in requests that finished).
(function () {
    'use strict';

    // Per request. The server takes 50 files and 96 MB (deploy/install.sh); Cloudflare takes 100 MB.
    var MAX_FILES = 40;
    var MAX_BYTES = 60 * 1024 * 1024;

    function split(files) {
        var batches = [];
        var batch = [];
        var bytes = 0;
        files.forEach(function (file) {
            if (batch.length && (batch.length >= MAX_FILES || bytes + file.size > MAX_BYTES)) {
                batches.push(batch);
                batch = [];
                bytes = 0;
            }
            batch.push(file);
            bytes += file.size;
        });
        if (batch.length) batches.push(batch);
        return batches.length ? batches : [[]];   // no files: still make the one request (a new list with no files)
    }

    async function run(files, handlers) {
        var batches = split(Array.prototype.slice.call(files));
        var total = files.length;
        var sent = 0;
        var all = { uploaded: [], skipped: [] };
        var first = null;

        for (var i = 0; i < batches.length; i++) {
            var result;
            try {
                result = i === 0 ? await handlers.first(batches[i]) : await handlers.next(batches[i], first);
            } catch (error) {
                error.uploaded = all.uploaded;
                error.skipped = all.skipped;
                error.sent = sent;
                throw error;
            }
            if (i === 0) first = result;
            all.uploaded = all.uploaded.concat(result.uploaded || []);
            all.skipped = all.skipped.concat(result.skipped || []);
            sent += batches[i].length;
            if (handlers.progress) handlers.progress(sent, total);
        }
        return all;
    }

    function formData(batch, extra) {
        var data = new FormData();
        Object.keys(extra || {}).forEach(function (key) { data.append(key, extra[key]); });
        batch.forEach(function (file) { data.append('filesInput[]', file); });
        return data;
    }

    window.tierUpload = { run: run, formData: formData };
})();
