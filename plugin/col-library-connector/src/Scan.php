<?php
/**
 * The page finder: POST /scan on the office server, called by the library's website when someone taps "See the page"
 * (and by the chat page view). Given an Internet Archive scan and the sentence shown, it says which page of the scan
 * holds the sentence and where its lines are: from the library's own copy of where every word sits on each scanned
 * page (scan_dir/<id>.scan, built on homebox from the archive's _djvu.xml files), so finding a page never waits on the
 * archive's search. The picture itself still comes from the archive.
 *
 * It answers with boxes only (no words), one per printed line of the sentence:
 *   {"leaf":179,"w":5312,"h":9393,"rot":270,"lines":[[l,t,r,b],...],"start":true,"end":true}
 * rot is 0, or for a page scanned sideways how far clockwise its picture must turn to read (IIIF rotation); w, h and
 * the boxes are of the page turned upright.
 * or 404 {"why":"not in our copy" | "not found" | "ambiguous" | "too long" | "too slow" | ...}, when the page should ask
 * the archive instead ("too long": a sentence over MAX_RUNS runs; "too slow": past MAX_SECONDS).
 *
 * Guards: only the website's origins (public_check_origins) and the chat page view's Claude sandbox
 * (claudeCardOrigin), POST with a small JSON body, the id checked against
 * the file names on disk, its own per-visitor and overall limits (apart from searches and checks: looking at pages
 * never uses up anyone's searches), two lookups at once, and a log line without the words.
 *
 * <id>.scan: one line of JSON {"v":1,"id":..,"text":[off,len],"pages":[[leaf,w,h,off,len,rot],...]} (offsets after
 * that line), then zlib blobs: the text (one line per page of the scan's words, each lowercased, long s as s, only
 * its letters and digits, split at hyphens and dashes; a word broken at a line's end is one word), and per page a
 * JSON list with one entry per word: [l,t,r,b,line] (a broken word also its second part's [l,t,r,b,line]).
 */

declare(strict_types=1);

namespace ColLibrary;

defined('ABSPATH') || exit;

final class Scan
{
    public const MAX_BODY = 4096;
    /** Lookups that may run at once (one takes ~0.05 s; PHP-FPM has 8 workers for everything). */
    public const SLOTS = 2;
    public const VISITOR_PER_MINUTE = 40;
    public const ALL_PER_MINUTE = 600;
    /** Words in a row the lookup searches for. */
    private const RUN = 5;
    /** The passage's words either side of the sentence that are used, at most. */
    private const CONTEXT = 12;
    private const MAX_FILE = 64 << 20;
    /**
     * Runs of words searched for one sentence, at most. Each run is looked for in the whole book's text, so a long
     * made-up sentence could keep a lookup busy for seconds. With the words either side this allows a sentence of about
     * 180 words (in a sample of 268,787 sentences from scanned works, 0.07% were longer); a longer one is left to the
     * archive's search, as when our copy can't say.
     */
    private const MAX_RUNS = 200;
    /** Seconds one lookup may take before it gives up and the page asks the archive (the website waits 4 s for us). */
    private const MAX_SECONDS = 2.0;

    /**
     * The chat page view's own origin in Claude: the sandbox Claude gives the card for this connector, as people add it
     * (https://HOST/mcp, signed in): https://{first 32 hex of sha256 of that URL}.claudemcpcontent.com, the same form
     * as Mcp::claudeDomain. Only that one origin; a null origin (any sandboxed page can send it) stays refused.
     */
    public static function claudeCardOrigin(string $host): string
    {
        if (!preg_match('/^[a-z0-9.-]+$/i', $host)) {
            return '';
        }
        return 'https://' . substr(hash('sha256', 'https://' . strtolower($host) . '/mcp'), 0, 32) . '.claudemcpcontent.com';
    }

