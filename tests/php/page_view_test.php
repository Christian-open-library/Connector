<?php

declare(strict_types=1);

/**
 * The page view's data (Format::quoteView, sourcesView, viewItem; Tools::withView): every tool that returns library
 * text gives the page view its passages, for accounts on the preview list only.
 */

namespace ColLibraryTest\PageView;

use ColLibrary\Context;
use ColLibrary\Format;
use ColLibrary\Mcp;
use ColLibrary\Tools;
use ColLibraryTest\Fixture;

require_once __DIR__ . '/fixture/testlib.php';

function preview(Context $c): Context
{
    return new Context($c->config, $c->limits, $c->log, $c->deadline, false, true);
}

/** The tool's result for a preview account, after checking that everyone else gets the same text and no view. */
function view(string $tool, array $args): array
{
    Fixture\store_or_skip();
    $plain = Tools::call($tool, $args, Fixture\context());
    assert_false($plain['isError'], "$tool should succeed: " . Fixture\text_of($plain));
    assert_false(isset($plain['structuredContent']), "$tool: no view data without the preview");
    assert_false(isset($plain['_meta']), "$tool: no _meta without the preview");
    $r = Tools::call($tool, $args, preview(Fixture\context()));
    assert_false(isset($r['structuredContent']), "$tool: no structuredContent, which some apps give the AI in place of the text");
    $v = $r['_meta'][Mcp::VIEW_DATA];
    // The view only adds: the AI is given exactly the same text with the preview as without it.
    assert_same(Fixture\text_of($plain), Fixture\text_of($r), "$tool: the same text with the preview");
    assert_same('sources', $v['view']);
    assert_same($tool, $v['tool']);
    foreach ($v['items'] as $item) {
        foreach (['ref', 'author', 'title', 'year', 'page', 'page_end', 'source', 'licensed', 'text', 'ocr', 'scan'] as $k) {
            assert_true(array_key_exists($k, $item), "$tool: item has $k");
        }
    }
    return $v;
}

function test_every_tool_with_library_text_gives_the_page_view_its_passages(): void
{
    $v = view('search_library', ['query' => 'be killing sin or it will be killing you', 'author' => 'Owen']);
    assert_true($v['items'] !== [], 'passages');
    assert_contains('[[', $v['items'][0]['text'], 'the words marked');
    assert_same(null, $v['items'][0]['scan'], 'no archive.org scan in the fixture');
    $ref = $v['items'][0]['ref'];
    assert_true(preg_match('/^P\d+$/', (string) $ref) === 1, 'a passage ref');

    $v = view('search_library', ['query' => 'the deeds of the body', 'mode' => 'exact']);
    assert_contains('[[', $v['items'][0]['text']);
    assert_contains('deeds of the body', strtolower(preg_replace('/.*\[\[(.*?)\]\].*/su', '$1', $v['items'][0]['text'])),
        'an exact search marks the words searched for');

    $v = view('read_passage', ['ref' => $ref]);
    assert_same(1, count($v['items']));
    assert_same($ref, $v['items'][0]['ref']);

    $v = view('check_quote', ['quote' => 'Be killing sin, or it will be killing you.', 'author' => 'John Owen']);
    assert_same('exact', $v['verdict']);
    assert_contains('[[be killing ſinne or it will be killing you', $v['items'][0]['text'], 'the quotation marked');

    $v = view('trace_phrase', ['phrase' => 'mortification of the deeds']);
    assert_true($v['items'] !== []);
    assert_contains('[[', $v['items'][0]['text']);

    $v = view('find_scripture_citations', ['reference' => 'Rom 8:28']);
    assert_true($v['items'] !== []);
    assert_true(is_string($v['label']) && $v['label'] !== '');

    $v = view('define_term', ['term' => 'conversation']);
    assert_true($v['items'] !== []);
    assert_same('conversation', $v['term']);
    assert_true($v['items'][0]['title'] !== '', 'the dictionary is named');
}

