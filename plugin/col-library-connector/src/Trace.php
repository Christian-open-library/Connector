<?php
/**
 * trace_phrase: the history of a word or phrase in the library (DESIGN.md section 7, "trace_phrase").
 *
 * 1. Candidates: one FTS5 query on the body column for the phrase's words (a NEAR group of its runs of
 *    uncommon words, so the commonest words such as "of" are never read from the index; see nearQuery), at most
 *    CANDIDATE_CAP passages. More than that: too common to trace.
 * 2. Word for word: the index stems words ("justified" is stored as "justifi", like "justify"), so a work counts
 *    only when one of its passages holds the exact words in order, old spellings matched through the build's
 *    spelling table (the way exact-mode search matches them), checked on the passage text itself (Matcher).
 * 3. The earliest works, by the year of the edition (the one date the library knows for the words as printed),
 *    one per writer, and writers who died before the first of them but whose words the library has only in a
 *    later printing or translation (their wording may be an editor's or translator's).
 * 4. Works using it per 50 years, beside the works the library holds from then. A period with more matching
 *    works than SAMPLE is estimated from SAMPLE of them spread across it, and says so.
 * Only work ids, years and counts are kept; the phrase is never logged.
 */

declare(strict_types=1);

namespace ColLibrary;

defined('ABSPATH') || exit;

final class TraceResult
{
    /**
     * @param list<array> $earliest passage rows with 'work', 'excerpt', 'after_death' (years, or null)
     * @param list<array> $older the same, for writers whose words are here only in later printings
     * @param list<array{label: string, from: int, held: int, matched: int, using: int, checked: int, found: int,
     *                   estimated: bool}> $periods
     * @param list<string> $notes
     */
    public function __construct(
        public readonly string $phrase,
        public readonly string $filters,
        public readonly array $earliest,
        public readonly array $older,
        public readonly array $periods,
        public readonly int $works,          // works found word for word (all checked works; estimates not added)
        public readonly bool $estimated,     // some period counts are estimates
        public readonly bool $tableSkipped,  // out of time before the period counts were done
        public readonly int $undated,        // works with no known year the index matched (not in the table; not checked)
        public readonly array $notes,
        public readonly int $doubtful = 0,   // works dated before their writer was born (left out of "earliest")
        public readonly bool $complete = true,   // every dated candidate work earlier than the last one shown was checked
        public readonly int $originals = 0,  // works held that are dated by their original (left out of the counts)
        public readonly int $candidates = 0, // works the index matched (the phrase or another form of its words)
        public readonly int $unsettled = 0,  // of them, works not read far enough to say either way
    ) {
    }

    /** The same result with the passages a limit kept (Licensed::limit) and its notes. */
    public function withHits(array $earliest, array $older, array $notes): self
    {
        return new self($this->phrase, $this->filters, $earliest, $older, $this->periods, $this->works, $this->estimated,
            $this->tableSkipped, $this->undated, array_merge($this->notes, $notes), $this->doubtful, $this->complete,
            $this->originals, $this->candidates, $this->unsettled);
    }

    /** True when no checked work holds the words. */
    public function none(): bool
    {
        return $this->earliest === [] && $this->older === [] && $this->works === 0
            && array_sum(array_column($this->periods, 'using')) === 0;
    }
}

final class Trace
{
    public const MAX_WORDS = 6;
    public const MAX_CHARS = 100;
    public const CANDIDATE_CAP = 150_000;    // passages read from the index; more is "too common"
    public const SAMPLE = 30;                // works checked per period before the count is estimated
    public const READS_TABLE = 4;            // passages read per work for the period counts
    public const READS_EARLIEST = 30;        // ... and for the earliest works, where one miss would mislead
    public const EARLIEST_DEFAULT = 5;
    public const EARLIEST_MAX = 10;
    public const OLDER_MAX = 3;
    /** Writers in later printings are listed only if they died at most this long before the first dated use: older
     *  ones (Church Fathers, medieval writers) are in the library in modern translations, whose words are the
     *  translator's, and an English word in a Father's 1880s translation says nothing about the Father's century. */
    public const OLDER_SPAN = 150;
    public const EARLIEST_TRIES = 80;        // works checked for the later-printings list before giving up
    public const EARLIEST_SHARE = 0.5;       // of the time left, at most this much for finding the earliest works
    public const PERIOD = 50;
    public const FIRST_PERIOD = 1500;        // earlier editions are one row
    public const EXCERPT_CHARS = 260;        // characters kept on each side of the words
    private const MIN_SECONDS = 2.5;         // no new check starts with less time than this left
    private const MAX_REPEATS = 3;

