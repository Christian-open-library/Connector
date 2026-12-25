# Christian Open Library connector

The AI connector for the [Christian Open Library](https://github.com/Christian-open-library). The library has 58,209 works, mostly Christian and nearly all public domain. They include the Church Fathers, medieval writers such as Aquinas, Catholic writers such as Teresa of Ávila and Newman, the Reformers, the Puritans, Spurgeon, Edwards, creeds and confessions, and the historic records of more than 80 denominations. There are verse-by-verse commentaries, Greek and Hebrew study helps, sermons, the Princeton Review, poetry and fiction, and classic philosophy. Bible translations and classic Bible dictionaries are there too. You can search it all from AI apps such as Claude, ChatGPT, Gemini and Grok.

It's a [Model Context Protocol](https://modelcontextprotocol.io) server. Your AI app asks it questions. It answers with passages quoted word for word from the library's copies of the books. Each comes with the author and title, and the year and page where the source gives them, so you can check them.

**Use it:** in Claude, open the library's page in [Claude's connector directory](https://claude.ai/directory/connectors/christian-open-library) and choose **Connect**. In ChatGPT, open its page in [ChatGPT's plugin directory](https://chatgpt.com/plugins/plugin_asdk_app_6b04d36830f88191950b1cfba6b19e55) and choose **Connect**. In other AI apps, add `https://mcp.christianopenlibrary.org/mcp` as a connector. Sign in with Google, your email or GitHub. It's free. Step-by-step instructions are on the [library's front page](https://github.com/Christian-open-library).

Then start a new chat and try one of these. Each answer links the printed page:

```
Search the Christian Open Library: what did J. C. Ryle say true holiness is? Quote him word for word and link the printed page.
```

```
Use the Christian Open Library to check: did Chesterton really say "Christianity has not been tried and found wanting; it has been found difficult and not tried"?
```

This repository holds the parts of the connector that handle sign-in, what is logged, limits, what is sent to outside services, and how the server is locked down, so anyone can check what happens to their questions. The library's own search, quote-checking and page-matching code is not published (since December 2026).

## What it can do

Nine read-only tools:

| Tool | What it does |
|---|---|
| `search_library` | Searches by meaning and by keyword together, then reranks the results. There is also an exact-phrase mode for a remembered quotation. Old spellings are matched automatically ("sinne" finds "sin"). |
| `read_passage` | Reads a passage by its reference, or a work by printed page. |
| `find_works` | Lists works by title, author, collection and years. |
| `read_scripture` | Reads Bible passages in eight public-domain translations (Berean Standard Bible by default, and the Geneva Bible of 1599), or in the original Hebrew and Greek, word by word. Short passages come with cross references. |
| `find_scripture_citations` | Finds which historic writers cited a verse, and where. |
| `define_term` | Looks up words in older Bible and theological dictionaries, and Greek and Hebrew words in the old lexicons, with where each is used in the Bible. |
| `check_quote` | Checks a quotation: did this author really write these words? It answers found word for word (with book, year, page and the sentences around it), found but worded differently (the real wording beside the one given, differences marked), found but by someone else (the earliest author in the library who used the words), or not found (which does not prove the quotation is false). If the words are in the Bible it gives the verse. If the credited author has a passage very like a quotation it can't find, it shows that passage. For about 160 commonly quoted writers still in copyright (C. S. Lewis, John Piper), it says their books are not in the library. |
| `trace_phrase` | Traces the history of a word or phrase in the library: the earliest works that use those exact words (with the writer's dates, and a note when a work was printed after its writer died), and how many works use it in each 50 years beside how many the library holds from then. Earliest in this library, not earliest ever. |
| `find_quotations_of` | Finds passages where later writers quote or cite a given writer by name ("saith S. Austin", "Calvin, Inst. 3"), earliest first, with the words that name him. A named credit is the later writer's claim, not proof. |

Each result comes with the text around it, so the AI can quote an author's own position rather than an objection he goes on to answer. If a quotation appears word for word in the library, it ranks first.

Each search result is marked as an exact, close, partial or loose match. "Close" means on the subject. It is not proof of the source. For who said something, the AI is told to use the quote checker. A result that credits its words to another writer ("as Augustine tells us") says so. When the library has nothing close to what was asked or has no such work, the result says NOT FOUND or NO CLOSE MATCH. It tells the AI not to quote from memory. Passages from scanned books are marked as uncorrected OCR. The library holds no AI-made translations, so when the AI translates a passage that isn't in English, it is told to show the original words and say the translation is its own.

## What's here

- **`plugin/col-library-connector/src/`** (PHP 8.1 or later): the MCP protocol handling (`Mcp.php`), sign-in (`OAuth.php`), what is logged (`Log.php`), per-person and shared limits (`RateLimit.php`), church and ministry links (`Links.php`, `KeyApi.php`), the limits on documents used by permission (`Licensed.php`), and the calls to Voyage AI, the one outside service that sees search words (`Voyage.php`). The search, ranking, quote-checking, formatting and page-matching code is private.
- **`server/www/index.php`** is the front controller for a plain PHP-FPM host. It handles the MCP endpoint, the OAuth discovery documents, the website's search box (`/search`) and a search-only key API (`/api/search`, `/api/check`; no keys are issued at present).
- **`indexer/injection.py`** is the scanner that refuses book text that looks aimed at an AI before a nightly build goes live. The rest of the book build is private.
- **`deploy/`** holds the scripts that push builds and releases to the server over SSH, to an account that can only upload and run a few deploy commands. **`deploy/office/connector/`** is the server's configuration: nginx, PHP-FPM in a locked-down systemd sandbox, an outbound proxy that allows only the two services the connector needs, and the Cloudflare Tunnel.
- **`tests/eval/`** is the accuracy test's script, which runs the library's test questions against the live connector. Since 9 December 2026 the questions themselves are private.

## Sign-in, privacy and limits

- **Sign-in:** the connector is an OAuth 2.1 resource server. [WorkOS AuthKit](https://workos.com) handles sign-in (a one-time code by email, Google, or GitHub). The connector checks each token's signature and claims itself.
- **No user data:** the connector keeps no copy of conversations or documents. Sign-in accounts are held by WorkOS, not by the connector.
- **Logs:** they record the method, status and timing, whether the answer found a match (read from the answer's own header), and which search settings were used (such as an author or a church, by name of the setting only, never which author or church), with a pseudonymous id per person (part of a hash). Daily counts of answers that found nothing are kept as numbers only. Search text isn't logged unless debugging is turned on, and keys are always removed.
- **Your questions:** to search by meaning, the search words are sent to Voyage AI. The library's Voyage account is opted out of data use. What Voyage keeps is set by [its own terms](https://www.voyageai.com/tos). [What happens to your question](https://github.com/Christian-open-library/.github/blob/main/PRIVACY.md) lists everyone who sees it.
- **Limits:** each person has daily limits on requests and on passages read in full (2,000 a day from `read_passage` and exact-mode search together, and 2,000 from searches inside one book or a few; counts only, not which passages), and a daily cap keeps search spending in check. An account that reads far more of the library than study needs is paused until the library looks.

## Links for church and ministry tools

Each person can add the connector to their own AI app for free. A link shared by a church or ministry's whole group, or a tool it builds for its own people, needs a written license. Write to hello@christianopenlibrary.org. The link is a remote MCP address with its own daily limits, so the group's tool gets the connector's tools and full passages without each person signing in. It runs under the license and the terms. A licensed link leaves out texts whose owners don't allow commercial use: the Christian Classics Ethereal Library, Documenting the American South, the Perseus lexicon and documents used by permission. The rules are on the website's [rules page](https://christianopenlibrary.org/download.html#church).

## Security

See [SECURITY.md](SECURITY.md) for how to report a problem, and [docs/security-review.md](docs/security-review.md) for the latest review.

## How well does search work?

A 75-question test checks whether the right book comes back. Today about 87% of questions find it in the top 8 results. The method, results by kind of question, and the limits of the test are in [docs/evaluation.md](docs/evaluation.md).

## License

The files in this repository are MIT (see [LICENSE](LICENSE)). The books themselves are nearly all public domain or openly licensed, with a few church documents used by their owners' permission. They live in a separate repository.

The Christian Open Library is an independent library, founded by [Matt Miller](https://github.com/mattm4444). If it's useful to you, you can give [monthly](https://buymeacoffee.com/christianopenlibrary/membership) or [once](https://buymeacoffee.com/christianopenlibrary), through [GitHub Sponsors](https://github.com/sponsors/Christian-open-library), or send Bitcoin over Lightning to `mattm4444@strike.me`. Every way to give is on the [Give page](https://christianopenlibrary.org/support.html).
