<?php
/**
 * Tests for src/KeyApi.php (POST /api/search and /api/check with a key for a free church tool) on the fixture build
 * (tests/php/fixture: Owen in two editions, Augustine 1886, Beza; fake Voyage).
 */

declare(strict_types=1);

namespace ColLibraryTest\KeyApi;

use ColLibrary\Config;
use ColLibrary\KeyApi;
use ColLibrary\Links;
use ColLibrary\PublicCheck;
use ColLibrary\PublicSearch;
use ColLibrary\Response;
use ColLibrary\Scan;
use ColLibraryTest\Fixture;

require_once __DIR__ . '/fixture/testlib.php';
col_src('Mcp', 'Bible', 'KeptAnswer', 'PublicCheck', 'PublicSearch', 'Modern', 'ModernList', 'Links', 'KeyApi');

const KEY = 'colk_Abcdefghijklmnopqrstuvwxyz0123456789_-ABCDEFG';
const KEY_B = 'colk_Bbcdefghijklmnopqrstuvwxyz0123456789_-ABCDEFG';
const LINK = 'LinkA_-abcdefghijklmnopqrstuvwxyz0123456789ABCD';
const TIME = Fixture\FIXED_TIME;

/** A links file with one personal link (LINK) and the given keys, as deploy/links.py writes it for the server. */
function links_file(array $keys = [['k1a2b3c', KEY, 100, 10]]): string
{
    $file = col_tmpdir('keys') . '/links.json';
    file_put_contents($file, json_encode([
        'links' => [['id' => 'l0a0b0c', 'sha256' => hash('sha256', LINK), 'calls_per_day' => 500, 'calls_per_minute' => 30]],
        'api_keys' => array_map(fn (array $k): array => ['id' => $k[0], 'sha256' => hash('sha256', $k[1]),
            'calls_per_day' => $k[2], 'calls_per_minute' => $k[3]], $keys),
    ]));
    return $file;
}

function cfg(array $overrides = []): Config
{
    Fixture\store_or_skip();
    return Fixture\config($overrides + ['links_file' => links_file()]);
}

function post(string $what, array|string $body, array $headers = [], ?Config $config = null, ?int $now = null,
              string $method = 'POST'): Response
{
    $config ??= cfg();
    $headers += ['Authorization' => 'Bearer ' . KEY, 'Content-Type' => 'application/json'];
    $body = is_array($body) ? (string) json_encode($body) : $body;
    return KeyApi::response($method, $what, $headers, $body, $config, fn (): int => $now ?? TIME);
}

function data(Response $r): array
{
    return json_decode((string) $r->body, true, 512, JSON_THROW_ON_ERROR);
}

function test_a_key_searches_with_short_excerpts(): void
{
    $r = post('search', ['q' => 'be killing sin or it will be killing you']);
    assert_same(200, $r->status, (string) $r->body);
    assert_same('no-store', $r->headers['Cache-Control']);
    assert_false(isset($r->headers['Access-Control-Allow-Origin']), 'no CORS: keys are for servers');
    $d = data($r);
    assert_same(2, $d['exact']);
    assert_same('John Owen', $d['hits'][0]['author']);
    assert_same(1668, $d['hits'][0]['year']);
    assert_same([], $d['notes']);
    assert_same(['hits', 'exact', 'note', 'notes'], array_keys($d));
    foreach ($d['hits'] as $h) {
        assert_same(KeyApi::HIT_FIELDS, array_keys($h), 'only the excerpt fields, in order');
        assert_true(mb_strlen(str_replace(['[[', ']]'], '', $h['text'])) <= PublicSearch::EXCERPT + 2, 'an excerpt, not the passage');
    }
}

function test_the_author_filter(): void
{
    $d = data(post('search', ['q' => 'killing sin', 'author' => 'Augustine']));
    foreach ($d['hits'] as $h) {
        assert_same('Augustine', $h['author']);
    }
    $owen = data(post('search', ['q' => 'killing sin', 'author' => 'John Owen']));
    assert_true($owen['hits'] !== []);
    foreach ($owen['hits'] as $h) {
        assert_same('John Owen', $h['author']);
    }
}

function test_a_key_checks_a_quotation(): void
{
    $r = post('check', ['quote' => 'Be killing sin, or it will be killing you.', 'author' => 'John Owen']);
    assert_same(200, $r->status, (string) $r->body);
    $d = data($r);
    assert_same('exact', $d['verdict']);
    assert_same('Of the Mortification of Sinne in Beleevers', $d['primary']['title']);
    assert_same('p. 1', $d['primary']['pages']);
    assert_true(array_key_exists('bible', $d));
}

