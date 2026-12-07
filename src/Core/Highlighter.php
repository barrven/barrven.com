<?php

declare(strict_types=1);

namespace Core;

/**
 * Semantic syntax highlighting for code, done on the server with no
 * dependencies and no JavaScript. Core\Markdown runs every fenced code block
 * that names a language through it.
 *
 * "Semantic" in two ways:
 *  - Classes say what a token is (tok-keyword, tok-function, tok-type, ...),
 *    never what colour it is. The palette lives in CSS: each theme's --syn-*
 *    tokens (core/themes/) and the .tok-* rules in core/site.css.
 *  - After lexing, a second pass reads the tokens around each name to work out
 *    what it means: a function being defined or called, a class after `new` or
 *    before `::`, a property after `->` or `.`, a table after FROM, the command
 *    word of a shell pipeline, a CSS property versus a selector. Definitions
 *    also get tok-def.
 *
 * Safe by construction: every piece of source text is HTML-escaped and the
 * only markup added is <span class="tok-..."> with class names from ROLES.
 * Unknown languages return null so the caller can fall back to plain text.
 *
 *   (new Highlighter())->highlight($code, 'php');   // HTML, or null
 *
 * Languages (aliases): php, javascript (js, mjs, cjs, jsx), typescript (ts, tsx),
 * json, css, html (htm, xml, svg, musicxml), sql (sqlite, mysql, postgres),
 * bash (sh, shell, zsh), python (py), yaml (yml), markdown (md), diff (patch).
 *
 * How it works: each language is a list of [role, regex] rules, joined into one
 * alternation and scanned left to right. A rule's role may be a closure that
 * turns the match into several tokens (a string with interpolation, an HTML tag,
 * a nested code fence), which is how languages embed each other. Then the
 * language's classify step refines generic `ident` tokens into roles.
 */
final class Highlighter
{
    /** Roles that become tok-<role> classes. Any other role renders as plain text. */
    private const ROLES = [
        'comment', 'string', 'escape', 'interpolation', 'number', 'constant',
        'keyword', 'operator', 'punctuation', 'variable', 'function', 'type',
        'builtin', 'property', 'tag', 'attr', 'selector', 'regex', 'meta',
        'heading', 'strong', 'emphasis', 'link', 'inserted', 'deleted', 'def',
    ];

    private const ALIASES = [
        'php' => 'php', 'phtml' => 'php',
        'javascript' => 'javascript', 'js' => 'javascript', 'mjs' => 'javascript', 'cjs' => 'javascript', 'jsx' => 'javascript',
        'typescript' => 'typescript', 'ts' => 'typescript', 'tsx' => 'typescript',
        'json' => 'json', 'jsonc' => 'json',
        'css' => 'css',
        'html' => 'markup', 'htm' => 'markup', 'xhtml' => 'markup', 'xml' => 'markup', 'svg' => 'markup', 'musicxml' => 'markup',
        'sql' => 'sql', 'sqlite' => 'sql', 'mysql' => 'sql', 'postgres' => 'sql', 'postgresql' => 'sql', 'psql' => 'sql',
        'bash' => 'bash', 'sh' => 'bash', 'shell' => 'bash', 'zsh' => 'bash',
        'python' => 'python', 'py' => 'python',
        'yaml' => 'yaml', 'yml' => 'yaml',
        'markdown' => 'markdown', 'md' => 'markdown',
        'diff' => 'diff', 'patch' => 'diff',
    ];

    // Regex pieces shared by several languages.
    private const DQ = '"(?:[^"\\\\]|\\\\[\s\S])*+"';
    private const SQ = '\'(?:[^\'\\\\]|\\\\[\s\S])*+\'';
    private const DQ_LINE = '"(?:[^"\\\\\n]|\\\\[\s\S])*+"';
    private const SQ_LINE = '\'(?:[^\'\\\\\n]|\\\\[\s\S])*+\'';
    private const BLOCK_COMMENT = '/\*[\s\S]*?(?:\*/|\z)';
    private const NUMBER = '(?<![\w$.])(?:0[xX][\da-fA-F_]+|0[bB][01_]+|0[oO][0-7_]+|(?:\d[\d_]*(?:\.\d[\d_]*)?|\.\d[\d_]*)(?:[eE][+-]?\d[\d_]*)?)';

    /** Compiled grammars, by internal name. @var array<string, array{pattern:string, rules:list<array{0:string|\Closure,1:string,2:?\Closure}>, gap:string, classify:?\Closure}> */
    private array $grammars = [];

    public function supports(string $lang): bool
    {
        return isset(self::ALIASES[strtolower($lang)]);
    }

    /** HTML for the code (escaped, with tok-* spans), or null if the language is unknown. */
    public function highlight(string $code, string $lang): ?string
    {
        $name = self::ALIASES[strtolower($lang)] ?? null;
        $tokens = $name === null ? null : $this->tokens($code, $name);

        return $tokens === null ? null : $this->render($tokens);
    }

    // ------------------------------------------------------------------ engine

    /**
     * Lexed and classified tokens. A token is [role, text] or, for a token with
     * structure inside it (a string with interpolation), [role, list of tokens].
     *
     * @return list<array{0:string,1:string|array}>|null
     */
    private function tokens(string $code, string $lang): ?array
    {
        if ($lang === 'php' && preg_match('/<\?(?:php\b|=)/i', $code) === 1) {
            return $this->phpTemplate($code);
        }

        $tokens = $this->lex($code, $lang);
        $classify = $this->grammar($lang)['classify'];

        return $tokens === null || $classify === null ? $tokens : $classify($tokens);
    }

    /** @return list<array{0:string,1:string|array}>|null */
    private function lex(string $code, string $lang): ?array
    {
        return $this->scan($code, $lang, 0, null)[0] ?? null;
    }