function test_a_failed_call_has_no_view(): void
{
    Fixture\store_or_skip();
    $r = Tools::call('read_passage', ['ref' => 'P99999999'], preview(Fixture\context()));
    assert_true($r['isError']);
    assert_false(isset($r['structuredContent']) || isset($r['_meta']));
}

function test_show_page_is_for_preview_accounts_only(): void
{
    assert_false(in_array(Tools::SHOW_TOOL, array_column(Tools::definitions(), 'name'), true), 'not in everyone\'s list');
    assert_same(Mcp::VIEW_TOOL, Tools::SHOW_TOOL);
    try {
        Tools::call(Tools::SHOW_TOOL, ['ref' => 'P1234500017'], Fixture\context());
        assert_true(false, 'refused without the preview');
    } catch (\ColLibrary\UnknownToolException) {
    }
}

function test_show_page_gives_the_view_one_passage_with_the_quoted_words_marked(): void
{
    Fixture\store_or_skip();
    $s = Tools::call('search_library', ['query' => 'be killing sin or it will be killing you', 'author' => 'Owen'],
        preview(Fixture\context()));
    $ref = $s['_meta'][Mcp::VIEW_DATA]['items'][0]['ref'];
    $r = Tools::call(Tools::SHOW_TOOL, ['ref' => $ref, 'words' => "be killing  sinne,\nor it will be killing you"],
        preview(Fixture\context()));
    assert_false($r['isError'], Fixture\text_of($r));
    assert_contains($ref, Fixture\text_of($r), 'the text names the ref, for a view given the text only');
    $v = $r['structuredContent'];
    assert_same($v, $r['_meta'][Mcp::VIEW_DATA]);
    assert_same('show_page', $v['tool']);
    assert_same(1, count($v['items']));
    assert_same($ref, $v['items'][0]['ref']);
    $marked = strtolower((string) preg_replace('/.*\[\[(.*?)\]\].*/su', '$1', $v['items'][0]['text']));
    assert_contains('or it will be killing you', $marked, 'the quoted words marked');
    // Words not in the passage: the first sentence is marked instead.
    $r = Tools::call(Tools::SHOW_TOOL, ['ref' => $ref, 'words' => 'nothing like this'], preview(Fixture\context()));
    assert_contains('[[', $r['structuredContent']['items'][0]['text']);
    $r = Tools::call(Tools::SHOW_TOOL, ['ref' => 'P99999999'], preview(Fixture\context()));
    assert_true($r['isError']);
    assert_false(isset($r['structuredContent']) || isset($r['_meta']));
}

function test_an_item_with_a_scan_a_licensed_work_and_a_bad_link(): void
{
    $work = ['author' => 'C. H. Spurgeon', 'title' => 'Salt-Cellars', 'year' => 1889, 'collection' => 'ia', 'license' => '',
             'source_url' => 'https://archive.org/details/saltcellars01spur'];
    $hit = ['id' => 7, 'work' => $work, 'page_start' => '12', 'page_end' => '13',
            'text' => 'A heading. I have a great need for Christ; I have a great Christ for my need. And more after it.'];
    $item = Format::viewItem($hit, static fn (array $h, string $t): ?array
        => ($i = strpos($t, 'I have a great need')) === false ? null : [$i, strpos($t, 'need.') + 5]);
    assert_same('P7', $item['ref']);
    assert_same(['saltcellars01spur'], $item['scan']['ids']);
    assert_same('page', $item['scan']['kind']);
    assert_contains('/page/12/', $item['scan']['url']);
    assert_contains('[[I have a great need for Christ; I have a great Christ for my need.]]', $item['text']);
    assert_true($item['scan']['phrase'] !== '');
    assert_same('13', $item['page_end']);
    $sermon = Format::viewItem(['text' => '[Text: Romans 8:28] ROMANS, viii. 28. All things work together.'] + $hit, null);
    assert_true(str_starts_with($sermon['text'], '[[ROMANS'), 'the typed-up heading left out: ' . $sermon['text']);
    // No mark given: the first sentence.
    assert_contains('[[A heading.]]', Format::viewItem($hit, null)['text']);
    // Used by permission: the official copy only.
    $lic = Format::viewItem(['work' => ['collection' => 'licensed', 'source_url' => 'https://urcna.org/x'] + $work] + $hit, null);
    assert_true($lic['licensed']);
    assert_same('', $lic['text']);
    assert_same(null, $lic['scan']);
    // A link that is not https is not passed on.
    $bad = Format::viewItem(['work' => ['source_url' => 'javascript:alert(1)'] + $work] + $hit, null);
    assert_same(null, $bad['source']);
    assert_same(null, $bad['scan']);
}