function test_documents_used_by_permission_are_never_shown(): void
{
    $dir = col_tmpdir('kalicensed');
    foreach (['library.sqlite', 'vectors.bin', 'ids.bin', 'manifest.json', 'config.php'] as $f) {
        if (is_file(Fixture\DIR . "/$f")) {
            copy(Fixture\DIR . "/$f", "$dir/$f");
        }
    }
    $db = new \PDO("sqlite:$dir/library.sqlite");
    $db->exec("UPDATE works SET collection = 'licensed', license = 'Used by permission' WHERE id = 103");
    $db = null;
    $config = cfg(['data_dir' => $dir]);
    $d = data(post('search', ['q' => 'our heart is restless until it repose in thee'], [], $config));
    foreach ($d['hits'] as $h) {
        assert_true($h['author'] !== 'Augustine', 'the licensed work is left out');
        assert_not_contains('restless', $h['text']);
    }
    $c = data(post('check', ['quote' => 'our heart is restless, until it repose in Thee'], [], $config));
    if (($c['primary'] ?? null) !== null && ($c['primary']['licensed'] ?? false)) {
        assert_same(null, $c['primary']['text'], 'a check names the document but gives no text');
    }
    assert_not_contains('repose in Thee', (string) json_encode($c['primary'] ?? null), 'no text of the document');
}

function test_keys_and_personal_links_are_kept_apart(): void
{
    $r = post('search', ['q' => 'grace'], ['Authorization' => 'Bearer ' . LINK]);
    assert_same(401, $r->status, 'a personal link is not a key');
    assert_same(null, Links::find(links_file(), KEY), 'and a key never opens the AI connector route');
    assert_true(Links::find(links_file(), LINK) !== null);
}

function test_who_may_call_it(): void
{
    $r = post('search', ['q' => 'grace'], ['Authorization' => '']);
    assert_same(401, $r->status);
    assert_same('Bearer', $r->headers['WWW-Authenticate']);
    assert_contains('Authorization: Bearer', data($r)['error']);
    assert_same(401, post('search', ['q' => 'grace'], ['Authorization' => 'Bearer ' . KEY_B])->status, 'unknown key');
    assert_same(401, post('search', ['q' => 'grace'], ['Authorization' => 'Bearer short'])->status);
    $config = cfg(['links_file' => links_file([])]);
    assert_same(401, post('search', ['q' => 'grace'], [], $config)->status, 'no keys: nobody gets in');
    $r = post('search', ['q' => 'grace'], ['Origin' => 'https://example.org']);
    assert_same(403, $r->status, 'a web page');
    assert_contains('never from a web page', data($r)['error']);
    assert_same(405, post('search', ['q' => 'grace'], [], null, null, 'GET')->status);
    assert_same(404, post('other', ['q' => 'grace'])->status);
    // A broken key list refuses every key, and says why in PHP's error log.
    $bad = col_tmpdir('keys') . '/links.json';
    file_put_contents($bad, '{"links": [], "api_keys": [{"id": "x", "sha256": "no"}]}');
    assert_same(401, post('search', ['q' => 'grace'], [], cfg(['links_file' => $bad]))->status);
    assert_contains('api keys refused', col_error_log());
}

function test_input_errors(): void
{
    assert_same(415, post('search', ['q' => 'grace'], ['Content-Type' => 'text/plain'])->status);
    assert_same(400, post('search', '{"q":')->status);
    assert_same(400, post('search', '["grace"]')->status);
    assert_contains('Unknown field', data(post('search', ['q' => 'grace', 'limit' => 50]))['error']);
    assert_contains('Send "q"', data(post('search', ['q' => '  ']))['error']);
    assert_contains('too long', data(post('search', ['q' => str_repeat('a', PublicSearch::MAX_CHARS + 1)]))['error']);
    assert_contains('"author" must be text', data(post('search', ['q' => 'grace', 'author' => 7]))['error']);
    assert_contains('Send "quote"', data(post('check', ['q' => 'grace']))['error'] . data(post('check', ['quote' => '']))['error']);
    assert_contains('too many gaps', data(post('check', ['quote' => 'a ... b ... c ... d ... e ... f']))['error']);
    assert_same(413, post('search', ['q' => str_repeat('a', KeyApi::MAX_BODY)])->status);
}