    /** @param array<string,string> $headers */
    public static function response(string $method, array $headers, string $body, string $visitor,
                                    Config|string|null $config = null, ?\Closure $clock = null): Response
    {
        $headers = array_change_key_case($headers, CASE_LOWER);
        try {
            $config = $config instanceof Config ? $config : Config::load($config);
        } catch (\Throwable $e) {
            error_log('col-library-connector: ' . $e->getMessage());
            return Response::json(404, '{}');
        }
        $dir = $config->scanDir();
        if ($dir === null || !$config->publicSearch()) {
            return Response::json(404, '{}');
        }
        if (hash_equals(PublicCheck::smokeCode($config), (string) ($headers['x-library-smoke'] ?? ''))) {
            $visitor = PublicCheck::SMOKE;
        }
        $log = Log::fromConfig($config)->with(['link' => 'public']);
        $origin = Config::normalizeOrigin((string) ($headers['origin'] ?? ''));
        if ($origin === null || (!in_array($origin, $config->publicCheckOrigins(), true)
                && $origin !== self::claudeCardOrigin((string) ($headers['host'] ?? '')))) {
            $log->info('scan', ['status' => 403]);
            return PublicCheck::answer(403, ['error' => 'This answers only the library\'s own website.'], null);
        }
        $method = strtoupper($method);
        if ($method === 'OPTIONS') {
            return new Response(204, [
                'Access-Control-Allow-Origin' => $origin,
                'Access-Control-Allow-Methods' => 'POST',
                'Access-Control-Allow-Headers' => 'Content-Type',
                'Access-Control-Max-Age' => '86400',
                'Vary' => 'Origin',
            ], null);
        }
        if ($method !== 'POST') {
            return PublicCheck::answer(405, ['error' => 'Use POST.'], $origin, ['Allow' => 'POST, OPTIONS']);
        }
        if (strlen($body) > self::MAX_BODY) {
            return PublicCheck::answer(413, ['error' => 'That is too long.'], $origin);
        }
        $type = strtolower(trim(explode(';', (string) ($headers['content-type'] ?? ''), 2)[0]));
        if (!in_array($type, ['text/plain', 'application/json'], true)) {
            return PublicCheck::answer(415, ['error' => 'Send JSON.'], $origin);
        }
        try {
            $in = json_decode($body, true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $in = null;
        }
        $id = is_array($in) && is_string($in['id'] ?? null) ? $in['id'] : '';
        $ok = is_array($in) && array_diff(array_keys($in), ['id', 'w', 'b', 'a']) === []
            && preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,150}$/D', $id) === 1
            && is_string($in['w'] ?? null) && trim($in['w']) !== ''
            && (!isset($in['b']) || is_string($in['b'])) && (!isset($in['a']) || is_string($in['a']));
        if (!$ok) {
            return PublicCheck::answer(400, ['error' => 'Give the scan (id) and the sentence (w).'], $origin);
        }
        $file = "$dir/$id.scan";
        if (!is_file($file)) {
            $log->info('scan', ['status' => 404, 'why' => 'not in our copy']);
            return PublicCheck::answer(404, ['why' => 'not in our copy'], $origin);
        }

        $now = $clock !== null ? (int) $clock() : time();
        $limits = new RateLimit($config->stateDir(), $config->maxCallsPerMinute(), $config->maxCallsPerDay(),
            $config->maxVoyageTokensPerDay(), $log, $clock);
        $refusal = $limits->takeScan(PublicCheck::visitorCode($visitor, $config, $now), self::VISITOR_PER_MINUTE,
            self::ALL_PER_MINUTE);
        if ($refusal !== null) {
            $log->info('scan', ['status' => 429, 'limit' => $refusal[0]]);
            return PublicCheck::answer(429, ['error' => $refusal[1], 'limit' => $refusal[0]], $origin,
                ['Retry-After' => (string) $refusal[2]]);
        }
        $slot = PublicCheck::slot($config->stateDir(), 'scan', self::SLOTS);
        if ($slot === null) {
            $log->info('scan', ['status' => 429, 'limit' => 'busy']);
            return PublicCheck::answer(429, ['error' => 'Busy right now. Try again in a few seconds.', 'limit' => 'busy'],
                $origin, ['Retry-After' => '3']);
        }
        try {
            $started = microtime(true);
            $out = self::lookup($file, mb_substr($in['w'], 0, 1500), mb_substr((string) ($in['b'] ?? ''), -400),
                mb_substr((string) ($in['a'] ?? ''), 0, 400));
            $ms = (int) round((microtime(true) - $started) * 1000);
            if (isset($out['why'])) {
                $log->info('scan', ['status' => 404, 'why' => $out['why'], 'ms' => $ms]);
                return PublicCheck::answer(404, $out, $origin);
            }
            $log->info('scan', ['status' => 200, 'lines' => count($out['lines']), 'ms' => $ms]);
            return PublicCheck::answer(200, $out, $origin, ['Cache-Control' => 'private, max-age=86400']);
        } catch (\Throwable $e) {
            $log->error('scan_failed', ['error' => Text::logMessage($e)]);
            return PublicCheck::answer(404, ['why' => 'failed'], $origin);
        } finally {
            flock($slot, LOCK_UN);
            fclose($slot);
        }
    }

