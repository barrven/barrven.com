// Minimal QR code generator: byte mode, error correction level M, versions
// 1-10 (up to 213 bytes), which is plenty for a join link. No dependencies.
//
//   QR.matrix(text)           -> array of rows of booleans (true = dark module)
//   QR.render(element, text)  -> draws it into element as an inline SVG
//
// Follows ISO/IEC 18004: Reed-Solomon over GF(256) with polynomial 0x11D, the
// standard function patterns, zig-zag data placement and the 8 data masks
// (the one with the lowest penalty score wins).
(function () {
    'use strict';

    var MAX_VERSION = 10;
    // Level M: error correction codewords per block, and number of blocks, by version (index = version)
    var EC_PER_BLOCK = [0, 10, 16, 26, 18, 24, 16, 18, 22, 22, 26];
    var NUM_BLOCKS = [0, 1, 1, 1, 2, 2, 4, 4, 4, 5, 5];
    var FORMAT_BITS_M = 0;   // the 2-bit code for level M

    // ---- Version geometry ----

    function alignPositions(version) {
        if (version === 1) return [];
        var count = Math.floor(version / 7) + 2;
        var size = version * 4 + 17;
        var step = Math.ceil((version * 4 + 4) / (count * 2 - 2)) * 2;
        var result = [6];
        for (var pos = size - 7; result.length < count; pos -= step) result.splice(1, 0, pos);
        return result;
    }

    function rawModules(version) {
        var n = (16 * version + 128) * version + 64;
        if (version >= 2) {
            var count = Math.floor(version / 7) + 2;
            n -= (25 * count - 10) * count - 55;
            if (version >= 7) n -= 36;
        }
        return n;
    }

    function dataCodewords(version) {
        return Math.floor(rawModules(version) / 8) - EC_PER_BLOCK[version] * NUM_BLOCKS[version];
    }

    // ---- Reed-Solomon ----

    function gfMul(x, y) {
        var z = 0;
        for (var i = 7; i >= 0; i--) {
            z = (z << 1) ^ ((z >>> 7) * 0x11D);
            z ^= ((y >>> i) & 1) * x;
        }
        return z;
    }

    function rsGenerator(degree) {
        var coefs = [];
        for (var i = 0; i < degree - 1; i++) coefs.push(0);
        coefs.push(1);   // start with the monomial x^0
        var root = 1;
        for (var d = 0; d < degree; d++) {
            // multiply the polynomial by (x - root)
            for (var j = 0; j < coefs.length; j++) {
                coefs[j] = gfMul(coefs[j], root);
                if (j + 1 < coefs.length) coefs[j] ^= coefs[j + 1];
            }
            root = gfMul(root, 0x02);
        }
        return coefs;
    }

    function rsRemainder(data, gen) {
        var result = gen.map(function () { return 0; });
        data.forEach(function (b) {
            var factor = b ^ result.shift();
            result.push(0);
            gen.forEach(function (coef, i) { result[i] ^= gfMul(coef, factor); });
        });
        return result;
    }

    // ---- Encoding ----

    function utf8Bytes(text) {
        var s = unescape(encodeURIComponent(text));
        var bytes = [];
        for (var i = 0; i < s.length; i++) bytes.push(s.charCodeAt(i));
        return bytes;
    }

    function buildCodewords(bytes) {
        var version = 0;
        for (var v = 1; v <= MAX_VERSION; v++) {
            var countBits = v < 10 ? 8 : 16;
            if (4 + countBits + bytes.length * 8 <= dataCodewords(v) * 8) { version = v; break; }
        }
        if (!version) throw new Error('Text too long for QR code');

        var bits = [];
        function put(value, length) {
            for (var i = length - 1; i >= 0; i--) bits.push((value >>> i) & 1);
        }
        put(0x4, 4);                              // byte mode
        put(bytes.length, version < 10 ? 8 : 16); // character count
        bytes.forEach(function (b) { put(b, 8); });

        var capacity = dataCodewords(version) * 8;
        put(0, Math.min(4, capacity - bits.length));   // terminator
        while (bits.length % 8) bits.push(0);
        for (var pad = 0xEC; bits.length < capacity; pad ^= 0xEC ^ 0x11) put(pad, 8);

        var data = [];
        for (var i = 0; i < bits.length; i += 8) {
            var byte = 0;
            for (var j = 0; j < 8; j++) byte = (byte << 1) | bits[i + j];
            data.push(byte);
        }

        // Split into blocks, add error correction to each, then interleave
        var numBlocks = NUM_BLOCKS[version];
        var ecLen = EC_PER_BLOCK[version];
        var rawCodewords = Math.floor(rawModules(version) / 8);
        var numShort = numBlocks - (rawCodewords % numBlocks);
        var shortLen = Math.floor(rawCodewords / numBlocks) - ecLen;
        var gen = rsGenerator(ecLen);

        var blocks = [];
        for (var b = 0, k = 0; b < numBlocks; b++) {
            var len = shortLen + (b < numShort ? 0 : 1);
            var chunk = data.slice(k, k + len);
            k += len;
            blocks.push({ data: chunk, ec: rsRemainder(chunk, gen) });
        }

        var result = [];
        for (var col = 0; col <= shortLen; col++) {
            blocks.forEach(function (block) {
                if (col < block.data.length) result.push(block.data[col]);
            });
        }
        for (var e = 0; e < ecLen; e++) {
            blocks.forEach(function (block) { result.push(block.ec[e]); });
        }

        return { version: version, codewords: result };
    }

    // ---- Drawing the matrix ----

    function bit(x, i) { return ((x >>> i) & 1) !== 0; }

    function makeMatrix(version, codewords) {
        var size = version * 4 + 17;
        var modules = [];
        var isFunction = [];
        for (var y = 0; y < size; y++) {
            modules.push(new Array(size).fill(false));
            isFunction.push(new Array(size).fill(false));
        }

        function setFunction(x, y, dark) {
            modules[y][x] = dark;
            isFunction[y][x] = true;
        }

        function finder(cx, cy) {
            for (var dy = -4; dy <= 4; dy++) {
                for (var dx = -4; dx <= 4; dx++) {
                    var dist = Math.max(Math.abs(dx), Math.abs(dy));
                    var x = cx + dx, y = cy + dy;
                    if (x >= 0 && x < size && y >= 0 && y < size) setFunction(x, y, dist !== 2 && dist !== 4);
                }
            }
        }

        function alignment(cx, cy) {
            for (var dy = -2; dy <= 2; dy++) {
                for (var dx = -2; dx <= 2; dx++) {
                    setFunction(cx + dx, cy + dy, Math.max(Math.abs(dx), Math.abs(dy)) !== 1);
                }
            }
        }

        function formatBits(mask) {
            var data = (FORMAT_BITS_M << 3) | mask;
            var rem = data;
            for (var i = 0; i < 10; i++) rem = (rem << 1) ^ ((rem >>> 9) * 0x537);
            var bits = ((data << 10) | rem) ^ 0x5412;
            var i2;
            for (i2 = 0; i2 <= 5; i2++) setFunction(8, i2, bit(bits, i2));
            setFunction(8, 7, bit(bits, 6));
            setFunction(8, 8, bit(bits, 7));
            setFunction(7, 8, bit(bits, 8));
            for (i2 = 9; i2 < 15; i2++) setFunction(14 - i2, 8, bit(bits, i2));
            for (i2 = 0; i2 < 8; i2++) setFunction(size - 1 - i2, 8, bit(bits, i2));
            for (i2 = 8; i2 < 15; i2++) setFunction(8, size - 15 + i2, bit(bits, i2));
            setFunction(8, size - 8, true);   // the always-dark module
        }

        function versionBits() {
            if (version < 7) return;
            var rem = version;
            for (var i = 0; i < 12; i++) rem = (rem << 1) ^ ((rem >>> 11) * 0x1F25);
            var bits = (version << 12) | rem;
            for (var j = 0; j < 18; j++) {
                var a = size - 11 + (j % 3), b = Math.floor(j / 3);
                setFunction(a, b, bit(bits, j));
                setFunction(b, a, bit(bits, j));
            }
        }

        // Function patterns
        for (var i = 0; i < size; i++) {
            setFunction(6, i, i % 2 === 0);
            setFunction(i, 6, i % 2 === 0);
        }
        finder(3, 3);
        finder(size - 4, 3);
        finder(3, size - 4);
        var pos = alignPositions(version);
        pos.forEach(function (px, ix) {
            pos.forEach(function (py, iy) {
                var onFinder = (ix === 0 && iy === 0) || (ix === 0 && iy === pos.length - 1) || (ix === pos.length - 1 && iy === 0);
                if (!onFinder) alignment(px, py);
            });
        });
        formatBits(0);   // placeholder so these cells count as function modules
        versionBits();

        // Data, zig-zagging up and down in pairs of columns from the right
        var n = 0;
        for (var right = size - 1; right >= 1; right -= 2) {
            if (right === 6) right = 5;   // skip the vertical timing column
            for (var vert = 0; vert < size; vert++) {
                for (var j = 0; j < 2; j++) {
                    var x = right - j;
                    var upward = ((right + 1) & 2) === 0;
                    var y = upward ? size - 1 - vert : vert;
                    if (!isFunction[y][x] && n < codewords.length * 8) {
                        modules[y][x] = bit(codewords[n >>> 3], 7 - (n & 7));
                        n++;
                    }
                }
            }
        }

        function applyMask(mask) {
            for (var y = 0; y < size; y++) {
                for (var x = 0; x < size; x++) {
                    var invert;
                    switch (mask) {
                        case 0: invert = (x + y) % 2 === 0; break;
                        case 1: invert = y % 2 === 0; break;
                        case 2: invert = x % 3 === 0; break;
                        case 3: invert = (x + y) % 3 === 0; break;
                        case 4: invert = (Math.floor(x / 3) + Math.floor(y / 2)) % 2 === 0; break;
                        case 5: invert = x * y % 2 + x * y % 3 === 0; break;
                        case 6: invert = (x * y % 2 + x * y % 3) % 2 === 0; break;
                        default: invert = ((x + y) % 2 + x * y % 3) % 2 === 0;
                    }
                    if (!isFunction[y][x] && invert) modules[y][x] = !modules[y][x];
                }
            }
        }

        function penalty() {
            var score = 0, x, y, k;
            // Runs of 5+ same-coloured modules, in rows then columns
            for (var dir = 0; dir < 2; dir++) {
                for (var a = 0; a < size; a++) {
                    var run = 1;
                    for (var b = 1; b < size; b++) {
                        var cur = dir ? modules[b][a] : modules[a][b];
                        var prev = dir ? modules[b - 1][a] : modules[a][b - 1];
                        if (cur === prev) {
                            run++;
                            if (run === 5) score += 3; else if (run > 5) score++;
                        } else {
                            run = 1;
                        }
                    }
                }
            }
            // 2x2 blocks of one colour
            for (y = 0; y < size - 1; y++) {
                for (x = 0; x < size - 1; x++) {
                    var c = modules[y][x];
                    if (c === modules[y][x + 1] && c === modules[y + 1][x] && c === modules[y + 1][x + 1]) score += 3;
                }
            }
            // Finder-like patterns 1011101 with 4 light modules on a side
            var pattern = [true, false, true, true, true, false, true];
            for (var d2 = 0; d2 < 2; d2++) {
                for (var p = 0; p < size; p++) {
                    for (var q = 0; q <= size - 7; q++) {
                        var match = true;
                        for (k = 0; k < 7 && match; k++) {
                            match = (d2 ? modules[q + k][p] : modules[p][q + k]) === pattern[k];
                        }
                        if (!match) continue;
                        var lightBefore = true, lightAfter = true;
                        for (k = 1; k <= 4; k++) {
                            var bq = q - k, aq = q + 6 + k;
                            if (bq >= 0 && (d2 ? modules[bq][p] : modules[p][bq])) lightBefore = false;
                            if (aq < size && (d2 ? modules[aq][p] : modules[p][aq])) lightAfter = false;
                        }
                        if (lightBefore || lightAfter) score += 40;
                    }
                }
            }
            // Dark/light balance
            var dark = 0;
            modules.forEach(function (row) { row.forEach(function (m) { if (m) dark++; }); });
            score += Math.floor(Math.abs(dark * 20 - size * size * 10) / (size * size)) * 10;
            return score;
        }

        var bestMask = 0, bestScore = Infinity;
        for (var mask = 0; mask < 8; mask++) {
            applyMask(mask);
            formatBits(mask);
            var score = penalty();
            if (score < bestScore) { bestScore = score; bestMask = mask; }
            applyMask(mask);   // masks are their own inverse
        }
        applyMask(bestMask);
        formatBits(bestMask);

        return modules;
    }

    function matrix(text) {
        var built = buildCodewords(utf8Bytes(text));
        return makeMatrix(built.version, built.codewords);
    }

    // Draws dark-on-light with the 4-module quiet zone scanners need, whatever the page theme.
    function render(element, text) {
        var m = matrix(text);
        var quiet = 4;
        var dim = m.length + quiet * 2;
        var NS = 'http://www.w3.org/2000/svg';

        var svg = document.createElementNS(NS, 'svg');
        svg.setAttribute('viewBox', '0 0 ' + dim + ' ' + dim);
        svg.setAttribute('shape-rendering', 'crispEdges');
        svg.setAttribute('aria-hidden', 'true');

        var bg = document.createElementNS(NS, 'rect');
        bg.setAttribute('width', String(dim));
        bg.setAttribute('height', String(dim));
        bg.setAttribute('fill', '#ffffff');
        svg.appendChild(bg);

        var d = '';
        m.forEach(function (row, y) {
            row.forEach(function (dark, x) {
                if (dark) d += 'M' + (x + quiet) + ',' + (y + quiet) + 'h1v1h-1z';
            });
        });
        var path = document.createElementNS(NS, 'path');
        path.setAttribute('d', d);
        path.setAttribute('fill', '#000000');
        svg.appendChild(path);

        element.innerHTML = '';
        element.appendChild(svg);
    }

    var api = { matrix: matrix, render: render, _internals: { rsGenerator: rsGenerator, rsRemainder: rsRemainder } };
    if (typeof window !== 'undefined') window.QR = api;
    // Exposed so the encoder can be tested in Node
    if (typeof module !== 'undefined') module.exports = api;
})();
