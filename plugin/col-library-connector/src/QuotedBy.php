<?php
/**
 * find_quotations_of: passages where later writers quote or cite a given writer by name.
 *
 * Measured first (2026-11-28, /mnt/photos/library-work/new-tools-2026-11-28/tool-quoted-by/): a passage counts
 * when the writer's name stands in a credit ("saith S. Austin", "as Calvin observes", "according to Luther",
 * "Chrysostom: \"...\""), or with a reference to one of his works ("Aug. de Civ. Dei l. 19", "Calvin, Inst. 3",
 * any work abbreviation in a margin note). A bare mention ("Calvin went to Geneva") does not count. Finding
 * quotations by shared runs of words was measured too and not built: 27 of 72 hits were real (the rest Scripture
 * both quote, reprints of the writer's own text, a publisher's notice) and it needs minutes per writer.
 *
 * 1. The writer: the library's works by that name (Filters::authorKeys), his dates (authors table), the name word
 *    to look for ("Bernard" of "Bernard of Clairvaux", "Calvin" of "John Calvin"), its old spellings (spelling
 *    table), and Latin forms and abbreviations of writers often cited (FORMS).
 * 2. Candidates: one FTS query for the name forms (and the topic words, all of them), in other writers' works
 *    allowed by the filters, written after he could be quoted (WRITING_YEARS after he began writing).
 * 3. Earliest first: works by Quote::when, but an edition printed more than LATER_EDITION years after its writer
 *    died is dated by its own year (its notes and
 *    introductions are the editor's: an 1890s note in a translation of Cassian is not Cassian's).
 * 4. The passages are read in that order and kept when a credit is found, until the page is full or time is short.
 *    At most PER_WORK passages of one quoting work are listed.
 */

declare(strict_types=1);

namespace ColLibrary;

defined('ABSPATH') || exit;

/** What find_quotations_of found, ready for Format::quotedBy. */
final class QuotedByResult
{
    /**
     * @param list<array> $hits passage rows with 'work', 'credit' (the words that credit him, one line), 'in_note',
     *                          'excerpt' (verbatim text around the credit), 'edition' (dated by the edition's year)
     * @param list<string> $forms the name forms searched for
     * @param list<string> $notes
     */
    public function __construct(
        public readonly string $name,
        public readonly string $note,        // "354–430, Church Father" or ''
        public readonly array $forms,
        public readonly string $heading,     // filters and topic, e.g. 'words "grace"'
        public readonly array $hits,
        public readonly int $offset,
        public readonly bool $more,          // more passages may follow (another page)
        public readonly bool $incomplete,    // time ran short before the page was full
        public readonly int $candidates,     // passages naming him, before the credit check
        public readonly array $notes,
    ) {
    }
}

final class QuotedBy
{
    public const MAX_OFFSET = 200;
    public const PER_WORK = 3;
    /** Passages naming the writer read at most (in id order) before ordering them. */
    public const CANDIDATES_MAX = 250000;
    /** Passages read per call to look for credits. */
    public const READ_MAX = 3000;
    private const BATCH = 100;
    /** A work printed this many years after its writer died is a later edition: its notes may be the editor's. */
    public const LATER_EDITION = 50;
    /** Years after a writer began writing (authors table) before anyone is taken to quote him. */
    public const WRITING_YEARS = 10;
    private const BEFORE = 500;          // characters of text shown before the credit
    private const AFTER = 700;           // and after it
    private const TOPIC_NEAR = 600;      // a topic word must be this near the credit
    private const MIN_SECONDS = 1.0;     // no new batch starts with less time than this left

