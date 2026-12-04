<?php
/**
 * Plain-text (Markdown) tool results (PLUGIN-SPEC.md "Result text format"). Passage text is
 * printed verbatim, except that every field that comes from the library (text, notes, labels,
 * metadata, verses, dictionary entries) goes through Text::inert(), so no Markdown image or link
 * and no HTML tag in the books can become live in a client that renders the result; every passage
 * is headed by
 *   [n] P<id> · Author, *Title* (Year) · pp. X–Y · Section
 * A whole result stays under MAX_CHARS: when it would not, the longest passage texts are cut
 * to an equal share of the room (marked with "…") and the result says so.
 */

declare(strict_types=1);

namespace ColLibrary;

defined('ABSPATH') || exit;

final class Format
{
    public const MAX_CHARS = 120000;
    private const NOTES_MAX = 3000;     // characters of footnotes printed per passage
    private const MIN_TEXT = 300;       // a shortened passage keeps at least this much

    /** Collection codes (as stored in works.collection) and their labels (indexer/corpus.py). */
    public const COLLECTIONS = [
        'eebo-tcp' => 'EEBO-TCP (original 1500s-1700s editions)',
        'evans-tcp' => 'Evans-TCP (early American imprints)',
        'ecco-tcp' => 'ECCO-TCP (1700s editions)',
        'ccel-schaff' => 'Church Fathers (Schaff, CCEL)',
        'fathers-other' => 'Church Fathers, other editions (mostly Greek, Latin and Syriac)',
        'ccel' => 'CCEL',
        'internet-archive' => 'Internet Archive (OCR)',
        'project-gutenberg' => 'Project Gutenberg',
        'standard-ebooks' => 'Standard Ebooks',
        'docsouth' => 'Documenting the American South',
        'creeds-json' => 'Creeds and confessions',
        'contributed' => 'Contributed',
        'licensed' => 'Used by permission (present-day church documents)',
    ];

    /** Said with every work of the licensed shelf (collection "licensed"). */
    public const PERMISSION_RULE = 'Used by permission of its owner (not public domain): quote only what answers the '
        . 'question, never the whole document, credit the owner, and give the "Official copy" link.';

    // ---------------------------------------------------------------------------- search

    public static function search(SearchResult $r): string
    {
        $q = Text::echo($r->query, 200);
        $notes = $r->notes;
        if ($r->mode === 'exact') {
            $first = $r->offset + 1;
            $last = $r->offset + count($r->hits);
            $of = $r->totalCapped ? 'more than ' . number_format((int) $r->total) : number_format((int) $r->total);
            $order = str_starts_with($r->method, 'exact phrase, ') ? substr($r->method, 14) : 'in book order';
            $top = "Results $first-$last of $of for the exact phrase \"$q\" ($order)";
            if ($r->total !== null && ($r->totalCapped || $last < $r->total)) {
                $notes[] = "More passages contain this phrase: repeat the search with offset $last for the next ones.";
            }
        } else {
            $top = 'Results 1-' . count($r->hits) . " for \"$q\" ({$r->method})";
        }
        if ($r->hits !== []) {
            $top .= "\n" . self::CONTEXT_RULE;
        }
        $matches = array_filter(array_column($r->hits, 'match'));
        if ($matches !== []) {
            $top .= "\n" . self::MATCH_RULE;
            if (array_intersect($matches, ['exact', 'close']) === []) {
                $top .= "\n" . (in_array('partial', $matches, true) ? self::NO_CLOSE_MATCH : self::NO_MATCH);
            }
        }
        if ($r->hits !== []) {
            $top .= "\n" . self::CITE_RULE;
        }
        $blocks = [];
        foreach ($r->hits as $i => $p) {
            $head = self::passageHeader($p, $r->offset + $i + 1) . self::matchLabel($p['match'] ?? null)
                . self::authorLine($p['work']) . self::churchLine($p['work']);
            if (isset($p['context_before'])) {
                $head .= "\n" . self::contextLine($p['context_before'], 'before');
            }
            $tail = self::notesLine($p) . self::retoldLine($p);
            if (isset($p['context_after'])) {
                $tail .= "\n" . self::contextLine($p['context_after'], 'after');
            }
            $tail .= self::scanLine($p['work']) . self::sourceLine($p['work'])
                . self::pageLinkLine($p['work'], $p['page_start'] ?? null, $p['text']);
            if ($p['also'] !== []) {
                $also = [];
                foreach ($p['also'] as $a) {
                    $also[] = self::workLabel($a['work']) . ', P' . $a['id'];
                }
                $tail .= "\nAlso in: " . implode('; ', $also);
            }
            $blocks[] = ['head' => $head, 'text' => Text::inert($p['text']), 'tail' => $tail];
        }
        $notFound = $matches !== [] && array_intersect($matches, ['exact', 'close', 'partial']) === [];
        return self::assemble($top, $blocks, self::notesFooter($notes) . ($notFound ? "\n\n" . self::REQUEST_LINE : ''));
    }

    /** Shown above every list of search results. */
    public const CONTEXT_RULE = 'Each result shows the text just before and after it ("Before"/"After"), or the '
        . 'whole neighbouring passage when the result opens with an objection, a question or an answer. Quote the '
        . 'author\'s own position, not an objection he answers; read_passage gives more context by ref.';

    /** Shown above every list of search results: how to quote and cite, so readers can check the answer. */
    public const CITE_RULE = 'In your answer, quote only words shown in a passage here, never from memory, and put '
        . 'each quotation in quotation marks. After each one give the author, title, year and page, and its link '
        . '("Scan page", "Find on scan" or "Copied from") so the reader can open the source and check it. Say so '
        . 'when you paraphrase, and still give the link.';

    /** Shown above search results that carry a match strength. */
    public const MATCH_RULE = 'Each result is marked with how well it matches: "exact words" (it holds the query '
        . 'word for word), "close" (it is about what was asked, which does not prove it is the source), "partial" '
        . '(related) or "loose" (only loosely related; do not rely on it). For who said or wrote something, use '
        . 'check_quote or search again with author set.';

    /** Shown when no result is an exact or close match but some are partial. */
    public const NO_CLOSE_MATCH = 'NO CLOSE MATCH: these passages are related to the query but may not answer it. '
        . 'If they do not, tell the user the library may not have it; do not stretch a passage to fit.';

    /** Shown when every result is only loosely related. */
    public const NO_MATCH = 'NOT FOUND: nothing in the library matches this query; the passages below are only '
        . 'loosely related. Tell the user the library does not appear to have it. ' . self::FROM_MEMORY_RULE;

    /** Last line of an answer that says the library lacks a work or author: where to ask for it. */
    public const REQUEST_LINE = 'If a public-domain work the user wants is not in the library, they can ask for it to be '
        . 'added: https://github.com/Christian-open-library/.github/issues/new?template=suggest-a-book.yml';

    /** What to do about something the library does not have. */
    public const FROM_MEMORY_RULE = 'Do not quote or cite it from memory as though it came from the library.';

    /** Shown with every passage of a work whose text is uncorrected OCR. */
    public const SCAN_NOTE = 'Text: uncorrected OCR of a scanned book, so some letters and words are misread; '
        . 'give the scan link with any quotation so the reader can check the wording.';

    /** Words of a neighbouring passage shown before or after a result (the whole passage for a Q&A pair). */
    public const CONTEXT_WORDS = 45;
    public const CONTEXT_FULL_CHARS = 1500;

    /**
     * How a passage opens: 'objection', 'question' or 'answer' (Obj., Obiect., Quest., Q., Answ., Resp.,
     * Sol. and the like), or null. Its other half is in the passage after (objection, question) or
     * before (answer).
     */
    public static function opening(string $text): ?string
    {
        $start = (string) preg_replace('/^(?:\s|\[p\. [^\]]{1,20}\]|[#>*_]+)+/u', '', mb_substr($text, 0, 300));
        if (preg_match('/^(?:ob[ij]ect(?:ions?)?\b|ob[ij]\.|it (?:is|will be|may be) ob[ij]ected\b)/iu', $start)) {
            return 'objection';
        }
        if (preg_match('/^(?:quest(?:ion)?\.|qu\.|q\.\s)/iu', $start)) {
            return 'question';
        }
        if (preg_match('/^(?:answ?(?:er)?\.|resp\.|sol(?:ution)?\.)/iu', $start)) {
            return 'answer';
        }
        return null;
    }

    /**
     * The neighbour of a result as shown with it: the last (before) or first (after) words, or the
     * whole passage (clipped) when $full.
     * @return array{id: int, pages: string, text: string, full: bool, label: string}
     */
    public static function contextOf(array $neighbour, string $side, bool $full, string $label = ''): array
    {
        $text = (string) $neighbour['text'];
        if ($full) {
            $text = Text::clip($text, self::CONTEXT_FULL_CHARS);
        } else {
            $words = preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if (count($words) > self::CONTEXT_WORDS) {
                $text = $side === 'before'
                    ? '…' . implode(' ', array_slice($words, -self::CONTEXT_WORDS))
                    : implode(' ', array_slice($words, 0, self::CONTEXT_WORDS)) . '…';
            } else {
                $text = implode(' ', $words);
            }
        }
        return ['id' => (int) $neighbour['id'], 'pages' => self::pages($neighbour['page_start'], $neighbour['page_end']),
                'text' => $text, 'full' => $full, 'label' => $label];
    }

