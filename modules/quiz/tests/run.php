<?php

declare(strict_types=1);

/**
 * Dependency-free test runner:  php modules/quiz/tests/run.php
 * Exits non-zero if any check fails. Never calls the OpenAI API.
 */

require dirname(__DIR__, 3) . '/src/bootstrap.php';

use Modules\Quiz\ClientIp;
use Modules\Quiz\Courses;
use Modules\Quiz\Llm\Anthropic;
use Modules\Quiz\Llm\Factory;
use Modules\Quiz\Llm\OpenAi;
use Modules\Quiz\QuizGenerator;
use Modules\Quiz\RateLimiter;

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

$courses = new Courses();
$core1 = 'comptia a+ core1';

echo "Courses\n";
$all = $courses->all();
check('finds both course manifests', count($all) === 2);
check('find() returns a known course', ($courses->find($core1)['name'] ?? '') === 'Comptia A+ Core 1');
check('find() returns null for an unknown course', $courses->find('nope') === null);

$sub = 0;
$unresolved = [];
foreach ($courses->find($core1)['sections'] as $section) {
    foreach ($section['subSections'] as $detail) {
        $sub++;
        if ($courses->lesson($core1, $detail) === null) {
            $unresolved[] = $detail;
        }
    }
}
check("all $sub core1 sub-sections resolve to a lesson file", $sub === 126 && $unresolved === []);

$lesson = $courses->lesson($core1, '12. What Is a CPU');
check('lesson() derives section without the "Book Chapter N - " prefix',
    $lesson !== null && $lesson['section'] === 'Section 4: CPUs');
check('lesson() points at an existing file', $lesson !== null && is_file($lesson['file']));

echo "Path safety\n";
check('rejects ../ in course', $courses->lesson('../' . $core1, '12. What Is a CPU') === null);
check('rejects ../ in detail', $courses->lesson($core1, '../../../etc/passwd') === null);
check('rejects a numbered detail that is not in the manifest', $courses->lesson($core1, '12. Not A Real Lesson') === null);
check('rejects a bare number', $courses->lesson($core1, '12') === null);
check('rejects empty input', $courses->lesson('', '') === null);

echo "History + prompt\n";
check('cleanHistory drops non-strings and blanks',
    QuizGenerator::cleanHistory(['a', 5, null, '  ', ['x'], 'b']) === ['a', 'b']);
check('cleanHistory caps entry length',
    mb_strlen(QuizGenerator::cleanHistory([str_repeat('x', 5000)])[0]) === QuizGenerator::MAX_HISTORY_CHARS);
$many = array_map(static fn(int $i): string => "q$i", range(1, QuizGenerator::MAX_HISTORY + 10));
$kept = QuizGenerator::cleanHistory($many);
check('cleanHistory keeps the most recent entries',
    count($kept) === QuizGenerator::MAX_HISTORY && end($kept) === 'q' . (QuizGenerator::MAX_HISTORY + 10));

$gen = new QuizGenerator($courses, null, true);
$first = $gen->messages($lesson, []);
check('first message is "Begin!"', $first[1]['content'] === 'Begin!');
check('system prompt carries course/section/detail/transcript tags',
    str_contains($first[0]['content'], '<course>comptia a+ core1</course>')
    && str_contains($first[0]['content'], '<section>Section 4: CPUs</section>')
    && str_contains($first[0]['content'], '<detail>12. What Is a CPU</detail>')
    && str_contains($first[0]['content'], '<transcript>'));
$next = $gen->messages($lesson, ['What is a CPU?']);
check('follow-up message lists history and forbids repeats',
    str_contains($next[1]['content'], '<history><q>What is a CPU?</q></history>')
    && str_contains($next[1]['content'], 'Do not repeat'));

echo "Question validation\n";
$canned = json_decode((string) file_get_contents(dirname(__DIR__) . '/data/exampleRes.json'), true);
check('canned example response is valid', QuizGenerator::isValidQuestion($canned));
$bad = $canned;
$bad['correct_answer'] = 99;
check('rejects correct_answer not among option ids', !QuizGenerator::isValidQuestion($bad));
$bad = $canned;
unset($bad['questionText']);
check('rejects a missing field', !QuizGenerator::isValidQuestion($bad));
$bad = $canned;
$bad['options'] = [];
check('rejects empty options', !QuizGenerator::isValidQuestion($bad));
check('rejects non-arrays', !QuizGenerator::isValidQuestion('nope'));

echo "generate()\n";
[$status, $body] = $gen->generate($core1, '12. What Is a CPU', []);
check('test mode returns the canned question with 200', $status === 200 && ($body['questionText'] ?? '') === $canned['questionText']);
[$status] = $gen->generate($core1, '../../x', []);
check('unknown lesson returns 404', $status === 404);
[$status] = (new QuizGenerator($courses, null, false))->generate($core1, '12. What Is a CPU', []);
check('live mode without an API client returns 500', $status === 500);

