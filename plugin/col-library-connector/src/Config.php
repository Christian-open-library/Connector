<?php
/**
 * Server config: a PHP file outside the web root that returns an array (PLUGIN-SPEC.md, "Server
 * config"; documented in deploy/server-config.example.php). Loaded once per request.
 */

namespace ColLibrary;

defined('ABSPATH') || exit;

/** Missing or invalid config. The message is safe to log (it never contains key values). */
final class ConfigException extends \RuntimeException
{
}

final class Config
{
    public const DEFAULT_ORIGINS = ['https://claude.ai', 'https://claude.com', 'https://www.claude.ai', 'https://chatgpt.com', 'https://chat.openai.com', 'https://gemini.google.com', 'https://copilot.microsoft.com', 'https://chat.mistral.ai'];
    public const LOG_LEVELS = ['off', 'info', 'debug'];
    /** Websites whose pages may call the public quotation checker (PublicCheck) from a browser. */
    public const PUBLIC_CHECK_ORIGINS = ['https://christianopenlibrary.org', 'https://www.christianopenlibrary.org'];

    /** Values used when a key is absent. data_dir and state_dir default relative to the file. */
    private const DEFAULTS = [
        'voyage_api_key'            => '',
        'embed_model'               => 'voyage-4-lite',
        'embed_dims'                => 512,
        'rerank_model'              => 'rerank-3',
        'nprobe'                    => 32,
        'max_calls_per_minute'      => 120,
        'max_calls_per_day'         => 10000,
        'max_voyage_tokens_per_day' => 15_000_000,
        // One person's daily re-ranking allowance (RateLimit; at most a fifth of the line above).
        'max_voyage_tokens_per_person_per_day' => 3_000_000,   // RateLimit::PERSON_VOYAGE_DEFAULT
        // Passages of documents used by permission (the licensed shelf) one person may be given per UTC day (Licensed).
        'max_licensed_passages_per_person_per_day' => 100,
        // Passages read_passage, exact-mode search_library, find_scripture_citations, find_quotations_of, trace_phrase and
        // show_page may give one person (account or personal link) in full
        // per UTC day (RateLimit::readRefusal and countRead).
        // 2,000 = a signed-in account's 500 calls a day x read_passage's default 4 passages (1 before, the passage,
        // 2 after), so ordinary use stays under it; reading whole books 20 or 21 passages at a time doesn't (2026-11-19).
        // The same number again, on a count of its own, for the passages normal searches inside one book or a few give
        // (RateLimit::READ_FEW, 2026-12-24); the line below holds for those too.
        'max_read_passages_per_person_per_day' => 2000,
        // The same passages for everyone together per UTC day (RateLimit::readRefusal): past it, until 00:00 UTC, only accounts that have
        // read under RateLimit::READ_LIGHT (300) passages today, licensed apps and the owner's unlimited account may read
        // in full, so ordinary readers never meet it even if nobody raises it in time. A crowd of accounts each staying under its
        // own limit is stopped here on its first day. 50,000 = 6.5x the busiest day so far (7,722 on 2026-12-12); at this
        // ceiling a full copy (8.68M passages) would take ~174 days. Raise it as the library grows (deploy/reading.py
        // alerts when a day passes READ_ALL_WARN of it). Added 2026-12-15 (copy audit, Matt: "do what you think is best").
        'max_read_passages_per_day' => 50_000,
        // Passages sent to the reranker per search, and characters of each (Search). These set what a
        // search costs: about rerank_candidates x rerank_doc_chars / 3.7 tokens (50 x 800: ~10,700, measured 2026-11-13).
        // 50 -> 75 on 2026-12-15 (stage 4a, 28,462 works): the 4,807 added books pushed known answers (Justin's
        // First Apology, Julian of Norwich 1901) out of the first 50; on the 88 questions in-process, 74/80 at 50
        // and 77/82 at 75 (the build before them: 78/82 at 50). Voyage tokens per search x1.52.
        'rerank_candidates'         => 75,
        'rerank_doc_chars'          => 800,
        // Share of the meaning search's rows scored exactly (Search::signShortlist): the rest are passed over by their
        // sign pattern first. 1 = score every row. 0.1 since 2026-12-16 (Search::signShortlist has the measurements).
        'vector_prefilter_keep'     => 0.1,
        // The public quotation checker (PublicCheck, POST /check): off since 2026-11-16, when the website's library
        // search replaced it (the code stays for now). The pages that may call the public routes, and their limits per
        // visitor and for everyone together (their own counters, apart from the signed-in limits above), shared by
        // the checker and the search.
        'public_check'                       => false,
        'public_check_origins'               => self::PUBLIC_CHECK_ORIGINS,
        'public_check_visitor_per_minute'    => 6,
        'public_check_visitor_per_day'       => 60,
        'public_check_per_minute'            => 60,
        'public_check_per_day'               => 10000,
        // Hours an answer is kept (encrypted with a key made from the words checked), so a shared link opened by many
        // people is checked once. 0: never kept.
        'public_check_cache_hours'           => 24,
        // The public library search on the website (PublicSearch): on or off. It answers the same pages and shares the
        // checker's limits above (public_check_*); its re-ranking has its own daily allowance, apart from everyone
        // else's (past it, searches still answer, in keyword + meaning order). One search re-ranks ~10,700 tokens.
        // Like any one person's allowance it is capped at a fifth of max_voyage_tokens_per_day (RateLimit::
        // LINK_VOYAGE_DIVISOR): with 15M a day, at most 3M; the office server's 100M (limits.sh growth, 2026-12-08)
        // allows 20M. 15M is ~1,400 re-ranked searches, at most ~75 cents a day (raised from 3M on 2026-12-08, Matt's go,
        // as X followers grew; totals above raised from 30/min and 3,000/day the same day).
        'public_search'                      => true,
        'public_search_voyage_tokens_per_day' => 15_000_000,
        // One visitor's searches a minute (12 since 2026-12-21: narrowing a search on the Browse page asks again), and a
        // day inside any one book (RateLimit::takeBook): at 8 excerpts of 460 characters, 10 show at most ~37,000
        // characters of it, so no book can be read out through the search box.
        'public_search_visitor_per_minute'   => 12,
        'public_search_book_per_day'         => 10,
        'allowed_origins'           => self::DEFAULT_ORIGINS,
        'log_level'                 => 'off',
        'log_queries'               => false,
        'voyage_fake'               => false,
    ];