    /** "Before (P122 · p. 22): …" or a labelled whole passage. */
    private static function contextLine(array $c, string $side): string
    {
        $where = 'P' . $c['id'] . ($c['pages'] !== '' ? ' · ' . $c['pages'] : '');
        $label = $c['label'] !== '' ? $c['label'] : ($side === 'before' ? 'Before' : 'After');
        return "$label ($where): " . Text::inert(Text::oneLine($c['text'], self::CONTEXT_FULL_CHARS + 10));
    }

    /** Text for a search that found nothing (returned with isError, per the spec). */
    public static function noResults(SearchResult $r): string
    {
        $q = Text::echo($r->query, 200);
        if ($r->mode === 'exact') {
            if ($r->total !== null && $r->total > 0) {
                $text = "Only {$r->total} passage" . ($r->total === 1 ? ' contains' : 's contain')
                    . " the exact phrase \"$q\"; use an offset below {$r->total}.";
            } else {
                $text = "NOT FOUND: no passage in the library contains the exact phrase \"$q\". Old spellings are "
                    . 'matched automatically; try fewer or different words, or search in mode "best". If it is still '
                    . 'not found, the wording may differ, the work may not be in the library, or the quotation may be '
                    . 'misattributed: say the library could not confirm it. ' . self::FROM_MEMORY_RULE;
            }
        } else {
            $text = "NOT FOUND: no passages found for \"$q\". Try other words or a shorter query"
                . (self::hasFilterNote($r->notes) ? ', or loosen the filters' : '') . '. If nothing is found, tell the '
                . 'user the library does not appear to have it. ' . self::FROM_MEMORY_RULE;
        }
        return $text . self::notesFooter($r->notes) . "\n\n" . self::REQUEST_LINE;
    }

    // ------------------------------------------------------------------------- read_passage

    /**
     * @param array $work work row
     * @param list<array> $passages in reading order
     * @param list<string> $notes extra lines for the end (page lookup notes)
     */
    public static function readPassage(array $work, array $passages, int $targetId, ?int $previousId,
                                       ?int $nextId, array $notes = []): string
    {
        $top = self::workLabel($work) . ' · work_id ' . $work['id'] . ' · ' . self::collectionLabel($work['collection']);
        if ($work['full_title'] !== '' && $work['full_title'] !== $work['title']) {
            $top .= "\nFull title: " . self::field($work['full_title'], 400);
        }
        $where = array_filter([$work['source_url'] !== '' ? self::sourceWord($work) . ': ' . self::field($work['source_url'], 500) : '',
                               $work['license'] !== '' ? 'License: ' . self::field($work['license'], 200) : '']);
        $top .= self::authorLine($work) . self::churchLine($work);
        $top .= $where !== [] ? "\n" . implode(' · ', $where) : '';
        $top .= self::scanLine($work);
        $blocks = [];
        foreach ($passages as $p) {
            $head = 'P' . $p['id'];
            $pages = self::pages($p['page_start'], $p['page_end']);
            $head .= ($pages !== '' ? " · $pages" : '') . ($p['section'] !== '' ? ' · ' . self::field($p['section'], 200) : '');
            if ($p['id'] === $targetId) {
                $head .= ' · (requested passage)';
            }
            $blocks[] = ['head' => $head, 'text' => Text::inert($p['text']),
                         'tail' => rtrim(self::notesLine($p) . self::pageLinkLine($work, $p['page_start'] ?? null, $p['text']))];
        }
        $foot = [];
        $foot[] = $previousId !== null ? "Earlier text: ref P$previousId" : 'This is the beginning of the work.';
        $foot[] = $nextId !== null ? "Later text: ref P$nextId" : 'This is the end of the work.';
        $bottom = implode(' · ', $foot) . ($notes !== [] ? "\n" . implode("\n", $notes) : '');
        return self::assemble($top, $blocks, $bottom);
    }

    // ---------------------------------------------------------------------------- find_works

    /**
     * @param list<array> $works  @param list<string> $notes
     * @param string $lead a line printed first (when no work matched every word of the query)
     */
    public static function works(array $works, int $total, string $heading, array $notes = [], string $lead = ''): string
    {
        $top = ($lead !== '' ? $lead . "\n\n" : '')
            . 'Works 1-' . count($works) . ' of ' . number_format($total) . ($heading !== '' ? " $heading" : '');
        $blocks = [];
        foreach ($works as $i => $w) {
            $lines = [];
            if ($w['full_title'] !== '' && $w['full_title'] !== $w['title']) {
                $lines[] = 'Full title: ' . self::field($w['full_title'], 400);
            }
            $facts = [$w['type'] !== '' ? self::field($w['type'], 60) : 'work', self::collectionLabel($w['collection']),
                      number_format($w['n_passages']) . ' passage' . ($w['n_passages'] === 1 ? '' : 's')];
            $range = self::pages($w['page_first'] ?? null, $w['page_last'] ?? null);
            if ($range !== '') {
                $facts[] = $range;
            }
            if ($w['license'] !== '') {
                $facts[] = 'License: ' . self::field($w['license'], 200);
            }
            $lines[] = implode(' · ', $facts);
            if (($w['author_note'] ?? '') !== '') {
                $lines[] = ltrim(self::authorLine($w));
            }
            if (self::churchLine($w) !== '') {
                $lines[] = ltrim(self::churchLine($w));
            }
            if ($w['source_url'] !== '') {
                $lines[] = self::sourceWord($w) . ': ' . self::field($w['source_url'], 500);
            }
            $blocks[] = ['head' => '[' . ($i + 1) . '] work_id ' . $w['id'] . ' · ' . self::workLabel($w),
                         'text' => implode("\n", $lines), 'tail' => ''];
        }
        if ($total > count($works)) {
            $notes[] = 'More works match: narrow the query or the filters, or raise the limit (at most 50).';
        }
        return self::assemble($top, $blocks, self::notesFooter($notes));
    }

    // ------------------------------------------------------------------------ read_scripture

    /**
     * "John 3:16-18 (BSB)", then one verse per line ("16 For God so loved…"; "9:1 …" when the
     * passage crosses chapters), notes, the topics of a short passage and a pointer to its citations.
     */
    public static function scripture(BibleText $t): string
    {
        $lines = [$t->label . ' (' . $t->translation . ')'];
        foreach ($t->verses as $v) {
            $lines[] = ($t->withChapter ? $v['chapter'] . ':' : '') . $v['verse'] . ' ' . self::field($v['text'], 4000);
        }
        $topics = array_map(static fn (string $n): string => self::field($n, 200), $t->topics);
        $out = implode("\n", $lines) . ($t->notes !== [] ? "\n\n" . implode("\n", $t->notes) : '') . "\n\n"
            . ($topics !== [] ? "Topics (Nave's, Torrey's): " . implode('; ', $topics) . "\n" : '')
            . 'For passages in the library that cite this, use find_scripture_citations'
            . ($t->citeAs !== null ? " with the KJV's numbering: \"{$t->citeAs}\"." : '.');
        return Text::clip($out, self::MAX_CHARS);
    }

    // -------------------------------------------------------------- find_scripture_citations