echo "LLM providers\n";
$schema = json_decode((string) file_get_contents(dirname(__DIR__) . '/data/responseSchema.json'), true);

/** Fake transport: records the request, returns a canned reply. */
$fake = static function (int $status, ?string $body, array &$seen): Closure {
    return static function (string $url, array $headers, array $payload) use ($status, $body, &$seen): array {
        $seen = ['url' => $url, 'headers' => $headers, 'payload' => $payload];
        return ['status' => $status, 'body' => $body];
    };
};

check('factory lists openai and anthropic', Factory::providers() === ['openai', 'anthropic']);
check('factory defaults to OpenAI and its default model',
    Factory::create('', 'k') instanceof OpenAi);
check('factory is case-insensitive', Factory::create(' Anthropic ', 'k') instanceof Anthropic);
$threw = false;
try {
    Factory::create('nope', 'k');
} catch (InvalidArgumentException $e) {
    $threw = str_contains($e->getMessage(), 'nope') && str_contains($e->getMessage(), 'openai, anthropic');
}
check('factory rejects an unknown provider and names the choices', $threw);

$seen = [];
$reply = json_encode(['choices' => [['message' => ['content' => json_encode($canned)]]]]);
$openai = Factory::create('openai', 'sk-test', 'my-model', $fake(200, $reply, $seen));
$out = $openai->generateJson('SYS', 'USR', $schema);
check('openai: parses the structured answer', ($out['data']['questionText'] ?? '') === $canned['questionText']);
check('openai: calls chat completions with bearer key',
    $seen['url'] === 'https://api.openai.com/v1/chat/completions'
    && in_array('Authorization: Bearer sk-test', $seen['headers'], true));
check('openai: sends model, both messages and the json_schema format',
    $seen['payload']['model'] === 'my-model'
    && $seen['payload']['messages'][0] === ['role' => 'system', 'content' => 'SYS']
    && $seen['payload']['messages'][1] === ['role' => 'user', 'content' => 'USR']
    && $seen['payload']['response_format']['type'] === 'json_schema'
    && $seen['payload']['response_format']['json_schema']['name'] === 'quiz_response');
check('openai: uses the default model when none is set',
    (Factory::create('openai', 'k', '', $fake(200, $reply, $seen))->generateJson('a', 'b', $schema)) && $seen['payload']['model'] === OpenAi::DEFAULT_MODEL);

$reply = json_encode(['content' => [
    ['type' => 'text', 'text' => 'thinking'],
    ['type' => 'tool_use', 'name' => 'quiz_response', 'input' => $canned],
]]);
$anthropic = Factory::create('anthropic', 'ak-test', 'my-claude', $fake(200, $reply, $seen));
$out = $anthropic->generateJson('SYS', 'USR', $schema);
check('anthropic: parses the tool input as the answer', ($out['data']['questionText'] ?? '') === $canned['questionText']);
check('anthropic: calls messages with x-api-key and version header',
    $seen['url'] === 'https://api.anthropic.com/v1/messages'
    && in_array('x-api-key: ak-test', $seen['headers'], true)
    && in_array('anthropic-version: 2023-06-01', $seen['headers'], true));
check('anthropic: system prompt is top-level and user is the only message',
    $seen['payload']['model'] === 'my-claude'
    && $seen['payload']['system'] === 'SYS'
    && $seen['payload']['messages'] === [['role' => 'user', 'content' => 'USR']]);
check('anthropic: offers the tool with tool_choice auto (forced choice is rejected by some models)',
    $seen['payload']['tool_choice'] === ['type' => 'auto']
    && $seen['payload']['tools'][0]['name'] === 'quiz_response'
    && $seen['payload']['tools'][0]['input_schema'] === $schema['schema']);
check('anthropic: uses the default model when none is set',
    (Factory::create('anthropic', 'k', '', $fake(200, $reply, $seen))->generateJson('a', 'b', $schema)) && $seen['payload']['model'] === Anthropic::DEFAULT_MODEL);
