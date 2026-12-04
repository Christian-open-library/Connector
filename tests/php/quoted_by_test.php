<?php
/**
 * Tests for src/QuotedBy.php (find_quotations_of) and Format::quotedBy, through Tools::call on a copy of the fixture
 * build with a few made-up quoting works added (in the style of real ones; not quotations).
 */

declare(strict_types=1);

namespace ColLibraryTest\QuotedBy;

use ColLibrary\Context;
use ColLibrary\Filters;
use ColLibrary\Log;
use ColLibrary\Mcp;
use ColLibrary\QuotedBy;
use ColLibrary\RateLimit;
use ColLibrary\Store;
use ColLibrary\Tools;
use ColLibraryTest\Fixture;

require_once __DIR__ . '/fixture/testlib.php';
col_src('Quote', 'Modern', 'ModernList', 'QuotedBy', 'Mcp');

/** The fixture with quoting works: 201 Brooks (1652), 202 Richard Bernard (1610), 203 Bernard of Clairvaux (own),
 *  204 Cassian in an 1894 translation, 205 a scanned 1850 book with four credits, 206 a licensed document. */
function qdir(): string
{
    static $dir = null;
    if ($dir !== null) {
        return $dir;
    }
    Fixture\store_or_skip();
    $dir = col_tmpdir('quotedby');
    foreach (['library.sqlite', 'vectors.bin', 'ids.bin', 'manifest.json', 'config.php'] as $f) {
        if (is_file(Fixture\DIR . "/$f")) {
            copy(Fixture\DIR . "/$f", "$dir/$f");
        }
    }
    $db = new \PDO("sqlite:$dir/library.sqlite");
    $db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    $work = $db->prepare('INSERT INTO works(id, key, author, author_slug, title, full_title, year, type, collection, '
        . 'license, source_url, tcp_id, series, ocr, n_passages, page_first, page_last) '
        . "VALUES (?, ?, ?, ?, ?, ?, ?, 'book', ?, 'public-domain', ?, '', '', ?, 0, '1', '9')");
    foreach ([
        [201, 'Thomas Brooks', 'A Mute Christian under the Smarting Rod', 1652, 'eebo-tcp', 'https://quod.lib.umich.edu/e/eebo/A1', 0],
        [202, 'Richard Bernard', 'The Isle of Man', 1610, 'eebo-tcp', 'https://quod.lib.umich.edu/e/eebo/A2', 0],
        [203, 'Bernard of Clairvaux', 'Sermons on the Song of Songs', 1895, 'internet-archive', 'https://archive.org/details/bern1', 1],
        [204, 'John Cassian', 'The Institutes', 1894, 'ccel-schaff', 'https://ccel.org/ccel/schaff/npnf211', 0],
        [205, 'Henry Example', 'Lectures on Grace', 1850, 'internet-archive', 'https://archive.org/details/lectures1850', 1],
        [206, 'Example Synod', 'Book of Church Order', 1925, 'licensed', 'https://example.org/bco', 0],
    ] as [$id, $author, $title, $year, $coll, $url, $ocr]) {
        $work->execute([$id, "test/$id", $author, strtolower(str_replace(' ', '-', $author)), $title, $title, $year, $coll,
            $url, $ocr]);
    }
    $db->exec("INSERT INTO authors(name, dates, tradition, note) VALUES ('Thomas Brooks', '1608–1680', 'Puritan', "
        . "'English Puritan'), ('Richard Bernard', '1568–1641', 'Puritan', 'English Puritan'), ('Bernard of Clairvaux', "
        . "'1090–1153', 'Medieval', 'French Cistercian abbot'), ('John Cassian', 'c. 360–435', 'Church Father', 'monk')");
    $pass = $db->prepare('INSERT INTO passages(id, work_id, seq, part, page_start, page_end, section, text, notes, words, '
        . 'vec_pos) VALUES (?, ?, ?, NULL, ?, ?, \'\', ?, ?, 50, NULL)');
    $fts = $db->prepare('INSERT INTO passages_fts(rowid, body, notes, header) VALUES (?, ?, ?, ?)');
    $add = function (int $work, int $seq, string $text, array $notes = []) use ($pass, $fts): void {
        $id = $work * 100000 + $seq;
        $pass->execute([$id, $work, $seq, (string) (10 + $seq), (string) (10 + $seq), gzcompress($text),
            $notes === [] ? null : gzcompress(json_encode($notes))]);
        $fts->execute([$id, $text, implode(' ', $notes), '']);
    };
    $add(201, 1, 'The soul that is quiet under the rod is blessed. As Austin saith, "Lord, here burn, here cut, that thou '
        . 'mayest spare me for ever." Grace makes the heart still under every stroke.');
    $add(201, 2, 'Augustine went to Milan when he was young, and heard Ambrose preach there.');
    $add(201, 3, 'Mr. Bernard saith that the heart is a deep well. But St. Bernard saith, Grace is the honey of the '
        . 'soul, and love the wine of it.');
    $add(201, 4, 'A silent spirit is a sweet frame of grace in the time of trouble.', ['Aug. Conf. l. 9. c. 12.']);
    $add(201, 5, 'The churches confess this faith in grace.', ['Aug. Conf. Art. 4.']);
    $add(202, 1, 'Richard Bernard saith in his Isle of Man that conscience is a court.');
    $add(203, 1, 'I, Bernard, say that love is the honey of the soul.');
    $add(204, 1, 'The monk must be humble and labour with his hands.', ['Aug. de Civ. Dei l. 19, on the peace of order.']);
    for ($s = 1; $s <= 4; $s++) {
        $add(205, $s, "Lecture $s. Of the freeness of grace. Augustine says, \"Give what thou commandest, and command "
            . "what thou wilt.\" So the old writer of grace, number $s.");
    }
    $add(206, 1, 'The session shall examine the members. As Augustine says, "Love, and do what thou wilt," which is '
        . 'not license but grace.');
    $db = null;
    return $dir;
}