    /** @var array<string, int|string|bool> timings and counts for the log line (never the phrase) */
    public array $trace = [];

    /** @var array<int, ?array> work id => the passage that holds the words (null: none in the passages read) */
    private array $verdict = [];
    /** @var array<int, int> work id => passages read so far for it */
    private array $read = [];

    public function __construct(private readonly Store $store, private readonly float $deadline)
    {
    }

    /** @throws SearchInputException for a phrase that can't be traced (said plainly) */
    public function run(string $phrase, Filters $filters, int $limit): TraceResult
    {
        $t0 = microtime(true);
        $tokens = $this->tokens($phrase);
        // Years are the edition's own here (the table counts editions), not the writer's lifetime as in search.
        $other = new Filters(author: $filters->author, collection: $filters->collection,
            denomination: $filters->denomination, tradition: $filters->tradition);
        ['ids' => $allowed, 'notes' => $notes] = $other->resolve($this->store);
        $notes = array_values(array_filter($notes, static fn (string $n): bool => !str_starts_with($n, 'Filters:')));
        $works = $this->store->allWorks();
        $inYears = static fn (?int $y): bool => $y !== null && ($filters->yearFrom === null || $y >= $filters->yearFrom)
            && ($filters->yearTo === null || $y <= $filters->yearTo);
        $pool = $allowed ?? array_keys($works);
        if ($filters->hasYears()) {
            $pool = array_values(array_filter($pool, static fn (int $id): bool => $inYears($works[$id]['year'])));
            if ($pool === []) {
                throw new SearchInputException('The library holds no works printed in those years that match the '
                    . 'other filters (years here are the edition\'s own).');
            }
        }

        // 1. Candidates.
        $t = microtime(true);
        $this->requireTime();
        $ids = $this->store->matchInOrder(self::nearQuery($tokens), $allowed === null && !$filters->hasYears() ? null : $pool,
            self::CANDIDATE_CAP + 1, 0);
        $this->trace['candidates'] = count($ids);
        $this->trace['index_ms'] = self::ms($t);
        if (count($ids) > self::CANDIDATE_CAP) {
            throw new SearchInputException('TOO COMMON TO TRACE: these words are in more than '
                . number_format(self::CANDIDATE_CAP) . ' passages (counting other forms of its words). Add a word to make '
                . 'the phrase more distinctive, or narrow it with author, collection, denomination, tradition or years.');
        }
        $inPool = array_flip($pool);
        $byWork = [];
        $total = [];   // candidate passages per work (only the first READS_EARLIEST are ever read)
        foreach ($ids as $id) {
            $w = intdiv($id, Store::SEQ_MULT);
            if (!isset($inPool[$w])) {
                continue;
            }
            $total[$w] = ($total[$w] ?? 0) + 1;
            if ($total[$w] <= self::READS_EARLIEST) {
                $byWork[$w][] = $id;
            }
        }
        $this->trace['candidate_works'] = count($byWork);
        $matcher = new Matcher($this->store, $tokens);

        // 2-3. The earliest works by edition year, one per writer, then older writers in later printings.
        $t = microtime(true);
        $lives = $this->store->authorLives();
        $dated = [];
        $undatedWorks = [];
        $originals = [];   // dated by the original, not by the library's text (creeds, manuscripts): see original()
        foreach (array_keys($byWork) as $w) {
            if (self::original($works[$w])) {
                $originals[] = $w;
            } elseif ($works[$w]['year'] !== null) {
                $dated[$w] = [$works[$w]['year'], $w];
            } else {
                $undatedWorks[] = $w;
            }
        }
        asort($dated);
        // A quick pass over the works in date order (READS_TABLE passages each), then a deeper look at those printed
        // before the last one found that have more candidates than were read (where another form of the word, such
        // as "Calvin" for "Calvinism", fills the first ones), while the time set aside for this lasts.
        $until = microtime(true) + max(0.0, ($this->deadline - microtime(true) - self::MIN_SECONDS) * self::EARLIEST_SHARE);
        $earliest = [];
        $writers = [];
        $doubtful = 0;
        $open = [];
        $complete = true;
        $keep = function (array $hit, int $w) use (&$earliest, &$writers, &$doubtful, $works, $lives, $matcher): void {
            $work = $works[$w];
            $born = self::born($work);
            if ($born !== null && $work['year'] < $born) {
                $doubtful++;   // a catalogue slip: printed before the writer was born
                return;
            }
            $writers[self::writerKey($work)] = true;
            $earliest[] = $this->hit($hit, $work, $lives[$work['author']] ?? null, $matcher);
        };
        foreach (array_keys($dated) as $w) {
            if (count($earliest) >= $limit) {
                break;
            }
            if (isset($writers[self::writerKey($works[$w])])) {
                continue;
            }
            if (microtime(true) >= $until || !$this->timeLeft()) {
                $complete = false;
                break;
            }
            $hit = $this->check($matcher, $w, $byWork[$w], self::READS_TABLE);
            if ($hit !== null) {
                $keep($hit, $w);
            } elseif (count($byWork[$w]) > self::READS_TABLE) {
                $open[] = $w;
            }
        }
        $last = count($earliest) >= $limit ? (int) $earliest[count($earliest) - 1]['work']['year'] : PHP_INT_MAX;
        foreach ($open as $w) {
            if ($works[$w]['year'] > $last || isset($writers[self::writerKey($works[$w])])) {
                continue;
            }
            if (microtime(true) >= $until || !$this->timeLeft()) {
                $complete = false;
                break;
            }
            $hit = $this->check($matcher, $w, $byWork[$w], self::READS_EARLIEST);
            if ($hit !== null) {
                $keep($hit, $w);
            }
        }
        usort($earliest, static fn (array $x, array $y): int => [$x['work']['year'], $x['id']] <=> [$y['work']['year'], $y['id']]);
        $earliest = array_slice($earliest, 0, $limit);
        $writers = [];
        foreach ($earliest as $e) {
            $writers[self::writerKey($e['work'])] = true;
        }
        $first = $earliest !== [] ? (int) $earliest[0]['work']['year'] : PHP_INT_MAX;
        if ($earliest === [] && $complete) {
            // No dated work has the words: works with no known year that do, so the answer is not NOT FOUND.
            foreach ($undatedWorks as $w) {
                if (count($earliest) >= $limit || !$this->timeLeft()) {
                    break;
                }
                if (!isset($writers[self::writerKey($works[$w])])
                    && ($hit = $this->check($matcher, $w, $byWork[$w], self::READS_EARLIEST)) !== null) {
                    $writers[self::writerKey($works[$w])] = true;
                    $earliest[] = $this->hit($hit, $works[$w], $lives[$works[$w]['author']] ?? null, $matcher);
                }
            }
        }
        // Earlier writers the library has only in later printings or translations, and texts dated by their original.
        $older = [];
        $byDate = [];
        foreach (array_keys($byWork) as $w) {
            $work = $works[$w];
            $life = $lives[$work['author']] ?? null;
            if (in_array($w, $originals, true)) {
                $date = (int) ($work['year'] ?? $life[1] ?? PHP_INT_MAX);
            } elseif ($life !== null && $life[1] < $first && ($first === PHP_INT_MAX || $life[1] >= $first - self::OLDER_SPAN)
                && ($work['year'] === null || $work['year'] > $life[1])) {
                $date = $life[1];
            } else {
                continue;
            }
            if (($date < $first || $first === PHP_INT_MAX) && !isset($writers[self::writerKey($work)])) {
                $byDate[$w] = [$date, $w];
            }
        }
        asort($byDate);
        $tries = 0;
        foreach (array_keys($byDate) as $w) {
            if (count($older) >= self::OLDER_MAX || $tries >= self::EARLIEST_TRIES || !$this->timeLeft()) {
                break;
            }
            $work = $works[$w];
            if (isset($writers[self::writerKey($work)])) {
                continue;
            }
            $tries++;
            $hit = $this->check($matcher, $w, $byWork[$w], self::READS_EARLIEST);
            if ($hit !== null) {
                $writers[self::writerKey($work)] = true;
                $older[] = $this->hit($hit, $work, $lives[$work['author']] ?? null, $matcher);
            }
        }
        $this->trace['earliest_ms'] = self::ms($t);
        $this->trace['earliest_complete'] = $complete;

        // 4. Per period: works using the words / works held.
        $t = microtime(true);
        $held = [];
        $leftOut = 0;
        foreach ($pool as $w) {
            $y = $works[$w]['year'];
            if (self::original($works[$w])) {
                $leftOut++;
            } elseif ($y !== null) {
                $held[self::period($y)] = ($held[self::period($y)] ?? 0) + 1;
            }
        }
        ksort($held);
        $matched = [];
        foreach (array_keys($dated) as $w) {
            $matched[self::period($works[$w]['year'])][] = $w;
        }
        $periods = [];
        $skipped = false;
        $estimated = false;
        foreach ($held as $from => $n) {
            $cands = $matched[$from] ?? [];
            sort($cands);
            $sample = count($cands) <= self::SAMPLE ? $cands : self::spread($cands, self::SAMPLE);
            $found = 0;
            foreach ($sample as $w) {
                if (!array_key_exists($w, $this->verdict) && !$this->timeLeft()) {
                    $skipped = true;
                    break 2;
                }
                if ($this->check($matcher, $w, $byWork[$w], self::READS_TABLE) !== null) {
                    $found++;
                }
            }
            $isEstimate = count($sample) < count($cands);
            $estimated = $estimated || $isEstimate;
            $periods[] = ['label' => self::periodLabel($from), 'from' => $from, 'held' => $n, 'matched' => count($cands),
                'using' => $isEstimate ? (int) round(count($cands) * $found / count($sample)) : $found,
                'checked' => count($sample), 'found' => $found, 'estimated' => $isEstimate];
        }
        $this->trace['table_ms'] = self::ms($t);
        $this->trace['works_checked'] = count($this->verdict);
        $this->trace['passages_read'] = array_sum($this->read);
        $this->trace['ms'] = self::ms($t0);
        $verified = count(array_filter($this->verdict, static fn (?array $v): bool => $v !== null));
        // Candidate works not settled either way: never read, or read only in part without finding the words.
        $unread = 0;
        foreach (array_keys($byWork) as $w) {
            if (($this->verdict[$w] ?? null) === null && ($this->read[$w] ?? 0) < $total[$w]) {
                $unread++;
            }
        }
        $this->trace['unsettled'] = $unread;
        return new TraceResult($phrase, $filters->describe(), $earliest, $older, $skipped ? [] : $periods, $verified,
            $estimated, $skipped, count($undatedWorks), $notes, $doubtful, $complete, $leftOut, count($byWork), $unread);
    }