    /**
     * Writers often cited under other forms: looseKey of the name word => [forms in text (regex, case as printed),
     * abbreviations (followed by a period)]. Others are found by their name word and its old spellings.
     */
    private const FORMS = [
        'augustine' => [['Augustine', 'Augustin', 'Austin', 'Austine', 'Austen', 'Augustinus', 'Augustini', 'Augustino', 'Augustinum'], ['Aug']],
        'chrysostom' => [['Chrysostom', 'Chrysostome', 'Chrysostomus', 'Chrysostomi', 'Chrysostomo'], ['Chrys', 'Chrysost']],
        'jerome' => [['Jerome', 'Hierom', 'Hierome', 'Ierome', 'Ierom', 'Hieronymus', 'Hieronymi', 'Hieronymo'], ['Hier', 'Hieron']],
        'ambrose' => [['Ambrose', 'Ambrosius', 'Ambrosii', 'Ambros'], ['Ambr', 'Amb']],
        'bernard' => [['Bernard', 'Bernarde', 'Barnard', 'Bernardus', 'Bernardi'], ['Bern', 'Bernard']],
        'luther' => [['Luther', 'Lutherus', 'Lutheri', 'Luthero'], ['Luth']],
        'calvin' => [['Calvin', 'Caluin', 'Calvine', 'Caluine', 'Calvinus', 'Caluinus', 'Calvini', 'Caluini'], ['Calv', 'Caluin', 'Calvin']],
        'basil' => [['Basil', 'Basill', 'Basilius', 'Basilii'], ['Basil', 'Bas']],
        'tertullian' => [['Tertullian', 'Tertullianus', 'Tertulliani'], ['Tertul', 'Tertull', 'Tert']],
        'cyprian' => [['Cyprian', 'Ciprian', 'Cyprianus', 'Cypriani'], ['Cypr', 'Cyp']],
        'athanasius' => [['Athanasius', 'Athanasie', 'Athanasii'], ['Athan', 'Ath']],
        'origen' => [['Origen', 'Origenes', 'Origene'], ['Orig']],
        'gregory' => [['Gregory', 'Gregorie', 'Gregorius', 'Gregorii'], ['Greg']],
        'aquinas' => [['Aquinas', 'Aquinate'], ['Aquin']],
        'anselm' => [['Anselm', 'Anselme', 'Anselmus'], ['Anselm']],
        'beza' => [['Beza', 'Beze', 'Bèze'], ['Bez']],
        'melanchthon' => [['Melanchthon', 'Melancthon', 'Melanchton', 'Melanthon'], ['Melanct', 'Melanch']],
    ];
    /** Places a writer is named by ("Augustine of Hippo") when the library's name for him leaves them out. */
    private const PLACES = ['augustine' => ['hippo'], 'chrysostom' => ['constantinople', 'antioch'],
        'jerome' => ['bethlehem', 'stridon'], 'ambrose' => ['milan'], 'basil' => ['caesarea'],
        'cyprian' => ['carthage'], 'athanasius' => ['alexandria'], 'calvin' => ['geneva'], 'luther' => ['wittenberg']];
    /** Surnames shared by too many people to take alone as one writer's (common English and Welsh surnames). */
    public const COMMON_SURNAMES = ['owen', 'edwards', 'henry', 'taylor', 'brown', 'smith', 'jones', 'williams', 'hall',
        'scott', 'clarke', 'clark', 'adams', 'watson', 'gill', 'hill', 'wood', 'wright', 'white', 'green', 'young',
        'allen', 'baker', 'bell', 'cook', 'cooper', 'davies', 'davis', 'evans', 'harris', 'hughes', 'jackson',
        'johnson', 'king', 'lewis', 'martin', 'miller', 'moore', 'morgan', 'morris', 'parker', 'phillips', 'price',
        'roberts', 'robinson', 'russell', 'thomas', 'thompson', 'turner', 'walker', 'ward', 'wilson', 'stone', 'hunt',
        'mason', 'fisher', 'palmer', 'marshall', 'hooker', 'bradford', 'bates', 'gray', 'grey', 'mather'];
    /** Abbreviations that name something else ("Aug. Conf." is the Augsburg Confession). */
    private const NOT_ABBR = '/^\s*(?:Conf(?:ess)?\.?\s*(?:Art|Augs|of\s+Augs)|Confession\b|Augs)/u';

