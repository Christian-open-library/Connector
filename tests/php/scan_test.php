<?php
/**
 * Tests for src/Scan.php (POST /scan, the website's page finder) on small scan files made here.
 */

declare(strict_types=1);

namespace ColLibraryTest\Scan;

use ColLibrary\Config;
use ColLibrary\PublicCheck;
use ColLibrary\Response;
use ColLibrary\Scan;
use ColLibraryTest\Fixture;

require_once __DIR__ . '/fixture/testlib.php';
col_src('PublicCheck', 'Scan');

const SITE = 'https://christianopenlibrary.org';
const TIME = Fixture\FIXED_TIME;

/**
 * A scan file like tools/scan_words.py writes: $pages is a list of [leaf, w, h, lines], a line a list of
 * [word, l, t, r, b]. A word ending in "-" at a line's end joins the next line's first word.
 */
function make_scan(string $dir, string $id, array $pages): string
{
    $texts = $blobs = $index = [];
    foreach ($pages as [$leaf, $w, $h, $lines]) {
        $raw = [];
        foreach ($lines as $ln => $line) {
            foreach ($line as [$word, $l, $t, $r, $b]) {
                $raw[] = [$word, [$l, $t, $r, $b], $ln];
            }
        }
        $words = $boxes = [];
        for ($i = 0; $i < count($raw); $i++) {
            [$word, $box, $ln] = $raw[$i];
            $extra = [];
            if (str_ends_with($word, '-') && isset($raw[$i + 1]) && $raw[$i + 1][2] !== $ln) {
                $word = substr($word, 0, -1) . $raw[$i + 1][0];
                $extra = array_merge($raw[$i + 1][1], [$raw[$i + 1][2]]);
                $i++;
            }
            foreach (Scan::words($word) as $tok) {
                $words[] = $tok;
                $boxes[] = array_merge($box, [$ln], $extra);
            }
        }
        $texts[] = implode(' ', $words);
        $blobs[] = gzcompress((string) json_encode($boxes));
        $index[] = [$leaf, $w, $h];
    }
    $text = gzcompress(implode("\n", $texts));
    $off = strlen($text);
    foreach ($blobs as $i => $blob) {
        $index[$i][] = $off;
        $index[$i][] = strlen($blob);
        $off += strlen($blob);
    }
    $head = json_encode(['v' => 1, 'id' => $id, 'text' => [0, strlen($text)], 'pages' => $index]);
    file_put_contents("$dir/$id.scan", $head . "\n" . $text . implode('', $blobs));
    return "$dir/$id.scan";
}

/** One line of words laid left to right at height $t, 10 px a letter and a space between. */
function line(string $words, int $t, int $x = 100): array
{
    $out = [];
    foreach (explode(' ', $words) as $w) {
        $out[] = [$w, $x, $t, $x + 10 * mb_strlen($w), $t + 30];
        $x += 10 * mb_strlen($w) + 10;
    }
    return $out;
}

function scan_dir(): string
{
    static $dir = null;
    if ($dir !== null) {
        return $dir;
    }
    $dir = col_tmpdir('scan');
    make_scan($dir, 'watsonbody1692', [
        [1, 1000, 1600, [line('A BODY OF DIVINITY', 50)]],
        [179, 1000, 1600, [
            line('Phil. 1. 21. For to me to Live is Chriſt, and to Dye is Gain.', 100),
            line('Paul was a great admirer of Chriſt.', 140),
            line('1. To me to live is Chriſt, i. Ee. Chriſt is the', 180),
            line('Principle of my Life. I fetch my Spi-', 220),
            line('ritual Life from Chriſt, as the Branch fetcheth', 260),
        ]],
        [180, 1000, 1600, [line('Another page about the life of grace and glory.', 100),
            line('The life of grace is begun here below and', 1500)]],
        [182, 1000, 1600, [array_merge(line('The saints shall sing', 300), [['the', 20, 20, 980, 1580]],
            line('song of Moses and of the Lamb for ever.', 300, 340))]],
        [181, 1000, 1600, [line('226 A Believers Privilege at Death.', 50),
            line('the life of glory is the same life grown up to its full measure in heaven.', 100)]],
    ]);
    return $dir;
}

function cfg(array $overrides = []): Config
{
    Fixture\store_or_skip();
    return Fixture\config($overrides + ['scan_dir' => scan_dir()]);
}

function post(array|string $body, array $headers = [], string $ip = '203.0.113.9', ?Config $config = null,
              string $method = 'POST', ?int $now = null): Response
{
    $config ??= cfg();
    $headers += ['Origin' => SITE, 'Content-Type' => 'text/plain;charset=UTF-8'];
    $body = is_array($body) ? (string) json_encode($body) : $body;
    return Scan::response($method, $headers, $body, $ip, $config, fn (): int => $now ?? TIME);
}