    /** Integer keys and their allowed ranges. */
    private const INT_RANGES = [
        'embed_dims'                => [1, 4096],
        'nprobe'                    => [1, 65536],
        'max_calls_per_minute'      => [1, 1_000_000],
        'max_calls_per_day'         => [1, 1_000_000_000],
        'max_voyage_tokens_per_day' => [0, 1_000_000_000_000],
        'max_voyage_tokens_per_person_per_day' => [1, 1_000_000_000_000],
        'max_licensed_passages_per_person_per_day' => [0, 1_000_000],
        'max_read_passages_per_person_per_day' => [0, 100_000_000],
        'max_read_passages_per_day' => [1, 1_000_000_000],
        'rerank_candidates'         => [2, 1000],
        'rerank_doc_chars'          => [200, 20000],
        'public_check_visitor_per_minute' => [0, 10_000],
        'public_check_visitor_per_day'    => [0, 1_000_000],
        'public_check_per_minute'         => [0, 100_000],
        'public_check_per_day'            => [0, 10_000_000],
        'public_check_cache_hours'        => [0, 168],
        'public_search_voyage_tokens_per_day' => [1, 1_000_000_000_000],
        'public_search_visitor_per_minute' => [0, 10_000],
        'public_search_book_per_day'       => [0, 1_000_000],
    ];

    private function __construct(private readonly array $values, private readonly string $path)
    {
    }

    /**
     * Where the config file is: the COL_LIBRARY_CONFIG constant (wp-config.php) if defined, else
     * <home>/col-library/config.php for the user PHP runs as. The home directory comes from posix,
     * else $HOME, else the parent of the WordPress root (PHP-FPM often clears $HOME; managed WordPress hosts
     * keep the site in <home>/<domain>/, and deploy/deploy.sh defines COL_LIBRARY_CONFIG when the
     * layout differs). Null if no home directory is known.
     */
    public static function defaultPath(): ?string
    {
        if (defined('COL_LIBRARY_CONFIG')) {
            return (string) constant('COL_LIBRARY_CONFIG');
        }
        $home = null;
        if (function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
            $pw = posix_getpwuid(posix_geteuid());
            if (is_array($pw) && is_string($pw['dir'] ?? null) && $pw['dir'] !== '') {
                $home = $pw['dir'];
            }
        }
        if ($home === null) {
            $env = getenv('HOME');
            $home = is_string($env) && $env !== '' ? $env : null;
        }
        if ($home === null && defined('ABSPATH')) {
            $parent = dirname(rtrim((string) constant('ABSPATH'), '/'));
            $home = str_starts_with($parent, '/') && $parent !== '/' ? $parent : null;
        }
        return $home === null ? null : rtrim($home, '/') . '/col-library/config.php';
    }