    /**
     * The reference and its text (BSB and KJV), how often it is cited, then the citing passages in
     * the search result format, each marked with what it cites and whether only in a margin note.
     */
    /** Latin and Greek editions, whose Psalm numbers are the Vulgate's (indexer.references.VULGATE_TITLE_RE) */
    private const VULGATE_TITLE = '/\((?:Latin|Greek)(?:\)|,| translation\b| version\b)/';
    /** English works that number the Psalms as the Douay-Rheims does, [author, title] (indexer.references.DOUAY_WORKS) */
    public const DOUAY_WORKS = [
        ['Alphonsus Liguori', 'Dignity and Duties of the Priest or Selva, Volume 12 (Complete Ascetical Works, Centenary Edition, ed. Eugene Grimm)'],
        ['Alphonsus Liguori', 'Preparation for Death, or Considerations on the Eternal Maxims (1854)'],
        ['Alphonsus Liguori', 'The Divine Office, Volume 14 (Complete Ascetical Works, Centenary Edition, ed. Eugene Grimm)'],
        ['Alphonsus Liguori', 'The Holy Eucharist, Volume 6 (Complete Ascetical Works, Centenary Edition, ed. Eugene Grimm)'],
        ['Alphonsus Liguori', 'The Holy Mass, Volume 13 (Complete Ascetical Works, Centenary Edition, ed. Eugene Grimm)'],
        ['Alphonsus Liguori', 'The Incarnation, Birth and Infancy of Jesus Christ, Volume 4 (Complete Ascetical Works, Centenary Edition, ed. Eugene Grimm)'],
        ['Alphonsus Liguori', 'The True Spouse of Jesus Christ, Volume 10 (Part 1) (Complete Ascetical Works, Centenary Edition, ed. Eugene Grimm)'],
        ['Anselm', 'St. Anselm\'s Book of Meditations and Prayers'],
        ['Bonaventure', 'A Franciscan View of the Spiritual and Religious Life, tr. Dominic Devas (1922)'],
        ['Francis de Sales', 'Letters to Persons in Religion (Library of St. Francis de Sales, tr. H. B. Mackey)'],
        ['Francis de Sales', 'Letters to Persons in the World (Library of St. Francis de Sales, tr. H. B. Mackey)'],
        ['Francis de Sales', 'The Catholic Controversy (Library of St. Francis de Sales, tr. H. B. Mackey, 3rd ed.)'],
        ['Francis de Sales', 'The Spiritual Conferences (Library of St. Francis de Sales, 1906 imprimatur)'],
        ['Francis de Sales', 'Treatise on the Love of God'],
        ['Francis of Assisi', 'The Writings of Saint Francis of Assisi, tr. Paschal Robinson (1906)'],
        ['Gertrude the Great', 'The Life and Revelations of Saint Gertrude (1870)'],
        ['Giovanni da Parma', 'The Lady Poverty - A XIII. Century Allegory, tr. Montgomery Carmichael (1901)'],
        ['Girolamo Savonarola', 'The Triumph of the Cross, tr. John Procter (1901)'],
        ['Gregory the Great', 'Selected Epistles, Part II'],
        ['Gregory the Great', 'The Book of Pastoral Rule and Selected Epistles'],
        ['Hugh of St. Victor', 'Explanation of the Rule of St. Augustine, tr. Aloysius Smith (1911)'],
        ['John Tauler', 'The Sermons and Conferences of John Tauler, tr. Walter Elliott (1910)'],
        ['John of the Cross', 'The Complete Works, Volume 2 (tr. David Lewis, 1864)'],
        ['John of the Cross', 'The Living Flame of Love, with his Letters, Poems and Minor Writings (tr. David Lewis, ed. Benedict Zimmerman)'],
        ['Joseph Wilhelm and Thomas B. Scannell', 'A Manual of Catholic Theology Based on Scheeben\'s Dogmatik, Volume 1'],
        ['Joseph Wilhelm and Thomas B. Scannell', 'A Manual of Catholic Theology Based on Scheeben\'s Dogmatik, Volume 2'],
        ['Matthias Joseph Scheeben', 'The Glories of Divine Grace, a Free Rendering of the Original Treatise'],
        ['N. Orloff', 'The Octoechos, or the Book of Eight Tones, a Primer containing the Sunday Service in the Eight Tones (1898)'],
        ['Optatus', 'The Work of St. Optatus against the Donatists (Vassall-Phillips 1917)'],
        ['Origen', 'Commentary on Matthew, books 10-17 (Klostermann 1935-37)'],
        ['Richard Challoner', 'Considerations upon Christian Truths and Christian Duties, Meditations for Every Day in the Year'],
        ['Richard Challoner', 'The Lives of the Fathers of the Eastern Deserts (Sadlier 1863)'],
        ['Roman Catholic Church', 'Catechism of the Council of Trent for Parish Priests (McHugh and Callan 1923)'],
        ['Severus of Antioch', 'The Sixth Book of the Select Letters of Severus, Volume 2, Translation, Part 2 (Brooks 1904)'],
        ['Teresa of Avila', 'The Life of St. Teresa of Jesus'],
        ['Thomas Aquinas', 'Aquinas Ethicus - The Moral Teaching of St. Thomas, Volume 2, tr. Joseph Rickaby (1892)'],
        ['Thomas Aquinas', 'Of God and His Creatures'],
        ['Thomas Aquinas', 'On Prayer and the Contemplative Life'],
        ['Thomas Aquinas', 'Summa Contra Gentiles, Book III, tr. English Dominican Fathers (1928)'],
        ['Thomas Aquinas', 'Summa Contra Gentiles, Book IV, tr. English Dominican Fathers (1929)'],
        ['Thomas Aquinas', 'Summa Theologica, Part I'],
        ['Thomas Aquinas', 'Summa Theologica, Part I-II (Pars Prima Secundae) From the Complete American Edition'],
        ['Thomas Aquinas', 'Summa Theologica, Part II-II (Secunda Secundae) Translated by Fathers of the'],
        ['Thomas Aquinas', 'Summa Theologica, Part III (Tertia Pars) From the Complete American Edition'],
        ['Thomas Aquinas', 'Summa Theologica, Third Part (Supplement) QQ. 87-99 and Appendices, tr. English Dominican Fathers (1922)'],
        ['Thomas a Kempis', 'A Meditation on the Incarnation of Christ and Sermons on the Life and Passion of Our Lord, tr. Vincent Scully (1907)'],
        ['Thomas a Kempis', 'Sermons to the Novices Regular, tr. Vincent Scully (1907)'],
    ];
    public const VULGATE_PSALMS_NOTE = 'The Latin and Greek editions, and some Catholic works in English that follow the '
        . 'Douay-Rheims, number the Psalms as the Vulgate and Septuagint do, counting the heading as a verse; their '
        . 'citations are listed here by the KJV\'s numbers (their "Ps 118:69" is Psalm 119:69). Where the verse is '
        . 'uncertain, only the psalm is listed.';

    /** Whether a work's Psalm numbers are the Vulgate's (indexer.references.vulgate_work_ids) */
    public static function vulgatePsalms(array $work): bool
    {
        return preg_match(self::VULGATE_TITLE, $work['title'] ?? '') === 1
            || in_array([$work['author'] ?? '', $work['title'] ?? ''], self::DOUAY_WORKS, true);
    }

    public static function citations(CitationResult $r): string
    {
        $top = "Citations of {$r->label} in the library" . ($r->heading !== '' ? " ({$r->heading})" : '');
        foreach ($r->texts as $t) {
            $top .= "\n\n" . $t['label'] . "\n" . implode("\n", array_map([Text::class, 'inert'], $t['lines']))
                . ($t['more'] ? "\n…" : '');
        }
        $first = $r->offset + 1;
        $last = $r->offset + count($r->hits);
        $inNotes = ($r->inNotes > 0 ? number_format($r->inNotes) : 'none') . ' of them in margin notes';
        $verses = $r->passages - $r->chapterOnly;
        $one = $r->chapterOnly === 1;
        if ($r->chapterOnly > 0 && $r->label !== $r->chapterLabel) {
            // the count for verses leaves out the passages that cite only their chapter
            $top .= "\n\n" . ($verses > 0
                ? 'Cited in ' . self::plural($verses, 'passage') . '; ' . number_format($r->chapterOnly) . ' more '
                    . ($one ? 'cites' : 'cite') . " {$r->chapterLabel} as a whole and " . ($one ? 'comes' : 'come')
                    . ' after them (' . self::plural($r->passages, 'passage') . ' across ' . self::plural($r->works, 'work')
                    . " in all, $inNotes)"
                : "No passage cites {$r->label} itself; " . self::plural($r->chapterOnly, 'passage') . ' across '
                    . self::plural($r->works, 'work') . ' ' . ($one ? 'cites' : 'cite') . " {$r->chapterLabel} as a whole"
                    . " ($inNotes)");
        } else {
            $top .= "\n\nCited in " . self::plural($r->passages, 'passage') . ' across ' . self::plural($r->works, 'work')
                . " ($inNotes)";
            if ($r->chapterOnly === $r->passages) {
                $top .= '; ' . ($r->passages === 1 ? 'it cites' : 'all of them cite') . " {$r->chapterLabel} as a whole";
            } elseif ($r->chapterOnly > 0) {
                $top .= '; ' . number_format($r->chapterOnly) . ' of them ' . ($one ? 'cites' : 'cite')
                    . " only {$r->chapterLabel} as a whole and " . ($one ? 'comes' : 'come') . ' after the others';
            }
        }
        $top .= $r->onText > 0
            ? ". Passages $first-$last: first the " . self::plural($r->onText, 'passage') . ' in commentaries, expositions '
                . "and sermons on the text (by their heading or title), then the rest; earliest works first in each, one "
                . 'passage per work in turn:'
            : ". Passages $first-$last, earliest works first, one passage per work in turn:";
        $blocks = [];
        foreach ($r->hits as $i => $p) {
            $blocks[] = ['head' => self::passageHeader($p, $r->offset + $i + 1) . " · (cites {$p['cites']})"
                             . ($p['in_note'] ? ' (in a margin note)' : '') . self::authorLine($p['work']) . self::churchLine($p['work']),
                         'text' => Text::inert($p['text']), 'tail' => self::notesLine($p) . self::scanLine($p['work']) . self::sourceLine($p['work'])
                             . self::pageLinkLine($p['work'], $p['page_start'] ?? null, $p['text'])];
        }
        $notes = $r->notes;
        if (preg_match('/^Psalms? /', $r->label) === 1 && array_filter($r->hits,
                static fn (array $p): bool => self::vulgatePsalms($p['work']))) {
            $notes[] = self::VULGATE_PSALMS_NOTE;
        }
        if ($last < $r->passages) {
            array_unshift($notes, $last <= Citations::MAX_OFFSET
                ? "More passages cite {$r->label}: repeat with offset $last for the next ones."
                : "More passages cite {$r->label}, beyond the largest offset (" . number_format(Citations::MAX_OFFSET)
                    . '): narrow the reference to fewer verses, or filter by author, work_id, collection or years.');
        }
        return self::assemble($top, $blocks, self::notesFooter($notes));
    }

    /** Text for a reference no passage cites (returned with isError). */
    public static function noCitations(CitationResult $r, bool $chapterRefs): string
    {
        $verses = $r->label !== $r->chapterLabel;
        $try = $verses ? ["the whole chapter (\"{$r->chapterLabel}\")", 'a nearby verse'] : ['a nearby chapter'];
        if (!$chapterRefs) {
            $try[] = 'include_chapter_refs true';
        }
        if ($r->heading !== '') {
            $try[] = 'looser filters';
        }
        $try[] = 'or a search for the words of the ' . ($verses ? 'verse' : 'passage');
        return "No passage in the library cites {$r->label}" . ($r->heading !== '' ? " ({$r->heading})" : '') . '. '
            . 'Citations are found in the usual styles ("Rom. 8. 28", "Rom. viii. 28", "Romans 8:28"), in the text and '
            . 'in margin notes, but not a verse given only by its number ("ver. 30"). Try ' . implode(', ', $try) . '.'
            . self::notesFooter($r->notes);
    }

