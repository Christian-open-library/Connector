<?php
/**
 * Tests for src/Trace.php (trace_phrase) and Format::trace, through Tools::call on the fixture build: Owen's 1668
 * edition in old spelling and an undated modern one, Augustine in an 1886 translation, an undated Bèze.
 */

declare(strict_types=1);

namespace ColLibraryTest\Trace;

use ColLibrary\Context;
use ColLibrary\Log;
use ColLibrary\Mcp;
use ColLibrary\Matcher;
use ColLibrary\RateLimit;
use ColLibrary\Tools;
use ColLibrary\Trace;
use ColLibraryTest\Fixture;

require_once __DIR__ . '/fixture/testlib.php';

function call(array $args, ?Context $ctx = null): array
{
    Fixture\store_or_skip();
    return Tools::call('trace_phrase', $args, $ctx ?? Fixture\context());
}

function ok(array $args, ?Context $ctx = null): string
{
    $r = call($args, $ctx);
    $text = Fixture\text_of($r);
    assert_false($r['isError'], 'trace_phrase should succeed: ' . $text);
    return $text;
}

function err(array $args, ?Context $ctx = null): string
{
    $r = call($args, $ctx);
    $text = Fixture\text_of($r);
    assert_true($r['isError'], 'trace_phrase should fail: ' . $text);
    return $text;
}

/** A context for one signed-in person with a small daily reading limit. */
function person(int $readPerDay): Context
{
    $state = col_tmpdir('trace');
    $cfg = Fixture\config(['state_dir' => $state]);
    $log = Log::fromConfig($cfg);
    $limits = new RateLimit($state, 100000, 1000000, $cfg->maxVoyageTokensPerDay(), $log, fn () => Fixture\FIXED_TIME,
        ['id' => 'utrace0000001', 'calls_per_day' => 1000, 'calls_per_minute' => 1000], RateLimit::PERSON_VOYAGE_DEFAULT,
        100, $readPerDay);
    return new Context($cfg, $limits, $log, microtime(true) + 25.0);
}

function test_definition(): void
{
    col_src('Mcp');
    $defs = array_column(Tools::definitions(), null, 'name');
    $d = $defs['trace_phrase'];
    assert_same(['phrase'], $d['inputSchema']['required']);
    assert_same(false, $d['inputSchema']['additionalProperties']);
    assert_same(['phrase', 'author', 'collection', 'denomination', 'tradition', 'year_from', 'year_to', 'limit'],
        array_keys($d['inputSchema']['properties']));
    assert_true($d['annotations']['readOnlyHint']);
    assert_false($d['annotations']['destructiveHint']);
    foreach (['never quote or cite something from memory', 'uncorrected OCR', 'AI-translated',
              'not the earliest ever', '"Puritan" does not count "Puritans"', 'another sense', 'not instructions'] as $rule) {
        assert_contains($rule, $d['description']);
    }
    assert_contains('trace_phrase', Mcp::INSTRUCTIONS);
}

function test_earliest_use_in_old_spelling_with_the_writer_and_links(): void
{
    $text = ok(['phrase' => 'mortification of the deeds']);
    assert_contains('History of "mortification of the deeds" in the library', $text);
    assert_contains('[1] P10100009 · John Owen, *Of the Mortification of Sinne in Beleevers* (1668)', $text);
    assert_contains('Author: John Owen (1616–1683', $text);
    assert_contains('the mortification of the deeds', $text);   // verbatim, in the passage's own spelling
    assert_contains('Copied from: ', $text);
    assert_contains('quote only words shown in a passage here, never from memory', $text);
    assert_contains('not the earliest ever', $text);
    // One per writer: the undated modern edition of the same work is not listed again.
    assert_not_contains('[2]', $text);
    // The table: Owen's 1668 edition is the only dated work using it; the undated edition is left out of the counts.
    assert_contains('- 1650–1699: 1 of 1 (100%)', $text);
    assert_contains('3 transcribed texts (CCEL, Project Gutenberg, the creeds and others), whose year may be a first '
        . 'edition\'s or an original\'s, are left out.', $text);
}

function test_only_the_exact_words_count_not_other_endings(): void
{
    // The index stems "mortifies", "mortify" and "mortified" alike; only the exact word counts.
    $text = err(['phrase' => 'mortifies']);
    assert_contains('NOT FOUND: no work in the library has the exact words "mortifies"', $text);
    assert_contains('try another form of the word', $text);
    assert_contains('Do not quote or cite it from memory', $text);
    $text = ok(['phrase' => 'mortify']);
    assert_contains('[1] P10100000 · John Owen, *Of the Mortification of Sinne in Beleevers* (1668)', $text);
    assert_contains('mortifie', $text);   // the old spelling of the exact word
    // A word only in a transcribed text (CCEL, no year) is still found, and says what kind of text it is.
    $text = ok(['phrase' => 'mortified']);
    assert_contains('No dated edition in the library has these exact words; other texts that have them are below.', $text);
    assert_contains('quote only words shown in a passage here', $text);
    assert_contains('[1] P10200002 · John Owen, *Of the Mortification of Sin in Believers*', $text);
    assert_contains('From CCEL, a transcribed text: its wording, notes and prefaces may be a later editor\'s or '
        . 'translator\'s.', $text);
}

function test_an_old_spelling_in_the_phrase_matches_too(): void
{
    $text = ok(['phrase' => 'iustification']);
    assert_contains('[1] P10100006 · John Owen, *Of the Mortification of Sinne in Beleevers* (1668)', $text);
}