function ctx(int $readPerDay = 2000, ?string $state = null): Context
{
    $state ??= col_tmpdir('qbstate');
    $cfg = Fixture\config(['state_dir' => $state, 'data_dir' => qdir()]);
    $log = Log::fromConfig($cfg);
    $link = ['id' => 'uqqqqqqqqqqqq', 'calls_per_day' => 1000, 'calls_per_minute' => 1000];
    $limits = new RateLimit($state, 100000, 1000000, $cfg->maxVoyageTokensPerDay(), $log,
        fn (): int => Fixture\FIXED_TIME, $link, RateLimit::PERSON_VOYAGE_DEFAULT, 100, $readPerDay);
    return new Context($cfg, $limits, $log, microtime(true) + 25.0);
}

function find(array $args, ?Context $c = null): array
{
    return Tools::call('find_quotations_of', $args, $c ?? ctx());
}

function text(array $args, ?Context $c = null): string
{
    $r = find($args, $c);
    $t = Fixture\text_of($r);
    assert_false($r['isError'], $t);
    return $t;
}

function refs(string $text): array
{
    preg_match_all('/^\[\d+\] P(\d+)\b/m', $text, $m);
    return array_map('intval', $m[1]);
}

function test_credits_are_listed_earliest_first_and_bare_mentions_are_not(): void
{
    $t = text(['author' => 'Augustine', 'limit' => 10]);
    assert_contains('Passages where later writers quote or cite Augustine (354–430', $t);
    $ids = refs($t);
    // Brooks 1652: the credit, the margin note; Henry Example 1850 (at most 3 of 4); Cassian dated by his 1894 edition;
    // the licensed document 1925. Not: the bare mention (20100002), the Augsburg Confession note (20100005), his own book.
    assert_same([20100001, 20100004, 20500001, 20500002, 20500003, 20400001, 20600001], $ids);
    assert_contains('Names him: "Austin saith"', $t);
    assert_contains('(in a margin note)', $t);
    assert_contains('[margin note] Aug. Conf. l. 9. c. 12.', $t);
    assert_contains('Dated by this edition (1894), not by its writer', $t);
    assert_contains('Author: Thomas Brooks (1608–1680', $t);
    assert_contains('Text: uncorrected OCR', $t);
    assert_contains('Scan page: https://archive.org/details/lectures1850/page/11', $t);
    assert_contains('Official copy: https://example.org/bco', $t);
    assert_contains("not proof the words are his: use check_quote", $t);
    assert_not_contains('More passages may follow', $t);
}

function test_paging_and_the_per_work_cap(): void
{
    $first = text(['author' => 'Augustine', 'limit' => 2]);
    assert_same([20100001, 20100004], refs($first));
    assert_contains('More passages may follow: repeat with offset 2.', $first);
    $next = text(['author' => 'Augustine', 'limit' => 2, 'offset' => 2]);
    assert_same([20500001, 20500002], refs($next));
    assert_contains('[3] P20500001', $next);
    $none = find(['author' => 'Augustine', 'offset' => 50]);
    assert_true($none['isError']);
    assert_contains('No more passages (after the first 50)', Fixture\text_of($none));
}