    /** Reads and validates the config file. @throws ConfigException */
    public static function load(?string $path = null): self
    {
        $path ??= self::defaultPath();
        if ($path === null || $path === '') {
            throw new ConfigException('config path unknown: COL_LIBRARY_CONFIG is not defined and there is no home directory');
        }
        if (!is_file($path) || !is_readable($path)) {
            throw new ConfigException("config file missing or unreadable: $path");
        }
        if (function_exists('opcache_invalidate')) {
            // An edited file (a rotated url_key) takes effect at once, whatever OPcache's
            // revalidation settings are.
            @opcache_invalidate($path, true);
        }
        try {
            // A static closure, so the file sees no variables from this scope.
            $values = (static fn (string $file): mixed => include $file)($path);
        } catch (\Throwable $e) {
            throw new ConfigException("config file failed to load: $path: " . get_class($e) . ' on line ' . $e->getLine());
        }
        if (!is_array($values)) {
            throw new ConfigException("config file does not return an array: $path");
        }
        return self::fromArray($values, $path);
    }

    /**
     * Validates config values (as returned by the file) and fills in defaults.
     * @throws ConfigException listing every problem found
     */
    public static function fromArray(array $values, string $path = ''): self
    {
        $errors = [];
        $v = $values + self::DEFAULTS;
        $base = $path !== '' ? dirname($path) : '';

        $key = $values['url_key'] ?? null;
        if (!is_string($key) || !preg_match('/^[A-Za-z0-9_-]{43,128}$/D', $key)) {
            $errors[] = 'url_key must be a string of 43 to 128 characters from A-Z a-z 0-9 _ -';
        }
        foreach (['voyage_api_key', 'embed_model', 'rerank_model'] as $k) {
            if (!is_string($v[$k])) {
                $errors[] = "$k must be a string";
            }
        }
        foreach (['embed_model', 'rerank_model'] as $k) {
            if (is_string($v[$k]) && $v[$k] === '') {
                $errors[] = "$k must not be empty";
            }
        }
        foreach (['data_dir' => 'current', 'state_dir' => ''] as $k => $sub) {
            if (!array_key_exists($k, $values)) {
                if ($base === '') {
                    $errors[] = "$k is required";
                    continue;
                }
                $v[$k] = $sub === '' ? $base : "$base/$sub";
            }
            if (!is_string($v[$k]) || !str_starts_with($v[$k], '/') || str_contains($v[$k], "\0")) {
                $errors[] = "$k must be an absolute path";
            } else {
                $v[$k] = rtrim($v[$k], '/') ?: '/';
            }
        }
        if (array_key_exists('links_file', $values)) {
            $l = $values['links_file'];
            if (!is_string($l) || !str_starts_with($l, '/') || str_contains($l, "\0")) {
                $errors[] = 'links_file must be an absolute path';
            }
        }
        if (array_key_exists('scan_dir', $values)) {
            $d = $values['scan_dir'];
            if ($d !== null && (!is_string($d) || !str_starts_with($d, '/') || str_contains($d, "\0"))) {
                $errors[] = 'scan_dir must be an absolute path or null';
            } elseif ($d !== null) {
                $v['scan_dir'] = rtrim($d, '/') ?: '/';
            }
        } elseif ($base !== '') {
            $v['scan_dir'] = dirname($base) . '/scan';   // beside the config's folder: /srv/library/scan on the office server
        }
        if (array_key_exists('wp_root', $values)) {
            $r = $values['wp_root'];
            if (!is_string($r) || !str_starts_with($r, '/') || str_contains($r, "\0")) {
                $errors[] = 'wp_root must be an absolute path';
            } else {
                $v['wp_root'] = rtrim($r, '/') ?: '/';
            }
        }
        foreach (self::INT_RANGES as $k => [$min, $max]) {
            if (!is_int($v[$k]) || $v[$k] < $min || $v[$k] > $max) {
                $errors[] = "$k must be an integer from $min to $max";
            }
        }
        $origins = $v['public_check_origins'];
        if (!is_array($origins) || !array_is_list($origins)) {
            $errors[] = 'public_check_origins must be a list of origins such as https://christianopenlibrary.org';
        } else {
            $normalized = [];
            foreach ($origins as $o) {
                $n = is_string($o) ? self::normalizeOrigin($o) : null;
                if ($n === null) {
                    $errors[] = 'public_check_origins entries must look like https://host or https://host:port';
                    break;
                }
                $normalized[] = $n;
            }
            $v['public_check_origins'] = $normalized;
        }
        foreach (['log_queries', 'voyage_fake', 'public_check', 'public_search'] as $k) {
            // Strictly a bool: voyage_fake must never switch on by accident (e.g. from "0").
            if (!is_bool($v[$k])) {
                $errors[] = "$k must be true or false";
            }
        }
        $keep = $v['vector_prefilter_keep'];
        if (!(is_float($keep) || is_int($keep)) || $keep <= 0 || $keep > 1) {
            $errors[] = 'vector_prefilter_keep must be a number above 0 and at most 1';
        }
        if (!in_array($v['log_level'], self::LOG_LEVELS, true)) {
            $errors[] = "log_level must be one of: " . implode(', ', self::LOG_LEVELS);
        }
        $origins = $v['allowed_origins'];
        if (!is_array($origins) || !array_is_list($origins)) {
            $errors[] = 'allowed_origins must be a list of origins such as https://claude.ai';
        } else {
            $normalized = [];
            foreach ($origins as $o) {
                $n = is_string($o) ? self::normalizeOrigin($o) : null;
                if ($n === null) {
                    $errors[] = 'allowed_origins entries must look like https://host or https://host:port';
                    break;
                }
                $normalized[] = $n;
            }
            $v['allowed_origins'] = $normalized;
        }

        if ($errors) {
            throw new ConfigException('invalid config' . ($path !== '' ? " ($path)" : '') . ': ' . implode('; ', $errors));
        }
        return new self($v, $path);
    }