    // -------------------------------------------------------------------------- find_quotations_of

    /** Passages that quote or cite a writer by name, earliest first (QuotedBy). */
    public static function quotedBy(QuotedByResult $r): string
    {
        $who = self::field($r->name, 200) . ($r->note !== '' ? ' (' . self::field($r->note, 300) . ')' : '');
        $top = "Passages where later writers quote or cite $who by name" . ($r->heading !== '' ? " ({$r->heading})" : '')
            . "\nName forms looked for: " . self::field(implode(', ', $r->forms), 400)
            . "\nPassages " . ($r->offset + 1) . '-' . ($r->offset + count($r->hits)) . ', earliest first (at most '
            . QuotedBy::PER_WORK . ' from one work). A named credit is the later writer\'s claim, not proof the words are '
            . 'his: use check_quote to check them against his own works.';
        $blocks = [];
        foreach ($r->hits as $i => $p) {
            $how = ' · Names him: "' . self::field($p['credit'], 80) . '"' . ($p['in_note'] ? ' (in a margin note)' : '');
            $edition = $p['edition'] ? "\nDated by this edition ({$p['when']}), not by its writer: the credit may be the "
                . 'editor\'s or translator\'s note.' : '';
            if (($p['undated'] ?? false) && !$p['edition']) {
                $edition = "\nThis edition's year is not known: a credit in a note may be its editor's or translator's, "
                    . 'not the writer\'s.';
            }
            $blocks[] = ['head' => self::passageHeader($p, $r->offset + $i + 1) . $how . self::authorLine($p['work'])
                             . self::churchLine($p['work']) . $edition,
                         'text' => Text::inert($p['excerpt']),
                         'tail' => self::scanLine($p['work']) . self::sourceLine($p['work'])
                             . self::pageLinkLine($p['work'], $p['page_start'] ?? null, $p['excerpt'])];
        }
        $notes = $r->notes;
        if ($r->more) {
            $next = $r->offset + count($r->hits);
            array_unshift($notes, $next <= QuotedBy::MAX_OFFSET
                ? "More passages may follow: repeat with offset $next."
                : 'More passages may follow, beyond the largest offset (' . QuotedBy::MAX_OFFSET . '): narrow by words, '
                    . 'tradition, collection or years.');
        } elseif ($r->incomplete) {
            array_unshift($notes, 'Not every passage naming him could be read in the time of one call, so more may '
                . 'follow: repeat with offset ' . ($r->offset + count($r->hits)) . ', or narrow by words, tradition, '
                . 'collection or years.');
        }
        $notes[] = 'Text shown is the passage around the credit ("…" where it was cut); read the whole passage by its ref.';
        return self::assemble($top, $blocks, self::notesFooter($notes));
    }

    /** Text for a writer no passage quotes by name (returned with isError). */
    public static function noQuotations(QuotedByResult $r): string
    {
        $what = $r->offset > 0 ? 'No more passages (after the first ' . $r->offset . ')' : 'NOT FOUND: no passage';
        $text = "$what in the library " . ($r->offset > 0 ? 'quote or cite ' : 'quotes or cites ') . self::field($r->name, 200) . ' by name'
            . ($r->heading !== '' ? " ({$r->heading})" : '') . '. Looked for: ' . self::field(implode(', ', $r->forms), 400) . '.';
        if ($r->incomplete && $r->offset > 0) {
            $text = 'No passage found after the first ' . $r->offset . ' in the time of one call: not every passage naming '
                . self::field($r->name, 200) . ' could be read, so this is not the end of the list. Narrow by words, '
                . 'tradition, collection or years to see more.';
            return $text . self::notesFooter($r->notes);
        }
        if ($r->incomplete) {
            $text .= ' Not every passage naming him could be read in the time of one call (' . number_format($r->candidates)
                . ' name him): narrow by words, tradition, collection or years, or try again.';
        } elseif ($r->heading !== '') {
            $text .= ' Try fewer words or looser filters.';
        }
        return $text . self::notesFooter($r->notes);
    }

    // --------------------------------------------------------------------------- define_term

    /** Dictionary entries: headword, source and year, page, the dictionary's work_id, then the text. */
    public static function definitions(DictionaryResult $r): string
    {
        $exact = count(array_filter($r->entries, static fn (array $e): bool => $e['exact'] && !$e['indexed']));
        $spelled = count(array_filter($r->entries, static fn (array $e): bool => $e['exact'] && $e['indexed']));
        $begins = count($r->entries) - $exact - $spelled;
        $term = Text::echo($r->term, 100);
        $top = "Dictionary entries for \"$term\"" . ($r->source !== null ? ' in ' . Dictionary::SOURCES[$r->source] : '')
            . ($r->norm !== Dictionary::norm($r->term) ? " (as \"{$r->norm}\")" : '') . ': '
            . ($exact > 0 ? "$exact with this headword" : 'none with exactly this headword')
            . ($spelled > 0 ? "; $spelled with another headword indexed under it (check the meaning)" : '')
            . ($begins > 0 ? ($exact + $spelled > 0 ? ', then ' : '; ') . "$begins whose headword begins with it" : '');
        $cap = count($r->entries) === 1 ? Dictionary::ENTRY_ALONE_CHARS : Dictionary::ENTRY_CHARS;
        $blocks = [];
        foreach ($r->entries as $i => $e) {
            $head = '[' . ($i + 1) . '] ' . self::field($e['headword'], 200) . ' · '
                . (Dictionary::SOURCES[$e['source']] ?? self::field($e['source'], 40))
                . ($e['page'] !== null ? ' · p. ' . self::field($e['page'], 40) : '')
                . ($e['work_id'] !== null ? ' · work_id ' . $e['work_id'] : '')
                . ($e['indexed'] ? ' · indexed as "' . self::field($e['norm'], 100) . '"' : '');
            // a single entry is shown whole: how to ask for this one alone (Dictionary::lookup)
            $whole = '';
            if ($e['first'] && count($r->entries) > 1) {
                $whole = '; to read all of it, repeat with ' . ($r->source === null ? "source \"{$e['source']}\" and " : '')
                    . 'limit 1';
            } elseif ($e['alone']) {
                $whole = '; to read all of it, look up "' . self::field($e['headword'], 100) . "\" with source "
                    . "\"{$e['source']}\" and limit 1";
            }
            $tail = $e['cut'] ? "\n(Entry shortened to " . number_format($cap) . ' of its ' . number_format($e['length'])
                . " characters$whole.)" : '';
            $blocks[] = ['head' => $head, 'text' => Text::inert($e['text']), 'tail' => $tail];
        }
        $notes = $r->notes;
        if ($r->more) {
            $notes[] = 'More entries match: raise the limit (at most 20)'
                . ($r->source === null ? ' or choose a source' : '') . '.';
        }
        return self::assemble($top, $blocks, self::notesFooter($notes));
    }

    /** Text for a term no dictionary has (returned with isError). */
    public static function noDefinitions(DictionaryResult $r): string
    {
        $term = Text::echo($r->term, 100);
        return "No dictionary entry for \"$term\"" . ($r->source !== null ? ' in ' . Dictionary::SOURCES[$r->source] : '')
            . '. ' . ($r->notes !== [] ? implode(' ', $r->notes) . ' ' : '')
            . 'Try another spelling or form of the word (old spellings such as "sinne" are matched automatically, and '
            . '"justif" finds every headword that begins with it), or a related word.';
    }

    // ------------------------------------------------------------------------------ check_quote

    /** What every quote check that finds nothing must say. */
    public const QUOTE_NOT_FOUND_RULE = 'This does not show that the quotation is false: the library holds over 9,200 '
        . 'works, not everything ever written or every edition, so it can only say that it cannot confirm it. Tell the '
        . 'user so plainly. ' . self::FROM_MEMORY_RULE;