    /**
     * Scans from $pos until the end, or until a token equal to $stop has been
     * emitted (used to stop PHP at `?>`).
     *
     * @return array{0: list<array{0:string,1:string|array}>, 1: int}|null null if PCRE failed
     */
    private function scan(string $code, string $lang, int $pos, ?string $stop): ?array
    {
        $g = $this->grammar($lang);
        $len = strlen($code);
        $out = [];
        $last = null; // last significant token, for context-sensitive rules

        while ($pos < $len) {
            $found = preg_match($g['pattern'], $code, $m, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL, $pos);
            if ($found === false) {
                return null;
            }
            if ($found === 0) {
                $out[] = [$g['gap'], substr($code, $pos)];
                $pos = $len;
                break;
            }

            [$text, $start] = $m[0];
            if ($start > $pos) {
                $out[] = [$g['gap'], substr($code, $pos, $start - $pos)];
            }
            if ($text === '') { // never expected; step over one character so we can't loop
                $step = 1;
                while ($start + $step < $len && (ord($code[$start + $step]) & 0xC0) === 0x80) {
                    $step++;
                }
                $out[] = [$g['gap'], substr($code, $start, $step)];
                $pos = $start + $step;
                continue;
            }

            $rule = null;
            foreach ($g['rules'] as $n => $candidate) {
                if ($m['r' . $n][0] !== null) {
                    $rule = $candidate;
                    break;
                }
            }
            [$role, , $guard] = $rule ?? ['', '', null];

            if ($guard !== null && !$guard($last)) {
                // Not allowed here, e.g. "/" after a value is division, not a regex.
                $text = $text[0];
                $role = 'operator';
            }
            $pos = $start + strlen($text);

            foreach (is_string($role) ? [[$role, $text]] : $role($text) as $token) {
                $out[] = $token;
                if ($token[0] !== $g['gap'] && $token[0] !== 'comment') {
                    $last = $token;
                }
            }

            if ($stop !== null && $text === $stop) {
                break;
            }
        }

        return [$out, $pos];
    }

    /** @return array{pattern:string, rules:list<array{0:string|\Closure,1:string,2:?\Closure}>, gap:string, classify:?\Closure} */
    private function grammar(string $lang): array
    {
        if (!isset($this->grammars[$lang])) {
            $def = $this->define($lang);
            $rules = [];
            $alternatives = [];
            foreach ($def['rules'] as $n => $rule) {
                $rules[] = [$rule[0], $rule[1], $rule[2] ?? null];
                $alternatives[] = '(?<r' . $n . '>' . $rule[1] . ')';
            }
            // \x01 as the delimiter: every printable character appears in some rule.
            $this->grammars[$lang] = [
                'pattern' => "\x01" . implode('|', $alternatives) . "\x01",
                'rules' => $rules,
                'gap' => $def['gap'] ?? '',
                'classify' => $def['classify'] ?? null,
            ];
        }

        return $this->grammars[$lang];
    }

    /** @param list<array{0:string,1:string|array}> $tokens */
    private function render(array $tokens, string $parent = ''): string
    {
        $html = '';
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            [$role, $content] = $tokens[$i];
            $class = $role === $parent ? null : $this->classFor($role);

            if (is_array($content)) {
                $inner = $this->render($content, $role);
            } else {
                // Merge neighbours that would get the same span.
                while ($i + 1 < $count && is_string($tokens[$i + 1][1])
                    && ($tokens[$i + 1][0] === $role || ($class === null && $this->classFor($tokens[$i + 1][0]) === null))) {
                    $content .= $tokens[++$i][1];
                }
                $inner = htmlspecialchars($content, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }

            $html .= $class === null ? $inner : '<span class="' . $class . '">' . $inner . '</span>';
        }

        return $html;
    }

    /** "function def" -> "tok-function tok-def"; null for roles that render plain. */
    private function classFor(string $role): ?string
    {
        static $cache = [];

        if (!array_key_exists($role, $cache)) {
            $classes = [];
            foreach (explode(' ', $role) as $part) {
                if (in_array($part, self::ROLES, true)) {
                    $classes[] = 'tok-' . $part;
                }
            }
            $cache[$role] = $classes === [] ? null : implode(' ', $classes);
        }

        return $cache[$role];
    }

    // ----------------------------------------------------------- rule helpers

    /** @return array<string, int> */
    private static function set(string $words): array
    {
        return array_flip(preg_split('/\s+/', trim($words)) ?: []);
    }

    /** A string token whose inside is lexed with a sub-grammar (escapes, interpolation). */
    private function str(string $inside, string $role = 'string'): \Closure
    {
        return function (string $s) use ($inside, $role): array {
            $kids = $this->lex($s, $inside);

            return [[$role, $kids === null || count($kids) === 1 ? $s : $kids]];
        };
    }

    /** Code embedded in a string, e.g. ${expr}: delimiters are punctuation, the middle is $lang. */
    private function embed(string $lang, int $open, int $close): \Closure
    {
        return function (string $s) use ($lang, $open, $close): array {
            $middle = substr($s, $open, strlen($s) - $open - $close);

            return [['interpolation', [
                ['punctuation', substr($s, 0, $open)],
                ...($this->tokens($middle, $lang) ?? [['', $middle]]),
                ['punctuation', substr($s, -$close)],
            ]]];
        };
    }

    /** Index of the next significant (non-space, non-comment) token after $i, before $limit. */
    private static function nextSig(array $t, int $i, ?int $limit = null): ?int
    {
        $limit ??= count($t);
        for ($j = $i + 1; $j < $limit; $j++) {
            if ($t[$j][0] !== '' && $t[$j][0] !== 'comment') {
                return $j;
            }
        }

        return null;
    }

    // ------------------------------------------------------ semantic: C-like

    /**
     * Refines `ident` tokens using the tokens around them. $c holds the
     * language's word sets (keywords, constants, types, builtins, variables,
     * soft keywords, defFn/defType/refType: words that make the next name a
     * function definition, a type definition or a type) and switches
     * (ci: case-insensitive, caps: ALL_CAPS is a constant, pascal: PascalCase
     * is a type, member: member-access operators, hook: language-specific rules).
     */
    private function classifyCode(array $t, array $c): array
    {
        $sig = [];
        foreach ($t as $i => $token) {
            if ($token[0] !== '' && $token[0] !== 'comment') {
                $sig[] = $i;
            }
        }

        $lexical = array_map(static fn (array $token): string => $token[0], $t);
        // Text of the k-th significant token: '' for structured tokens, null past either end.
        $at = static fn (int $k): ?string => isset($sig[$k]) ? (is_string($t[$sig[$k]][1]) ? $t[$sig[$k]][1] : '') : null;
        $roleAt = static fn (int $k): ?string => isset($sig[$k]) ? $lexical[$sig[$k]] : null;

        foreach ($sig as $k => $i) {
            if ($lexical[$i] === 'ident' || $lexical[$i] === 'qident') {
                $t[$i][0] = $this->nameRole($t[$i][1], $lexical[$i] === 'ident', $k, $c, $at, $roleAt);
            }
        }

        return $t;
    }