function test_topic_words_must_be_near_the_credit(): void
{
    $t = text(['author' => 'Augustine', 'words' => 'commandest', 'limit' => 10]);
    assert_same([20500001, 20500002, 20500003], refs($t));
    assert_contains('with the words "commandest" near the credit', $t);
    $r = find(['author' => 'Augustine', 'words' => 'zorbleth']);
    assert_true($r['isError']);
    assert_contains('NOT FOUND: no passage in the library quotes or cites Augustine by name', Fixture\text_of($r));
    assert_same('not_found', Mcp::outcome($r));
}

function test_a_shared_name_needs_a_fuller_form(): void
{
    // Richard Bernard is in the library too: "Mr. Bernard saith" and "Richard Bernard saith" are not Bernard of
    // Clairvaux; "St. Bernard saith" is. His own sermons are never listed.
    $t = text(['author' => 'Bernard of Clairvaux']);
    assert_same([20100003], refs($t));
    assert_contains('Names him: "St. Bernard saith"', $t);
    assert_contains('Other writers in the library share the name "Bernard" (Richard Bernard)', $t);
}

function test_filters_and_work_id(): void
{
    assert_same([20500001, 20500002, 20500003], refs(text(['author' => 'Augustine', 'year_from' => 1800, 'year_to' => 1860,
        'limit' => 10])));
    assert_same([20100004], refs(text(['author' => 'Augustine', 'work_id' => 103])));
    $r = find(['author' => 'Augustine', 'work_id' => 101]);
    assert_true($r['isError']);
    assert_contains('Work 101 is not by Augustine', Fixture\text_of($r));
}

function test_input_checks(): void
{
    foreach ([[[], 'author is required'], [['author' => '...'], 'author must contain letters'],
              [['author' => 'Augustine', 'limit' => 11], 'limit'], [['author' => 'Augustine', 'offset' => 201], 'offset'],
              [['author' => 'Augustine', 'words' => 'the and of'], 'only common words'],
              [['author' => 'Augustine', 'query' => 'x'], 'Unknown argument "query"'],
              [['author' => 'Nobodyatall'], 'No works in the library match']] as [$args, $want]) {
        $r = find($args);
        assert_true($r['isError'], json_encode($args));
        assert_contains($want, Fixture\text_of($r));
    }
}

function test_it_counts_toward_the_daily_reading_limit(): void
{
    $state = col_tmpdir('qbread');
    $c = ctx(5, $state);
    assert_same(5, count(refs(text(['author' => 'Augustine', 'limit' => 5], $c))));
    assert_same(5, $c->limits->readingReport()['read'][6]);
    $r = find(['author' => 'Augustine'], ctx(5, $state));
    assert_true($r['isError']);
    assert_contains('Daily reading limit reached', Fixture\text_of($r));
}

function test_the_definition(): void
{
    $defs = array_column(Tools::definitions(), null, 'name');
    $d = $defs['find_quotations_of'];
    assert_true($d['annotations']['readOnlyHint']);
    assert_false($d['annotations']['destructiveHint']);
    assert_same(['author'], $d['inputSchema']['required']);
    assert_contains('never quote or cite from memory', $d['description']);
    assert_contains('uncorrected OCR', $d['description']);
    assert_contains('translation is your own', $d['description']);
    assert_contains('find_quotations_of', Mcp::INSTRUCTIONS);
    assert_same('author', Mcp::filtersUsed(['author' => 'Calvin', 'words' => 'supper']), 'topic words are not a setting name in the usage counts');
}