    public static function quoteCheck(QuoteResult $r): string
    {
        $who = $r->author !== null ? Text::echo($r->author, 100) : null;
        $top = 'Quote check: "' . Text::echo($r->quote, 600) . '"' . ($who !== null ? " (credited to $who)" : '');
        $p = $r->primary;
        $e = $r->earliest;
        $lines = [];
        if ($p === null) {
            $lines[] = 'NOT FOUND: no passage in the library has these words or wording close to them. '
                . self::QUOTE_NOT_FOUND_RULE;
            if ($r->modern !== null) {
                $lines[] = self::inCopyright($r);
            } elseif ($who !== null) {
                $lines[] = $r->authorWorks > 0
                    ? 'The library has ' . self::plural($r->authorWorks, 'work') . " by $who; it holds only some of this author's writings."
                    : "The library has no works by $who.";
            }
            foreach ($r->notes as $n) {
                $lines[] = $n;
            }
            if ($r->modern === null) {
                $lines[] = self::REQUEST_LINE;
            }
            return $top . "\n" . implode("\n", $lines);
        }
        $where = self::quoteWhere($p);
        $credit = $p['credit'] !== null ? self::field($p['credit'], 80) : null;
        if ($r->verdict === QuoteResult::OTHER_AUTHOR && $credit !== null
            && Quote::byAuthor($p['work'], $r->authorKeys)) {
            $lines[] = "FOUND, BUT BY SOMEONE ELSE: the words are in $where, but there $who is quoting $credit: a credit "
                . "line, \"— $credit\", follows them. Tell the user the words are $credit's as quoted by $who"
                . ($p['edits'] > 0 || $p['misread'] > 0 ? ' (worded a little differently; see below)' : '') . '.';
        } elseif ($r->verdict === QuoteResult::OTHER_AUTHOR && !empty($p['named'])) {
            $lines[] = "FOUND ONLY AS QUOTED: the earliest work in the library with these words is $where"
                . ($p['edits'] > 0 || $p['misread'] > 0 ? ' (worded a little differently; see below)' : '')
                . ", and there the writer names $who just before or after them, so he gives them as $who's. "
                . ($r->authorWorks > 0
                    ? 'None of the library\'s ' . self::plural($r->authorWorks, 'work') . " by $who has them (it holds only "
                        . 'some of this author\'s writings, editions and translations, so this does not show the words are not theirs).'
                    : "The library has no works by $who.");
            $lines[] = 'Tell the user the library has these words only as ' . self::field((string) $p['work']['author'], 80)
                . " quotes them, crediting $who; read the sentences before them, and do not say $who did not write them.";
        } elseif ($r->verdict === QuoteResult::OTHER_AUTHOR) {
            $lines[] = "FOUND, BUT NOT BY $who: the earliest work in the library with these words is $where"
                . ($p['edits'] > 0 || $p['misread'] > 0 ? ' (worded a little differently; see below)' : '') . '. '
                . ($r->authorWorks > 0
                    ? 'None of the library\'s ' . self::plural($r->authorWorks, 'work') . " by $who has them (the library "
                        . 'holds only some of this author\'s writings, so this does not prove the words are not theirs).'
                    : "The library has no works by $who, so it cannot say whether he also used these words.");
            $lines[] = 'Tell the user who the library shows using these words first, and that the credit to ' . $who
                . ' is not confirmed.';
        } elseif ($r->verdict === QuoteResult::EXACT) {
            $lines[] = "FOUND WORD FOR WORD: these words are in $where. Spelling, capitals and punctuation were not "
                . 'compared; quote the library\'s wording below.';
        } elseif ($r->verdict === QuoteResult::SCAN_LETTERS) {
            $lines[] = "FOUND, BUT " . ($p['misread'] === 1 ? 'A WORD DIFFERS' : 'WORDS DIFFER') . " BY A LETTER: the "
                . "words are in $where, except that " . self::plural($p['misread'], 'word') . ' in this book\'s text '
                . ($p['misread'] === 1 ? 'differs' : 'differ') . ' from the quotation by a letter or two (marked in '
                . 'bold below). The text is uncorrected OCR of a scan, so this may be a misread letter or a different '
                . 'word: CHECK THE SCAN (link below) before quoting, and do not tell the user the quotation is word for '
                . 'word until the scan confirms it.';
        } elseif ($r->verdict === QuoteResult::LEFT_OUT) {
            $lines[] = "FOUND WITH WORDS LEFT OUT: every word given is in $where, in this order, but with other words "
                . 'between them where the quotation has "...", and a piece between those marks is only a word or two. '
                . 'That shows the words occur there, not that the author put it this way: read the passage below, '
                . 'quote the library\'s wording in full, and do not call the version given word for word.';
        } else {
            $lines[] = "FOUND, BUT WORDED DIFFERENTLY: the closest wording is in $where: {$p['same']} of the {$p['words']} "
                . 'words given are there in the same order. The real wording and the one given are shown side by side '
                . 'below, with the words that differ in bold. Quote the library\'s wording, not the version given.';
        }
        if ($r->modern !== null && $r->verdict === QuoteResult::OTHER_AUTHOR && $credit === null) {
            $lines[] = self::inCopyright($r);
        }
        if ($r->verdict !== QuoteResult::OTHER_AUTHOR && $e !== null && $e['work']['id'] !== $p['work']['id']
            && $e['when'] < $p['when'] && Text::looseKey($e['work']['author']) !== Text::looseKey($p['work']['author'])) {
            $lines[] = 'EARLIER SOURCE: ' . ($e['edits'] === 0 && $e['misread'] === 0 ? 'the same words are' : 'similar words are')
                . ' in an earlier work, ' . self::quoteWhere($e) . '. '
                . ($who !== null ? "$who may have been quoting or echoing it; say so." : 'The later writer may have been quoting it.');
        }
        if ($r->verdict === QuoteResult::OTHER_AUTHOR && empty($p['named'])) {
            foreach ($r->matches as $m) {
                if (!empty($m['named']) && $m['work']['id'] !== $p['work']['id']) {
                    $lines[] = "CREDITED THERE TO $who: " . self::quoteWhere($m) . " names $who next to these words. Say that "
                        . 'this later writer credits them so, and that the earlier work above does not.';
                    break;
                }
            }
        }
        if ($r->phraseWorks > Quote::COMMON_WORKS) {
            array_unshift($lines, 'COMMON WORDING: ' . number_format($r->phraseWorks) . ' or more works in the library use these exact '
                . 'words, so they may be a Bible verse, a proverb or a stock phrase; the earliest holder is not necessarily '
                . 'their author.');
        }
        if ($p['edits'] > 0 && Quote::fromScan($p['work'])) {
            $lines[] = 'SCAN: this book\'s text is uncorrected OCR of a scan, so some of the differences may be misread '
                . 'letters rather than different words: check the scan before saying the wording differs.';
        }
        if ($credit !== null && $r->verdict !== QuoteResult::OTHER_AUTHOR) {
            $lines[] = "NOTE: in this work a credit line, \"— $credit\", follows the words: the writer is quoting $credit.";
        } elseif ($credit === null && $p['quoting']) {
            $lines[] = 'NOTE: just before these words the writer seems to be quoting someone (a quotation mark, or a word '
                . 'such as "saith" or "says"): read the sentences before them to see whose words they are.';
        }
        foreach ($r->notes as $n) {
            $lines[] = $n;
        }
        $out = $top . "\n" . implode("\n", $lines) . "\n\n" . self::quoteBlock($p);
        $others = array_values(array_filter($r->matches, static fn (array $m): bool => $m['work']['id'] !== $p['work']['id']));
        if ($others !== []) {
            $out .= "\n\nOther works in the library with these words (earliest first"
                . (count($others) > 8 ? ', 8 of ' . count($others) : '') . '):';
            foreach (array_slice($others, 0, 8) as $m) {
                $out .= "\n- " . self::quoteWhere($m) . ' · P' . $m['passage']['id'] . ' · ' . self::quoteMatchLabel($m)
                    . ($m['credit'] !== null ? ' · credited there to ' . self::field($m['credit'], 80)
                        : ($m['quoting'] ? ' · seems to be quoting someone' : ''));
            }
        }
        return mb_strlen($out) > self::MAX_CHARS ? Text::clip($out, self::MAX_CHARS) : $out;
    }

    /** The line for a quotation credited to a writer still in copyright (Modern) whose books here lack it. */
    private static function inCopyright(QuoteResult $r): string
    {
        $name = $r->modern['name'];
        return "IN COPYRIGHT: the books of $name" . ($r->modern['died'] !== null ? " (died {$r->modern['died']})" : '')
            . ' are still in copyright, so the library '
            . ($r->authorWorks > 0 ? 'holds only ' . self::plural($r->authorWorks, 'work') . ' by ' . $name
                : 'does not hold them')
            . ". Tell the user the library cannot confirm or rule out that $name wrote these words, and suggest "
            . "checking $name's own books.";
    }

    /** "John Owen (1616–1683), *Of the Mortification of Sin* (1668), p. 11" */
    private static function quoteWhere(array $m): string
    {
        $w = $m['work'];
        $note = (string) ($w['author_note'] ?? '');
        $dates = $note !== '' ? trim(explode(',', $note, 2)[0]) : '';
        $title = $w['title'] !== '' ? $w['title'] : 'Untitled';
        $page = $m['page'] !== null && $m['page'] !== '' ? $m['page'] : null;
        $pageEnd = $m['page_end'] !== null && $m['page_end'] !== '' ? $m['page_end'] : null;
        return ($w['author'] !== '' ? self::field($w['author'], 200) . ($dates !== '' ? ' (' . self::field($dates, 60) . ')' : '')
                . ', ' : '')
            . '*' . self::field($title, 300) . '*' . ($w['year'] !== null ? ' (' . $w['year'] . ')' : ' (year not known)')
            . ($page !== null ? ', ' . self::pages($page, $pageEnd ?? $page) : '');
    }

    private static function quoteMatchLabel(array $m): string
    {
        if ($m['edits'] === 0) {
            if ($m['misread'] > 0) {
                return self::plural($m['misread'], 'word') . ' ' . ($m['misread'] === 1 ? 'differs' : 'differ')
                    . ' by a letter (check the scan), the rest word for word';
            }
            return ($m['thin_pieces'] ?? false) ? 'every word, with words left out between them' : 'word for word';
        }
        return "{$m['same']} of {$m['words']} words the same";
    }

    /** The passage block: header, author, the wording (side by side when it differs), context, links. */
    private static function quoteBlock(array $m): string
    {
        $p = $m['passage'];
        $w = $m['work'];
        $out = self::passageHeader($p) . ' · Match: ' . self::quoteMatchLabel($m) . self::authorLine($w) . self::churchLine($w);
        $text = Text::inert(Text::oneLine(Text::plain($m['text']), 3000));
        if ($m['edits'] === 0 && $m['misread'] === 0) {
            $out .= "\nThe library's wording: \"" . $text . '"';
        } else {
            $out .= "\nCompared word by word (spelling, capitals and punctuation ignored; differing words in bold):"
                . "\nThe library's wording: \"" . Text::inert(Text::oneLine(self::plainKeepBold($m['lib_marked']), 3000)) . '"'
                . "\nThe wording given:     \"" . Text::inert(Text::oneLine($m['quote_marked'], 3000)) . '"';
            if ($m['changes'] !== []) {
                $out .= "\nDifferences (given vs library): " . Text::inert(Text::oneLine(implode('; ', $m['changes']), 1500));
            }
        }
        $out .= "\nIn context: \"" . Text::inert(Text::oneLine($m['before'], 600)) . ($m['before'] !== '' ? ' ' : '')
            . '**' . $text . '**' . (preg_match('/^\s/u', $m['after']) === 1 ? ' ' : '')
            . Text::inert(Text::oneLine($m['after'], 600)) . '"'
            . self::scanLine($w) . self::sourceLine($w) . self::pageLinkLine($w, $m['page'], $m['text']);
        return $out;
    }