function test_more_than_the_view_shows_is_counted(): void
{
    $work = ['author' => 'A', 'title' => 'T', 'year' => null, 'collection' => '', 'license' => '', 'source_url' => ''];
    $hits = [];
    for ($i = 1; $i <= Format::VIEW_ITEMS + 3; $i++) {
        $hits[] = ['id' => $i, 'work' => $work, 'page_start' => null, 'page_end' => null, 'text' => "Passage $i here."];
    }
    $v = Format::sourcesView('search_library', $hits, null, ['x' => 1]);
    assert_same(Format::VIEW_ITEMS, count($v['items']));
    assert_same(3, $v['more']);
    assert_same(1, $v['x']);
    assert_same('Untitled', Format::viewItem(['work' => ['title' => ''] + $work] + $hits[0], null)['title']);
}

function test_a_citation_marks_the_words_it_goes_with(): void
{
    $text = 'He speaks of providence. All things work together for good to them that love God, Rom. viii. 28. '
        . 'And so we rest.';
    [$s, $e] = Format::citationSpan(['cites' => 'Rom 8:28'], $text);
    $marked = substr($text, $s, $e - $s);
    assert_contains('All things work together for good', $marked);
    assert_contains('viii. 28', $marked);
    assert_not_contains('And so we rest', $marked);
    $t2 = 'See Romans 8:28, where all things are said to work together.';
    [$s, $e] = Format::citationSpan(['cites' => 'Rom 8:28, 8:30'], $t2);
    assert_contains('8:28', substr($t2, $s, $e - $s));
    assert_same(null, Format::citationSpan(['cites' => 'Rom 8:28'], 'Nothing about it here, only Rom. 8. 280.'));
    $t3 = 'Rom. viii. 28. We know that all things work together for good to them that love God. Then more.';
    [$s, $e] = Format::citationSpan(['cites' => 'Rom 8:28'], $t3);
    assert_contains('all things work together', substr($t3, $s, $e - $s), 'a heading takes in the words after it');
    $t4 = 'As Augustine saith, Love. And do what thou wilt, which is not license but grace. Later words here.';
    [$s, $e] = Format::creditSpan(['credit' => 'Augustine saith'], $t4);
    assert_same('As Augustine saith, Love. And do what thou wilt, which is not license but grace.', substr($t4, $s, $e - $s));
    assert_same(null, Format::citationSpan(['cites' => 'Rom 8'], $text), 'a chapter alone marks nothing');
}

function test_a_quote_that_is_not_found_has_no_passages(): void
{
    Fixture\store_or_skip();
    $r = Tools::call('check_quote', ['quote' => 'A Bible that is falling apart usually belongs to someone who is not'],
        preview(Fixture\context()));
    assert_same('not_found', $r['_meta'][Mcp::VIEW_DATA]['verdict']);
    assert_same([], $r['_meta'][Mcp::VIEW_DATA]['items']);
    assert_not_contains('See the page', Fixture\text_of($r), 'nothing about the view in the text');
}