    /**
     * The phrase as words in modern spelling (the form the index and the spelling table use).
     * @return list<string>
     * @throws SearchInputException
     */
    public function tokens(string $phrase): array
    {
        if (mb_strlen($phrase) > self::MAX_CHARS) {
            throw new SearchInputException('The phrase is too long: give 1 to ' . self::MAX_WORDS . ' words.');
        }
        $words = Text::words(Text::normalize($phrase));
        if ($words === []) {
            throw new SearchInputException('The phrase has no words to trace.');
        }
        if (count($words) > self::MAX_WORDS) {
            throw new SearchInputException('The phrase is too long: give 1 to ' . self::MAX_WORDS . ' words (a term, '
                . 'not a sentence; to find a sentence, search for it in exact mode or check it as a quotation).');
        }
        $tokens = Text::modernTokens($words, $this->store->spellings($words));
        if (array_filter($tokens, static fn (string $t): bool => !Text::isStopword($t) && mb_strlen($t) > 1) === []) {
            throw new SearchInputException('The phrase has only very common words; include a more distinctive word.');
        }
        if (max(array_count_values($tokens)) > self::MAX_REPEATS) {
            throw new SearchInputException('The phrase repeats a word too often; give the term itself.');
        }
        return $tokens;
    }

    /**
     * An FTS5 query every passage holding the phrase matches: its runs of uncommon words, as phrases, in a NEAR group
     * whose distance is the number of index tokens between the first run and the last (common words and the runs
     * between). The commonest words ("of", "the") are then never read from the index, which costs seconds for a
     * plain phrase query. Possessives ("god's") are stored as two tokens; each word is counted as the index
     * splits it, plus one, so the distance is never too small. One run: that run as a phrase.
     * @param list<string> $tokens
     */
    public static function nearQuery(array $tokens): string
    {
        $runs = [];      // [first index token, one past the last, words]
        $pos = 0;
        $open = false;
        foreach ($tokens as $t) {
            $n = self::indexTokens($t);
            if (Text::isStopword($t) || mb_strlen($t) < 2) {
                $open = false;
            } elseif ($open) {
                $runs[count($runs) - 1][1] = $pos + $n;
                $runs[count($runs) - 1][2][] = $t;
            } else {
                $runs[] = [$pos, $pos + $n, [$t]];
                $open = true;
            }
            $pos += $n;
        }
        $quoted = array_map(static fn (array $r): string => Text::quote(implode(' ', $r[2])), $runs);
        if (count($runs) === 1) {
            return 'body : ' . $quoted[0];
        }
        $distance = $runs[count($runs) - 1][0] - $runs[0][1] + count($runs) - 1;   // one spare per gap
        return 'body : NEAR(' . implode(' ', $quoted) . ', ' . $distance . ')';
    }