    /** Text::plain() that keeps the **bold** marks added by the quote checker. */
    private static function plainKeepBold(string $text): string
    {
        $text = str_replace('**', "\u{E000}", $text);
        return str_replace("\u{E000}", '**', Text::plain($text));
    }

    // ------------------------------------------------------------------------------- pieces

    /** "[n] P<id> · Author, *Title* (Year) · pp. X–Y · Section" */
    public static function passageHeader(array $p, ?int $n = null): string
    {
        $parts = [($n !== null ? "[$n] " : '') . 'P' . $p['id'], self::workLabel($p['work'])];
        $pages = self::pages($p['page_start'], $p['page_end']);
        if ($pages !== '') {
            $parts[] = $pages;
        }
        if ($p['section'] !== '') {
            $parts[] = self::field($p['section'], 200);
        }
        return implode(' · ', $parts);
    }

    /** "Author, *Title* (Year)"; the year is left out when unknown. */
    public static function workLabel(array $w): string
    {
        $title = $w['title'] !== '' ? $w['title'] : 'Untitled';
        return ($w['author'] !== '' ? self::field($w['author'], 200) . ', ' : '') . '*' . self::field($title, 300) . '*'
            . ($w['year'] !== null ? ' (' . $w['year'] . ')' : '');
    }

    /** "p. 23" when start and end agree, "pp. 23–24" when not, "" when unknown. */
    public static function pages(?string $start, ?string $end): string
    {
        $start = $start === null || $start === '' ? null : self::field($start, 40);
        $end = $end === null || $end === '' ? null : self::field($end, 40);
        if ($start !== null && $end !== null && $start !== $end) {
            return "pp. {$start}–{$end}";
        }
        $one = $start ?? $end;
        return $one === null ? '' : "p. $one";
    }

    public static function collectionLabel(string $code): string
    {
        return self::COLLECTIONS[$code] ?? self::field($code, 60);
    }

    /** A library field on one line, at most $max characters, made inert (Text::inert). */
    public static function field(string $text, int $max): string
    {
        return Text::inert(Text::oneLine($text, $max));
    }

    private static function notesLine(array $p): string
    {
        if ($p['notes'] === []) {
            return '';
        }
        return "\nNotes: " . Text::inert(Text::clip(implode(' | ', array_map(static fn (string $n): string
            => Text::oneLine($n, self::NOTES_MAX), $p['notes'])), self::NOTES_MAX));
    }

    /**
     * The link that lets a reader check a passage of a work copied from an Internet Archive scan:
     * "\nScan page: <url>" when the passage starts on a plain printed page number (archive.org opens its viewer at
     * the page with that label, ".../page/100"), else "\nFind on scan: <url>". Either way the address carries a
     * quoted run of words from the passage ("?q=..."), so the viewer searches the scan for them and highlights them
     * (the scan's own OCR is the text the library copied, so the words match). Other sources have no page-level
     * address.
     */
    private static function pageLinkLine(array $w, ?string $pageStart, string $text = ''): string
    {
        $link = self::scanLink($w, $pageStart, $text);
        return $link === null ? '' : "\n" . ($link['kind'] === 'page' ? 'Scan page' : 'Find on scan') . ': ' . $link['url'];
    }

    /**
     * The scan address behind pageLinkLine: ['kind' => 'page'|'find', 'url' => ...], or null when the work is not
     * from an Internet Archive scan (or a "find" link would have no words to look for).
     * @return array{kind: string, url: string}|null
     */
    public static function scanLink(array $w, ?string $pageStart, string $text = ''): ?array
    {
        $id = self::archiveId((string) ($w['source_url'] ?? ''));
        if ($id === null) {
            return null;
        }
        $phrase = self::scanPhrase($text);
        $q = $phrase === '' ? '' : '?q=' . rawurlencode('"' . $phrase . '"');
        if ($pageStart !== null && preg_match('/^[1-9][0-9]{0,4}$/', trim($pageStart))) {
            return ['kind' => 'page', 'url' => "https://archive.org/details/$id/page/" . trim($pageStart) . '/mode/1up' . $q];
        }
        return $q === '' ? null : ['kind' => 'find', 'url' => "https://archive.org/details/$id$q"];
    }

    /**
     * Five words in a row from a passage to search a scan for: the first run of five plain words (letters only, two
     * or more each, punctuation around them ignored) that holds a word of six or more letters, so the run is
     * distinctive. Page marks are skipped. "" when the passage has no such run (e.g. a table of figures).
     */
    public static function scanPhrase(string $text): string
    {
        $text = preg_replace('/\[p\. [^\]]{1,20}\]/u', ' ', Text::plain($text)) ?? '';
        $run = [];
        foreach (preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $tok) {
            $core = trim($tok, ".,;:!?\"'()[]\u{2018}\u{2019}\u{201C}\u{201D}-");
            if (preg_match('/^[A-Za-z]{2,}$/', $core) !== 1) {
                $run = [];
                continue;
            }
            $run[] = $core;
            if (count($run) > 5) {
                array_shift($run);
            }
            if (count($run) === 5 && max(array_map('strlen', $run)) >= 6) {
                return implode(' ', $run);
            }
        }
        return '';
    }

    /** At most this many passages go to the page view from one tool call (the text result has them all). */
    public const VIEW_ITEMS = 8;

    /**
     * What the page view (Mcp::VIEW_URI) draws for a quote check, for accounts on the preview list: the verdict and
     * the passage (viewItem), with the quoted words marked. Nothing here is not already in the text result.
     * @return array<string,mixed>
     */
    public static function quoteView(QuoteResult $r): array
    {
        $p = $r->primary;
        if ($p === null) {
            return ['view' => 'sources', 'tool' => 'check_quote', 'verdict' => $r->verdict, 'items' => [], 'more' => 0];
        }
        $before = Text::oneLine(Text::plain(mb_substr((string) $p['before'], -400)), 400);
        $words = Text::oneLine(Text::plain((string) $p['text']), 1500);
        $after = Text::oneLine(Text::plain(mb_substr((string) $p['after'], 0, 400)), 400);
        $hit = ['id' => $p['passage']['id'], 'work' => $p['work'], 'page_start' => $p['page'], 'page_end' => $p['page_end'],
                'text' => ($before !== '' ? $before . ' ' : '') . $words . ($after !== '' ? ' ' . $after : '')];
        // The words the check found, as viewItem cleans them; if the cleaning changed what is around them so they
        // can't be told apart, the words alone, so that nothing else is ever marked under a verdict.
        $find = PublicSearch::clean($words);
        $place = static function (string $text) use ($find, $before): ?array {
            $from = min(strlen($text), max(0, strlen(PublicSearch::clean($before)) - 8));
            $i = $find === '' ? false : (strpos($text, $find, $from) ?: strpos($text, $find));
            return $i === false ? null : [$i, $i + strlen($find)];
        };
        if ($place(PublicSearch::clean($hit['text'])) === null) {
            $hit['text'] = $words;
        }
        $item = self::viewItem($hit, static fn (array $h, string $text): ?array => $place($text));
        return ['view' => 'sources', 'tool' => 'check_quote', 'verdict' => $r->verdict, 'items' => [$item], 'more' => 0];
    }

    /**
     * What the page view draws for a list of passages (search results, a passage read, its citations, quotations,
     * dictionary entries), for accounts on the preview list: each passage's work and page, a short excerpt with the
     * words to mark in [[ ]], and the scan to look on. Nothing here is not already in the text result.
     * @param list<array> $hits passages with 'work', 'id', 'text', 'page_start' and 'page_end'
     * @param (callable(array, string): ?array)|null $mark where to mark in a hit's plain text, as [start, end] byte
     *        offsets (PublicSearch::phraseSpan, bestSentence), or null for its first sentence
     * @param array<string,mixed> $extra
     * @return array<string,mixed>
     */
    public static function sourcesView(string $tool, array $hits, ?callable $mark, array $extra = []): array
    {
        $items = [];
        foreach (array_slice($hits, 0, self::VIEW_ITEMS) as $h) {
            $items[] = self::viewItem($h, $mark);
        }
        return ['view' => 'sources', 'tool' => $tool, 'items' => $items, 'more' => max(0, count($hits) - count($items))] + $extra;
    }

