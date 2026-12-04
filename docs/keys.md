# Keys for free church tools

A church building a free tool of its own, such as a sermon-preparation helper for its pastors, can ask for a key
at hello@christianopenlibrary.org. With a key, the tool's server can search the library and check quotations. It
gets the same short passages the [library's website](https://christianopenlibrary.org) shows, each with its source.
A key never gets whole books, the AI connector's other tools, or any text of the documents shown by permission. A
tool that is sold, or open to the public, needs a written license ([the rules](https://christianopenlibrary.org/download.html#reuse)).

## Calling it

Send JSON with your key in the `Authorization` header, from your server. A request from a web page (one that
carries an `Origin` header) is refused, so the key never sits where visitors could copy it.

```
POST https://mcp.christianopenlibrary.org/api/search
Authorization: Bearer colk_...
Content-Type: application/json

{"q": "what is the use of the law to a believer", "author": "John Owen"}
```

`q` is a question, a topic or a remembered line, up to 500 characters. `author` is optional: the forms an AI app
would use work ("C. H. Spurgeon", "Calvin", "Augustine of Hippo").

The answer has up to 8 `hits`, word-for-word matches first:

| Field | What it is |
|---|---|
| `author`, `dates`, `title`, `year`, `page` | Who wrote it, their dates, the book, its year and page where known |
| `text` | About 460 characters of the passage; `[[` and `]]` mark the words that answer the search |
| `link` | The printed page on the scan when there is one, else where the library's copy came from |
| `scan` | `true` when `link` opens a scanned page |
| `ref` | The passage's reference in the library |

`exact` counts the word-for-word matches, `note` says how they are ordered, and `notes` holds the search's own
remarks (for example how an author's name was matched).

```
POST https://mcp.christianopenlibrary.org/api/check
Authorization: Bearer colk_...
Content-Type: application/json

{"quote": "Be killing sin, or it will be killing you.", "author": "John Owen"}
```

`verdict` is one of `exact` (word for word), `scan_letters`, `left_out`, `reworded`, `quoting`, `other_author` or
`not_found`. `primary` is the best match, with the library's wording, the sentences around it, the page and links.
`others` lists other works with the words, `earlier` an earlier source, and `bible` a Bible verse with the words. A
document shown by permission is named with a link to its official copy, and none of its words.

## Limits and errors

Each key has a daily and a per-minute limit (100 a day and 10 a minute unless agreed otherwise). The library
answers one keyed request at a time, so a second tool calling at the same moment is asked to wait a few seconds.

| Status | Meaning |
|---|---|
| 400 | The request needs fixing; `error` says how |
| 401 | No key, or the key is unknown or withdrawn |
| 403 | Sent from a web page |
| 429 | A limit: `limit` is `minute`, `day` or `busy`; wait for `Retry-After` seconds |
| 503 | The library or the check is unavailable for a moment; try again |

The server records each request's key number, time and status, and how many passages came back. It never records
the words searched or checked. Searches are ranked with the help of Voyage AI, as for the website
([what happens to your question](https://christianopenlibrary.org/privacy.html)).

Credit the library and link to the passage's source when you show a passage. A key can be withdrawn at any time.