    private function nameRole(string $w, bool $bare, int $k, array $c, \Closure $at, \Closure $roleAt): string
    {
        $ci = $c['ci'] ?? false;
        $in = static fn (string $set, ?string $s): bool => $s !== null && isset($c[$set][$ci ? strtolower($s) : $s]);
        $prev = $at($k - 1);
        $next = $at($k + 1);

        // $obj->name, obj.name, Foo::NAME
        if ($prev !== null && in_array($prev, $c['member'] ?? [], true) && in_array($roleAt($k - 1), ['operator', 'punctuation'], true)) {
            if ($next === '(') {
                return 'function';
            }
            if ($prev === '::') {
                return strtolower($w) === 'class' ? 'keyword' : 'constant';
            }

            return 'property';
        }

        if ($bare) {
            if ($in('constants', $w)) {
                return 'constant';
            }
            if ($in('keywords', $w)) {
                return 'keyword';
            }
            // Contextual keywords (from, as, type, match...) only when they read like one.
            if ($in('soft', $w) && !in_array($next, [null, '(', ')', '=', ':', ',', ';', '.', ']', '}', '=>'], true)) {
                return 'keyword';
            }
        }

        if (isset($c['hook']) && ($role = $c['hook']($w, $k, $at, $roleAt)) !== null) {
            return $role;
        }

        return match (true) {
            $in('defFn', $prev) => 'function def',
            $in('defType', $prev) => 'type def',
            $in('refType', $prev) => 'type',
            $next === '::' => 'type',
            $in('builtins', $w) => 'builtin',
            $in('variables', $w) => 'variable',
            $next === '(' => 'function',
            $in('types', $w) => 'type',
            !empty($c['caps']) && strlen($w) > 1 && preg_match('/^_*[A-Z][A-Z0-9_]*$/', $w) === 1 => 'constant',
            !empty($c['pascal']) && preg_match('/^\\\\?[A-Z]/', $w) === 1 && preg_match('/[a-z]/', $w) === 1 => 'type',
            str_contains($w, '\\') => 'type', // PHP namespaced name
            default => 'ident',
        };
    }

    /** Index of the ")" matching the "(" at significant index $k. */
    private static function closing(int $k, \Closure $at): ?int
    {
        $depth = 0;
        for ($m = $k; $m < $k + 2000 && ($s = $at($m)) !== null; $m++) {
            if ($s === '(') {
                $depth++;
            } elseif ($s === ')' && --$depth === 0) {
                return $m;
            }
        }

        return null;
    }

    // --------------------------------------------------------------- languages

    /** @return array{rules: list<array>, gap?: string, classify?: \Closure} */
    private function define(string $lang): array
    {
        return match ($lang) {
            'php' => $this->php(),
            'javascript' => $this->javascript(false),
            'typescript' => $this->javascript(true),
            'json' => $this->json(),
            'css' => $this->css(),
            'markup' => $this->markup(),
            'sql' => $this->sql(),
            'bash' => $this->bash(),
            'python' => $this->python(),
            'yaml' => $this->yaml(),
            'markdown' => $this->markdown(),
            'diff' => $this->diff(),

            // Sub-grammars for the inside of strings and tags. Gaps are string text.
            'escapes' => ['gap' => 'string', 'rules' => [
                ['escape', '\\\\(?:u\{[\da-fA-F]+\}|u[\da-fA-F]{4}|x[\da-fA-F]{2}|[0-7]{1,3}|[\s\S])'],
            ]],
            'php:sq' => ['gap' => 'string', 'rules' => [
                ['escape', '\\\\[\\\\\']'],
            ]],
            'php:dq' => ['gap' => 'string', 'rules' => [
                ['escape', '\\\\(?:[nrtvef\\\\$"]|[0-7]{1,3}|x[\da-fA-F]{1,2}|u\{[\da-fA-F]+\})'],
                [$this->embed('php', 1, 1), '\{(?=\$)(?:[^{}]|\{[^{}]*\})*\}'],
                ['variable', '\$\{[^}]*\}'],
                [fn (string $s): array => strpbrk($s, '-[') === false
                    ? [['variable', $s]]
                    : [['interpolation', $this->tokens($s, 'php') ?? [['', $s]]]],
                    '\$[A-Za-z_\x80-\xff][\w\x80-\xff]*(?:->[A-Za-z_]\w*|\[[^\]\n]*\])?'],
            ]],
            'js:tpl' => ['gap' => 'string', 'rules' => [
                ['escape', '\\\\(?:u\{[\da-fA-F]+\}|u[\da-fA-F]{4}|x[\da-fA-F]{2}|[\s\S])'],
                [$this->embed('javascript', 2, 1), '\$\{(?:[^{}`]|\{(?:[^{}`]|\{[^{}`]*\})*\}|`(?:[^`\\\\]|\\\\[\s\S])*`)*\}'],
            ]],
            'bash:dq' => ['gap' => 'string', 'rules' => [
                ['escape', '\\\\[$`"\\\\\n]'],
                [$this->embed('bash', 2, 1), '\$\((?:[^()]|\((?:[^()]|\([^()]*\))*\))*\)'],
                ['variable', '\$(?:\{[^}]*\}|[A-Za-z_]\w*|[0-9@#?$!*-])'],
                [$this->embed('bash', 1, 1), '`[^`]*`'],
            ]],
            'python:f' => ['gap' => 'string', 'rules' => [
                ['escape', '\{\{|\}\}|\\\\[\s\S]'],
                [$this->embed('python', 1, 1), '\{[^{}]*\}'],
            ]],
            'markup:attrs' => ['rules' => [
                ['string', '"[^"]*"|\'[^\']*\''],
                [static function (string $s): array {
                    preg_match('/^=(\s*)(.*)$/s', $s, $m);
                    return [['punctuation', '='], ['', $m[1]], ['string', $m[2]]];
                }, '=[ \t]*[^\s"\'=<>`]+'],
                ['punctuation', '/?>|='],
                ['attr', '[^\s"\'<>/=]+'],
            ]],

            default => throw new \LogicException("No grammar for $lang"),
        };
    }