    /** How many tokens the index makes of one word ("god's" -> 2). */
    private static function indexTokens(string $word): int
    {
        return max(1, (int) preg_match_all('/[\p{L}\p{N}]+/u', $word));
    }

    /**
     * The first passage of a work (of the candidates, at most $reads read in all) holding the words; null if none
     * of those read does. Verdicts are kept: a work is never read twice past what was read for it.
     * @param list<int> $candidates passage ids in book order
     */
    private function check(Matcher $matcher, int $work, array $candidates, int $reads): ?array
    {
        if (array_key_exists($work, $this->verdict) && ($this->verdict[$work] !== null || ($this->read[$work] ?? 0) >= $reads
                || ($this->read[$work] ?? 0) >= count($candidates))) {
            return $this->verdict[$work];
        }
        $start = $this->read[$work] ?? 0;
        $todo = array_slice($candidates, $start, max(0, $reads - $start));
        $this->verdict[$work] = null;
        foreach (array_chunk($todo, 8) as $chunk) {
            foreach ($this->store->passages($chunk) as $p) {
                $this->read[$work] = ($this->read[$work] ?? 0) + 1;
                if ($matcher->holds((string) $p['text'])) {
                    return $this->verdict[$work] = $p;
                }
            }
        }
        $this->read[$work] = max($this->read[$work] ?? 0, $start + count($todo));
        return null;
    }