    /** The search words of a text (the same way as the scan files are built). @return list<string> */
    public static function words(string $s): array
    {
        $out = [];
        foreach (preg_split('/[\s\p{Z}\x{2010}-\x{2015}-]+/u', $s) ?: [] as $w) {
            $w = (string) preg_replace('/[^\p{L}\p{N}]+/u', '', str_replace("\u{17F}", 's', mb_strtolower($w)));
            if ($w !== '') {
                $out[] = $w;
            }
        }
        return $out;
    }

    /**
     * Where $sentence is printed in the scan file $file: its page and one box per printed line, or ['why' => ...].
     * $before and $after are the passage's words either side of it, to tell its place from the same words elsewhere.
     * @return array<string,mixed>
     */
    public static function lookup(string $file, string $sentence, string $before = '', string $after = '',
                                  float $seconds = self::MAX_SECONDS): array
    {
        $until = microtime(true) + $seconds;
        $S = self::words($sentence);
        $B = array_slice(self::words($before), -self::CONTEXT);
        $A = array_slice(self::words($after), 0, self::CONTEXT);
        $C = array_merge($B, $S, $A);
        $k = min(self::RUN, count($C));
        if ($S === [] || $k < 3) {
            return ['why' => 'too short'];
        }
        if (count($C) - $k + 1 > self::MAX_RUNS) {
            return ['why' => 'too long'];
        }
        $f = @fopen($file, 'rb');
        if ($f === false || filesize($file) > self::MAX_FILE) {
            return ['why' => 'not in our copy'];
        }
        try {
            $head = json_decode((string) fgets($f, 1 << 21), true, 6, JSON_THROW_ON_ERROR);
            $base = ftell($f);
            fseek($f, $base + (int) $head['text'][0]);
            $text = gzuncompress((string) fread($f, (int) $head['text'][1]));
            if (!is_string($text)) {
                return ['why' => 'not in our copy'];
            }
            // " w w w \n w w \n ... ": every word between spaces, pages apart.
            $pages = explode("\n", $text);
            $hay = ' ' . implode(" \n ", $pages) . ' ';
            $starts = [];
            $at = 1;
            foreach ($pages as $p) {
                $starts[] = $at;
                $at += strlen($p) + 3;
            }
            $lenB = count($B);
            $lenS = count($S);
            $votes = [];   // "page:start" => [runs in the sentence itself, all runs]
            $occ = [];
            for ($j = 0; $j + $k <= count($C); $j++) {
                if (microtime(true) > $until) {
                    return ['why' => 'too slow'];
                }
                $needle = ' ' . implode(' ', array_slice($C, $j, $k)) . ' ';
                $touches = $j < $lenB + $lenS && $j + $k > $lenB;
                for ($pos = strpos($hay, $needle); $pos !== false && count($occ) < 5000; $pos = strpos($hay, $needle, $pos + 1)) {
                    $p = self::pageAt($starts, $pos + 1);
                    $t = $pos + 1 > $starts[$p] ? substr_count($hay, ' ', $starts[$p], $pos - $starts[$p] + 1) : 0;
                    $st = $t - ($j - $lenB);
                    $occ[] = [$p, $t, $j];
                    $v = $votes["$p:$st"] ?? [0, 0];
                    $votes["$p:$st"] = [$v[0] + ($touches ? 1 : 0), $v[1] + 1];
                }
            }
            // Starts a word or two apart (the scan read a word more or less) count together.
            $best = [];
            foreach ($votes as $key => $v) {
                [$p, $st] = array_map('intval', explode(':', (string) $key));
                $tot = [0, 0];
                for ($d = -2; $d <= 2; $d++) {
                    $w = $votes[$p . ':' . ($st + $d)] ?? null;
                    if ($w !== null) {
                        $tot[0] += $w[0];
                        $tot[1] += $w[1];
                    }
                }
                if ($tot[0] > 0) {   // at least one run of the sentence's own words
                    $best[] = [$tot[1], $tot[0], $v[1], $p, $st];
                }
            }
            if ($best === []) {
                return ['why' => 'not found'];
            }
            rsort($best);
            $top = $best[0];
            if ($top[0] < 2 && count($C) - $k + 1 >= 3) {
                return ['why' => 'not found'];   // one phrase alone, where more could match: not proof (another volume)
            }
            $size = fn (int $q): int => $pages[$q] === '' ? 0 : substr_count($pages[$q], ' ') + 1;
            foreach (array_slice($best, 1) as $b) {
                // The same sentence going on over the page turn (a running head or page number between: a few words).
                $turn = ($b[3] === $top[3] + 1 && abs($b[4] - ($top[4] - $size($top[3]))) <= 25)
                    || ($b[3] === $top[3] - 1 && abs($b[4] - ($top[4] + $size($b[3]))) <= 25);
                if (($b[3] !== $top[3] || abs($b[4] - $top[4]) > 2) && $b[0] >= $top[0] && !$turn) {
                    return ['why' => 'ambiguous'];
                }
            }
            [$p, $st] = [$top[3], $top[4]];
            // The sentence's ends, from the runs found nearest each.
            $first = $last = null;
            foreach ($occ as $o) {
                if ($o[0] === $p && abs($o[1] - ($o[2] - $lenB) - $st) <= 3) {
                    $first = $first === null || $o[2] < $first[2] ? $o : $first;
                    $last = $last === null || $o[2] > $last[2] ? $o : $last;
                }
            }
            $st = $first[1] - ($first[2] - $lenB);
            $en = $last[1] + ($lenB + $lenS - 1 - $last[2]);
            $n = $size($p);
            // A sentence that runs on from the page before (or over to the next) is marked from the first word found
            // on this page (to the last), not from where its start would be counted back to: that is the running head.
            $from = max(0, $st >= 0 ? $st : $first[1]);
            $to = min($n - 1, $en <= $n - 1 ? $en : $last[1] + $k - 1);
            [$leaf, $w, $h, $off, $len] = $head['pages'][$p];
            $rot = (int) ($head['pages'][$p][5] ?? 0);
            fseek($f, $base + (int) $off);
            $boxes = json_decode((string) gzuncompress((string) fread($f, (int) $len)), true, 4, JSON_THROW_ON_ERROR);
            $parts = [];
            for ($i = $from; $i <= $to; $i++) {
                $bx = $boxes[$i];
                array_push($parts, ...(count($bx) >= 10 ? [array_slice($bx, 0, 5), array_slice($bx, 5, 5)] : [array_slice($bx, 0, 5)]));
            }
            $hs = array_map(fn ($q) => $q[3] - $q[1], $parts);
            sort($hs);
            $tall = $hs === [] ? 0 : $hs[intdiv(count($hs), 2)] * 3;
            $lines = [];
            foreach ($parts as [$l, $t, $r, $b, $ln]) {
                if ($b - $t > $tall) {
                    continue;   // a box many lines tall (a border or picture read as a word)
                }
                $L = $lines[$ln] ?? null;
                $lines[$ln] = $L === null ? [$l, $t, $r, $b] : [min($L[0], $l), min($L[1], $t), max($L[2], $r), max($L[3], $b)];
            }
            if ($lines === []) {
                return ['why' => 'not found'];
            }
            ksort($lines);
            return ['leaf' => (int) $leaf, 'w' => (int) $w, 'h' => (int) $h, 'rot' => $rot, 'lines' => array_values($lines),
                'start' => $st >= 0, 'end' => $en <= $n - 1];
        } catch (\JsonException | \ValueError | \TypeError) {
            return ['why' => 'not in our copy'];
        } finally {
            fclose($f);
        }
    }

    /** @param list<int> $starts */
    private static function pageAt(array $starts, int $pos): int
    {
        $lo = 0;
        $hi = count($starts) - 1;
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi + 1, 2);
            if ($starts[$mid] <= $pos) {
                $lo = $mid;
            } else {
                $hi = $mid - 1;
            }
        }
        return $lo;
    }
}