    /**
     * Canonical form of an Origin value for comparison: lower-case scheme and host, no trailing
     * slash, no default port. Null if it is not an http(s) origin (e.g. "null" or a full URL).
     */
    public static function normalizeOrigin(string $origin): ?string
    {
        $o = strtolower(trim($origin));
        $o = rtrim($o, '/');   // one report saw "https://claude.ai/"
        if (!preg_match('#^(https?)://([a-z0-9.-]+|\[[0-9a-f:.]+\])(?::(\d{1,5}))?$#D', $o, $m)) {
            return null;
        }
        $port = $m[3] ?? '';
        if (($m[1] === 'https' && $port === '443') || ($m[1] === 'http' && $port === '80')) {
            $port = '';
        }
        return $m[1] . '://' . $m[2] . ($port !== '' ? ":$port" : '');
    }

    /**
     * True if absolute path $path is $root or inside it, after resolving "." and ".." and the
     * symlinks of the part that exists. Used to refuse data and state directories in the web root.
     */
    public static function isInside(string $path, string $root): bool
    {
        $p = self::resolve($path);
        $r = rtrim(self::resolve($root), '/');
        return $r === '' || $p === $r || str_starts_with($p, $r . '/');
    }

    private static function resolve(string $path): string
    {
        $parts = [];
        foreach (explode('/', $path) as $seg) {
            if ($seg === '..') {
                array_pop($parts);
            } elseif ($seg !== '' && $seg !== '.') {
                $parts[] = $seg;
            }
        }
        // The longest existing prefix goes through realpath (symlinks); the rest is appended.
        $missing = [];
        while (($real = realpath('/' . implode('/', $parts))) === false && $parts !== []) {
            array_unshift($missing, array_pop($parts));
        }
        return rtrim((string) $real, '/') . ($missing !== [] ? '/' . implode('/', $missing) : '');
    }

    public function path(): string
    {
        return $this->path;
    }

    public function urlKey(): string
    {
        return $this->values['url_key'];
    }

    /** The personal-links file (links_file, else links.json next to the config file); null if neither is known. */
    public function linksPath(): ?string
    {
        if (isset($this->values['links_file'])) {
            return $this->values['links_file'];
        }
        return $this->path !== '' ? dirname($this->path) . '/links.json' : null;
    }

    public function voyageKey(): string
    {
        return $this->values['voyage_api_key'];
    }

    public function dataDir(): string
    {
        return $this->values['data_dir'];
    }

    public function stateDir(): string
    {
        return $this->values['state_dir'];
    }

    /**
     * The page finder's copy of where the words sit on each scanned page (scan_dir; by default scan/ beside the
     * config's folder), or null when there is none: the website then asks the Internet Archive itself (Scan).
     */
    public function scanDir(): ?string
    {
        $d = $this->values['scan_dir'] ?? null;
        return is_string($d) && is_dir($d) ? $d : null;
    }

    /** The WordPress root allowed to serve the endpoint (wp_root; written by deploy.sh), or null. */
    public function wpRoot(): ?string
    {
        return $this->values['wp_root'] ?? null;
    }

