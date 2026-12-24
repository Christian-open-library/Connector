<?php
/**
 * Per-request context handed to the tools, and the exception Tools::call throws for unknown tools.
 * Shared interface between the protocol layer (Http/Mcp) and the tools layer; see PLUGIN-SPEC.md.
 */

namespace ColLibrary;

defined('ABSPATH') || exit;

final class Context
{
    public function __construct(
        public readonly Config $config,
        public readonly RateLimit $limits,
        public readonly Log $log,
        public readonly float $deadline,   // microtime(true) by which the tool must finish
        public readonly bool $owner = false,   // the request came with the owner's url_key (Http::process)
        public readonly bool $preview = false,   // a signed-in account on homebox's "preview" list (OAuth::principal)
        bool $views = false,
        public readonly bool $app = false,   // a licensed app's address (Links app_links): Store::hideForApps
        /** @var list<int> works taken out for this app by hand (its address's hide_work_ids) */
        public readonly array $appHidden = [],
        public readonly bool $gift = false,   // a gift link (Links gift_links): Store::hideForGiftLinks
    ) {
        $this->views = $views || $preview;
    }

    /**
     * Whether this request gets the page view (show_page and its page): always for a preview account, else only
     * when Mcp has found the app can show it (Mcp::showsViews) and the page view is on for everyone.
     */
    public readonly bool $views;

    /** The same context with the page view on. */
    public function withViews(): self
    {
        return new self($this->config, $this->limits, $this->log, $this->deadline, $this->owner, $this->preview, true,
            $this->app, $this->appHidden, $this->gift);
    }

    /** Whether this request is told of "Send to my e-reader" (ereader/README.md): never by a paid app's address or a gift link, since
     *  sending is never sold or tied to a gift. */
    public function eReader(): bool
    {
        return !$this->app && !$this->gift;
    }

    /** The build, with the works a licensed app or a gift link may not see left out when this request comes from one. */
    public function store(): Store
    {
        $store = new Store($this->config->dataDir());
        return $this->app ? $store->hideForApps($this->appHidden) : ($this->gift ? $store->hideForGiftLinks() : $store);
    }

    /** Seconds left before the deadline (negative once it has passed). */
    public function remaining(): float
    {
        return $this->deadline - microtime(true);
    }
}

/** Thrown by Tools::call for a tool name it does not know; Mcp turns it into JSON-RPC -32602. */
final class UnknownToolException extends \Exception
{
}