    private function php(): array
    {
        $cfg = [
            'ci' => true,
            'keywords' => self::set('abstract and as break case catch class clone const continue declare default do echo else elseif empty enddeclare endfor endforeach endif endswitch endwhile enum extends final finally fn for foreach function global goto if implements include include_once instanceof insteadof interface isset list match namespace new or print private protected public readonly require require_once return static switch throw trait try unset use var while xor yield exit die eval'),
            'constants' => self::set('true false null'),
            'types' => self::set('int integer float double string bool boolean array void mixed never iterable object callable self parent'),
            'defFn' => self::set('function fn'),
            'defType' => self::set('class interface trait enum'),
            'refType' => self::set('extends implements new instanceof use namespace insteadof'),
            'member' => ['->', '?->', '::'],
            'caps' => true,
            'pascal' => true,
        ];

        return [
            'rules' => [
                ['meta', '<\?(?:php\b|=)?|\?>'],
                ['comment', self::BLOCK_COMMENT . '|(?://|#(?!\[))(?:[^\n?]|\?(?!>))*'],
                ['meta', '#\[(?:[^\[\]\n]|\[[^\[\]\n]*\])*\]'],
                [function (string $s): array { // heredoc, or nowdoc when the label is quoted with '
                    return preg_match('/^<<<[ \t]*\'/', $s) === 1 ? [['string', $s]] : $this->str('php:dq')($s);
                }, '<<<[ \t]*(?<phq>["\']?)(?<phd>[A-Za-z_]\w*)\k<phq>\n[\s\S]*?\n[ \t]*\k<phd>\b'],
                [$this->str('php:sq'), self::SQ],
                [$this->str('php:dq'), self::DQ],
                ['variable', '\$+[A-Za-z_\x80-\xff][\w\x80-\xff]*'],
                ['number', self::NUMBER],
                ['ident', '\\\\?[A-Za-z_\x80-\xff][\w\x80-\xff]*(?:\\\\[A-Za-z_\x80-\xff][\w\x80-\xff]*)*'],
                ['operator', '\?->|->|=>|::|\.\.\.|\?\?=?|<=>|\*\*=?|===|!==|<<=?|>>=?|&&|\|\||\+\+|--|[-+*/%.&|^!<>=?:@~]=?|\\\\'],
                ['punctuation', '[()\[\]{};,]'],
            ],
            'classify' => fn (array $t): array => $this->classifyCode($t, $cfg),
        ];
    }

    /** PHP mixed with HTML (a view): markup outside <?php ... ?>, PHP inside. */
    private function phpTemplate(string $code): ?array
    {
        $out = [];
        $pos = 0;
        $len = strlen($code);

        while ($pos < $len) {
            if (preg_match('/<\?(?:php\b|=)/i', $code, $m, PREG_OFFSET_CAPTURE, $pos) !== 1) {
                array_push($out, ...($this->tokens(substr($code, $pos), 'markup') ?? [['', substr($code, $pos)]]));
                break;
            }
            $open = $m[0][1];
            if ($open > $pos) {
                $html = substr($code, $pos, $open - $pos);
                array_push($out, ...($this->tokens($html, 'markup') ?? [['', $html]]));
            }
            $scanned = $this->scan($code, 'php', $open, '?>');
            if ($scanned === null) {
                return null;
            }
            array_push($out, ...$this->grammar('php')['classify']($scanned[0]));
            $pos = $scanned[1];
        }

        return $out;
    }

    private function javascript(bool $ts): array
    {
        $cfg = [
            'keywords' => self::set('async await break case catch class const continue debugger default delete do else export extends finally for function if implements import in instanceof let new return static super switch this throw try typeof var void while with yield'
                . ($ts ? ' enum interface private protected public' : '')),
            'soft' => self::set('as from of get set' . ($ts ? ' type declare namespace module abstract readonly keyof infer is satisfies asserts override' : '')),
            'constants' => self::set('true false null undefined NaN Infinity'),
            'types' => $ts ? self::set('number string boolean any unknown never void object bigint symbol') : [],
            'builtins' => self::set('console window document globalThis navigator location history localStorage sessionStorage fetch setTimeout setInterval clearTimeout clearInterval requestAnimationFrame queueMicrotask structuredClone require module exports process Math JSON Intl Reflect'),
            'defFn' => self::set('function'),
            'defType' => self::set('class' . ($ts ? ' interface enum type' : '')),
            'refType' => self::set('extends implements new instanceof'),
            'member' => ['.', '?.'],
            'caps' => true,
            'pascal' => true,
            'hook' => function (string $w, int $k, \Closure $at, \Closure $roleAt): ?string {
                $next = $at($k + 1);
                // const add = (a, b) => ..., handler: function () {...}
                if (($next === '=' || $next === ':') && $this->jsFunctionAt($k + 2, $at, $roleAt)) {
                    return 'function def';
                }
                // Method definition: name(args) {
                if ($next === '(' && ($close = self::closing($k + 1, $at)) !== null && $at($close + 1) === '{') {
                    return 'function def';
                }
                if ($w[0] === '#') {
                    return $next === '(' ? 'function' : 'property';
                }
                // Object literal key
                if ($next === ':' && in_array($at($k - 1), ['{', ','], true)) {
                    return 'property';
                }

                return null;
            },
        ];

        return [
            'rules' => [
                ['meta', '\A#![^\n]*'],
                ['comment', self::BLOCK_COMMENT . '|//[^\n]*'],
                [$this->str('js:tpl'), '`(?:[^`\\\\$]|\\\\[\s\S]|\$(?!\{)|\$\{(?:[^{}`]|\{(?:[^{}`]|\{[^{}`]*\})*\}|`(?:[^`\\\\]|\\\\[\s\S])*`)*\})*+`'],
                [$this->str('escapes'), self::DQ_LINE . '|' . self::SQ_LINE],
                ['regex', '/(?![*/])(?:[^/\\\\\[\n]|\\\\[^\n]|\[(?:[^\]\\\\\n]|\\\\[^\n])*\])+/[dgimsuvy]*', fn (?array $last): bool => self::regexAllowed($last)],
                ['meta', '@[A-Za-z_$][\w$]*(?:\.[A-Za-z_$][\w$]*)*'],
                ['number', self::NUMBER . 'n?'],
                ['ident', '#?[A-Za-z_$\x80-\xff][\w$\x80-\xff]*'],
                ['operator', '=>|\.\.\.|\?\?=?|\?\.(?!\d)|\*\*=?|===|!==|<<=?|>>>?=?|&&=?|\|\|=?|\+\+|--|[-+*/%&|^!~<>=?:]=?|\.'],
                ['punctuation', '[()\[\]{};,]'],
            ],
            'classify' => fn (array $t): array => $this->classifyCode($t, $cfg),
        ];
    }