function test_a_quote_check_marks_only_the_words_it_found(): void
{
    Fixture\store_or_skip();
    $r = Tools::call('check_quote', ['quote' => 'Be killing sin, or it will be killing you.', 'author' => 'John Owen'],
        preview(Fixture\context()));
    $text = $r['_meta'][Mcp::VIEW_DATA]['items'][0]['text'];
    assert_same(1, substr_count($text, '[['), 'one mark');
    assert_contains('[[be killing ſinne or it will be killing you]]', $text);
}

function test_requests_from_a_preview_account_are_traced_for_the_owner_only(): void
{
    $c = Fixture\context();
    $as = static fn (bool $owner, bool $preview): Context => new Context($c->config, $c->limits, $c->log, $c->deadline, $owner, $preview);
    $post = static fn (array $body, Context $ctx) => (new Mcp())->handle('POST', ['Content-Type' => 'application/json',
        'Accept' => 'application/json, text/event-stream'], json_encode(['jsonrpc' => '2.0', 'id' => 1] + $body), $ctx);
    $post(['method' => 'resources/read', 'params' => ['uri' => Mcp::VIEW_URI]], $as(false, true));
    $post(['method' => 'tools/list'], $as(false, false));
    $lines = @file($c->config->stateDir() . '/preview-trace.jsonl', FILE_IGNORE_NEW_LINES) ?: [];
    assert_same(1, count($lines), 'only the preview account is traced');
    $l = json_decode($lines[0], true);
    assert_same('resources/read', $l['method']);
    assert_same('page-view', $l['uri']);
    assert_false(isset($l['arguments']) || isset($l['query']), 'never what was asked');
    // The page view's own call says, as yes or no, what the app gave it, and the card's origin in a sandbox's form only.
    $probe = static fn (string $origin): array => ['method' => 'tools/call', 'params' => ['name' => 'show_page',
        'arguments' => ['ref' => 'P1'], '_meta' => [Mcp::VIEW_PROBE => ['result' => true, 'meta' => false, 'input' => true,
        'words' => 'never kept', 'origin' => $origin]]]];
    $post($probe('https://a6016b006365204161a269894e670f0e.claudemcpcontent.com'), $as(false, true));
    $post($probe('https://evil.example/?q=grace'), $as(false, true));
    $lines = @file($c->config->stateDir() . '/preview-trace.jsonl', FILE_IGNORE_NEW_LINES) ?: [];
    assert_same('view:result,input origin:https://a6016b006365204161a269894e670f0e.claudemcpcontent.com theme:none', json_decode($lines[1], true)['probe']);
    assert_same('view:result,input origin:other theme:none', json_decode($lines[2], true)['probe']);
    $r = $post(['method' => Mcp::PREVIEW_TRACE_METHOD], $as(false, false));
    assert_contains('-32601', (string) $r->body, 'anyone else: method not found');
    $r = $post(['method' => Mcp::PREVIEW_TRACE_METHOD], $as(true, false));
    assert_contains('page-view', (string) $r->body, 'the owner key reads it');
}

function test_claude_gets_the_sandbox_domain_for_its_connector_url(): void
{
    $server = ['HTTP_HOST' => 'mcp.example.org', 'REQUEST_URI' => '/mcp'];
    $want = substr(hash('sha256', 'https://mcp.example.org/mcp'), 0, 32) . '.claudemcpcontent.com';
    assert_same(['domain' => $want], Mcp::claudeDomain('claude-ai/0.1.0', $server));
    assert_same(['domain' => $want], Mcp::claudeDomain('Anthropic/ClaudeAI/1.0.0', $server));
    assert_same([], Mcp::claudeDomain('openai-mcp/1.0.0', $server), 'other apps: nothing');
    assert_same([], Mcp::claudeDomain('claude-ai/0.1.0', []), 'no request URL: nothing');
    assert_same([], Mcp::claudeDomain('claude-ai/0.1.0', ['HTTP_HOST' => 'a b', 'REQUEST_URI' => '/mcp']));
}