function data(Response $r): array
{
    return json_decode((string) $r->body, true, 512, JSON_THROW_ON_ERROR);
}

function test_words_fold_like_the_scan_files(): void
{
    assert_same(['to', 'me', 'to', 'live', 'is', 'christ', 'i'], Scan::words('To me to live is Chriſt, i.'));
    assert_same(['spi', 'ritual', 'life'], Scan::words('Spi- ritual  Life'));
    assert_same(['θεοῦ', 'λόγος'], Scan::words('Θεοῦ — λόγος'));
}

function test_a_verse_quoted_twice_on_the_page_marks_the_sentence_not_the_verse(): void
{
    $r = Scan::lookup(scan_dir() . '/watsonbody1692.scan', 'To me to live is Chriſt, i.', '1.',
        'Ee. Chriſt is the Principle of my Life. I fetch my Spiritual Life from Chriſt');
    assert_same(179, $r['leaf'] ?? null, json_encode($r));
    assert_same(1, count($r['lines']));
    assert_same(180, $r['lines'][0][1], 'the third line, not the verse in the first');
    assert_same(130, $r['lines'][0][0], 'begins at "To", after "1."');
    assert_true($r['start'] && $r['end']);
}

function test_a_sentence_over_lines_and_a_broken_word(): void
{
    $r = Scan::lookup(scan_dir() . '/watsonbody1692.scan', 'I fetch my Spiritual Life from Chriſt, as the Branch fetcheth',
        'Chriſt is the Principle of my Life.', '');
    assert_same(179, $r['leaf'] ?? null, json_encode($r));
    assert_same([220, 260], array_map(fn ($l) => $l[1], $r['lines']));
}

function test_a_sentence_over_the_page_turn_marks_no_running_head(): void
{
    $sentence = 'The life of grace is begun here below and the life of glory is the same life grown up to its full measure in heaven.';
    // Most of it over the page: that page, from its first word there.
    $r = Scan::lookup(scan_dir() . '/watsonbody1692.scan', $sentence);
    assert_same(181, $r['leaf'] ?? null, json_encode($r));
    assert_same([100], array_map(fn ($l) => $l[1], $r['lines']), 'not the running head');
    assert_same(false, $r['start']);
    assert_same(true, $r['end']);
    // The passage's words before it are on the first page: that page, where it begins.
    $r = Scan::lookup(scan_dir() . '/watsonbody1692.scan', $sentence, 'Another page about the life of grace and glory.');
    assert_same(180, $r['leaf'] ?? null, json_encode($r));
    assert_same([1500], array_map(fn ($l) => $l[1], $r['lines']));
    assert_same([true, false], [$r['start'], $r['end']]);
}

function test_a_border_read_as_a_word_is_not_marked(): void
{
    $r = Scan::lookup(scan_dir() . '/watsonbody1692.scan', 'The saints shall sing the song of Moses and of the Lamb for ever.', '', '');
    assert_same(182, $r['leaf'] ?? null, json_encode($r));
    assert_same([[100, 300, 730, 330]], $r['lines'], 'the line, not the border read as "the"');
}

function test_not_found_and_too_short(): void
{
    assert_same('not found', Scan::lookup(scan_dir() . '/watsonbody1692.scan', 'Nothing like this is printed anywhere in it.')['why'] ?? null);
    assert_same('not found', Scan::lookup(scan_dir() . '/watsonbody1692.scan', 'Nothing here but John was a great admirer of nobody else at all today.')['why'] ?? null,
        'one common phrase alone is not proof');
    assert_same('too short', Scan::lookup(scan_dir() . '/watsonbody1692.scan', 'Amen.')['why'] ?? null);
    assert_same('not in our copy', Scan::lookup(scan_dir() . '/nothere.scan', 'To me to live is Christ')['why'] ?? null);
}

