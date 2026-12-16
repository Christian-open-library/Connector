<?php
/**
 * Keys for free church tools: POST /api/search and POST /api/check on the office server, called by another app's
 * server with a key that Matt hands out (deploy/links.py add-key). They run the same engines, with the same short
 * answers, as the website's search box (PublicSearch) and the quotation checker (PublicCheck): excerpts of about 460
 * characters, and the documents used by permission left out (a check names such a document, with no text). It is not
 * the AI connector: no whole passages and no other tools.
 *
 * The keys sit in the personal-links file (Config::linksPath) under "api_keys", hashes only, in the same shape as
 * personal links but with ids "k" + hex. Personal links are read only from "links", so a key never opens the
 * /mcp/<key> route and a personal link never works here.
 *
 * So that keyed traffic can't crowd out the AI connector or the website:
 *  - at most SLOTS keyed requests run at once, for all keys together (state/api-key-N.lock); the next gets 429 busy.
 *    With PublicSearch::SLOTS and Scan::SLOTS (the page finder) that leaves CONNECTOR_WORKERS of PHP-FPM's 8 for AI
 *    apps (3 while no key is issued). The retired quotation checker (PublicCheck::SLOTS) takes none while public_check
 *    is off, as it is on the office server.
 *  - each key has its own calls per minute and per day (RateLimit's link limits, counted under its id).
 *  - all keys together are the pool "keys": at most POOL_SHARE of the server's calls per minute and per day and of
 *    the daily re-ranking budget. Past their re-ranking allowance, searches still answer, in keyword + meaning order.
 *  - a request from a web page (it has an Origin header) is refused: a key in a page would be anyone's.
 * The log line has the key's id, status, counts and time; never the words.
 */

declare(strict_types=1);

namespace ColLibrary;

defined('ABSPATH') || exit;

final class KeyApi
{
    public const MAX_BODY = 4096;
    /** Keyed requests that may run at once, all keys together. One search takes about 1-2.5 s on the server. */
    public const SLOTS = 1;
    /** PHP-FPM workers (php-fpm.conf pm.max_children) and how many the public routes may never take. */
    public const WORKERS = 8;
    public const CONNECTOR_WORKERS = 2;
    public const POOL = 'keys';
    public const POOL_SHARE = 0.05;
    public const MAX_AUTHOR = 100;
    public const KEY_PATTERN = '/^colk_[A-Za-z0-9_-]{43,120}$/D';
    /** The fields of a search hit a key gets: the website's excerpt fields as of 2026-12-03, and no others, so a later
     *  change to what the website shows (a whole scanned page, say) doesn't reach keys without a decision. */
    public const HIT_FIELDS = ['ref', 'author', 'dates', 'title', 'year', 'page', 'link', 'scan', 'text', 'cut_start', 'cut_end'];