    private const VERB = '(?:saith|sayth|says|sayes|said|speaketh|speaks|spake|writeth|writes|wrote|observes|observeth|'
        . 'tells\s+us|telleth\s+us|teacheth|teaches|affirmeth|affirms|confesseth|confesses|complaineth|complains|'
        . 'noteth|notes|expoundeth|expounds|interpreteth|interprets|remarks|testifieth|testifies|witnesseth|witnesses|'
        . 'reports|relates|exhorteth|exhorts|argues|argueth|answers|answereth|puts\s+it|hath\s+it|has\s+it|'
        . 'excellently|well|truly|sweetly|elegantly|inquit|ait|dicit|scribit)';
    /** Verbs that may come before the name ("saith Augustine"); others there take him as their object. */
    private const VERB_BEFORE = '(?:saith|sayth|says|sayes|said|writeth|writes|observes|observeth|remarks|quoth|'
        . 'speaketh|speaks|testifieth|confesseth|complaineth|inquit|ait|dicit|scribit|excellently|well|truly|sweetly)';
    /** In a margin note any short form of a work after the name is a reference ("Aug. in Ps. 3", "Calv. Inst."). */
    private const NOTE_REF = '(?:de|in|lib|l|hom|homil|serm|ser|ep|epist|epistle|tract|tr|cont|contra|confess|conf|'
        . 'instit|inst|institutes|com|comm|comment|commentary|on|upon|enar|enarr|retract|ench|enchir|med|medit|cant|'
        . 'psal|ps|ad|cap|c|tom|t|opera|op|loc|dial|quaest|qu|catech)\b';
    /** In running text only real citation forms. */
    /** Latin titles after "de" ("Aug. de Civ. Dei"): a work, not a family name ("Bernard de Morlaix"). */
    private const DE_WORKS = '(?:Civ|Civit|Civitate|Trin|Trinitate|Doctr|Doct|Doctrina|Gen|Genesi|Grat|Gratia|Spir|Spiritu|'
        . 'Pecc|Bapt|Nat|Natura|Praed|Praedest|Persev|Corr|Corrept|Lib|Libero|Catech|Cons|Consid|Diligendo|Sacerd|'
        . 'Sacerdotio|Serv|Servo|Fide|Bono|Vera|Util|Mor|Moribus|Haer|Haeres|Mend|Ord|Ordine)';
    private const TEXT_REF = '(?:de\s+' . self::DE_WORKS . '\b|'
        . '(?:lib|hom|homil|serm|ser|ep|epist|tract|tr|cont|contra|confess|conf|instit|inst|enar|enarr|retract|ench|'
        . 'enchir|medit|opera|op|quaest|qu|loc|catech|comm|comment)\.?\s*[\divxlcIVXLC]|'
        . '(?:Confess|Conf|Instit|Inst|Enarr|Enar|Retract|Enchir|Ench|Serm|Hom|Homil|Tract|Epist|Ep|Opera|Comm|Comment|Quaest)\b|'
        . '(?:in|on|upon)\s+(?:Psal|Ps|Joan|Johan|Joh|John|Matt|Mat|Gal|Gen|Rom|Cant|Canticles|Heb|Cor|Eph|Isa|Esa|Act|Acts)\b\.?\s*[\divxlcIVXLC])';
    private const TITLE = '(?:S\.|St\.?|Saint|Sainct|Sanct\.?|holy|blessed|good|old|learned|godly|devout|father|Father|Dr\.?|Doctor|Mr\.?|Master)';
    /** Words before the name that make it someone else ("Friar Bernard", "Archbishop Augustine", "the Great St. Bernard"). */
    private const OTHER_BEFORE = '/(?:Archbishop|Abp\.?|Dom|Brother|Friar|Fra|Frere|Frère|Pass|Mount|Hospice|Great\s+St\.?|Little|Fort|Port|Lake|Cape|Martin\s+Luther\s+King|of)\s*$/u';
    /** Words after the name that make it someone else or something else ("Bernard de Morlaix", "Luther Lee"). */
    private const OTHER_AFTER = '/^(?:\s+(?:de|du|des|d\'|d’|von|van|la|le)\s*\p{Lu}|\s+(?:Pass|Hospice|of\s+Canterbury|King|Burbank)\b|\'s\s+(?:Pass|Hospice))/u';
    /** Titles that mark a saint or an ancient ("St. Bernard"): they settle which of two writers with one name is meant. */
    private const SAINT = '(?:S\.|St\.?|Saint|Sainct|Sanct\.?|holy|blessed)';

    public array $trace = [];

    public function __construct(
        private readonly Store $store,
        private readonly float $deadline,
        private readonly int $readMax = self::READ_MAX,   // lower in tests
    ) {
    }