$textJson = json_encode(['content' => [['type' => 'text', 'text' => "Here you go:
" . json_encode($canned) . "
Hope that helps."]]]);
$out = Factory::create('anthropic', 'k', '', $fake(200, $textJson, $seen))->generateJson('a', 'b', $schema);
check('anthropic: falls back to JSON found in a text reply', ($out['data']['questionText'] ?? '') === $canned['questionText']);
$noTool = json_encode(['content' => [['type' => 'text', 'text' => 'sorry']]]);
check('anthropic: no tool_use block is an error',
    isset(Factory::create('anthropic', 'k', '', $fake(200, $noTool, $seen))->generateJson('a', 'b', $schema)['error']));

foreach (['openai', 'anthropic'] as $name) {
    $out = Factory::create($name, 'SECRET-KEY', '', $fake(401, '{"error":"SECRET-KEY bad"}', $seen))->generateJson('a', 'b', $schema);
    check("$name: HTTP error gives a safe message with the status",
        str_contains($out['error'] ?? '', '401') && !str_contains($out['error'], 'SECRET-KEY'));
    $out = Factory::create($name, 'k', '', $fake(0, null, $seen))->generateJson('a', 'b', $schema);
    check("$name: network failure gives an error", str_contains($out['error'] ?? '', 'Could not reach'));
    $out = Factory::create($name, 'k', '', $fake(200, 'not json', $seen))->generateJson('a', 'b', $schema);
    check("$name: unreadable body gives an error", isset($out['error']));
}

echo "Provider errors
";
$apiErr = '{"error":{"type":"invalid_request_error","message":"bad model SECRET-KEY nope"}}';
$logged = [];
$logger = static function (string $line) use (&$logged): void { $logged[] = $line; };
$quiet = Factory::create('anthropic', 'SECRET-KEY', 'm1', $fake(400, $apiErr, $seen), false, $logger)->generateJson('a', 'b', $schema);
check('quiet: user-facing error has the status but not the provider message',
    $quiet['error'] === 'The Anthropic API request failed with status 400.');
check('quiet: provider message is logged with the key redacted and the model named',
    count($logged) === 1 && str_contains($logged[0], 'bad model [redacted] nope') && str_contains($logged[0], 'model: m1')
    && !str_contains($logged[0], 'SECRET-KEY'));
$verbose = Factory::create('openai', 'SECRET-KEY', '', $fake(400, $apiErr, $seen), true)->generateJson('a', 'b', $schema);
check('verbose (APP_DEBUG): error includes the provider message, key redacted',
    str_contains($verbose['error'], 'status 400') && str_contains($verbose['error'], 'bad model [redacted] nope')
    && !str_contains($verbose['error'], 'SECRET-KEY'));
$logged = [];
Factory::create('openai', 'k', '', $fake(500, 'not json at all', $seen), false, $logger)->generateJson('a', 'b', $schema);
check('non-JSON error body logs nothing and does not break', $logged === []);

$gen2 = new QuizGenerator($courses, Factory::create('anthropic', 'k', '', $fake(200, json_encode(['content' => [['type' => 'tool_use', 'name' => 'quiz_response', 'input' => $canned]]]), $seen)), false);
[$status, $body] = $gen2->generate($core1, '12. What Is a CPU', ['earlier question']);
check('generator end to end through a provider returns the question',
    $status === 200 && ($body['questionText'] ?? '') === $canned['questionText']
    && str_contains($seen['payload']['messages'][0]['content'], '<q>earlier question</q>'));
$badAnswer = $canned;
$badAnswer['correct_answer'] = 99;
$gen3 = new QuizGenerator($courses, Factory::create('anthropic', 'k', '', $fake(200, json_encode(['content' => [['type' => 'tool_use', 'name' => 'quiz_response', 'input' => $badAnswer]]]), $seen)), false);
[$status] = $gen3->generate($core1, '12. What Is a CPU', []);
check('generator rejects an invalid question from a provider with 502', $status === 502);
$gen4 = new QuizGenerator($courses, Factory::create('openai', 'k', '', $fake(500, null, $seen)), false);
[$status] = $gen4->generate($core1, '12. What Is a CPU', []);
check('generator maps a provider failure to 502', $status === 502);

echo "Rate limiter\n";
$makeDb = static function (): PDO {
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec((string) file_get_contents(dirname(__DIR__) . '/migrations/001_rate_limit.sql'));
    return $db;
};
$t = 1_000_000;
$clock = static function () use (&$t): int { return $t; };

$db = $makeDb();
$rl = new RateLimiter($db, 3, 0, $clock);
check('allows up to the per-visitor limit', $rl->attempt('1.1.1.1') === null && $rl->attempt('1.1.1.1') === null && $rl->attempt('1.1.1.1') === null);
$t += 600;
$blocked = $rl->attempt('1.1.1.1');
check('blocks the next request with scope "client"', ($blocked['scope'] ?? '') === 'client');
check('retry_after is when the oldest request leaves the hour window', ($blocked['retry_after'] ?? 0) === 3000);
check('a blocked attempt is not recorded', (int) $db->query('SELECT COUNT(*) FROM quiz_requests')->fetchColumn() === 3);
check('another visitor is unaffected', $rl->attempt('2.2.2.2') === null);
$t += 3000;
check('allowed again once the window has passed', $rl->attempt('1.1.1.1') === null);
check('stores a hash, never the raw address',
    (int) $db->query("SELECT COUNT(*) FROM quiz_requests WHERE client LIKE '%1.1.1.1%'")->fetchColumn() === 0);

$t = 2_000_000;
$db = $makeDb();
$rl = new RateLimiter($db, 0, 2, $clock);
$rl->attempt('a');
$rl->attempt('b');
$blocked = $rl->attempt('c');
check('global cap blocks everyone with scope "global"', ($blocked['scope'] ?? '') === 'global');
check('global retry_after counts from the oldest request in 24h', ($blocked['retry_after'] ?? 0) === RateLimiter::GLOBAL_WINDOW);
$t += RateLimiter::GLOBAL_WINDOW;
check('global cap frees up after 24 hours', $rl->attempt('c') === null);
check('rows older than 24 hours are purged', (int) $db->query('SELECT COUNT(*) FROM quiz_requests')->fetchColumn() === 1);

$db = $makeDb();
$rl = new RateLimiter($db, 0, 0, $clock);
$all = true;
for ($i = 0; $i < 50; $i++) {
    $all = $all && $rl->attempt('x') === null;
}
check('a limit of 0 turns limiting off', $all);

$db = $makeDb();
$rl = new RateLimiter($db, 2, 3, $clock);
$rl->attempt('a');
$rl->attempt('a');
check('per-visitor limit is checked before the global one', ($rl->attempt('a')['scope'] ?? '') === 'client');
$rl->attempt('b');
check('global cap applies across different visitors', ($rl->attempt('c')['scope'] ?? '') === 'global');

check('message mentions minutes for a short wait', str_contains(RateLimiter::message(['scope' => 'client', 'retry_after' => 600]), '10 minutes'));
check('message mentions hours for a long wait', str_contains(RateLimiter::message(['scope' => 'global', 'retry_after' => 14400]), '4 hours'));
check('client and global messages differ',
    RateLimiter::message(['scope' => 'client', 'retry_after' => 60]) !== RateLimiter::message(['scope' => 'global', 'retry_after' => 60]));

echo "Client IP\n";
check('plain request uses REMOTE_ADDR', ClientIp::resolve(['REMOTE_ADDR' => '203.0.113.9']) === '203.0.113.9');
check('trusts CF-Connecting-IP from a Cloudflare address',
    ClientIp::resolve(['REMOTE_ADDR' => '172.67.10.10', 'HTTP_CF_CONNECTING_IP' => '198.51.100.7']) === '198.51.100.7');
check('trusts it from a Cloudflare IPv6 address',
    ClientIp::resolve(['REMOTE_ADDR' => '2606:4700::1', 'HTTP_CF_CONNECTING_IP' => '2001:db8::5']) === '2001:db8::5');
check('ignores a spoofed CF-Connecting-IP from a non-Cloudflare address',
    ClientIp::resolve(['REMOTE_ADDR' => '203.0.113.9', 'HTTP_CF_CONNECTING_IP' => '198.51.100.7']) === '203.0.113.9');
check('ignores a malformed CF-Connecting-IP even from Cloudflare',
    ClientIp::resolve(['REMOTE_ADDR' => '172.67.10.10', 'HTTP_CF_CONNECTING_IP' => 'not-an-ip']) === '172.67.10.10');
check('CIDR edges: 104.16.0.0/13 and 104.24.0.0/14 cover their ends, not the gaps',
    ClientIp::isCloudflare('104.16.0.0') && ClientIp::isCloudflare('104.23.255.255')
    && ClientIp::isCloudflare('104.24.0.0') && ClientIp::isCloudflare('104.27.255.255')
    && !ClientIp::isCloudflare('104.15.255.255') && !ClientIp::isCloudflare('104.28.0.0'));
check('a non-Cloudflare IPv4 and IPv6 are not Cloudflare', !ClientIp::isCloudflare('8.8.8.8') && !ClientIp::isCloudflare('2001:db8::1'));
check('missing REMOTE_ADDR gives a stable placeholder', ClientIp::resolve([]) === 'unknown');

echo "Module definition\n";
$def = require dirname(__DIR__) . '/module.php';
check('is listed on the projects page', $def['project'] === true && $def['url'] === '/quiz');
$routes = array_map(static fn(array $r): string => $r[0] . ' ' . $r[1], $def['routes']);
check('declares the picker, lesson and question routes',
    $routes === ['GET /quiz', 'GET /quiz/lesson', 'POST /quiz/api/question']);
check('every route handler exists',
    array_reduce($def['routes'], static fn(bool $ok, array $r): bool => $ok && method_exists($r[2][0], $r[2][1]), true));
check('Core\Modules discovers it as a project',
    in_array('Infini Quiz', array_column(Core\Modules::projects(), 'title'), true));

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
