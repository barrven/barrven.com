<?php

declare(strict_types=1);

/**
 * Dependency-free tests for the core (src/Core):  php tests/run.php
 * Exits non-zero if any check fails.
 */

require dirname(__DIR__) . '/src/bootstrap.php';

use Core\Highlighter;
use Core\Markdown;

$passed = 0;
$failed = 0;

function check(string $name, bool $ok): void
{
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo "  ok   $name\n";
    } else {
        $failed++;
        echo "  FAIL $name\n";
    }
}

$h = new Highlighter();

/** Does $html contain a span with exactly these classes around exactly this (escaped) text? */
function has(string $html, string $classes, string $text): bool
{
    $class = implode(' ', array_map(static fn (string $c): string => 'tok-' . $c, explode(' ', $classes)));

    return str_contains($html, '<span class="' . $class . '">' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</span>');
}

/** The visible text of highlighted HTML must be the source, byte for byte. */
function roundTrips(?string $html, string $code): bool
{
    return $html !== null && html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8') === $code;
}

echo "Highlighter: safety\n";
$evil = "<script>alert('x')</script> \" & <img src=x onerror=alert(1)>";
foreach (['php', 'js', 'css', 'html', 'sql', 'bash', 'python', 'yaml', 'markdown', 'diff', 'json'] as $lang) {
    $out = (string) $h->highlight($evil, $lang);
    check("$lang: source never reaches the page as markup", !str_contains($out, '<script') && !str_contains($out, '<img') && roundTrips($out, $evil));
}
check('only tok-* spans are added', preg_match_all('/<(?!\/?span\b)/', (string) $h->highlight($evil, 'html')) === 0
    && preg_match_all('/<span class="(?!tok-[a-z]+(?: tok-[a-z]+)*")/', (string) $h->highlight($evil, 'html')) === 0);
check('unknown language returns null', $h->highlight('x', 'cobol') === null);
check('language names are case-insensitive', $h->highlight('x', 'PHP') !== null && $h->supports('Js'));
check('empty code is fine', $h->highlight('', 'php') === '');
check('invalid UTF-8 does not break output', str_contains((string) $h->highlight("\$s = 'a\xffb';", 'php'), "\u{FFFD}"));
check('unterminated string and comment still render', roundTrips($h->highlight("\$a = \"open\n/* never closed", 'php'), "\$a = \"open\n/* never closed"));

echo "Highlighter: PHP\n";
$php = <<<'CODE'
<?php
namespace Modules\Blog;
#[\Attribute]
final class Post extends Base implements \Stringable
{
    public const MAX = 10;
    public function html(?string $x = null): string
    {
        $md = new Markdown();
        return "Hi {$this->name} $user->id\n" . self::MAX . Foo::bar() . strlen('it\'s');
    }
}
CODE;
$out = (string) $h->highlight($php, 'php');
check('round-trips', roundTrips($out, $php));
check('open tag and attribute are meta', has($out, 'meta', '<?php') && has($out, 'meta', '#[\Attribute]'));
check('class being defined is a type definition', has($out, 'type def', 'Post'));
check('extends/implements/new name types', has($out, 'type', 'Base') && has($out, 'type', '\Stringable') && has($out, 'type', 'Markdown'));
check('namespace name is a type', has($out, 'type', 'Modules\Blog'));
check('function being defined is a function definition', has($out, 'function def', 'html'));
check('scalar type hints are types', has($out, 'type', 'string'));
check('keywords and constants', has($out, 'keyword', 'final') && has($out, 'constant', 'null') && has($out, 'constant', 'MAX'));
check('variables', has($out, 'variable', '$md') && has($out, 'variable', '$this'));
check('Foo::bar() is a type and a call', has($out, 'type', 'Foo') && has($out, 'function', 'bar'));
check('interpolation inside double quotes', has($out, 'property', 'name') && has($out, 'variable', '$user') && has($out, 'escape', '\n'));
check("escaped quote in single quotes", has($out, 'escape', "\\'"));
$view = '<h2><?= e($post->title) ?></h2><?php if ($x): ?><b>y</b><?php endif; ?>';
$out = (string) $h->highlight($view, 'php');
check('views: HTML outside PHP tags is markup', has($out, 'tag', 'h2') && has($out, 'tag', 'b'));
check('views: PHP inside tags is PHP', has($out, 'meta', '<?=') && has($out, 'function', 'e') && has($out, 'property', 'title') && has($out, 'keyword', 'endif'));
check('views: round-trip', roundTrips($out, $view));

echo "Highlighter: JavaScript / TypeScript / JSON\n";
$js = "const add = (a, b) => a / b / 2;\nconst re = /ab+c/gi;\nclass A extends B { #n = 1; greet(x) { return `hi \${x.name}`; } }\nconsole.log({ key: 1 });";
$out = (string) $h->highlight($js, 'js');
check('round-trips', roundTrips($out, $js));
check('arrow function assigned to a const is a definition', has($out, 'function def', 'add'));
check('division is not a regex', has($out, 'operator', '/') && !str_contains($out, 'tok-regex">/ b'));
check('regex literal', has($out, 'regex', '/ab+c/gi'));
check('method definition and private field', has($out, 'function def', 'greet') && has($out, 'property', '#n'));
check('template interpolation is code', str_contains($out, 'tok-interpolation') && has($out, 'property', 'name'));
check('builtins, object keys, method calls', has($out, 'builtin', 'console') && has($out, 'property', 'key') && has($out, 'function', 'log'));
$out = (string) $h->highlight("interface User { name: string }\ntype Id = string | number;", 'ts');
check('TS: interface and type alias are definitions', has($out, 'type def', 'User') && has($out, 'type def', 'Id') && has($out, 'type', 'number'));
$out = (string) $h->highlight('{"name": "x", "ok": true, "n": -1.5}', 'json');
check('JSON: keys are properties, values are values', has($out, 'property', '"name"') && has($out, 'string', '"x"') && has($out, 'constant', 'true') && has($out, 'number', '-1.5'));

echo "Highlighter: CSS / HTML\n";
$css = ":root { --accent: #6ee7ff; }\n.prose pre::before, a:hover { color: var(--accent) !important; margin: 0 1.2em; }\n@media (max-width: 600px) { .x { top: 0; } }";
$out = (string) $h->highlight($css, 'css');
check('round-trips', roundTrips($out, $css));
check('selectors', has($out, 'selector', '.prose') && has($out, 'selector', 'pre::before') && has($out, 'selector', 'a:hover'));
check('properties vs values', has($out, 'property', 'color') && has($out, 'function', 'var') && has($out, 'number', '1.2em') && has($out, 'number', '#6ee7ff'));
check('custom properties and at-rules', has($out, 'variable', '--accent') && has($out, 'keyword', '@media') && has($out, 'property', 'max-width'));
$html = "<!DOCTYPE html>\n<a href=\"/x\" hidden>A &amp; B</a>\n<style>p { color: red; }</style>\n<script>let n = 1;</script>";
$out = (string) $h->highlight($html, 'html');
check('round-trips', roundTrips($out, $html));
check('tags, attributes, entities', has($out, 'tag', 'a') && has($out, 'attr', 'href') && has($out, 'string', '"/x"') && has($out, 'escape', '&amp;'));
check('<style> and <script> bodies are CSS and JS', has($out, 'property', 'color') && has($out, 'keyword', 'let'));

echo "Highlighter: SQL\n";
$sql = "INSERT INTO votes (id, name)\nSELECT ?, :name WHERE EXISTS (SELECT 1 FROM lists l WHERE l.id = 3 AND status = 'open');\nCREATE TABLE t (email VARCHAR(255), at TEXT DEFAULT CURRENT_TIMESTAMP);\nSELECT count(*), date(at) FROM t;";
$out = (string) $h->highlight($sql, 'sql');
check('round-trips', roundTrips($out, $sql));
check('tables after INTO/FROM/TABLE are types, not calls', has($out, 'type', 'votes') && has($out, 'type', 'lists') && has($out, 'type', 't'));
check('alias.column', has($out, 'type', 'l') && has($out, 'property', 'id'));
check('parameters', has($out, 'variable', '?') && has($out, 'variable', ':name'));
check('column types vs functions', has($out, 'type', 'VARCHAR') && has($out, 'function', 'count') && has($out, 'function', 'date'));
check('keywords are case-insensitive', has($out, 'keyword', 'INSERT') && has($out, 'constant', 'CURRENT_TIMESTAMP'));

echo "Highlighter: shell\n";
$sh = "#!/usr/bin/env bash\nPORT=\"\${1:-8000}\" # port\nfor f in *.md; do echo \"\$(basename \"\$f\")\" | sort -r; done\nserve() { APP_ENV=dev php -S localhost:\$PORT; }\ncase \"\$1\" in\n  a|b) exit 1 ;;\nesac";
$out = (string) $h->highlight($sh, 'bash');
check('round-trips', roundTrips($out, $sh));
check('commands at command position', has($out, 'builtin', 'echo') && has($out, 'function', 'sort') && has($out, 'function', 'php') && has($out, 'function', 'basename'));
check('assignments keep command position, values stay plain', has($out, 'variable', 'APP_ENV') && !has($out, 'function', 'dev'));
check('keywords, options, variables', has($out, 'keyword', 'for') && has($out, 'keyword', 'in') && has($out, 'attr', '-r') && has($out, 'variable', '${1:-8000}'));
check('function definition and case patterns', has($out, 'function def', 'serve') && !has($out, 'function', 'a') && has($out, 'keyword', 'esac'));

echo "Highlighter: Python / YAML / Markdown / diff\n";
$py = "@dataclass\nclass P(Base):\n    def go(self, n=None):\n        return f\"{self.x}\" + len(MAX)";
$out = (string) $h->highlight($py, 'python');
check('Python', roundTrips($out, $py) && has($out, 'meta', '@dataclass') && has($out, 'type def', 'P') && has($out, 'function def', 'go')
    && has($out, 'variable', 'self') && has($out, 'builtin', 'len') && has($out, 'constant', 'None') && str_contains($out, 'tok-interpolation'));
$out = (string) $h->highlight("title: Hi\ntags: [a, b]\ndraft: false\ndate: 2026-11-02", 'yaml');
check('YAML', has($out, 'property', 'title') && has($out, 'constant', 'false') && has($out, 'number', '2026-11-02'));
$md = "---\ntitle: Hi\n---\n# Head\nSome **bold** and `code`.\n```php\necho \$x;\n```";
$out = (string) $h->highlight($md, 'markdown');
check('Markdown, with front matter and a nested fence', roundTrips($out, $md) && has($out, 'heading', '# Head') && has($out, 'strong', '**bold**')
    && has($out, 'property', 'title') && has($out, 'keyword', 'echo') && has($out, 'variable', '$x'));
$out = (string) $h->highlight("--- a/x\n+++ b/x\n@@ -1 +1 @@\n-old\n+new\n same", 'diff');
check('diff', has($out, 'deleted', '-old') && has($out, 'inserted', '+new') && has($out, 'meta', '@@ -1 +1 @@'));

echo "Markdown integration\n";
$md = new Markdown();
$html = $md->convert("```php\necho 'x';\n```\n\n```\nplain <b>\n```\n\n```cobol\nMOVE <x>\n```\n\nInline `code` stays plain.");
check('fenced block with a known language is highlighted', str_contains($html, '<pre data-lang="php"><code class="language-php"><span class="tok-keyword">echo</span>'));
check('block without a language is plain escaped text', str_contains($html, "<pre><code>plain &lt;b&gt;</code></pre>"));
check('unknown language is plain escaped text', str_contains($html, '<code class="language-cobol">MOVE &lt;x&gt;</code>'));
check('inline code is not highlighted', str_contains($html, '<code>code</code>'));
check('highlighting can be turned off', !str_contains((new Markdown(null))->convert("```php\necho 1;\n```"), 'tok-'));
check('plainText ignores the spans', Markdown::plainText("```php\necho 'x';\n```") === "echo 'x';");

echo "Every blog post renders and round-trips its code blocks\n";
foreach (glob(dirname(__DIR__) . '/modules/blog/posts/*.md') ?: [] as $file) {
    $source = (string) file_get_contents($file);
    $ok = true;
    preg_match_all('/^```(\w+)\n(.*?)\n```$/ms', $source, $blocks, PREG_SET_ORDER);
    foreach ($blocks as [, $lang, $code]) {
        $out = $h->highlight($code, $lang);
        $ok = $ok && ($out === null || roundTrips($out, $code));
    }
    check(basename($file), $ok && (new Markdown())->convert($source) !== '');
}

echo "Turnstile (no network: every case here is refused before siteverify)\n";
/** The HttpException verify() throws, or null if it returned. */
function turnstileError(string $token): ?Core\HttpException
{
    try {
        Core\Turnstile::verify($token, 'test');
    } catch (Core\HttpException $e) {
        return $e;
    }

    return null;
}
$savedSecret = getenv('TURNSTILE_SECRET_KEY');
putenv('TURNSTILE_SECRET_KEY');
check('missing secret key fails closed with 503', turnstileError('abc')?->status === 503);
putenv('TURNSTILE_SECRET_KEY=test-secret');
check('empty token is refused with 422', turnstileError('')?->status === 422);
check('oversized token is refused with 422', turnstileError(str_repeat('a', 2049))?->status === 422);
$_SESSION = ['turnstile_last' => hash('sha256', 'already-sent')];
$reused = turnstileError('already-sent');
check('a token already sent to siteverify is refused without a second call', $reused?->status === 422
    && str_contains($reused->getMessage(), 'already used'));
unset($_SESSION);
putenv($savedSecret === false ? 'TURNSTILE_SECRET_KEY' : 'TURNSTILE_SECRET_KEY=' . $savedSecret);
$withData = new Core\HttpException(422, 'Nope', ['captcha' => 'unused']);
check('HttpException carries extra JSON fields', $withData->data === ['captcha' => 'unused'] && $withData->getMessage() === 'Nope');

echo "Consent (cookie banner)\n";
$_COOKIE = [];
check('no answer yet', Core\Consent::choice() === null && !Core\Consent::granted());
$_COOKIE[Core\Consent::COOKIE] = 'yes please';
check('unknown cookie values count as no answer', Core\Consent::choice() === null);
$_COOKIE[Core\Consent::COOKIE] = 'denied';
$_COOKIE[Core\Consent::VISITOR_COOKIE] = str_repeat('a', 32);
check('after Reject there is no visitor id, even if a cookie lingers', !Core\Consent::granted() && Core\Consent::visitorId(true) === null);
Core\Consent::save(true);
$vid = Core\Consent::visitorId();
check('Accept keeps a valid visitor id', Core\Consent::granted() && $vid === str_repeat('a', 32));
$_COOKIE[Core\Consent::VISITOR_COOKIE] = '../../etc/passwd';
check('a malformed visitor id is ignored, and replaced on request', Core\Consent::visitorId() === null && preg_match('/^[a-f0-9]{32}$/', (string) Core\Consent::visitorId(true)) === 1);
Core\Consent::save(false);
check('Reject removes the visitor id', Core\Consent::choice() === 'denied' && !isset($_COOKIE[Core\Consent::VISITOR_COOKIE]));
$_COOKIE = [];

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