    /** Is a function expression at significant index $k? (function, async, (a) =>, a =>) */
    private function jsFunctionAt(int $k, \Closure $at, \Closure $roleAt): bool
    {
        $s = $at($k);
        if ($s === 'function' || $s === 'async') {
            return true;
        }
        if ($s === '(') {
            $close = self::closing($k, $at);

            return $close !== null && $at($close + 1) === '=>';
        }

        return $roleAt($k) === 'ident' && $at($k + 1) === '=>';
    }

    /** A "/" starts a regex literal only where a value can start. */
    private static function regexAllowed(?array $last): bool
    {
        if ($last === null) {
            return true;
        }
        [$role, $text] = $last;
        if (!is_string($text)) {
            return false;
        }

        return match ($role) {
            'operator' => $text !== '++' && $text !== '--',
            'punctuation' => !in_array($text, [')', ']', '}'], true),
            'ident' => in_array($text, ['return', 'typeof', 'instanceof', 'in', 'of', 'new', 'delete', 'void', 'throw', 'case', 'do', 'else', 'yield', 'await'], true),
            default => false,
        };
    }

    private function json(): array
    {
        return [
            'rules' => [
                ['comment', self::BLOCK_COMMENT . '|//[^\n]*'],
                [$this->str('escapes'), self::DQ_LINE],
                ['number', '-?(?:0|[1-9]\d*)(?:\.\d+)?(?:[eE][+-]?\d+)?'],
                ['ident', '[A-Za-z_]\w*'],
                ['punctuation', '[{}\[\],:]'],
            ],
            'classify' => function (array $t): array {
                foreach ($t as $i => [$role, $content]) {
                    $next = self::nextSig($t, $i);
                    if ($role === 'string' && $next !== null && $t[$next][1] === ':') {
                        // A key. Its inner text takes the key colour; escapes keep theirs.
                        $t[$i] = ['property', is_array($content)
                            ? array_map(static fn (array $k): array => [$k[0] === 'string' ? '' : $k[0], $k[1]], $content)
                            : $content];
                    } elseif ($role === 'ident') {
                        $t[$i][0] = in_array($content, ['true', 'false', 'null'], true) ? 'constant' : 'ident';
                    }
                }

                return $t;
            },
        ];
    }

    private function css(): array
    {
        return [
            'rules' => [
                ['comment', self::BLOCK_COMMENT],
                [$this->str('escapes'), self::DQ_LINE . '|' . self::SQ_LINE],
                [static function (string $s): array {
                    preg_match('/^(url)(\(\s*)(.*?)(\s*\))$/is', $s, $m);
                    return [['function', $m[1]], ['punctuation', $m[2]], ['string', $m[3]], ['punctuation', $m[4]]];
                }, '(?i)url\(\s*(?![\'"])[^)\n]*\)'],
                ['keyword', '@[\w-]+|(?i)!\s*important\b'],
                ['hash', '#[\w-]+'],
                ['number', '(?<![\w-])[+-]?(?:\d+(?:\.\d+)?|\.\d+)(?:[eE][+-]?\d+)?(?:%|[a-zA-Z]+)?'],
                ['variable', '--[\w-]+'],
                ['ident', '-?[A-Za-z_\x80-\xff][\w\x80-\xff-]*'],
                ['punctuation', '[{}();:,.>~+*\[\]=|^$&#]'],
            ],
            'classify' => fn (array $t): array => $this->classifyCss($t),
        ];
    }

    /**
     * CSS names mean different things by position. Each run of tokens up to
     * "{", ";" or "}" is either a selector (it ends in "{"), an at-rule
     * prelude (it starts with @media...), or a declaration (property: value).
     */
    private function classifyCss(array $t): array
    {
        $n = count($t);
        $isEnd = static fn (array $tok): bool => $tok[0] === 'punctuation' && in_array($tok[1], ['{', ';', '}'], true);

        for ($i = 0; $i < $n; $i = $j + 1) {
            for ($j = $i; $j < $n && !$isEnd($t[$j]); $j++);
            $first = $t[$i][0] === '' || $t[$i][0] === 'comment' ? self::nextSig($t, $i, $j) : $i;
            if ($first === null) {
                continue;
            }

            if ($t[$first][0] === 'keyword' && str_starts_with($t[$first][1], '@')) {
                for ($k = $first + 1; $k < $j; $k++) {
                    if ($t[$k][0] === 'ident') {
                        $next = self::nextSig($t, $k, $j);
                        $after = $next === null ? null : $t[$next][1];
                        $t[$k][0] = match (true) {
                            $after === ':' => 'property',
                            $after === '(' => 'function',
                            in_array(strtolower($t[$k][1]), ['and', 'or', 'not', 'only'], true) => 'keyword',
                            default => 'ident',
                        };
                    }
                }
            } elseif ($j < $n && $t[$j][1] === '{') {
                $inBrackets = false;
                for ($k = $first; $k < $j; $k++) {
                    [$role, $text] = $t[$k];
                    if ($role === 'punctuation') {
                        if ($text === '[' || $text === ']') {
                            $inBrackets = $text === '[';
                        } elseif (in_array($text, ['.', ':', '&', '*', '#'], true)) {
                            $t[$k][0] = 'selector';
                        }
                    } elseif ($role === 'ident' || $role === 'hash') {
                        $t[$k][0] = $inBrackets ? 'attr' : 'selector';
                    }
                }
            } else {
                $colon = null;
                for ($k = $first; $k < $j && $colon === null; $k++) {
                    if ($t[$k][0] === 'punctuation' && $t[$k][1] === ':') {
                        $colon = $k;
                    }
                }
                for ($k = $first; $k < $j; $k++) {
                    if ($t[$k][0] === 'ident') {
                        $next = self::nextSig($t, $k, $j);
                        $t[$k][0] = $colon !== null && $k < $colon ? 'property'
                            : ($next !== null && $t[$next][1] === '(' ? 'function' : 'ident');
                    } elseif ($t[$k][0] === 'hash') {
                        $t[$k][0] = 'number'; // a colour
                    }
                }
            }
        }

        return $t;
    }