    /**
     * Where a passage cites the verse it was found for, for the page view to mark: the sentence holding the first
     * chapter and verse of $h['cites'] ("Rom 8:28") as printed ("viii. 28", "8:28", "8. 28"), or null.
     * @return array{0: int, 1: int}|null
     */
    public static function citationSpan(array $h, string $text): ?array
    {
        if (preg_match('/(\d+):(\d+)/', (string) ($h['cites'] ?? ''), $m) !== 1) {
            return null;
        }
        $roman = static function (int $n): string {
            $out = '';
            foreach (['c' => 100, 'xc' => 90, 'l' => 50, 'xl' => 40, 'x' => 10, 'ix' => 9, 'v' => 5, 'iv' => 4, 'i' => 1] as $r => $v) {
                for (; $n >= $v; $n -= $v) {
                    $out .= $r;
                }
            }
            return $out;
        };
        $c = (int) $m[1];
        $re = '/(?<![\w])(?:' . $c . '|' . $roman($c) . ')\s*[.:,]\s*(?:v(?:er)?\.?\s*)?' . (int) $m[2] . '(?!\d)/iu';
        if (preg_match($re, $text, $at, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        // The words a citation goes with usually come before it.
        return self::sentencesAround($text, $at[0][1], $at[0][1] + strlen($at[0][0]), -1);
    }

    /**
     * Where a passage names the writer it was found for (find_quotations_of: $h['credit'], "Augustine saith"), for
     * the page view to mark: that sentence and, if it is short, what follows it (the words quoted), or null.
     * @return array{0: int, 1: int}|null
     */
    public static function creditSpan(array $h, string $text): ?array
    {
        $credit = PublicSearch::clean((string) ($h['credit'] ?? ''));
        $at = $credit === '' ? false : strpos($text, $credit);
        return $at === false ? null : self::sentencesAround($text, $at, $at + strlen($credit), 1);
    }

    /**
     * The sentences of $text holding bytes [$from, $to), with more on one side ($dir -1 before, 1 after) while that
     * is too short to mean much alone: "Rom. viii. 28" is three sentences to PublicSearch::sentences. Null if none.
     * @return array{0: int, 1: int}|null
     */
    private static function sentencesAround(string $text, int $from, int $to, int $dir): ?array
    {
        $sent = PublicSearch::sentences($text);
        $k = $j = null;
        foreach ($sent as $i => [$s, $e]) {
            if ($k === null && $from < $e) {
                $k = $i;
            }
            if ($s < $to) {
                $j = $i;
            }
        }
        if ($k === null || $j === null) {
            return null;
        }
        $j = max($k, $j);
        [$s, $e] = [$sent[$k][0], $sent[$j][1]];
        while ($e - $s < 60) {
            $back = $k > 0 && $e - $sent[$k - 1][0] <= 320;
            $on = $j + 1 < count($sent) && $sent[$j + 1][1] - $s <= 320;
            // The side asked for first, the other when that side has nothing (a heading at the top of a passage).
            if ($back && ($dir < 0 || !$on)) {
                $s = $sent[--$k][0];
            } elseif ($on) {
                $e = $sent[++$j][1];
            } else {
                break;
            }
        }
        return [$s, $e];
    }

    /**
     * One passage for the page view: its work, page, an excerpt (PublicSearch::excerpt) with the words to mark in
     * [[ ]], the Internet Archive scan to find them on (null when the work has none) and where its text came from.
     * A work used by permission gets no text and no scan, only its official copy.
     * @param (callable(array, string): ?array)|null $mark
     * @return array<string,mixed>
     */
    public static function viewItem(array $h, ?callable $mark): array
    {
        $w = $h['work'];
        $page = ($h['page_start'] ?? null) !== null && $h['page_start'] !== '' ? (string) $h['page_start'] : null;
        $end = ($h['page_end'] ?? null) !== null && $h['page_end'] !== '' ? (string) $h['page_end'] : null;
        $source = (string) ($w['source_url'] ?? '');
        $item = ['ref' => isset($h['id']) ? 'P' . $h['id'] : null,
                 'author' => Text::oneLine((string) $w['author'], 200),
                 'title' => Text::oneLine($w['title'] !== '' ? (string) $w['title'] : 'Untitled', 300),
                 'year' => $w['year'] !== null ? (int) $w['year'] : null,
                 'page' => $page, 'page_end' => $end,
                 'source' => preg_match('~^https://~i', $source) === 1 ? Text::oneLine($source, 500) : null];
        if (self::isLicensed($w)) {
            return $item + ['licensed' => true, 'text' => '', 'ocr' => false, 'scan' => null];
        }
        // A heading some typed-up sermons carry ("[Text: Romans 8:28]") is not printed on the scan.
        $text = trim((string) preg_replace('/\[Text: [^\]\n]{1,80}\]\s*/u', '', PublicSearch::clean((string) $h['text'])));
        $span = $mark !== null ? $mark($h, $text) : null;
        $span ??= PublicSearch::sentences($text)[0] ?? null;
        $ex = PublicSearch::excerpt($text, $span);
        $marked = $span !== null ? substr($text, $span[0], $span[1] - $span[0]) : '';
        $id = self::archiveId($source);
        $scan = null;
        if ($id !== null) {
            // Five words to search the scan for, from the marked words if they have a run of them, else from the rest
            // of the passage (the page view looks for the marked words themselves first: ScanPage.find).
            $phrase = self::scanPhrase($marked) ?: self::scanPhrase($text);
            $link = self::scanLink($w, $page, $phrase) ?? ['kind' => 'book', 'url' => "https://archive.org/details/$id"];
            $scan = ['ids' => [$id], 'phrase' => $phrase, 'url' => $link['url'], 'kind' => $link['kind']];
        }
        return $item + ['licensed' => false, 'text' => $ex['text'], 'ocr' => Quote::fromScan($w), 'scan' => $scan];
    }

    /** The Internet Archive item name of a "https://archive.org/details/<id>" address, or null. */
    public static function archiveId(string $url): ?string
    {
        return preg_match('~^https://archive\.org/details/([A-Za-z0-9][A-Za-z0-9._-]{0,150})/?$~', trim($url), $m) === 1 ? $m[1] : null;
    }

    /** "\nText: uncorrected OCR…" for a work whose text is OCR of a scan, else "". */
    private static function scanLine(array $w): string
    {
        return Quote::fromScan($w) ? "\n" . self::SCAN_NOTE : '';
    }

    /**
     * "\nAuthor: Albert Barnes (1798–1870, American Presbyterian minister, New School)" when the library
     * has a note on the author, else "". It says who is speaking; it does not judge him.
     */
    private static function authorLine(array $w): string
    {
        $note = (string) ($w['author_note'] ?? '');
        return $note === '' || $w['author'] === '' ? ''
            : "\nAuthor: " . self::field($w['author'], 200) . ' (' . self::field($note, 300) . ')';
    }

    /**
     * "\nChurch record: …" for a work from the library's church records (Churches::label), and for a work used by
     * permission the rule that comes with it; else "".
     */
    private static function churchLine(array $w): string
    {
        $label = Churches::label($w);
        if (self::isLicensed($w)) {
            $label = ($label !== '' ? $label . ' ' : '') . self::PERMISSION_RULE;
        }
        return $label === '' ? '' : "\n" . self::field($label, 900);
    }

    /** "\nQuoting: ..." for a result that credits the words near the query's to another writer. */
    private static function retoldLine(array $p): string
    {
        if (!isset($p['retold'])) {
            return '';
        }
        $name = self::field($p['retold']['name'], 80);
        return "\nQuoting: this passage credits it to another writer (\"" . self::field($p['retold']['said'], 60)
            . "\"), so it may quote or retell $name rather than be the source; to find who said it, use "
            . "check_quote or search with author \"$name\".";
    }

    /** " · Match: close" for a search result that carries a match strength, else "". */
    private static function matchLabel(?string $match): string
    {
        return $match === null ? '' : ' · Match: ' . ($match === 'exact' ? 'exact words' : $match);
    }

    private static function sourceLine(array $w): string
    {
        return $w['source_url'] !== '' ? "\n" . self::sourceWord($w) . ': ' . self::field($w['source_url'], 500) : '';
    }

    /** True for a work of the licensed shelf: a present-day document the library quotes by permission. */
    public static function isLicensed(array $w): bool
    {
        return ($w['collection'] ?? '') === 'licensed';
    }

    /** "Official copy" for a work used by permission (its link is the owner's own copy), else "Copied from". */
    private static function sourceWord(array $w): string
    {
        return self::isLicensed($w) ? 'Official copy' : 'Copied from';
    }

    /** "1 passage", "1,234 passages" */
    private static function plural(int $n, string $noun): string
    {
        return number_format($n) . " $noun" . ($n === 1 ? '' : 's');
    }

    /** @param list<string> $notes */
    private static function notesFooter(array $notes): string
    {
        $notes = array_values(array_unique(array_filter($notes, static fn (string $n): bool => $n !== '')));
        return $notes === [] ? '' : "\n\nSearch notes: " . implode(' ', $notes);
    }

    private static function hasFilterNote(array $notes): bool
    {
        foreach ($notes as $n) {
            if (str_starts_with($n, 'Filters:')) {
                return true;
            }
        }
        return false;
    }

    /**
     * Joins a header line, blocks (head line, text, tail lines) and a footer, cutting the texts
     * when the whole would be longer than MAX_CHARS: short texts stay whole, longer ones are cut
     * to an equal share of the remaining room.
     * @param list<array{head:string, text:string, tail:string}> $blocks
     */
    private static function assemble(string $top, array $blocks, string $bottom): string
    {
        $fixed = mb_strlen($top) + mb_strlen($bottom) + 400;   // 400: separators and the cut note
        $lengths = [];
        foreach ($blocks as $i => $b) {
            $fixed += mb_strlen($b['head']) + mb_strlen($b['tail']) + 4;
            $lengths[$i] = mb_strlen($b['text']);
        }
        $room = self::MAX_CHARS - $fixed;
        $cut = false;
        if (array_sum($lengths) > $room) {
            $cap = max(self::MIN_TEXT, self::share($lengths, max(0, $room)));
            foreach ($blocks as $i => $b) {
                if ($lengths[$i] > $cap) {
                    $blocks[$i]['text'] = Text::clip($b['text'], $cap);
                    $cut = true;
                }
            }
        }
        $out = $top;
        foreach ($blocks as $b) {
            $out .= "\n\n" . $b['head'] . ($b['text'] !== '' ? "\n" . $b['text'] : '') . $b['tail'];
        }
        if ($cut) {
            $out .= "\n\nSome passages were shortened (ending in …) to keep this result under "
                . number_format(self::MAX_CHARS) . ' characters; read them in full by ref.';
        }
        $out .= $bottom === '' ? '' : (str_starts_with($bottom, "\n") ? $bottom : "\n\n" . $bottom);
        if (mb_strlen($out) > self::MAX_CHARS) {   // only if headers alone are huge
            $out = Text::clip($out, self::MAX_CHARS);
        }
        return $out;
    }

    /** Largest per-item length L such that the sum of min(length, L) fits in $room. @param list<int> $lengths */
    private static function share(array $lengths, int $room): int
    {
        sort($lengths);
        $n = count($lengths);
        $used = 0;
        foreach ($lengths as $i => $len) {
            $cap = intdiv($room - $used, $n - $i);
            if ($len > $cap) {
                return $cap;
            }
            $used += $len;
        }
        return PHP_INT_MAX;
    }

    // ---------------------------------------------------------------------------- trace_phrase

    /** How to read a trace (Format::trace): said with every one. */
    public const TRACE_CAVEATS = 'How to read this: these are the earliest uses in this library, not the earliest '
        . 'ever, and the library holds very different numbers of works from different periods, so compare the shares, '
        . 'not the counts. Works are dated by the edition the library has: a later edition or a translation counts in '
        . 'the years it was printed, and its wording may be an editor\'s or translator\'s. Scanned books are uncorrected '
        . 'OCR, which can misread words, so some uses are missed. Only these exact words count, in this order: a '
        . 'plural or another ending ("Puritans", "Puritanism") is a different word; trace each form separately. An '
        . 'early use may be in another sense ("Methodist" for one who follows a method, a papal "dispensation"): read '
        . 'the passage before calling it the first use in the later sense. Catalogue years of old books are sometimes '
        . 'estimates.';

    public static function trace(TraceResult $r): string
    {
        $q = Text::echo($r->phrase, 120);
        $top = "History of \"$q\" in the library" . ($r->filters !== '' ? ' (' . $r->filters . ')' : '');
        $blocks = [];
        if ($r->earliest !== [] && $r->earliest[0]['work']['year'] === null) {
            $top .= "\n" . self::CITE_RULE . "\n\nNo dated work in the library has these exact words. Works with no known "
                . 'edition year that do, one per writer:';
        } elseif ($r->earliest !== []) {
            $top .= "\n" . self::CITE_RULE . "\n\nEarliest works in the library with these exact words, by the year of "
                . 'the edition, one per writer:';
        } else {
            $top .= ($r->older !== [] ? "\n" . self::CITE_RULE : '') . "\n\n" . ($r->complete && $r->unsettled === 0 ? 'No dated edition in the library has these exact words'
                    : 'No dated edition in the library with these exact words was found in the time allowed')
                . ($r->older !== [] ? '; other texts that have them are below.' : '.');
        }
        $n = 0;
        foreach ($r->earliest as $p) {
            $blocks[] = self::traceBlock($p, ++$n);
        }
        foreach ($r->older as $i => $p) {
            $b = self::traceBlock($p, ++$n);
            if ($i === 0) {
                $b['head'] = 'Earlier writers whose words the library has only in later printings, translations or transcribed '
                    . 'texts (CCEL, Project Gutenberg, the creeds), which do not show when the words were first printed. The '
                    . 'wording may be an editor\'s or translator\'s: check an edition from the writer\'s own time before '
                    . "dating the words to it.\n\n" . $b['head'];
            }
            $blocks[] = $b;
        }
        $bottom = [];
        if ($r->tableSkipped) {
            $bottom[] = 'The counts by period could not be finished in the time allowed: ask again with a narrower range '
                . 'of years or another filter.';
        } elseif ($r->periods !== []) {
            $lines = ['By period (the year each text was printed): works with these exact words, of the works the '
                . 'library holds from those years:'];
            foreach ($r->periods as $row) {
                $lines[] = '- ' . $row['label'] . ': ' . self::traceCount($row);
            }
            if ($r->estimated) {
                $lines[] = 'Counts marked "about" are estimated from ' . Trace::SAMPLE . ' of the matching works in that '
                    . 'period, spread across it, each checked word for word.';
            }
            $bottom[] = implode("\n", $lines);
        }
        $extra = [];
        if ($r->undated > 0) {
            $extra[] = 'Up to ' . self::plural($r->undated, 'work') . ' with no known year ' . ($r->undated === 1 ? 'is' : 'are')
                . ' left out of the counts.';
        }
        if (!$r->complete) {
            $extra[] = 'Not every earlier work holding related forms of the words could be checked in the time allowed, '
                . 'so an earlier use in the library may have been missed; a shorter span of years (year_from and year_to) '
                . 'lets every work in it be checked.';
        }
        if ($r->originals > 0) {
            $extra[] = 'The counts cover only works whose year is the year their text was printed (original editions and '
                . 'dated scans); ' . self::plural($r->originals, 'transcribed text') . ' (CCEL, Project Gutenberg, the creeds '
                . 'and others), whose year may be a first edition\'s or an original\'s, ' . ($r->originals === 1 ? 'is' : 'are')
                . ' left out.';
        }
        if ($r->doubtful > 0) {
            $extra[] = self::plural($r->doubtful, 'work') . ' dated before ' . ($r->doubtful === 1 ? 'its writer was' : 'their writers were')
                . ' born ' . ($r->doubtful === 1 ? 'was' : 'were') . ' left out of the earliest works (a slip in the catalogue).';
        }
        $bottom[] = self::TRACE_CAVEATS . ($extra !== [] ? ' ' . implode(' ', $extra) : '');
        return self::assemble($top, $blocks, "\n\n" . implode("\n\n", $bottom) . self::notesFooter($r->notes));
    }

    /** Text for a phrase no work holds word for word (returned with isError). */
    public static function noTrace(TraceResult $r): string
    {
        $q = Text::echo($r->phrase, 120);
        $where = $r->filters !== '' ? ' (' . $r->filters . ')' : '';
        $head = $r->unsettled > 0
            ? "NOT FOUND AMONG THOSE CHECKED: the index matched " . self::plural($r->candidates, 'work') . "$where for these "
                . 'words or other forms of them; ' . number_format($r->candidates - $r->unsettled) . ' were read without '
                . "finding the exact words \"$q\", and " . number_format($r->unsettled) . ' could not be read far enough in the '
                . 'time allowed, so an exact use may still be among them. Narrow the search with filters to check them all.'
            : "NOT FOUND: no work in the library$where has the exact words \"$q\".";
        return $head . ' Only these exact words count: try another form of the word (a plural, another ending, an older '
            . 'spelling), fewer words, or no filters. If it is still not found, tell the user the library has no such use '
            . '(or none found); this does not show the term was never used. ' . self::FROM_MEMORY_RULE
            . self::notesFooter($r->notes);
    }

    /** One earliest work: its header, writer, when it was printed against the writer's life, the words, links. */
    private static function traceBlock(array $p, int $n): array
    {
        $head = self::passageHeader($p, $n) . self::authorLine($p['work']) . self::churchLine($p['work']);
        if ($p['original'] ?? false) {
            $head .= "\nFrom " . self::collectionLabel((string) $p['work']['collection']) . ', a transcribed text: '
                . ($p['work']['year'] !== null ? 'its year (' . $p['work']['year'] . ') may be the work\'s first edition or '
                    . 'original rather than this text\'s, and ' : '')
                . 'its wording, notes and prefaces may be a later editor\'s or translator\'s.';
        } elseif ($p['after_death'] !== null) {
            $head .= "\nPrinted " . self::plural((int) $p['after_death'], 'year') . ' after the writer died (' . $p['died']
                . '): a later edition or a translation, so the wording may be an editor\'s or translator\'s.';
        } elseif ($p['work']['year'] === null && $p['died'] !== null) {
            $head .= "\nEdition year unknown; the writer died in " . $p['died'] . '.';
        }
        $tail = self::scanLine($p['work']) . self::sourceLine($p['work'])
            . self::pageLinkLine($p['work'], $p['page_start'] ?? null, (string) $p['excerpt']);
        return ['head' => $head, 'text' => Text::inert((string) $p['excerpt']), 'tail' => $tail];
    }

    /** "12 of 950 (1.3%)", "about 1,240 of 2,105 (about 59%)". */
    private static function traceCount(array $row): string
    {
        $about = $row['estimated'] ? 'about ' : '';
        $share = $row['held'] > 0 ? 100 * $row['using'] / $row['held'] : 0.0;
        $pct = $row['using'] === 0 ? '0%' : ($share < 0.1 ? 'under 0.1%' : ($share < 10 ? number_format($share, 1) : number_format($share)) . '%');
        return $about . number_format($row['using']) . ' of ' . number_format($row['held']) . " ($about$pct)"
            . ($row['estimated'] ? '; ' . number_format($row['found']) . ' of ' . number_format($row['checked'])
                . ' checked of ' . number_format($row['matched']) . ' that the index matched' : '');
    }

}