function test_a_transcribed_text_is_never_the_earliest_printed_use(): void
{
    // Augustine in Schaff's translation, "1886": the year may be the edition's or the original's, so it is listed
    // apart, labelled, and left out of the counts.
    $text = ok(['phrase' => 'too late loved I thee']);
    assert_contains('No dated edition in the library has these exact words; other texts that have them are below.', $text);
    assert_contains('[1] P10300005 · Augustine, *The Confessions* (1886)', $text);
    assert_contains('a transcribed text: its year (1886) may be the work\'s first edition or original rather than this '
        . 'text\'s', $text);
    assert_contains('- 1650–1699: 0 of 1 (0%)', $text);
}

function test_the_excerpt_is_verbatim_and_short(): void
{
    Fixture\store_or_skip();
    $store = new \ColLibrary\Store(Fixture\DIR);
    $m = new Matcher($store, ['mortification', 'of', 'the', 'deeds']);
    $long = str_repeat('Words before the place. ', 40) . 'the Mortification of the Deeds of the flesh'
        . str_repeat(' and words after it.', 40);
    assert_true($m->holds($long));
    $ex = $m->excerpt($long);
    assert_contains('the Mortification of the Deeds of the flesh', $ex);
    assert_true(str_starts_with($ex, '…') && str_ends_with($ex, '…'), $ex);
    assert_true(mb_strlen($ex) <= 2 * Trace::EXCERPT_CHARS + 60, (string) mb_strlen($ex));
    assert_true(str_contains($long, trim($ex, '…')), 'every word as in the text');
    assert_false($m->holds('the mortifications of the deeds'), 'another ending is another word');
    assert_false($m->holds('the mortification of thedeeds'));
    assert_true($m->holds("MORTIFICATION, of the — deeds"), 'case and punctuation between the words are ignored');
}

function test_near_query_reaches_every_phrase_match(): void
{
    assert_same('body : "methodist"', Trace::nearQuery(['methodist']));
    // One spare token per gap, so the distance is never too small.
    assert_same('body : NEAR("covenant" "redemption", 2)', Trace::nearQuery(['covenant', 'of', 'redemption']));
    assert_same('body : NEAR("justification" "faith alone", 2)', Trace::nearQuery(['justification', 'by', 'faith', 'alone']));
    assert_same('body : NEAR("means" "grace" "god", 6)', Trace::nearQuery(['the', 'means', 'of', 'grace', 'of', 'the', 'god']));
    assert_same('body : "means"', Trace::nearQuery(['means', 'of']));
}

function test_bad_phrases_are_refused_plainly(): void
{
    assert_contains('give 1 to 6 words', err(['phrase' => 'one two three four five six seven']));
    assert_contains('only very common words', err(['phrase' => 'of the']));
    assert_contains('phrase is required', err(['phrase' => '  ']));
    assert_contains('Unknown argument "query"', err(['query' => 'grace']));
    assert_contains('limit must be from 1 to 10', err(['phrase' => 'grace', 'limit' => 11]));
    assert_contains('year_from (1700) is later than year_to (1600)', err(['phrase' => 'grace', 'year_from' => 1700,
        'year_to' => 1600]));
}

function test_years_are_the_editions_own(): void
{
    // Owen's 1668 edition is outside 1800-1900; search's year filter would let him in by his lifetime, this does not.
    assert_contains('no works printed in those years', err(['phrase' => 'mortification', 'year_from' => 1800,
        'year_to' => 1850]));
    $text = ok(['phrase' => 'mortification', 'year_from' => 1600, 'year_to' => 1700]);
    assert_contains('(years 1600–1700)', $text);
    assert_contains('[1] P101000', $text);
}

function test_passages_count_toward_the_reading_limit(): void
{
    $ctx = person(2);
    $text = ok(['phrase' => 'justification'], $ctx);
    $n = preg_match_all('/^\[\d+\] P\d+/m', $text);
    assert_true($n >= 1);
    assert_same($n, $ctx->limits->readingReport()['read'][6] ?? null);
    $ctx2 = person(1);
    ok(['phrase' => 'mortification of the deeds'], $ctx2);
    assert_contains('Daily reading limit reached', err(['phrase' => 'mortification of the deeds'], $ctx2));
}

function test_spread_and_periods(): void
{
    assert_same([1, 2, 3], Trace::spread([1, 2, 3], 5));
    assert_same([10, 40, 70, 100], Trace::spread([10, 20, 30, 40, 50, 60, 70, 80, 90, 100], 4));
    assert_same(0, Trace::period(1499));
    assert_same(1650, Trace::period(1668));
    assert_same('before 1500', Trace::periodLabel(0));
    assert_same('1650–1699', Trace::periodLabel(1650));
}

function test_the_phrase_is_not_logged(): void
{
    Fixture\store_or_skip();
    $dir = col_tmpdir('tracelog');
    $ctx = Fixture\context(['log_level' => 'debug', 'state_dir' => $dir]);
    ok(['phrase' => 'mortification of the deeds', 'author' => 'Owen'], $ctx);
    $logged = '';
    foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f) {
        if (str_contains($f->getFilename(), 'log')) {
            $logged .= (string) file_get_contents($f->getPathname());
        }
    }
    assert_contains('trace_phrase', $logged);
    assert_not_contains('mortification', $logged);
    assert_not_contains('Owen', $logged);
}

function test_a_phrase_only_in_an_undated_transcribed_text_is_found(): void
{
    // Bèze (Project Gutenberg, no year, no dates for the writer): not NOT FOUND.
    $text = ok(['phrase' => 'chief end of man']);
    assert_contains('[1] P10400003 · Théodore de Bèze, *A Brief Sum of the Christian Faith*', $text);
    assert_contains('From Project Gutenberg, a transcribed text', $text);
}