    /** A passage row ready for Format::trace: 'work', 'excerpt' and 'after_death'. */
    private function hit(array $p, array $work, ?array $life, Matcher $matcher): array
    {
        $p['work'] = $work;
        $p['excerpt'] = $matcher->excerpt((string) $p['text']);
        $p['after_death'] = $life !== null && $work['year'] !== null && $work['year'] > $life[1]
            ? $work['year'] - $life[1] : null;
        $p['died'] = $life[1] ?? null;
        $p['original'] = self::original($work);
        if ($p['original']) {
            $p['after_death'] = null;
        }
        return $p;
    }

    /** The writer a work is counted under for "one per writer": the author's name, or the work for anonymous ones. */
    private static function writerKey(array $work): string
    {
        $key = Text::looseKey((string) $work['author']);
        return $key === '' || in_array($key, ['anonymous', 'anon', 'unknown', 'various'], true) ? 'work:' . $work['id'] : $key;
    }

    /** Collections whose year is the year the library's text was printed: original editions (TCP), dated scans
     *  (Internet Archive, Documenting the American South), church records and documents used by permission. */
    public const EDITION_DATED = ['eebo-tcp', 'evans-tcp', 'ecco-tcp', 'internet-archive', 'docsouth', 'denominations',
                                  'licensed'];

    /**
     * True for a work whose year may not be the year its text was printed: the transcribed collections (CCEL, Project
     * Gutenberg, the creeds, contributed texts, Greek and Latin editions), which often give the work's first edition
     * or its original's date (Owen's "1654" Perseverance is the 1850s edition with its editor's notes; the
     * Tetrapolitan Confession "1530" is a modern translation), and anything dated before FIRST_PERIOD. These never
     * count as the earliest printed use and are left out of the counts by period.
     */
    public static function original(array $work): bool
    {
        return !in_array($work['collection'] ?? '', self::EDITION_DATED, true)
            || ($work['year'] !== null && $work['year'] < self::FIRST_PERIOD);
    }

    /** The writer's year of birth from the author note ("1616–1683, ..."), or null (unknown, or "fl."). */
    private static function born(array $work): ?int
    {
        return preg_match('/^(?:c\. )?(\d{3,4})–/u', (string) ($work['author_note'] ?? ''), $m) === 1 ? (int) $m[1] : null;
    }