    /** True if two absolute paths name the same place (after "..", "." and symlinks). */
    public static function samePath(string $a, string $b): bool
    {
        return rtrim(self::resolve($a), '/') === rtrim(self::resolve($b), '/');
    }

    public function embedModel(): string
    {
        return $this->values['embed_model'];
    }

    public function embedDims(): int
    {
        return $this->values['embed_dims'];
    }

    public function rerankModel(): string
    {
        return $this->values['rerank_model'];
    }

    public function nprobe(): int
    {
        return $this->values['nprobe'];
    }

    public function maxCallsPerMinute(): int
    {
        return $this->values['max_calls_per_minute'];
    }

    public function maxCallsPerDay(): int
    {
        return $this->values['max_calls_per_day'];
    }

    public function maxVoyageTokensPerDay(): int
    {
        return $this->values['max_voyage_tokens_per_day'];
    }

    public function maxVoyageTokensPerPersonPerDay(): int
    {
        return $this->values['max_voyage_tokens_per_person_per_day'];
    }

    public function maxLicensedPassagesPerPersonPerDay(): int
    {
        return $this->values['max_licensed_passages_per_person_per_day'];
    }

    public function maxReadPassagesPerPersonPerDay(): int
    {
        return $this->values['max_read_passages_per_person_per_day'];
    }

    public function maxReadPassagesPerDay(): int
    {
        return $this->values['max_read_passages_per_day'];
    }

    /** Config vector_prefilter_keep: above 0, at most 1 (checked when the file is read). */
    public function prefilterKeep(): float
    {
        return (float) $this->values['vector_prefilter_keep'];
    }

    public function rerankCandidates(): int
    {
        return $this->values['rerank_candidates'];
    }

    public function rerankDocChars(): int
    {
        return $this->values['rerank_doc_chars'];
    }

    /** @return list<string> normalized origins (see normalizeOrigin) */
    public function allowedOrigins(): array
    {
        return $this->values['allowed_origins'];
    }

    /** True only if the config file sets 'public_check' => true: the retired public quotation checker answers. */
    public function publicCheck(): bool
    {
        return $this->values['public_check'];
    }

    /** @return list<string> normalized origins of the pages that may call the public checker */
    public function publicCheckOrigins(): array
    {
        return $this->values['public_check_origins'];
    }

    /** @return array{visitor_minute: int, visitor_day: int, minute: int, day: int} the public checker's limits */
    public function publicCheckLimits(): array
    {
        return [
            'visitor_minute' => $this->values['public_check_visitor_per_minute'],
            'visitor_day' => $this->values['public_check_visitor_per_day'],
            'minute' => $this->values['public_check_per_minute'],
            'day' => $this->values['public_check_per_day'],
        ];
    }

    /** True unless the config file sets 'public_search' => false: the website's library search answers. */
    public function publicSearch(): bool
    {
        return $this->values['public_search'];
    }

    /** @return array{visitor_minute: int, visitor_day: int, minute: int, day: int} the website search's limits: the checker's, with its own a minute */
    public function publicSearchLimits(): array
    {
        return ['visitor_minute' => $this->values['public_search_visitor_per_minute']] + $this->publicCheckLimits();
    }

    /** Searches one visitor may make inside any one book per UTC day. */
    public function publicSearchBookPerDay(): int
    {
        return $this->values['public_search_book_per_day'];
    }

    /** Re-ranking tokens per UTC day for all public searches together (RateLimit counts them as one person). */
    public function publicSearchVoyageTokensPerDay(): int
    {
        return $this->values['public_search_voyage_tokens_per_day'];
    }

    /** Hours the public checker keeps an answer for a repeat of the same check (0: none). */
    public function publicCheckCacheHours(): int
    {
        return $this->values['public_check_cache_hours'];
    }

    public function logLevel(): string
    {
        return $this->values['log_level'];
    }

    public function logQueries(): bool
    {
        return $this->values['log_queries'];
    }

    /** True only when the config file sets 'voyage_fake' => true (local tests). */
    public function voyageFake(): bool
    {
        return $this->values['voyage_fake'] === true;
    }

    /** Any config value (validated, defaults applied); unknown keys are returned as written. */
    public function get(string $key, mixed $default = null): mixed
    {
        return array_key_exists($key, $this->values) ? $this->values[$key] : $default;
    }

    /** @return list<string> secret values that must never appear in logs or responses */
    public function secrets(): array
    {
        return array_values(array_filter([$this->urlKey(), $this->voyageKey()], fn ($s) => $s !== ''));
    }
}