    /**
     * @param string $what 'search' or 'check'
     * @param array<string,string> $headers
     */
    public static function response(string $method, string $what, array $headers, string $body,
                                    Config|string|null $config = null, ?\Closure $clock = null): Response
    {
        $headers = array_change_key_case($headers, CASE_LOWER);
        try {
            $config = $config instanceof Config ? $config : Config::load($config);
        } catch (\Throwable $e) {
            error_log('col-library-connector: ' . $e->getMessage());
            return Response::json(404, '{}');
        }
        if (!in_array($what, ['search', 'check'], true)) {
            return Response::json(404, '{}');
        }
        $event = "api_$what";
        $log = Log::fromConfig($config)->with(['link' => 'key']);
        if (strtoupper($method) !== 'POST') {
            return self::answer(405, ['error' => 'Use POST.'], ['Allow' => 'POST']);
        }
        if (isset($headers['origin'])) {
            $log->info($event, ['status' => 403, 'reason' => 'browser']);
            return self::answer(403, ['error' => 'Keys are for your app\'s server. Call this from there, never from a '
                . 'web page, where anyone could copy the key.']);
        }
        $auth = (string) ($headers['authorization'] ?? '');
        if (!preg_match('/^Bearer (\S+)$/D', $auth, $m)) {
            $log->info($event, ['status' => 401, 'reason' => $auth === '' ? 'no key' : 'not a bearer key']);
            return self::answer(401, ['error' => 'Send your key in the header Authorization: Bearer <key>.'],
                ['WWW-Authenticate' => 'Bearer']);
        }
        $key = self::find($config->linksPath(), $m[1]);
        if ($key === null) {
            $log->info($event, ['status' => 401, 'reason' => 'unknown key']);
            return self::answer(401, ['error' => 'This key is not known or has been withdrawn.'],
                ['WWW-Authenticate' => 'Bearer error="invalid_token"']);
        }
        $log = Log::fromConfig($config)->with(['link' => $key['id']]);
        if (strlen($body) > self::MAX_BODY) {
            return self::answer(413, ['error' => 'The request is too long (at most ' . self::MAX_BODY . ' bytes).']);
        }
        $type = strtolower(trim(explode(';', (string) ($headers['content-type'] ?? ''), 2)[0]));
        if ($type !== 'application/json') {
            return self::answer(415, ['error' => 'Send JSON with Content-Type: application/json.']);
        }
        try {
            $in = json_decode($body, true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $in = null;
        }
        if (!is_array($in) || array_is_list($in)) {
            return self::answer(400, ['error' => 'Send a JSON object.']);
        }
        $input = $what === 'search' ? self::searchInput($in) : self::checkInput($in);
        if (is_string($input)) {
            return self::answer(400, ['error' => $input]);
        }

        $limits = new RateLimit($config->stateDir(), $config->maxCallsPerMinute(), $config->maxCallsPerDay(),
            $config->maxVoyageTokensPerDay(), $log, $clock,
            ['id' => $key['id'], 'calls_per_minute' => $key['calls_per_minute'], 'calls_per_day' => $key['calls_per_day'],
             'pool' => self::POOL, 'pool_share' => self::POOL_SHARE],
            $config->maxVoyageTokensPerPersonPerDay(), $config->maxLicensedPassagesPerPersonPerDay());
        $kept = $what === 'search'
            ? PublicSearch::kept($config, $input['author'] === '' ? $input['q'] : $input['q'] . "\0author=" . $input['author'],
                Mcp::version())
            : PublicCheck::kept($config, $input['quote'], $input['author'], Mcp::version());
        if ($kept !== null && ($answer = $kept->read()) !== null) {
            if (($refusal = self::take($limits, $clock)) !== null) {
                $log->info($event, ['status' => 429, 'limit' => $refusal[0]]);
                return self::answer(429, ['error' => $refusal[1], 'limit' => $refusal[0]], ['Retry-After' => (string) $refusal[2]]);
            }
            $log->info($event, ['status' => 200, 'kept' => true]);
            return self::answer(200, $what === 'search' ? self::searchOut($answer, []) : $answer);
        }

        $slot = PublicCheck::slot($config->stateDir(), 'api-key', self::SLOTS);
        if ($slot === null) {
            $log->info($event, ['status' => 429, 'limit' => 'busy']);
            return self::answer(429, ['error' => 'Busy with another request. Wait a few seconds, then try again.',
                'limit' => 'busy'], ['Retry-After' => '3']);
        }
        try {
            if (($refusal = self::take($limits, $clock)) !== null) {
                $log->info($event, ['status' => 429, 'limit' => $refusal[0]]);
                return self::answer(429, ['error' => $refusal[1], 'limit' => $refusal[0]], ['Retry-After' => (string) $refusal[2]]);
            }
            $started = microtime(true);
            $ctx = new Context($config, $limits, $log, $started + PublicSearch::SECONDS);
            try {
                $store = new Store($config->dataDir());
                $voyage = Voyage::forBuild($ctx, $store);
                if ($what === 'search') {
                    $search = new Search($store, $voyage, $ctx->deadline, $config->nprobe(), $log, $config->prefilterKeep(),
                        Search::EXACT_SCAN_MAX, $config->rerankCandidates(), $config->rerankDocChars());
                    $result = $search->best($input['q'], new Filters(author: $input['author'] !== '' ? $input['author'] : null),
                        PublicSearch::LIMIT);
                    $out = PublicSearch::json($result, $search->queryTokens($input['q']), $store);
                    $whole = $result->notes === [];
                    $fields = ['hits' => count($out['hits']), 'exact' => $out['exact'], 'method' => $result->method];
                } else {
                    $check = new Quote($store, $voyage, $ctx->deadline, $config->nprobe(), $log,
                        $config->rerankCandidates(), $config->rerankDocChars());
                    $result = $check->check($input['quote'], $input['author'] !== '' ? $input['author'] : null);
                    $bible = null;
                    try {
                        $bible = PublicCheck::bible($store, $input['quote']);
                    } catch (\Throwable $e) {   // the answer from the books stands without it
                        $log->error('api_check_bible_failed', ['error' => Text::logMessage($e)]);
                    }
                    if ($result->incomplete && $result->verdict === QuoteResult::NOT_FOUND && $bible === null) {
                        $log->info($event, ['status' => 503, 'limit' => 'time',
                            'ms' => (int) round((microtime(true) - $started) * 1000)]);
                        return self::answer(503, ['error' => 'The check took too long to finish, so it gives no answer. '
                            . 'Try again in a moment.', 'limit' => 'time'], ['Retry-After' => '10']);
                    }
                    $out = PublicCheck::json($result);
                    $out['bible'] = $bible;
                    $whole = !$result->incomplete;
                    $fields = ['verdict' => $out['verdict'], 'bible' => $bible !== null];
                }
            } catch (SearchInputException $e) {
                return self::answer(400, ['error' => $e->getMessage()]);
            } catch (StoreException $e) {
                $log->error('store_unavailable', ['tool' => $event, 'error' => Text::logMessage($e)]);
                return self::answer(503, ['error' => 'The library is not available right now. Try again later.'],
                    ['Retry-After' => '60']);
            } catch (\Throwable $e) {
                $log->error('tool_failed', ['tool' => $event, 'error' => Text::logMessage($e),
                    'at' => basename($e->getFile()) . ':' . $e->getLine()]);
                return self::answer(500, ['error' => 'A problem on the server. Try again in a moment.']);
            }
            $log->info($event, ['status' => 200] + $fields + ['ms' => (int) round((microtime(true) - $started) * 1000)]);
            if ($whole && ($what === 'check' || $out['hits'] !== [])) {
                $kept?->write($out);   // as the website keeps it: shared with the website's search box
            }
            return self::answer(200, $what === 'search' ? self::searchOut($out, $result->notes) : $out);
        } finally {
            fclose($slot);
        }
    }

    /**
     * The key with this value, or null.
     * @return array{id: string, sha256: string, calls_per_day: int, calls_per_minute: int}|null
     */
    public static function find(?string $path, string $value): ?array
    {
        if ($path === null || !preg_match(self::KEY_PATTERN, $value) || !is_file($path)) {
            return null;
        }
        $hash = hash('sha256', $value);
        $found = null;
        foreach (self::load($path) as $k) {
            if (hash_equals($k['sha256'], $hash)) {   // every entry compared, in constant time
                $found = $k;
            }
        }
        return $found;
    }

    /**
     * Every key in the file's "api_keys" list; [] (reason in PHP's error log) if the list is missing or unusable.
     * @return list<array{id: string, sha256: string, calls_per_day: int, calls_per_minute: int}>
     */
    public static function load(string $path): array
    {
        try {
            $size = @filesize($path);
            if ($size === false || $size > Links::MAX_BYTES) {
                throw new \RuntimeException("$path is unreadable or too large");
            }
            $data = json_decode((string) @file_get_contents($path), true, 8, JSON_THROW_ON_ERROR);
            $list = is_array($data) ? ($data['api_keys'] ?? []) : null;
            if (!is_array($list) || !array_is_list($list) || count($list) > Links::MAX_LINKS) {
                throw new \RuntimeException("$path: api_keys must be a list");
            }
            $keys = [];
            $seen = [];
            foreach ($list as $i => $e) {
                $id = is_array($e) ? ($e['id'] ?? null) : null;
                $sha = is_array($e) ? ($e['sha256'] ?? null) : null;
                $day = is_array($e) ? ($e['calls_per_day'] ?? null) : null;
                $min = is_array($e) ? ($e['calls_per_minute'] ?? null) : null;
                if (!is_string($id) || !preg_match('/^k[0-9a-f]{6,16}$/D', $id)
                    || !is_string($sha) || !preg_match('/^[0-9a-f]{64}$/D', $sha)
                    || !is_int($day) || $day < 1 || $day > 100_000 || !is_int($min) || $min < 1 || $min > 1_000) {
                    throw new \RuntimeException("$path: api key $i needs an id (k + 6-16 hex digits), a sha256 and "
                        . 'whole-number calls_per_day (1-100000) and calls_per_minute (1-1000)');
                }
                if (isset($seen[$id]) || isset($seen[$sha])) {
                    throw new \RuntimeException("$path: api key $i repeats an id or key");
                }
                $seen[$id] = $seen[$sha] = true;
                $keys[] = ['id' => $id, 'sha256' => $sha, 'calls_per_day' => $day, 'calls_per_minute' => $min];
            }
            return $keys;
        } catch (\Throwable $e) {
            error_log('col-library-connector: api keys refused: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * A search answer as a key gets it: HIT_FIELDS of each hit, the word-for-word count and note, and the search's own
     * notes (how an author name was matched, a search cut short).
     * @param list<string> $notes
     */
    private static function searchOut(array $out, array $notes): array
    {
        $hits = [];
        foreach ($out['hits'] ?? [] as $h) {
            $hits[] = array_intersect_key((array) $h, array_flip(self::HIT_FIELDS));
        }
        $answer = ['hits' => $hits, 'exact' => (int) ($out['exact'] ?? 0)];
        if (isset($out['note'])) {
            $answer['note'] = (string) $out['note'];
        }
        $answer['notes'] = array_values($notes);
        return $answer;
    }

    /** @return array{q: string, author: string}|string the input, or what is wrong with it */
    private static function searchInput(array $in): array|string
    {
        if (array_diff(array_keys($in), ['q', 'author']) !== []) {
            return 'Unknown field: send "q" and, if you like, "author".';
        }
        $q = is_string($in['q'] ?? null) ? trim((string) preg_replace('/[\p{Cc}\p{Cf}\s]+/u', ' ', $in['q'])) : '';
        if ($q === '') {
            return 'Send "q": a question, a topic or a line you remember.';
        }
        if (mb_strlen($q) > PublicSearch::MAX_CHARS) {
            return '"q" is too long (at most ' . PublicSearch::MAX_CHARS . ' characters).';
        }
        $author = self::author($in);
        return is_string($author) && !str_starts_with($author, '!') ? ['q' => $q, 'author' => $author] : substr((string) $author, 1);
    }

    /** @return array{quote: string, author: string}|string the input, or what is wrong with it */
    private static function checkInput(array $in): array|string
    {
        if (array_diff(array_keys($in), ['quote', 'author']) !== []) {
            return 'Unknown field: send "quote" and, if you like, "author".';
        }
        $quote = is_string($in['quote'] ?? null) ? trim((string) preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $in['quote'])) : '';
        if ($quote === '') {
            return 'Send "quote": the words to check.';
        }
        if (mb_strlen($quote) > Quote::MAX_CHARS) {
            return '"quote" is too long (at most ' . Quote::MAX_CHARS . ' characters).';
        }
        if (preg_match_all('/\.{3,}|…/u', $quote) > PublicCheck::MAX_GAPS) {
            return '"quote" has too many gaps ("..."): at most ' . PublicCheck::MAX_GAPS . '.';
        }
        $author = self::author($in);
        return is_string($author) && !str_starts_with($author, '!') ? ['quote' => $quote, 'author' => $author]
            : substr((string) $author, 1);
    }

    /** The optional "author", '' if none, or '!' + what is wrong with it. */
    private static function author(array $in): string
    {
        if (!array_key_exists('author', $in) || $in['author'] === null) {
            return '';
        }
        if (!is_string($in['author'])) {
            return '!"author" must be text.';
        }
        $a = trim((string) preg_replace('/[\p{Cc}\p{Cf}\s]+/u', ' ', $in['author']));
        return mb_strlen($a) > self::MAX_AUTHOR ? '!"author" is too long (at most ' . self::MAX_AUTHOR . ' characters).' : $a;
    }

    /**
     * Counts the call against the key, all keys together and the server; null if it may run, else [which limit, a
     * message, seconds to wait]. RateLimit's messages speak of links and tool calls; here they are keys and requests.
     * @return array{0: string, 1: string, 2: int}|null
     */
    private static function take(RateLimit $limits, ?\Closure $clock): ?array
    {
        $refusal = $limits->takeCall();
        if ($refusal === null) {
            return null;
        }
        $now = $clock !== null ? (int) $clock() : time();
        $minute = str_contains($refusal, 'per minute');
        $message = str_replace(['this link allows', 'open accounts together may make', 'tool calls'],
            ['this key allows', 'all keys together may make', 'requests'], $refusal);
        return [$minute ? 'minute' : 'day', $message, $minute ? 60 - $now % 60 : 86400 - $now % 86400];
    }

    private static function answer(int $status, array $data, array $extra = []): Response
    {
        return Response::json($status, Mcp::json($data), $extra);
    }
}