    /**
     * @param list<string> $topic content words (modern spelling, lower case) that must be in the passage
     * @throws SearchInputException when the writer is not in the library, or no work allows the filters
     */
    public function find(string $author, ?int $workId, array $topic, Filters $filters, int $limit, int $offset): QuotedByResult
    {
        $t0 = microtime(true);
        $works = $this->store->allWorks();
        // 1. The writer.
        $own = (new Filters(author: $author))->resolve($this->store);
        $ownIds = array_flip($own['ids'] ?? []);
        $names = [];
        foreach (array_keys($ownIds) as $id) {
            $names[$works[$id]['author']] = true;
        }
        $names = self::onlyHim($author, array_map('strval', array_keys($names)), $this->store->sameWriter());
        $kept = array_flip($names);
        $ownIds = array_filter($ownIds, static fn ($v, int $id): bool => isset($kept[$works[$id]['author']]),
            ARRAY_FILTER_USE_BOTH);
        if ($workId !== null && !isset($ownIds[$workId])) {
            throw new SearchInputException(isset($works[$workId])
                ? "Work $workId is not by " . Text::echo($author, 60) . ' (it is ' . Format::field(Format::workLabel($works[$workId]), 200)
                    . '). Give the work_id of one of his own works, or leave it out.'
                : "No work has work_id $workId. Work ids come from the library's own results.");
        }
        $keys = self::nameKeys($names);
        if ($keys === []) {
            throw new SearchInputException('The name "' . Text::echo($author, 60) . '" is too common a word to find '
                . 'quotations by (it would match ordinary text or Bible names). Give the writer\'s full name.');
        }
        $lives = $this->store->authorLives();
        $life = null;
        foreach ($names as $n) {
            $life ??= $lives[$n] ?? null;
        }
        $traditions = $this->store->authorTraditions();
        $note = '';
        foreach (array_keys($ownIds) as $id) {
            if (($works[$id]['author_note'] ?? '') !== '') {
                $note = (string) $works[$id]['author_note'];
                break;
            }
        }
        // Other writers in the library with the same name word: then only a fuller form counts.
        $others = self::sameNameWriters($works, $keys, $names);
        $ancient = false;
        foreach ($names as $n) {
            $ancient = $ancient || in_array($traditions[$n]['tradition'] ?? '', ['Church Father', 'Medieval'], true)
                || ($life !== null && $life[1] < 1400);
        }
        // A common surname is shared by many people the library's writers mention (Robert Owen, Owen the Gunpowder
        // plotter): measured 2026-11-28, "Owen" alone was John Owen in 29 of 40. Then, as when two writers in the
        // library share the name, only a fuller form counts.
        $strict = $others !== [] || array_intersect($keys, self::COMMON_SURNAMES) !== [];
        $forms = self::forms($keys, $this->store);
        $own_words = [];
        foreach ($names as $n) {
            foreach (explode(' ', Text::looseKey($n)) as $w) {
                if (strlen($w) >= 3 && $w !== 'the' && $w !== 'and') {
                    $own_words[$w] = true;
                }
            }
        }
        foreach ($keys as $k) {
            foreach (self::PLACES[$k] ?? [] as $place) {
                $own_words[$place] = true;   // "Augustine of Hippo", "Chrysostom of Constantinople"
            }
        }
        $titleWords = $workId !== null ? self::titleForms((string) $works[$workId]['title'], $own_words) : [];
        if ($workId !== null && $titleWords === []) {
            throw new SearchInputException('The title of work ' . $workId . ' has no word distinctive enough to find '
                . 'citations of it by. Leave work_id out, and give a few words of its subject instead.');
        }

        // 2. Candidates.
        $f = $filters->resolve($this->store);
        $allowed = $f['ids'] !== null ? array_flip($f['ids']) : null;
        $notes = $f['notes'];
        $terms = [];
        foreach (array_merge($forms['words'], $forms['abbr']) as $w) {
            $k = Text::looseKey($w);
            if (!$strict || str_ends_with($w, '.') || in_array($w, $forms['abbr'], true) || preg_match('/(?:us|i|o|um)$/', $w) === 1) {
                $terms[Text::quote($k)] = true;
                continue;
            }
            // Only a fuller form counts (isHim), so only the fuller forms are looked up: "john owen", "st bernard".
            foreach (array_keys($own_words) as $g) {
                if (!in_array($g, $keys, true)) {
                    $terms[Text::quote("$g $k")] = true;
                    $terms[Text::quote("$k of $g")] = true;
                }
            }
            if ($ancient) {
                foreach (['st', 's', 'saint'] as $t) {
                    $terms[Text::quote("$t $k")] = true;
                }
            }
        }
        $match = '(' . implode(' OR ', array_map('strval', array_keys($terms))) . ')';
        foreach ($topic as $w) {
            $match .= ' AND ' . Text::quote($w);
        }
        $ids = $this->store->matchInOrder($match, $f['ids'], self::CANDIDATES_MAX + 1, 0);
        $capped = count($ids) > self::CANDIDATES_MAX;
        if ($capped) {
            array_splice($ids, self::CANDIDATES_MAX);
        }
        $this->trace['candidates'] = count($ids);
        $this->trace['fts_ms'] = (int) round((microtime(true) - $t0) * 1000);
        $from = $life !== null ? $life[0] + self::WRITING_YEARS : null;
        $when = [];      // work id => [year used, dated by the edition]
        $order = [];     // passage id => sort key
        foreach ($ids as $id) {
            $wid = intdiv($id, Store::SEQ_MULT);
            if (isset($ownIds[$wid]) || ($allowed !== null && !isset($allowed[$wid])) || !isset($works[$wid])) {
                continue;
            }
            if (!isset($when[$wid])) {
                $when[$wid] = self::dated($works[$wid], $lives[$works[$wid]['author']] ?? null);
            }
            [$year] = $when[$wid];
            if ($year === null || ($from !== null && $year < $from)) {
                continue;
            }
            $order[$id] = $year * 1000000 + $wid % 1000000;
        }
        unset($ids);
        asort($order);
        $order = array_map('intval', array_keys($order));
        $this->trace['ordered'] = count($order);

        // 3. Read in order until the page is full.
        $re = self::patterns($forms);
        $hits = [];
        $kept = 0;
        $perWork = [];
        $read = 0;
        $incomplete = false;
        $more = false;
        $need = $offset + $limit;
        $pos = 0;
        $total = count($order);
        while ($pos < $total) {
            if ($kept >= $need) {
                $more = true;
                break;
            }
            if ($this->deadline - microtime(true) < self::MIN_SECONDS || $read >= $this->readMax) {
                $incomplete = true;
                break;
            }
            $batch = array_slice($order, $pos, min(self::BATCH, $this->readMax - $read));
            $pos += count($batch);
            $read += count($batch);
            $rows = $this->store->passages($batch);
            foreach ($batch as $id) {
                if (!isset($rows[$id])) {
                    continue;
                }
                $p = $rows[$id];
                $wid = (int) $p['work_id'];
                if (($perWork[$wid] ?? 0) >= self::PER_WORK) {
                    continue;
                }
                $found = self::credit($p, $re, $strict, $ancient, $own_words, $topic, $titleWords);
                if ($found === null) {
                    continue;
                }
                $perWork[$wid] = ($perWork[$wid] ?? 0) + 1;
                if ($kept++ < $offset) {
                    continue;
                }
                if (count($hits) >= $limit) {
                    $more = true;
                    break 2;
                }
                $p['work'] = $works[$wid];
                $p['credit'] = $found['credit'];
                $p['in_note'] = $found['in_note'];
                $p['excerpt'] = $found['excerpt'];
                $p['edition'] = $when[$wid][1];
                $p['when'] = $when[$wid][0];
                // An undated edition of an ancient or medieval writer: its notes may be a modern editor's.
                $p['undated'] = $works[$wid]['year'] === null && $when[$wid][0] < 1500;
                $hits[] = $p;
            }
        }
        $this->trace['read'] = $read;
        $this->trace['ms'] = (int) round((microtime(true) - $t0) * 1000);
        if ($capped) {
            $notes[] = 'His name is in more than ' . number_format(self::CANDIDATES_MAX) . ' passages; only the first '
                . number_format(self::CANDIDATES_MAX) . ' (in library order) were looked at. Give topic words or filters '
                . 'to narrow it.';
        }
        if ($others === [] && $strict) {
            $notes[] = 'Many people share the name ' . implode(', ', array_map(static fn (string $k): string
                => '"' . ucfirst($k) . '"', array_keys($forms['keys']))) . ', so only passages that name him more fully '
                . '(with his first name) are listed, and some that quote him are missed. Even so, check each one is him: in a hand '
                . 'check for John Owen, 28 of 33 were.';
        }
        if ($others !== []) {
            $notes[] = 'Other writers in the library share the name ' . implode(', ', array_map(static fn (string $k): string
                => '"' . ucfirst($k) . '"', array_keys($forms['keys']))) . ' (' . implode('; ', array_map(
                static fn (string $o): string => Format::field($o, 80), array_slice($others, 0, 4))) . '), so only '
                . 'passages that name him more fully ("St.", his first name, a Latin form or a reference to his works) are listed.';
        }
        $heading = [];
        if ($topic !== []) {
            $heading[] = 'with the words ' . implode(', ', array_map(static fn (string $w): string => '"' . Text::echo($w, 40) . '"', $topic))
                . ' near the credit';
        }
        if ($workId !== null) {
            $heading[] = 'citing ' . Format::field(Format::workLabel($works[$workId]), 200);
        }
        if ($filters->active()) {
            $heading[] = $filters->describe();
        }
        $display = $names[0] ?? $author;
        $shown = $forms['words'];
        foreach ($forms['abbr'] as $a) {
            if (!in_array($a, $forms['words'], true)) {
                $shown[] = $a . '.';
            }
        }
        return new QuotedByResult($display, $note, $shown, implode('; ', $heading), $hits,
            $offset, $more, $incomplete, count($order), $notes);
    }