    private function markup(): array
    {
        return [
            'rules' => [
                ['comment', '<!--[\s\S]*?(?:-->|\z)'],
                ['string', '<!\[CDATA\[[\s\S]*?(?:\]\]>|\z)'],
                ['meta', '<![A-Za-z][^>]*>|<\?[\s\S]*?(?:\?>|\z)'],
                [fn (string $s): array => $this->embeddedBlock($s), '(?i)<(?<mkb>script|style)\b[^>]*>[\s\S]*?</\k<mkb>\s*>'],
                [fn (string $s): array => $this->tagTokens($s), '</?[A-Za-z][\w:.-]*(?:\s+[^\s"\'<>/=]+(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'=<>`]+))?)*\s*/?>'],
                [fn (string $s): array => $this->tagTokens($s), '</?[A-Za-z][\w:.-]*'], // a tag cut short, e.g. by an echo tag in a PHP view
                ['escape', '&(?:#\d+|#[xX][\da-fA-F]+|[A-Za-z]\w*);'],
            ],
        ];
    }

    private function tagTokens(string $tag): array
    {
        preg_match('~^(</?)([^\s/>]*)~', $tag, $m);
        $out = [['punctuation', $m[1]], ['tag', $m[2]]];
        $rest = substr($tag, strlen($m[0]));
        if ($rest !== '') {
            array_push($out, ...($this->lex($rest, 'markup:attrs') ?? [['', $rest]]));
        }

        return $out;
    }

    /** <script> and <style> elements: the tags as markup, the body as JS/JSON/CSS. */
    private function embeddedBlock(string $s): array
    {
        preg_match('~^(<[^>]*>)([\s\S]*?)(</[^>]*>)$~', $s, $m);
        $lang = stripos($m[1], '<style') === 0 ? 'css' : 'javascript';
        if ($lang === 'javascript' && preg_match('~\btype\s*=\s*["\']?([^"\'\s>]+)~i', $m[1], $type) === 1) {
            $type = strtolower($type[1]);
            $lang = str_contains($type, 'json') ? 'json' : (preg_match('~javascript|ecmascript|module~', $type) === 1 ? 'javascript' : '');
        }
        $body = $lang === '' ? null : $this->tokens($m[2], $lang);

        return [...$this->tagTokens($m[1]), ...($body ?? [['', $m[2]]]), ...$this->tagTokens($m[3])];
    }

    private function sql(): array
    {
        $types = self::set('integer int text real blob numeric varchar char nchar nvarchar boolean bool date datetime timestamp timestamptz time decimal float double precision bigint smallint tinyint mediumint serial bigserial uuid json jsonb bytea interval character varying');
        $tableAfter = self::set('from join into update table references exists view trigger');
        $cfg = [
            'ci' => true,
            'keywords' => self::set('select from where and or not insert into values update set delete create table index view trigger drop alter add rename column primary key foreign references unique check default as on join inner left right full outer cross natural using group by order having limit offset distinct all union intersect except case when then else end in is like glob ilike regexp between exists if replace returning with recursive asc desc collate begin commit rollback transaction savepoint release pragma autoincrement auto_increment constraint cascade restrict conflict ignore abort fail do nothing temp temporary without rowid strict virtual over partition window rows range preceding following unbounded current row filter cast escape analyze explain vacuum attach detach database schema grant revoke to show use top fetch next only first last nulls lateral materialized generated always stored deferrable initially deferred immediate exclusive for each before after instead of'),
            'constants' => self::set('null true false current_timestamp current_date current_time'),
            'types' => $types,
            'member' => ['.'],
            'hook' => static function (string $w, int $k, \Closure $at, \Closure $roleAt) use ($types, $tableAfter): ?string {
                $prev = strtolower((string) $at($k - 1));
                $next = $at($k + 1);
                if (isset($tableAfter[$prev]) && $roleAt($k - 1) === 'ident') {
                    return 'type'; // a table: FROM users, INSERT INTO votes (...)
                }
                if ($next === '.') {
                    return 'type'; // users.id: table or alias
                }
                if (isset($types[strtolower($w)])) {
                    // VARCHAR(255) after a column name is a type; date(x) in an expression is a call.
                    return $next === '(' && !in_array($roleAt($k - 1), ['ident', 'qident'], true) ? 'function' : 'type';
                }

                return null;
            },
        ];

        return [
            'rules' => [
                ['comment', '--[^\n]*|' . self::BLOCK_COMMENT],
                ['string', '(?i:[nexb])?\'(?:[^\']|\'\')*+\''],
                ['qident', '"(?:[^"]|"")*+"|`[^`]*`'],
                ['variable', '\?\d*|[:@$][A-Za-z_]\w*|\$\d+'],
                ['number', '0[xX][\da-fA-F]+|(?<![\w.])(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?'],
                ['ident', '[A-Za-z_\x80-\xff][\w$\x80-\xff]*'],
                ['operator', '<>|!=|<=|>=|\|\||::|->>?|[-+*/%=<>~&|^!]'],
                ['punctuation', '[().,;\[\]]'],
            ],
            'classify' => fn (array $t): array => $this->classifyCode($t, $cfg),
        ];
    }

    private function bash(): array
    {
        return [
            'rules' => [
                ['meta', '\A#![^\n]*'],
                ['comment', '(?<![^\s;|&()])#[^\n]*'],
                [fn (string $s): array => $this->heredoc($s), '(?m)<<-?[ \t]*(?<bhq>[\'"]?)(?<bhd>[A-Za-z_]\w*)\k<bhq>[^\n]*\n[\s\S]*?^[ \t]*\k<bhd>$'],
                [$this->str('bash:dq'), '"(?:[^"\\\\$]|\\\\[\s\S]|\$\((?:[^()]|\((?:[^()]|\([^()]*\))*\))*\)|\$(?!\())*+"'],
                ['string', '\$\'(?:[^\'\\\\]|\\\\[\s\S])*+\'|\'[^\']*\''],
                ['variable', '\$(?:\{[^}\n]*\}|[A-Za-z_]\w*|[0-9@#?$!*-])'],
                ['operator', '\d?(?:&>>?|>>?&?|<<<|<&?)'],
                ['attr', '(?<=\s)--?[A-Za-z0-9][\w-]*'],
                ['number', '(?<![\w./:-])\d+(?![\w./:-])'],
                ['variable', '[A-Za-z_]\w*(?=\+?=)'],
                ['word', '[A-Za-z0-9_./~%+:@,*?^-]+'],
                ['operator', '\\\\\n|\$\(\(|\$\(|\)\)|&&|\|\||;;|\|&|[|&;()`!{}\[\]=]'],
            ],
            'classify' => fn (array $t): array => $this->classifyBash($t),
        ];
    }

    private function heredoc(string $s): array
    {
        preg_match('/^(<<-?)([^\n]*)\n([\s\S]*)$/', $s, $m);
        preg_match('/^([ \t]*([\'"]?)\w+\2)(.*)$/', $m[2], $head);
        $body = $m[3];

        return [
            ['operator', $m[1]],
            ['string', $head[1]],
            ...($this->lex($head[3], 'bash') ?? [['', $head[3]]]), // rest of the line: arguments, not a new command
            ['', "\n"],
            ...($head[2] === '' ? $this->str('bash:dq')($body) : [['string', $body]]),
        ];
    }

    /**
     * In a shell the first word of each command is the command: a keyword,
     * a builtin or a program (tok-function). Command position is the start of
     * a line or the word after | && || ; ( $( and keywords like then/do.
     */
    private function classifyBash(array $t): array
    {
        $keywords = self::set('if then else elif fi for while until do done case esac in function select time coproc');
        $builtins = self::set('echo printf read cd pwd pushd popd dirs exit export local declare typeset readonly unset shift source alias unalias set shopt test eval exec trap wait kill jobs fg bg type command builtin hash getopts let mapfile readarray return break continue true false umask ulimit logout enable help history');
        $separators = [';', '&&', '||', '|', '|&', '&', '$(', '$((', '(', '`', '{', '!', ';;'];
        $command = true;     // the next word is a command
        $defineNext = false; // after `function`
        $assigning = false;  // inside the value of NAME=value
        $pattern = false;    // inside a case pattern, before its ")"
        $cases = 0;          // open case ... esac blocks
        $recent = ['', ''];  // last two significant texts

        foreach ($t as $i => [$role, $text]) {
            if ($pattern) {
                // Case patterns (*.md|*.txt) are plain text up to ")".
                if ($role === 'word' && $text === 'esac') {
                    $t[$i][0] = 'keyword';
                    $pattern = false;
                    $cases--;
                    $command = false;
                } elseif ($role === 'operator' && $text === ')') {
                    $pattern = false;
                    $command = true;
                }
            } elseif ($role === '') {
                $assigning = false;
                if (str_contains($text, "\n")) {
                    $command = true;
                }
            } elseif ($role === 'operator') {
                if ($text === '=' && $i > 0 && $t[$i - 1][0] === 'variable') {
                    $assigning = true; // NAME=value keeps command position: NAME=1 cmd
                } elseif (in_array($text, $separators, true)) {
                    $assigning = false;
                    $command = true;
                    $pattern = $text === ';;' && $cases > 0;
                } elseif (in_array($text, [')', '))', '}', '[', '[[', ']', ']]'], true)) {
                    $command = false;
                }
            } elseif ($assigning) {
                // the value: leave it as it is and stay in command position
            } elseif ($role === 'variable') {
                $next = $t[$i + 1] ?? null;
                if ($next === null || $next[1] !== '=') {
                    $command = false;
                }
            } elseif ($role === 'word') {
                $next = self::nextSig($t, $i);
                $nextText = $next === null ? null : $t[$next][1];
                $wasCommand = $command;
                $command = false;
                if ($defineNext) {
                    $t[$i][0] = 'function def';
                    $defineNext = false;
                } elseif ($wasCommand && isset($keywords[$text])) {
                    $t[$i][0] = 'keyword';
                    $defineNext = $text === 'function';
                    $command = in_array($text, ['then', 'do', 'else', 'elif', 'if', 'while', 'until', 'time', 'coproc'], true);
                    $cases += $text === 'case' ? 1 : ($text === 'esac' && $cases > 0 ? -1 : 0);
                } elseif ($wasCommand && $nextText === '(' && ($after = self::nextSig($t, $next)) !== null && $t[$after][1] === ')') {
                    $t[$i][0] = 'function def'; // name() { ... }
                } elseif ($wasCommand) {
                    $t[$i][0] = isset($builtins[$text]) ? 'builtin' : 'function';
                } elseif ($text === 'in' && in_array($recent[0], ['for', 'select', 'case'], true)) {
                    $t[$i][0] = 'keyword';
                    $pattern = $recent[0] === 'case';
                }
            } elseif ($role !== 'comment' && $role !== 'meta') {
                $command = false;
            }

            if ($role !== '' && $role !== 'comment') {
                $recent = [$recent[1], is_string($text) ? $text : ''];
            }
        }

        return $t;
    }

    private function python(): array
    {
        $cfg = [
            'keywords' => self::set('and as assert async await break class continue def del elif else except finally for from global if import in is lambda nonlocal not or pass raise return try while with yield'),
            'soft' => self::set('match case type'),
            'constants' => self::set('True False None'),
            'builtins' => self::set('print len range int str float list dict set frozenset tuple bool bytes bytearray open enumerate zip map filter sorted reversed sum min max abs any all isinstance issubclass super object input repr hash id iter next getattr setattr hasattr delattr callable format round divmod pow vars dir help Exception ValueError TypeError KeyError IndexError AttributeError RuntimeError StopIteration NotImplementedError OSError'),
            'variables' => self::set('self cls'),
            'defFn' => self::set('def'),
            'defType' => self::set('class'),
            'member' => ['.'],
            'caps' => true,
            'pascal' => true,
        ];

        return [
            'rules' => [
                ['comment', '#[^\n]*'],
                ['meta', '(?m)^[ \t]*\K@[A-Za-z_][\w.]*'],
                [function (string $s): array {
                    preg_match('/^([A-Za-z]*)/', $s, $p);
                    $prefix = strtolower($p[1]);
                    if (str_contains($prefix, 'f')) {
                        return $this->str('python:f')($s);
                    }

                    return str_contains($prefix, 'r') ? [['string', $s]] : $this->str('escapes')($s);
                }, '(?<![\w])(?i:[rbuf]{0,2})(?:"""[\s\S]*?(?:"""|\z)|\'\'\'[\s\S]*?(?:\'\'\'|\z)|' . self::DQ_LINE . '|' . self::SQ_LINE . ')'],
                ['number', '(?<![\w.])(?:0[xX][\da-fA-F_]+|0[bB][01_]+|0[oO][0-7_]+|(?:\d[\d_]*(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?j?)'],
                ['ident', '[A-Za-z_\x80-\xff][\w\x80-\xff]*'],
                ['operator', '\*\*=?|//=?|->|:=|<<=?|>>=?|<=|>=|==|!=|[-+*/%@&|^~<>=]=?|\.'],
                ['punctuation', '[()\[\]{};,:]'],
            ],
            'classify' => fn (array $t): array => $this->classifyCode($t, $cfg),
        ];
    }

    private function yaml(): array
    {
        return [
            'rules' => [
                ['comment', '(?<![^\s])#[^\n]*'],
                ['punctuation', '(?m)^(?:---|\.\.\.)(?=[ \t]*$)'],
                ['punctuation', '(?m)^[ \t]*\K-(?=[ \t]|$)'],
                ['property', '(?m)(?:^[ \t]*|(?<=-[ \t]))\K[\w$./-]+(?=[ \t]*:(?:[ \t]|$))'],
                [$this->str('escapes'), self::DQ_LINE],
                ['string', '\'(?:[^\'\n]|\'\')*+\''],
                ['meta', '(?<![^\s\[{,])(?:[&*][\w-]+|!!?[\w/-]*)'],
                ['number', '(?<![\w.:/-])\d{4}-\d\d-\d\d(?:[Tt ]\d\d:\d\d(?::\d\d(?:\.\d+)?)?(?:Z|[+-]\d\d:?\d\d)?)?(?![\w.:/-])'],
                ['number', '(?<![\w.:/-])[-+]?(?:0x[\da-fA-F]+|\d[\d_]*(?:\.\d+)?(?:[eE][+-]?\d+)?|\.inf|\.nan)(?![\w.:/-])'],
                ['constant', '(?<![\w.-])(?i:true|false|null|~)(?![\w.-])'],
                ['punctuation', '(?m)[\[\]{},]|:(?=[ \t]|$)|[|>][-+]?(?=[ \t]*$)'],
            ],
        ];
    }

    private function markdown(): array
    {
        return [
            'rules' => [
                [fn (string $s): array => $this->tokens($s, 'yaml') ?? [['', $s]], '\A---[ \t]*\n[\s\S]*?\n---[ \t]*(?=\n|\z)'],
                [fn (string $s): array => $this->fence($s), '(?m)^[ \t]{0,3}(?<mdf>`{3,}|~{3,})[^\n]*\n[\s\S]*?^[ \t]{0,3}\k<mdf>[ \t]*$'],
                ['heading', '(?m)^[ \t]{0,3}#{1,6}(?:[ \t][^\n]*)?$'],
                ['punctuation', '(?m)^[ \t]{0,3}(?:[-*_][ \t]*){3,}$'],
                ['punctuation', '(?m)^[ \t]*(?:>[ \t]?)+'],
                ['punctuation', '(?m)^[ \t]*(?:[-*+]|\d{1,9}[.)])(?=[ \t])'],
                ['string', '`[^`\n]+`'],
                ['link', '!?\[[^\]\n]*\]\([^)\n]*\)|<(?:https?://|mailto:)[^>\s]+>|https?://[^\s<)]+'],
                ['strong', '\*\*(?!\s)[^\n]+?\*\*|__(?!\s)[^\n]+?__'],
                ['emphasis', '(?<![\w*])\*(?![\s*])[^*\n]+\*(?!\w)|(?<![\w_])_(?![\s_])[^_\n]+_(?!\w)'],
                ['escape', '\\\\[\\\\`*_{}\[\]()#+\-.!|~>]'],
            ],
        ];
    }

    /** A fenced block inside Markdown: fences as punctuation, body in its own language. */
    private function fence(string $s): array
    {
        preg_match('/\A([ \t]*(?:`+|~+))([^\n]*)\n([\s\S]*?)(^[ \t]*(?:`+|~+)[ \t]*)\z/m', $s, $m);
        $alias = strtolower(trim(explode(' ', trim($m[2]))[0]));
        $lang = self::ALIASES[$alias] ?? null;
        $body = $lang === null ? null : $this->tokens($m[3], $lang);

        return [['punctuation', $m[1]], ['meta', $m[2]], ['', "\n"], ...($body ?? [['string', $m[3]]]), ['punctuation', $m[4]]];
    }

    private function diff(): array
    {
        return [
            'rules' => [
                ['meta', '(?m)^(?:diff |index |\+\+\+ |--- |@@)[^\n]*'],
                ['inserted', '(?m)^[+>][^\n]*'],
                ['deleted', '(?m)^[-<][^\n]*'],
                ['comment', '(?m)^\\\\[^\n]*'],
            ],
        ];
    }
}