    public static function period(int $year): int
    {
        return $year < self::FIRST_PERIOD ? 0 : intdiv($year, self::PERIOD) * self::PERIOD;
    }

    public static function periodLabel(int $from): string
    {
        return $from === 0 ? 'before ' . self::FIRST_PERIOD : $from . '–' . ($from + self::PERIOD - 1);
    }

    /** $n items spread evenly over a sorted list (first and last included). @param list<int> $items @return list<int> */
    public static function spread(array $items, int $n): array
    {
        $count = count($items);
        if ($count <= $n) {
            return $items;
        }
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $out[] = $items[(int) round($i * ($count - 1) / ($n - 1))];
        }
        return array_values(array_unique($out));
    }

    private function timeLeft(): bool
    {
        return $this->deadline - microtime(true) >= self::MIN_SECONDS;
    }

    /** @throws SearchInputException */
    private function requireTime(): void
    {
        if (!$this->timeLeft()) {
            throw new SearchInputException('The trace ran out of time. Try again, or narrow it with filters.');
        }
    }

    private static function ms(float $since): int
    {
        return (int) round((microtime(true) - $since) * 1000);
    }
}

/**
 * Whether a passage holds a phrase word for word, old spellings matched: each word of the passage counts as the word
 * the build's spelling table makes it ("iustified" is "justified"), as exact-mode search matches it, and nothing
 * else ("justify" is not "justified", though the index stems both alike). Capitals, accents, long s and punctuation
 * between the words are ignored; a possessive ("Christ's") counts as the word.
 */
final class Matcher
{
    private string $pattern;

    /** @param list<string> $tokens modern spellings, in order */
    public function __construct(private readonly Store $store, private readonly array $tokens)
    {
        $variants = $store->variantsOf($tokens, 1000);
        $parts = [];
        foreach ($tokens as $t) {
            $forms = array_values(array_unique(array_merge([$t], $variants[$t] ?? [])));
            usort($forms, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
            $parts[] = '(?:' . implode('|', array_map(static fn (string $f): string => preg_quote($f, '/'), $forms)) . ')';
        }
        $this->pattern = '/(?<![\p{L}\p{M}\p{N}])' . implode("(?:'s)?[^\\p{L}\\p{M}\\p{N}]+", $parts)
            . '(?![\p{L}\p{M}\p{N}])/u';
    }

    public function holds(string $text): bool
    {
        return preg_match($this->pattern, Text::normalize(Text::plain($text))) === 1;
    }

    /**
     * The words in their passage, verbatim: up to Trace::EXCERPT_CHARS characters on each side, cut at a space,
     * "…" where cut. Page marks are left out (the passage header gives the pages).
     */
    public function excerpt(string $text): string
    {
        $plain = Text::plain($text);
        $span = $this->span($plain);
        if ($span === null) {
            return Text::clip($plain, 2 * Trace::EXCERPT_CHARS);
        }
        [$s, $e] = $span;
        $before = mb_substr(substr($plain, 0, $s), -Trace::EXCERPT_CHARS);
        $after = mb_substr(substr($plain, $e), 0, Trace::EXCERPT_CHARS);
        $cutBefore = mb_strlen($before) < mb_strlen(substr($plain, 0, $s));
        $cutAfter = mb_strlen($after) < mb_strlen(substr($plain, $e));
        if ($cutBefore && ($sp = strpos($before, ' ')) !== false) {
            $before = substr($before, $sp + 1);
        }
        if ($cutAfter && ($sp = strrpos($after, ' ')) !== false) {
            $after = substr($after, 0, $sp);
        }
        return ($cutBefore ? '…' : '') . $before . substr($plain, $s, $e - $s) . $after . ($cutAfter ? '…' : '');
    }

    /** Byte offsets of the words in $plain (PublicSearch::tokens: the same spelling table), or null. */
    private function span(string $plain): ?array
    {
        $t = PublicSearch::tokens($plain, $this->store);
        $n = count($this->tokens);
        for ($i = 0, $last = count($t) - $n; $i <= $last; $i++) {
            $ok = true;
            for ($j = 0; $j < $n && $ok; $j++) {
                $w = $t[$i + $j]['w'];
                $ok = $w === $this->tokens[$j] || Text::unpossessive($w) === $this->tokens[$j];
            }
            if ($ok) {
                return [$t[$i]['off'], $t[$i + $n - 1]['off'] + $t[$i + $n - 1]['len']];
            }
        }
        return null;
    }
}