    /**
     * [year to order by, dated by the edition]: Quote::when (the writer's death for a later edition), except for an
     * edition printed more than LATER_EDITION years after its writer's death: that is dated by its own year, since
     * its notes and introduction are the editor's.
     * @param array{0:int,1:int}|null $writer the quoting writer's life (Store::authorLives)
     * @return array{0: ?int, 1: bool}
     */
    public static function dated(array $work, ?array $writer): array
    {
        $year = $work['year'] ?? null;
        if ($year !== null && $writer !== null && $year > $writer[1] + self::LATER_EDITION) {
            return [(int) $year, true];
        }
        $w = Quote::when($work);
        return [$w === 9999 ? null : $w, false];
    }

    /**
     * Name words to look for: of each name, the word before " of " ("Bernard of Clairvaux") or the last word
     * ("John Calvin"; keyOf), at least 4 letters and not a common word or Bible name (as Quote::writerKeys).
     * @param list<string> $names  @return list<string> looseKey forms
     */
    public static function nameKeys(array $names): array
    {
        $keys = [];
        foreach ($names as $n) {
            $k = self::keyOf($n);
            if (strlen($k) >= 4 && !in_array($k, self::NAME_SKIP, true)) {
                $keys[] = $k;
            }
        }
        return array_values(array_unique($keys));
    }

    /** Words that are no writer's name word on their own (Quote::writerKeys' list). */
    private const NAME_SKIP = ['love', 'hall', 'wood', 'more', 'good', 'hope', 'king', 'young', 'law', 'paul',
        'peter', 'john', 'james', 'david', 'moses', 'christ', 'jesus', 'lord', 'god', 'solomon', 'isaiah', 'jude',
        'church', 'council', 'synod', 'assembly', 'conference', 'convention', 'presbyterian', 'baptist', 'methodist',
        'reformed', 'lutheran', 'episcopal', 'congregational', 'united', 'general', 'american', 'evangelical'];

    /**
     * A name's name word (looseKey): the word before " of " or " the " ("Bernard of Clairvaux", "Gregory the Great"),
     * else the last word ("John Calvin"); "" for a name of one letter-word or none.
     */
    public static function keyOf(string $name): string
    {
        $words = array_values(array_filter(explode(' ', Text::looseKey($name)), 'strlen'));
        foreach ($words as $i => $w) {
            if ($i > 0 && ($w === 'of' || $w === 'the')) {
                return $words[$i - 1];
            }
        }
        return (string) end($words);
    }