function test_each_key_has_its_own_limits(): void
{
    $config = cfg(['links_file' => links_file([['k1a2b3c', KEY, 3, 2], ['k4d5e6f', KEY_B, 100, 10]])]);
    assert_same(200, post('search', ['q' => 'grace of god'], [], $config, TIME)->status);
    assert_same(200, post('search', ['q' => 'the love of god'], [], $config, TIME)->status);
    $r = post('search', ['q' => 'killing sin'], [], $config, TIME);
    assert_same(429, $r->status, 'two a minute');
    assert_same('minute', data($r)['limit']);
    assert_contains('this key allows at most 2 requests per minute', data($r)['error']);
    assert_same((string) (60 - TIME % 60), $r->headers['Retry-After']);
    assert_same(200, post('search', ['q' => 'killing sin'], [], $config, TIME + 60)->status);
    $r = post('search', ['q' => 'justification'], [], $config, TIME + 120);
    assert_same(429, $r->status, 'three a day');
    assert_same('day', data($r)['limit']);
    assert_same(200, post('search', ['q' => 'justification'], ['Authorization' => 'Bearer ' . KEY_B], $config, TIME + 120)->status,
        'another key has its own');
    // A repeat answered from the kept answer still counts against the key, and has the same shape.
    $kept = post('search', ['q' => 'grace of god'], ['Authorization' => 'Bearer ' . KEY_B], $config, TIME + 180);
    assert_same(200, $kept->status);
    assert_same(['hits', 'exact', 'notes'], array_values(array_diff(array_keys(data($kept)), ['note'])));
    foreach (data($kept)['hits'] as $h) {
        assert_same(KeyApi::HIT_FIELDS, array_keys($h));
    }
    $again = post('search', ['q' => 'grace of god'], [], $config, TIME + 180);
    assert_same(429, $again->status);
}

function test_busy_and_the_workers_left_for_the_connector(): void
{
    assert_true(PublicSearch::SLOTS + Scan::SLOTS + KeyApi::SLOTS <= KeyApi::WORKERS - KeyApi::CONNECTOR_WORKERS,
        'the website search, the page finder and keys together leave the AI connector at least 2 of the 8 workers');
    assert_true(PublicSearch::SLOTS + Scan::SLOTS <= KeyApi::WORKERS - 3, 'and at least 3 while no key is issued');
    // The retired quotation checker takes a worker only when switched on: off by default and on the office server.
    assert_false((new \ReflectionClassConstant(Config::class, 'DEFAULTS'))->getValue()['public_check'], 'public_check is off by default');
    foreach (['connector.tmpl.sh', 'connector.sh'] as $f) {
        assert_false(str_contains((string) file_get_contents(dirname(__DIR__, 2) . "/deploy/office/$f"), 'public_check'),
            "the office config ($f) leaves the retired checker off");
    }
    $fpm = (string) file_get_contents(dirname(__DIR__, 2) . '/deploy/office/connector/php-fpm.conf');
    assert_contains('pm.max_children = ' . KeyApi::WORKERS, $fpm);
    $config = cfg();
    $a = fopen($config->stateDir() . '/probe.lock', 'c');
    $b = fopen($config->stateDir() . '/probe.lock', 'c');
    flock($a, LOCK_EX | LOCK_NB);
    if (flock($b, LOCK_EX | LOCK_NB)) {
        col_skip('this PHP runtime (php-wasm) does not enforce flock between handles; PHP-FPM on the server does');
    }
    $held = [];
    for ($i = 0; $i < KeyApi::SLOTS; $i++) {
        $h = fopen($config->stateDir() . "/api-key-$i.lock", 'c');
        assert_true(flock($h, LOCK_EX | LOCK_NB));
        $held[] = $h;
    }
    $r = post('search', ['q' => 'grace'], [], $config);
    assert_same(429, $r->status);
    assert_same('busy', data($r)['limit']);
    fclose($held[0]);
    assert_same(200, post('search', ['q' => 'grace'], [], $config)->status);
}

function test_the_words_and_the_key_are_not_logged(): void
{
    $dir = col_tmpdir('colb');
    $config = cfg(['log_level' => 'debug', 'log_queries' => true, 'state_dir' => $dir]);
    assert_same(200, post('search', ['q' => 'be killing sin or it will be killing you'], [], $config)->status);
    assert_same(200, post('check', ['quote' => 'Be killing sin, or it will be killing you.'], [], $config)->status);
    $log = '';
    foreach (glob($dir . '/log-*.jsonl') ?: [] as $f) {
        $log .= (string) file_get_contents($f);
    }
    assert_contains('"api_search"', $log);
    assert_contains('"api_check"', $log);
    assert_contains('k1a2b3c', $log, 'counted under the key id');
    assert_not_contains('killing', $log, 'not the words');
    assert_not_contains(KEY, $log, 'not the key');
}