function test_the_endpoint(): void
{
    $r = post(['id' => 'watsonbody1692', 'w' => 'To me to live is Chriſt, i.', 'b' => '1.', 'a' => 'Ee. Chriſt is the Principle of my Life.']);
    assert_same(200, $r->status, (string) $r->body);
    assert_same(SITE, $r->headers['Access-Control-Allow-Origin']);
    assert_same(179, data($r)['leaf']);
    assert_same(0, data($r)['rot']);
    assert_not_contains('live', (string) $r->body, 'boxes only, no words');
    assert_same(404, post(['id' => 'notinourcopy', 'w' => 'To me to live is Christ'])->status);
    assert_same('not in our copy', data(post(['id' => 'notinourcopy', 'w' => 'To me to live is Christ']))['why']);
    assert_same(400, post(['id' => '../etc/passwd', 'w' => 'x y z'])->status);
    assert_same(400, post(['id' => 'watsonbody1692'])->status);
    assert_same(400, post(['id' => 'watsonbody1692', 'w' => 'a b c', 'q' => 'x'])->status, 'unknown fields');
    assert_same(413, post(str_repeat(' ', Scan::MAX_BODY + 1))->status);
    assert_same(415, post(['id' => 'watsonbody1692', 'w' => 'a b c'], ['Content-Type' => 'application/x-www-form-urlencoded'])->status);
    assert_same(403, post(['id' => 'watsonbody1692', 'w' => 'a b c'], ['Origin' => 'https://example.com'])->status);
    $card = 'https://a6016b006365204161a269894e670f0e.claudemcpcontent.com';   // seen 12-04 for https://mcp.christianopenlibrary.org/mcp
    assert_same($card, Scan::claudeCardOrigin('mcp.christianopenlibrary.org'));
    $r = post(['id' => 'watsonbody1692', 'w' => 'To me to live is Chriſt, i.', 'b' => '1.', 'a' => 'Ee. Chriſt is the Principle of my Life.'],
              ['Origin' => $card, 'Host' => 'mcp.christianopenlibrary.org']);
    assert_same(200, $r->status, 'the chat card in Claude');
    assert_same($card, $r->headers['Access-Control-Allow-Origin']);
    assert_same(403, post(['id' => 'watsonbody1692', 'w' => 'a b c'], ['Origin' => $card])->status, 'no Host: no card origin');
    assert_same(403, post(['id' => 'watsonbody1692', 'w' => 'a b c'], ['Origin' => $card, 'Host' => 'other.example'])->status);
    assert_same(403, post(['id' => 'watsonbody1692', 'w' => 'a b c'], ['Origin' => 'https://0123456789abcdef0123456789abcdef.claudemcpcontent.com', 'Host' => 'mcp.christianopenlibrary.org'])->status, 'another connector\'s card');
    assert_same(403, post(['id' => 'watsonbody1692', 'w' => 'a b c'], ['Origin' => 'null', 'Host' => 'mcp.christianopenlibrary.org'])->status);
    assert_same(204, post('', [], '1.2.3.4', null, 'OPTIONS')->status);
    assert_same(405, post('', [], '1.2.3.4', null, 'GET')->status);
    assert_same(404, post(['id' => 'watsonbody1692', 'w' => 'To me to live is Christ'], [], '1.2.3.4', cfg(['scan_dir' => null]))->status, 'no copy: off');
    assert_same(404, post(['id' => 'watsonbody1692', 'w' => 'To me to live is Christ'], [], '1.2.3.4', cfg(['public_search' => false]))->status);
}

function test_its_own_limits_apart_from_searches(): void
{
    $q = ['id' => 'watsonbody1692', 'w' => 'To me to live is Chriſt, i.'];
    $ip = '198.51.100.44';
    $c = cfg();
    for ($i = 0; $i < Scan::VISITOR_PER_MINUTE; $i++) {
        assert_same(200, post($q, [], $ip, $c)->status, "lookup $i");
    }
    $r = post($q, [], $ip, $c);
    assert_same(429, $r->status);
    assert_contains('a lot of pages', data($r)['error']);
    assert_same(200, post($q, [], '198.51.100.45', $c)->status, 'someone else');
    assert_same(200, post($q, [], $ip, $c, 'POST', TIME + 60)->status, 'the next minute');
    $smoke = ['X-Library-Smoke' => PublicCheck::smokeCode($c)];
    assert_same(200, post($q, $smoke, $ip, $c)->status, 'the smoke test counts apart');
}

function test_a_very_long_sentence_is_left_to_the_archive(): void
{
    $file = scan_dir() . '/watsonbody1692.scan';
    // About 180 words with the words either side is still searched; a longer one is not (each run reads the whole book).
    $long = 'For to me to Live is Christ and to Dye is Gain ' . implode(' ', array_map(fn (int $i): string => "w$i", range(1, 400)));
    assert_same('too long', Scan::lookup($file, $long)['why'] ?? null);
    assert_same('too long', Scan::lookup($file, str_repeat('a ', 745))['why'] ?? null, 'one-letter words count as words');
    $ok = implode(' ', array_map(fn (int $i): string => "w$i", range(1, 170)));
    assert_same('not found', Scan::lookup($file, $ok, 'Paul was a great admirer of Christ', 'Principle of my Life')['why'] ?? null);
}

function test_a_lookup_that_runs_out_of_time_gives_up(): void
{
    $file = scan_dir() . '/watsonbody1692.scan';
    $sentence = 'To me to live is Christ, i. e. Christ is the Principle of my Life.';
    assert_true(isset(Scan::lookup($file, $sentence)['lines']), 'found in the normal time');
    assert_same('too slow', Scan::lookup($file, $sentence, '', '', -1.0)['why'] ?? null, 'a budget already spent');
}