    /**
     * Of the writers an author filter matched ("Luther" matches Martin Luther, Luther Lee and Lutheran synods), the
     * ones the name asks for: those whose name word is a word of the name given. One writer, under one or more names
     * (Store::sameWriter: "John Calvin", "Jean Calvin"), or an error that lists them.
     * @param list<string> $names  @param array<string, list<string>> $same  @return list<string>
     * @throws SearchInputException
     */
    public static function onlyHim(string $author, array $names, array $same): array
    {
        $asked = array_flip(array_filter(explode(' ', Text::looseKey($author)), 'strlen'));
        $hits = array_values(array_filter($names, static fn (string $n): bool => isset($asked[self::keyOf($n)])));
        if ($hits === []) {
            throw new SearchInputException('Give the writer\'s surname or the name the library uses for him (e.g. '
                . '"Augustine", "John Calvin", "Bernard of Clairvaux"): "' . Text::echo($author, 60) . '" names no '
                . 'writer by it. Writers it matched: ' . implode('; ', array_map(static fn (string $n): string
                    => Format::field($n, 80), array_slice($names, 0, 6))) . '.');
        }
        $whole = array_values(array_filter($hits, static fn (string $n): bool => Text::looseKey($n) === Text::looseKey($author)));
        if (count($whole) === 1) {
            $hits = array_values(array_filter($hits, static fn (string $n): bool
                => $n === $whole[0] || in_array($n, $same[$whole[0]] ?? [], true)));
        }
        // One writer: every name is the first one or filed with it as the same writer.
        $first = $hits[0];
        foreach ($hits as $n) {
            if ($n !== $first && !in_array($n, $same[$first] ?? [], true)) {
                throw new SearchInputException('Several writers in the library have that name: ' . implode('; ',
                    array_map(static fn (string $h): string => Format::field($h, 80), array_slice($hits, 0, 8)))
                    . '. Give the full name of the one meant.');
            }
        }
        return $hits;
    }

    /**
     * Writers in the library, other than the quoted one, filed under a name with the same name word.
     * @param list<string> $keys  @param list<string> $names  @return list<string>
     */
    public static function sameNameWriters(array $works, array $keys, array $names): array
    {
        $mine = array_flip($names);
        $out = [];
        foreach ($works as $w) {
            $a = (string) $w['author'];
            if ($a === '' || isset($mine[$a]) || isset($out[$a])) {
                continue;
            }
            if (in_array(self::keyOf($a), $keys, true)) {
                $out[$a] = true;
            }
        }
        return array_map('strval', array_keys($out));
    }

    /**
     * The forms of the name searched for: words (as printed) and abbreviations (printed with a period after them).
     * @param list<string> $keys  @return array{words: list<string>, abbr: list<string>, keys: array<string,true>}
     */
    public static function forms(array $keys, ?Store $store): array
    {
        $words = [];
        $abbr = [];
        $variants = $store !== null ? $store->variantsOf($keys, 6) : [];
        foreach ($keys as $k) {
            [$w, $a] = self::FORMS[$k] ?? [[ucfirst($k)], []];
            array_push($words, ...$w);
            array_push($abbr, ...$a);
            foreach ($variants[$k] ?? [] as $v) {
                if (strlen($v) >= 4 && preg_match('/^[a-z]+$/', $v) === 1) {
                    $words[] = ucfirst($v);
                }
            }
        }
        return ['words' => array_values(array_unique($words)), 'abbr' => array_values(array_unique($abbr)),
            'keys' => array_fill_keys($keys, true)];
    }