function test_dating_and_name_helpers(): void
{
    // An edition printed long after its writer died is dated by itself; one from his life by the work's year.
    assert_same([1894, true], QuotedBy::dated(['year' => 1894, 'author_note' => 'c. 360–435'], [380, 435]));
    assert_same([1652, false], QuotedBy::dated(['year' => 1652, 'author_note' => '1608–1680, English Puritan'], [1628, 1680]));
    assert_same(['bernard'], QuotedBy::nameKeys(['Bernard of Clairvaux']));
    assert_same(['gregory'], QuotedBy::nameKeys(['Gregory the Great']), 'not "great"');
    // "Luther" matches Martin Luther, Luther Lee and a Lutheran synod: only the writer named Luther is meant.
    assert_same(['Martin Luther'], QuotedBy::onlyHim('Luther', ['Martin Luther', 'Luther Lee',
        'Evangelical Lutheran Synod of Ohio'], []));
    assert_same(['John Calvin', 'Jean Calvin'], QuotedBy::onlyHim('Calvin', ['John Calvin', 'Jean Calvin'],
        ['John Calvin' => ['Jean Calvin'], 'Jean Calvin' => ['John Calvin']]));
    assert_same(['John Owen'], QuotedBy::onlyHim('John Owen', ['John Owen', 'Owen Jones'], []));
    try {
        QuotedBy::onlyHim('Gregory', ['Gregory of Nyssa', 'Gregory of Tours'], []);
        assert_true(false, 'two writers named Gregory');
    } catch (\ColLibrary\SearchInputException $e) {
        assert_contains('Several writers in the library have that name: Gregory of Nyssa; Gregory of Tours', $e->getMessage());
    }
    assert_same(['calvin'], QuotedBy::nameKeys(['John Calvin', 'Jean Calvin']));
    assert_same([], QuotedBy::nameKeys(['Peter']), 'a Bible name is too common to find');
    assert_true(in_array('Austin', QuotedBy::forms(['augustine'], null)['words'], true));
    assert_contains('conf', implode(' ', QuotedBy::titleForms('The Confessions', ['augustine' => true])));
}

function test_a_common_surname_needs_a_fuller_form(): void
{
    $re = QuotedBy::patterns(QuotedBy::forms(['owen'], null));
    $own = ['john' => true, 'owen' => true];
    $p = fn (string $t): array => ['text' => $t, 'notes' => []];
    assert_same(null, QuotedBy::credit($p('Robert Owen says that the factory makes the man.'), $re, true, false, $own, [], []));
    assert_same(null, QuotedBy::credit($p('Mr. Owen saith the same in his book.'), $re, true, false, $own, [], []));
    assert_same('Owen saith', QuotedBy::credit($p('Dr. John Owen saith, "Be killing sin."'), $re, true, false, $own, [], [])['credit']);
    assert_same(null, QuotedBy::credit($p('As St. Owen saith of Eligius.'), $re, true, false, $own, [], []), 'a saint');
    assert_same(null, QuotedBy::credit($p('John Owen of Thrussington says the land is poor.'), $re, true, false, $own, [], []));
    assert_true(in_array('owen', QuotedBy::COMMON_SURNAMES, true));
    // An ancient writer's Latin abbreviation of a work after "de" is a reference, not a family name.
    $aug = QuotedBy::patterns(QuotedBy::forms(['augustine'], null));
    assert_true(QuotedBy::credit(['text' => 'x', 'notes' => ['Aug. de Civ. Dei l. 19.']], $aug, false, true, [], [], []) !== null);
    assert_same(null, QuotedBy::credit(['text' => 'x', 'notes' => ['Aug. Conf. Art. 4.']], $aug, false, true, [], [], []));
}

function test_the_time_and_reading_caps_stop_early_and_say_so(): void
{
    $store = new Store(qdir());
    $q = new QuotedBy($store, microtime(true) + 25.0, 1);
    $r = $q->find('Augustine', null, [], new Filters(), 10, 0);
    assert_true($r->incomplete);
    assert_true(count($r->hits) <= 10);
    $q = new QuotedBy($store, microtime(true) + 0.5);
    $r = $q->find('Augustine', null, [], new Filters(), 10, 0);
    assert_true($r->incomplete, 'less than a second left: no passage is read');
    assert_same([], $r->hits);
}

function test_the_page_view_gets_the_quoting_passages_for_a_preview_account(): void
{
    $c = ctx();
    $plain = find(['author' => 'Augustine', 'limit' => 10], $c);
    assert_false(isset($plain['structuredContent']) || isset($plain['_meta']), 'nothing for everyone else');
    $r = find(['author' => 'Augustine', 'limit' => 10],
        new Context($c->config, $c->limits, $c->log, $c->deadline, false, true));
    $v = $r['_meta'][Mcp::VIEW_DATA];
    assert_same($v, $r['_meta'][Mcp::VIEW_DATA]);
    assert_same('find_quotations_of', $v['tool']);
    assert_true($v['items'] !== []);
    assert_contains('[[', $v['items'][0]['text'], 'the sentence that names him marked');
}