    /** @return array<string,string> kind => regex with the name as group 1 */
    public static function patterns(array $forms): array
    {
        $alts = array_map(static fn (string $w): string => preg_quote($w, '/'), $forms['words']);
        $abbr = array_map(static fn (string $w): string => preg_quote($w, '/') . '\.', $forms['abbr']);
        usort($alts, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $n = '(?:' . implode('|', array_merge($alts, $abbr)) . ')(?![\p{L}\p{N}\'’])';
        $t = self::TITLE;
        $v = self::VERB;
        return [
            'says' => "/\\b(?:$t\\s+)?($n)(?:\\s+(?:the\\s+father|bishop\\s+of\\s+\\p{Lu}\\p{L}+|of\\s+\\p{Lu}\\p{L}+))?,?\\s+$v\\b/u",
            'says_before' => '/\b' . self::VERB_BEFORE . ",?\\s+(?:$t\\s+)?($n)/u",
            'according' => "/\\b(?:[Aa]ccording\\s+to|[Ii]n\\s+the\\s+words\\s+of|[Aa]s\\s+(?:saith|says|sayth|writes|observes))\\s+(?:$t\\s+)?($n)/u",
            'quotes' => "/(?<!\\bto\\s)(?<!\\bof\\s)(?<!\\babout\\s)(?<!\\bagainst\\s)(?<!\\bfrom\\s)\\b($n)\\s*[,:]\\s*[“\"‘]/u",
            'text_ref' => "/($n)[,.]?\\s+" . self::TEXT_REF . '/u',
            'note_ref' => "/($n),?\\s+(?i:" . self::NOTE_REF . ')/u',
        ];
    }

    /**
     * The first credit in a passage (its text, then its margin notes), or null.
     * @param array<string,string> $re patterns()  @param bool $strict only a fuller form of the name counts
     * @param array<string,true> $ownWords looseKey words of his own names  @param list<string> $topic
     * @param list<string> $titleWords titleForms() of the work asked about ([] for any)
     * @return array{credit: string, in_note: bool, excerpt: string}|null
     */
    public static function credit(array $p, array $re, bool $strict, bool $ancient, array $ownWords, array $topic,
                                  array $titleWords): ?array
    {
        $texts = [[Text::plain((string) $p['text']), false]];
        foreach ($p['notes'] ?? [] as $n) {
            $texts[] = [Text::plain((string) $n), true];
        }
        foreach ($texts as [$text, $inNote]) {
            if ($text === '') {
                continue;
            }
            foreach ($re as $kind => $pattern) {
                if (($kind === 'note_ref' && !$inNote) || ($kind === 'text_ref' && $inNote)) {
                    continue;
                }
                if (preg_match_all($pattern, $text, $m, PREG_OFFSET_CAPTURE) === false) {
                    continue;
                }
                foreach ($m[1] as $i => [$name, $at]) {
                    $end = $at + strlen($name);
                    if (!self::isHim($text, $at, $end, $name, $strict, $ancient, $ownWords)) {
                        continue;
                    }
                    if ($topic !== [] && !self::topicNear($text, $at, $topic, $inNote ? (string) $p['text'] : null)) {
                        continue;
                    }
                    if ($titleWords !== [] && !self::namesWork(mb_convert_encoding(substr($text, max(0, $at - 80), 280),
                            'UTF-8', 'UTF-8'), $titleWords)) {
                        continue;
                    }
                    $whole = $m[0][$i];
                    return ['credit' => Text::oneLine($whole[0], 80), 'in_note' => $inNote,
                        'excerpt' => $inNote ? self::around((string) $p['text'], 0, 0, self::BEFORE + self::AFTER)
                            . "\n[margin note] " . Text::clip($text, 500)
                            : self::around($text, $at, $end, 0)];
                }
            }
        }
        return null;
    }

    /** Whether the name at [$at, $end) is the writer asked about, not someone or something else of that name. */
    private static function isHim(string $text, int $at, int $end, string $name, bool $strict, bool $ancient,
                                  array $ownWords): bool
    {
        $before = mb_convert_encoding(substr($text, max(0, $at - 30), $at - max(0, $at - 30)), 'UTF-8', 'UTF-8');
        $after = mb_convert_encoding(substr($text, $end, 30), 'UTF-8', 'UTF-8');
        $work = preg_match('/^\s+de\s+' . self::DE_WORKS . '\b/u', $after) === 1;
        if (preg_match(self::OTHER_BEFORE, $before) === 1 || (!$work && preg_match(self::OTHER_AFTER, $after) === 1)) {
            return false;
        }
        if (str_starts_with($name, 'Aug') && preg_match(self::NOT_ABBR, $after) === 1) {
            return false;
        }
        // A first name in front that is not his ("Richard Bernard", "Claude Bernard").
        if (preg_match('/(\p{Lu}\p{Ll}+)\.?\s+$/u', $before, $m) === 1) {
            $w = Text::looseKey($m[1]);
            if (!isset($ownWords[$w]) && preg_match('/^' . self::TITLE . '$/u', $m[1]) !== 1
                && in_array($w, self::GIVEN_NAMES, true)) {
                return false;
            }
        }
        if ($ancient && preg_match('/\b(?:Mr\.?|Master)\s+$/u', $before) === 1) {
            return false;
        }
        $saint = preg_match('/' . self::SAINT . '\s+$/u', $before) === 1;
        if (!$ancient && $saint) {
            return false;   // "St. Owen" is a 7th-century bishop, not the Puritan
        }
        if (preg_match('/^\s+of\s+(\p{Lu}\p{L}+)/u', $after, $of) === 1 && !isset($ownWords[Text::looseKey($of[1])])) {
            return false;   // "Owen of Thrussington", "Bernard of Cluny": someone else
        }
        if ($strict) {
            // Two writers share the name, or many people do: only "St. Bernard", "Bernard of Clairvaux", "Bernardus",
            // "Bern." or his first name.
            $full = $saint
                || str_ends_with($name, '.') || preg_match('/(?:us|i|o|um)$/', $name) === 1
                || preg_match('/^\s+of\s+(\p{Lu}\p{L}+)/u', $after, $om) === 1 && isset($ownWords[Text::looseKey($om[1])]);
            if (!$full && preg_match('/(\p{Lu}\p{Ll}+)\s+$/u', $before, $fm) === 1) {
                $full = isset($ownWords[Text::looseKey($fm[1])]);
            }
            if (!$full) {
                return false;
            }
        }
        return true;
    }

    /** Given names that, right before the name word, make it another person's surname. */
    private const GIVEN_NAMES = ['john', 'richard', 'thomas', 'william', 'james', 'robert', 'henry', 'charles', 'george',
        'joseph', 'samuel', 'edward', 'claude', 'francis', 'george', 'david', 'daniel', 'peter', 'paul', 'stephen',
        'benjamin', 'jonathan', 'nathaniel', 'matthew', 'mark', 'luke', 'michael', 'hugh', 'walter', 'edmund',
        'nicholas', 'philip', 'andrew', 'arthur', 'alexander', 'christopher', 'anthony', 'lewis', 'louis', 'jean',
        'pierre', 'jacques', 'johann', 'karl', 'friedrich', 'hans', 'heinrich', 'mary', 'elizabeth', 'anne', 'sarah'];

    /** Whether a topic word is within TOPIC_NEAR characters of the credit (for a note, anywhere in the passage). */
    private static function topicNear(string $text, int $at, array $topic, ?string $body): bool
    {
        $zone = $body !== null ? $text . ' ' . Text::plain($body)
            : substr($text, max(0, $at - self::TOPIC_NEAR), 2 * self::TOPIC_NEAR);
        $words = array_flip(array_map(static fn (string $w): string => substr($w, 0, 5), Text::words(Text::normalize($zone))));
        foreach ($topic as $w) {
            if (isset($words[substr($w, 0, 5)])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Words that name a work of his near a credit: the distinctive words of its title (4+ letters), their first four
     * letters or more as an abbreviation ("Instit.", "Conf."), and Latin forms of a few titles.
     * @param array<string,true> $ownWords  @return list<string> looseKey forms (prefixes)
     */
    public static function titleForms(string $title, array $ownWords): array
    {
        $out = [];
        foreach (explode(' ', Text::looseKey($title)) as $w) {
            if (strlen($w) < 4 || Text::isStopword($w) || isset($ownWords[$w]) || in_array($w, self::TITLE_SKIP, true)) {
                continue;
            }
            $out[] = $w;
            foreach (self::TITLE_LATIN[$w] ?? [] as $l) {
                $out[] = $l;
            }
        }
        return array_values(array_unique($out));
    }

    private const TITLE_SKIP = ['works', 'volume', 'vols', 'complete', 'select', 'selected', 'writings', 'treatises',
        'christian', 'translated', 'translation', 'english', 'edition', 'parts', 'first', 'second', 'third', 'fourth',
        'books', 'saint', 'other', 'being', 'their', 'which', 'certain', 'divers', 'sundry', 'excellent', 'library',
        'fathers', 'nicene', 'church', 'father', 'latin', 'greek'];
    private const TITLE_LATIN = ['city' => ['civ', 'civit', 'civitate'], 'trinity' => ['trin', 'trinitate'],
        'confessions' => ['confess', 'conf'], 'institutes' => ['inst', 'instit', 'institutio'],
        'institution' => ['inst', 'instit', 'institutio'], 'sermons' => ['serm', 'sermo'], 'homilies' => ['hom', 'homil'],
        'letters' => ['ep', 'epist'], 'epistles' => ['ep', 'epist'], 'retractations' => ['retract'],
        'enchiridion' => ['ench', 'enchir'], 'galatians' => ['gal'], 'psalms' => ['psal', 'enarr', 'enar'],
        'canticles' => ['cant'], 'consideration' => ['consid', 'cons'], 'doctrine' => ['doctr', 'doct']];

    /** Whether text near a credit has a word naming the work (a title word, or a 4+ letter start of one). */
    private static function namesWork(string $near, array $titleWords): bool
    {
        foreach (explode(' ', Text::looseKey($near)) as $w) {
            foreach ($titleWords as $t) {
                if ($w === $t || (strlen($w) >= 4 && strlen($t) >= 4 && (str_starts_with($t, $w) || str_starts_with($w, $t)))
                    || (strlen($t) <= 3 && $w === $t)) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Verbatim text around [$at, $end), cut at spaces, with "…" where it was cut ($len > 0: the start, that long). */
    private static function around(string $text, int $at, int $end, int $len): string
    {
        if ($len > 0) {
            return Text::clip($text, $len);
        }
        $from = max(0, $at - self::BEFORE);
        $to = min(strlen($text), $end + self::AFTER);
        if ($from > 0) {
            $sp = strpos($text, ' ', $from);
            $from = $sp !== false && $sp < $at ? $sp + 1 : $from;
        }
        if ($to < strlen($text)) {
            $sp = strrpos(substr($text, 0, $to), ' ');
            $to = $sp !== false && $sp > $end ? $sp : $to;
        }
        $piece = mb_convert_encoding(substr($text, $from, $to - $from), 'UTF-8', 'UTF-8');
        return ($from > 0 ? '…' : '') . $piece . ($to < strlen($text) ? '…' : '');
    }
}
