# Security reviews

*Newest first: 24 December 2026 (shared links on the website); 23 December 2026 (e-mail addresses in phone alerts); 21 December 2026 (narrowing a search on the website); 18 December 2026 (the request log's size and page-view buttons); 17 December 2026 (reading on and full screen in the page view); 16 December 2026 (faster search: calls to Voyage AI); 15 December 2026, evening (new Bible sources); 15 December 2026 (tighter daily reading limits); 13 December 2026, evening (everything since 10 December); 13 December 2026 (nightly settings backup for the office server); 12 December 2026 (a gift link leaves out the same texts as an app); 11 December 2026 (links that leave some texts out); 10 December 2026, evening (everything since 4 December: Cite, page links, the page view in other apps, the daily search share); 10 December 2026, later (Cite inside the page view); 10 December 2026 (a bigger daily search share, a research list, and Cite in the page view); 8 December 2026 (the page view for everyone); 6 December 2026 (the page finder answers the page view in ChatGPT); 4 December 2026, evening (a second look: page links, the page finder, connector links and the page view in Claude chats); 4 December 2026, later (the page finder); 4 December 2026 (church tools get a connector link, not a key); 3 December 2026 (keys for free church tools); 29 November 2026 (no per-person limits for the founder's account); 24 November 2026 (a closer look at heavy accounts); 23 November 2026 (which search settings missed); 22 November 2026 (password sign-in and a 12-month log limit); 20 November 2026, later (the tradition filter and Bible-verse order); 20 November 2026 (search fixes after a round of testing); 19 November 2026, later (a church's own documents first); 19 November 2026 (a daily reading limit); 16 November 2026 (the Browse page's search in the books, and before it the library search on the website); 14 November 2026 (the quotation checker on the
website; everything changed since 10 November)
and 10 November 2026 (the whole connector). An earlier review of the first version ran on 8–9 November. All were carried out with Claude,
Anthropic's AI; none was an outside audit.*

*What is published (6 December 2026): from now on this repository holds the parts the reviews' privacy and security findings rest on (sign-in, logging, limits, the calls to Voyage AI, the server's lockdown and deploy path, the injection scanner and the accuracy test's script). The library's search, quote-checking and page-matching code is no longer published. The reviews still cover all of it. Since 9 December 2026 this repository starts fresh: its earlier versions and the accuracy test's questions are no longer published.*

## In short

- **No way was found for someone on the internet to** get past sign-in, read anything private, change the
  library or run code on the server.
- **Every issue found is fixed and live,** except two from 10 November that are partly fixed, with the
  remaining risk accepted (both are about a free, open service's shared daily limits; spending can't run away).
- **What the connector holds:** public-domain books, and some documents shown by permission of the church
  bodies that own them (limited per search and per person). It keeps no copy of your conversations or
  documents and doesn't log what you search for. Sign-in accounts are held by WorkOS. Details:
  [what happens to your question](https://christianopenlibrary.org/privacy.html).

## 24 December 2026, later: daily limits

- **Fixed:** searches inside one book or a few now have a daily limit, like reading.
- **Fixed:** the daily limits on sending books to an e-reader now count people, not accounts.
- **Fixed:** an account paused or closed on the connector can't send or download books either.

## 24 December 2026: shared links on the website

A shared link now opens on the passage that was shared. The review read the page's new code.

- **Corrected:** the website's printed-page screen said the library's server isn't involved. It is asked where the words are
  printed. The screen now says so.
- **Checked:** opening a shared link can send one more search, inside the book the passage is from. It counts toward the
  visitor's daily limits like any other search, and nothing new is kept. The
  [privacy page](https://christianopenlibrary.org/privacy.html) says so.
- **Corrected:** the privacy page left out GitHub, which hosts the website, and the Internet Archive, which supplies the
  page pictures. It also said the website never receives the words in a link. The address of a Browse page can carry them,
  and GitHub receives them. The page now says both.

## 23 December 2026: e-mail addresses in phone alerts

When someone reports a problem or writes to the library, Matt can get an alert on his phone. It travels through a public
notification service (ntfy.sh), on a channel with a long random name. An alert could include the e-mail address of the
person who wrote. **Fixed:** e-mail addresses are now taken out of these alerts before they are sent.

## 21 December 2026: narrowing a search on the website

A search in the books from the website's Browse page can now be narrowed to one book, a writer, a century, a tradition, a
subject or a kind of writing. The review read the server's new code and the page's.

| What was checked | Result |
|---|---|
| Someone could read a whole book out of the search box, excerpt by excerpt. | **Limited:** one visitor can make at most 10 searches a day inside any one book, which is at most about 37,000 characters of it. The limit of 60 searches a day stays. |
| The limit needs a count of which books a visitor searched. | **Not recorded:** the count is kept under a code made from the visitor's daily code and the book with a server secret. It shows neither. It is deleted the next day. |
| A document shown by permission could be reached by naming its number. | **Checked:** these documents are left out of the website's search however it is narrowed. |
| Made-up values could be sent in place of a century or a book's number. | **Checked:** a number must be a whole number. A name is only looked up in a list. Anything else is refused. |
| The log could show what someone is reading about. | **Checked:** it notes that a search was narrowed by, say, a century, never which. The words are not logged, as before. |

A visitor may now make 12 searches a minute instead of 6, because choosing another century or subject searches again. The
limits for everyone together are unchanged. The [privacy page](https://christianopenlibrary.org/privacy.html) says what
is sent.

## 18 December 2026: the request log's size and page-view buttons

The request log has a size cap for each month. On 13 December the busier traffic filled it, and from then on it kept only
errors, so the daily counts of calls stopped. The cap is now large enough for a busy month; the error lines still have
their own room above it, so a full log can't hide an error.

For the page view the log now also notes what kind of call it was: the AI asking for a page, the page view appearing, or a
button pressed in it (Keep reading, the Bible, another translation). It never records which page or verse. Nothing else
about the person is logged, and the [privacy page](https://christianopenlibrary.org/privacy.html) says so.

## 17 December 2026: reading on and full screen in the page view

The page view in AI apps now opens on the library's text of a passage, and a reader can go on through the book or choose a
chapter. It asks the library's own server for a few passages at a time, through the reader's own sign-in. Every passage
counts toward the same daily reading limits as before, and documents shown by permission are refused. The text is shown as
plain text, so nothing in a book can run in the reader's app. A link that leaves some texts out leaves them out here too.

Later the same day the page view also learned to open full screen and go back to the chat. It asks the reader's app for
that when the reader taps, and the app decides. It sends nothing new to the library. The page tool is now also marked to
stay loaded in Claude; it still only reads.

No issue was found. How it was checked: a read through every line changed, the connector's tests, and requests to the live
server, including one for a document shown by permission, which was refused.

## 16 December 2026: faster search: calls to Voyage AI

Searches are faster, and two things changed in how the server calls Voyage AI. What is sent is the same as before: the
words of the question, and for ranking, the passages found. First, the server now keeps its connection to Voyage open
between calls instead of opening a new one each time. Second, a search now asks for its question's meaning before it
runs the word search, and collects the answer afterwards. If Voyage doesn't answer, a search still gives up on it after
8 seconds and shows word-search results, as before, and failed calls are retried no more often than before. How it was
checked: the connector's tests, timed calls on the office server (including one to a server that never answers), and the 88-question accuracy test.

## 15 December 2026, evening: new Bible sources

The King James, American Standard, Douay-Rheims, Darby, Webster and Young's Bibles now come from eBible.org's
public-domain files, not from copies made by the Christian Classics Ethereal Library (CCEL), and the Geneva Bible of
1599 is added from the same place. Because they are no longer CCEL's copies, a link given with a gift and a licensed
app's address may now read them. CCEL's dictionaries still stay out of both. The new word-by-word Greek and Hebrew and
the cross references come from public-domain files too; each file is checked against a fixed fingerprint before it is
used, so a changed file stops the update instead of reaching the library. How it was checked: a test gift link read
the King James and the Geneva and still got no entries from CCEL's dictionaries; the link was then cancelled.

## 15 December 2026: tighter daily reading limits

A check of how much of the library one person or many could read out through the connector. Fixed and live:

- The Bible citations search now counts toward each person's daily reading limit, like opening a passage.
- There is now also a daily reading limit for everyone together, so many accounts can't read the library out at once.
- Accounts that read close to their limit day after day are now paused the same way as ones that reach it.

## 13 December 2026, evening: everything since 10 December

A review of everything changed since 10 December, carried out with Claude. No way was found for someone on the
internet to get past sign-in, read anything private, change the library or run code on the server. Fixed and live:

- The website now always uses a secure connection.
- A gift link now also leaves out the Bibles copied from CCEL.
- Smaller fixes to the page view, the dictionary results and the office server's setup.
- The tools the library uses to run itself are tighter.

## 13 December 2026: nightly settings backup for the office server

The office server now backs up its settings every night. The backup is encrypted to a key held only by the home
server, which keeps 14 days of copies and one off-site. It holds settings only: no request log, no daily-limit counts
and no member lists, so the privacy page's limits are unchanged. A test restore with the real key worked.

## 12 December 2026: a gift link leaves out the same texts as an app

A link given with a gift now also leaves out the books from Documenting the American South and texts under a
non-commercial licence, as a licensed app's address already did. Documenting the American South asks for permission
before any commercial use. How it was checked: the gift link goes through the same place that already left these
works out for an app, and the tests now check that both kinds of link leave out the same works. Ordinary links answer
as before.

## 11 December 2026: links that leave some texts out

Two kinds of connector link can now see less of the library. A link given with a gift can be set to leave out the
texts copied from the Christian Classics Ethereal Library (CCEL) and the documents used by permission of their owners.
A licensed app's own address leaves out more: those texts, Documenting the American South and texts under a
non-commercial licence. It also counts that address's calls by month, numbers only, so the app can be billed; nothing
says what was asked. No app address exists yet.

How it was checked: every tool reads the library through one place that drops the left-out works before anything is
searched, counted or shown, so no tool can return them, name them in a citation or use them to rank other results. Each
kind of link sits in its own list in the server's link file, so older server code, or an older copy of the script that
writes the file, turns such a link off instead of giving it the whole library. 49 questions asked through a gift link
on the real library returned none of the left-out works; the same questions through an ordinary link returned them in
35 answers, and ordinary links answer as before. Nothing new is logged and nothing new goes to anyone else.

## 10 December 2026, afternoon: Cite for every passage, and a Zotero record on the website

Cite in the page view now also works for passages typed up from a printed book and for documents used by
permission: those citations give the address the text was copied from, or the official copy, which the page view
already shows. On the website, a page opened in the page view now carries a hidden COinS record of the book (its
title, writers, year, volume and scan link), the standard reference managers such as Zotero read from a page. Every
value in it comes from the library's own record or the Internet Archive's public record of the scan, and is written
as encoded text in one attribute, so none of it can run as code. Nothing new goes to the library's server or to
anyone else.

## 10 December 2026, evening: everything since 4 December

A review of all that changed since the 4 December evening review: Cite on the website and in the page view (the
footnote, BibTeX, RIS and the page link), page links that reopen a page with the words marked, the page view in
ChatGPT, Grok and Antigravity, the bigger daily search share and the research list, and the tool descriptions that
now name the library "COL". It looked hardest at what comes from outside: page links anyone can write, book records
from the Internet Archive, and the messages between the page view and the app it is shown in. One issue was found
and is fixed.

| Question checked | Answer |
|---|---|
| Could a book record put a command into a citation? | Partly. BibTeX is read by LaTeX, and Cite kept LaTeX's own characters (& % $ # _ ^ ~) as they were. A title with &, as 98 of the library's titles have, stopped a paper from building. A scan's record at the Internet Archive, which the website's page link uses for the title and writer, could also have carried an instruction written as ^^5c (a backslash to LaTeX), since only braces and backslashes were taken out. Nothing ran in the reader's browser or on the library's server; the risk was to someone building a paper from the citation. **Fixed:** these characters are now written the way LaTeX expects. Tests cover it. |
| Could a page link show a page that isn't the library's, or run a script? | No. Its scan ID must be spelled like one and be on the library's published list of its scans. Its words are never shown as text: they only say where to mark the page, and marks appear only where the words are printed on it. The title and writer from the Internet Archive are shown as plain text. |
| Can RIS lines be faked from a title? | No. Every RIS field is made one line before it is written, so a title can't start a field of its own. |
| Can another page send the page view instructions? | No. The page view answers messages only from the app that shows it. It shows only text and the library's own icons, and opens only links the library's server made (https only). An app that won't let it copy gets the text selected to copy by hand; the page view never reads the clipboard. |
| Did showing the page view in more apps widen anything? | No. An app that says it can show it gets the same view of the same passages, counted toward the same reading limit. The page finder still answers only the website, Claude's frame and ChatGPT's frame; in Grok and Antigravity the page view asks the Internet Archive instead. |
| Does the bigger daily share make the shared limits easier to use up? | Somewhat. Accounts that aren't library members share 80% of the daily search-ranking budget. At about 280 re-ranked searches each, about 27 accounts in one day could use that share up (about 80 before). Searches would still answer, without the final ranking step, until the next day, and members, church links and the founder's account have their own 20%. Spending is still capped: the whole budget is at most about $5 a day. This is the shared-limits risk accepted on 10 November. |
| Does "COL" in the tool descriptions change anything? | No. It only tells the AI that "COL" means this library. |

## 10 December 2026 (later): Cite inside the page view

The page view's Cite button now makes the citation inside the chat (a footnote, BibTeX, RIS and the library's page
link) instead of opening the website. It is made in the reader's app from what the page view already shows and from
the Internet Archive's public record of the scan, which the page view already reads; nothing new goes to the
library's server. The page view now asks the app for permission to write to the clipboard, and only to write: it
can't read what is on the clipboard. An app that says no still gets the citation, shown selected for the reader to
copy.

## 10 December 2026: a bigger daily search share, a research list, and Cite in the page view

Each person's daily share of re-ranked searches went from about 90 to about 280, so a deep research run (several AI
researchers at once) fits in one day. The library-wide daily limit is unchanged, and no one person may use more than a
fifth of it. Past their share, a person's searches still answer, without the final ranking step, and the note now
says they can write in about a research project. Someone who does can be put on a private research list, kept on
the library's own computers like the other lists, which gives five times the share and lifts nothing else: calls,
reading limits and documents shown by permission stay as they are.

The page view in AI apps gained a Cite button. It opens the library's own page link (the scan's ID and words from
the book) on christianopenlibrary.org, where the citation is made in the reader's browser. Nothing new is sent to
the library's server, and the link carries nothing from your question.

| Question checked | Answer |
|---|---|
| Can someone put their own account on the research list? | No. Like the other lists, it is sent to the server with the member list, and a request can't change it. |
| What if the list is broken? | Nobody's share is raised, and the block and pause lists still work. Tests cover this. |
| Can the bigger share run up costs? | No. The library-wide daily limit still caps all re-ranking. A full day's share costs the library at most about 15 cents a person (a research-list account, about 75 cents). |

## 8 December 2026: the page view for everyone

The page view, reviewed on 4 and 6 December, is now shown to everyone whose app can draw it (Claude, and apps that
say they support MCP Apps), not only test accounts. Nothing else about it changed: the page finder keeps the same
limits and the same allowed addresses, and showing a page counts toward the daily reading limit like reading a
passage. The test log the preview used was removed in the 4 December review and isn't written anymore.

Scan page links now end with a few words of the passage (`?q=`), so the Internet Archive opens the page with those
words marked. Those words come from the book, never from your question, so the link tells the Internet Archive
nothing about what you searched for.

## 6 December 2026: the page finder answers the page view in ChatGPT

The page view (still shown only to test accounts) can now be drawn in ChatGPT as well as Claude. The page finder
(POST /scan) now also answers ChatGPT's frame for this connector: one fixed address that OpenAI makes from the
connector's own address (https://mcp-endpoint-{first 32 characters of a SHA-256 of the connector's address}.web-sandbox.oaiusercontent.com),
by the rule OpenAI publishes. Another connector's page in ChatGPT gets a different address and is refused, and a
test checks that. Nothing else about the page finder changed: same limits, same small plain-text request, an answer
of page numbers and boxes only. Apps whose page view isn't allowed still work. The page view asks the Internet Archive
instead, which is slower.

## 4 December 2026, evening: a second look at the newest parts

A second review the same day covered the website's page links, the page finder, connector links for church tools and
the page view inside Claude chats. Two issues were found. Both are fixed and live.

| Question checked | Answer |
|---|---|
| Could a page link show a page that isn't the library's? | It could. A page link (page.html#id=…) checked only that the scan's ID was spelled like one, so a link could name any Internet Archive item, and anyone can upload to the Internet Archive. The page then marked the link's words on that item and offered a citation under the library's name. No script could run. **Fixed:** page links open only the library's own scans, from a list published with the website and rebuilt each night (3,942 scans today). Any other link says the scan isn't one of the library's books and links to the Internet Archive. |
| Could someone slow the page finder on purpose? | Somewhat. A very long sentence made one lookup search far longer than a normal one: 8.2 seconds against under a second on the largest book, measured on the library's build computer, whose PHP is slower than the server's. Two lookups run at a time, so a script could keep both busy, and "See the page" would fall back to the Internet Archive for everyone. The AI connector kept its own request handlers throughout. **Fixed:** a lookup now stops after 200 five-word runs (more than 99.9% of 268,787 sentences sampled from the library are shorter) or 2 seconds, and the browser asks the Internet Archive. The same worst case now takes 1.6 seconds. |
| Are enough request handlers left for AI apps? | Yes, but the test that checks it didn't count the page finder. Website search (3 at once), the page finder (2) and keys (1) leave at least 2 of the server's 8 for AI apps, and 3 while no key is issued (none is). The retired quotation checker takes none while it is switched off. **Fixed:** the test counts all of them and checks that the checker is off. The 3 December review below said at least 3; that was written before the page finder. |
| Can a connector link be guessed, or used after it's withdrawn? | No. Each is 43 random characters, and the server keeps only a scrambled form. A wrong link gets the same answer as no link. A withdrawn link stops working on the next request. The web server keeps no access log, so the links aren't written to one. |
| Can another app use the page view's address inside Claude? | No. Claude checks that the page view's address belongs to the connector's own address, so no other connector can claim it, and the page finder answers only that one. The page view shows only the library's text, as plain text, and opens only https links. |
| Can the website's pages run a script put in a link? | No. Search words, page-link words and Internet Archive records are shown as plain text or escaped. |

## 4 December 2026, later: the page finder

"See the page" on the website now asks the library's own server which page of a scan holds a passage, before it
asks the Internet Archive. The server keeps its own copy of where each word sits on every scanned page, made from the
Internet Archive's public word-position files. The new address (POST /scan) was reviewed before it went live:

- It answers only the website's own address and the page view inside Claude chats (one fixed Claude address made
  from the connector's own address; other Claude pages, and pages with no address, are refused). It takes only a
  small POST of plain text: the scan's ID, the sentence and a few words around it. Anything else is refused.
- The scan ID must be letters, digits, dots, dashes or underscores, so it can't point outside the folder of word
  files. An ID the library has no file for gets "not in our copy", and the browser asks the Internet Archive instead.
- The answer is a page number and boxes, never words from the book.
- Each visitor has a per-minute limit, and there is one for everyone together, kept apart from the search limits.
  At most two lookups run at once.
- The log line says whether a page was found and how long it took. It never holds the words.
- The word files are made on the library's build computer and copied to the server by a program that accepts only
  plain files with the right name, size and first bytes. The web server can read them but not change them.

## 4 December 2026: church tools get a connector link, not a key

Church and ministry tools now get their own link to the connector instead of a key. A link is the same connector, with
the same limits and logging as a person's account: the log holds the link's number in place of a person's ID, and
never the words searched. No keys are issued. The key routes below stay in the code and refuse every request, since
no key exists.

## 3 December 2026: keys for free church tools

A church building a free tool of its own, such as a sermon-preparation helper for its pastors, can ask for a key.
The tool's server sends the key with each request to two new addresses on the library's server: one searches the
books, the other checks a quotation. The answers are the ones the website's search box gives: short passages of
about 460 characters, each with its source. A key gets no whole passages, none of the connector's other tools, and
nothing from the documents shown by permission (a quotation check may name such a document and link to its official
copy, with none of its text). There is no sign-up page. Matt makes each key by hand and can withdraw it at once.

| Question checked | Answer |
|---|---|
| Can a key be guessed? | No. Each is 43 random characters. The server keeps only a scrambled form (SHA-256) of each, so a copy of its list holds no working key. A wrong key is refused like no key at all. |
| Can a key open the AI connector? | No. Keys sit in their own list, which the connector's address never reads, and a personal connector link doesn't work as a key. Tests cover both. |
| Could a key leak through a web page? | A request sent from a web page is refused, so a tool that puts its key in a page stops working at once instead of leaking it quietly. The key goes in a request header, not in the address, so it isn't written into web logs along the way. |
| Can keyed tools slow the connector or the website? | No. All keys together run one request at a time, and the next is told to wait a few seconds. With the website search (3 at once) and the quotation checker (1, switched off since 16 November), at least 3 of the server's 8 request handlers are always left for AI apps. A test checks that sum against the server's setting. *Corrected 4 December: the page finder, added a day later, takes 2, so at least 2 are left (3 while no key is issued); see the 4 December evening review.* Each request stops after 12 seconds. A test on the live server ran 4 searches at once with no slowdown. |
| Can a key run up costs? | No. Each key has its own limits a minute and a day. All keys together may use at most 5% of the library's daily request and search-ranking limits. Past that, searches still answer, without the final ranking step. |
| Can a key copy the library? | Each answer holds at most 8 short passages, and each key has a daily limit (100 requests unless Matt sets another). |
| What is logged? | The key's ID, the answer's status and size, and the time taken. Never the words searched or checked, and never the key. |

## 29 November 2026: no per-person limits for the founder's account

Each signed-in account has its own daily limits: tool calls a day and a minute, passages read in full, and
re-ranked searches. Matt runs large checks of his own notes against the library, and his account kept hitting
those limits. Now an account on a private list kept on the library's own computers (at present only Matt's) has
no per-person limits. The library-wide limits still apply to it, along with the limit on documents shown by
permission. It can still be blocked or paused like any other account, and its use is still counted under
its own ID.

| Question checked | Answer |
|---|---|
| Can someone put their own account on the list? | No. The list is kept off the server and sent to it with the member list. A request can't change it. |
| What if the list is broken? | Nobody's limits are lifted, and the block and pause lists still work. Tests cover this. |
| Can one account now spend without bound? | No. The library's daily spending limit and its call limits still hold for everyone together. |
| Does it change what is logged? | No. |

## 24 November 2026: a closer look at heavy accounts

When one account makes far more requests than study needs, Matt gets an alert. Until now he had to sign in to
the library's computer with a password to see how that account used the library. Now the computer can list it
by itself, for those heavy accounts only and for the last week: when each one called, which tools it used, and
what the answers said (found, not found, or refused by a limit). It never includes what was searched or read.
The alert then says whether the account looks like a person or a program. Fast use alone is fine: AI research
tools are fast. An account is paused by itself only when it is fast, mostly lists books and opens passages, and
keeps running into the limits. That is what copying looks like. Matt is told at once. A paused account sees a
message asking it to write in, and Matt can let it back in. An account he has let back in is never paused again
by itself.

Questions checked:
- Does this record anything new? No. It reads the log lines the connector already keeps (see the privacy
  page) and adds them up.
- Can it be used to look at any account someone chooses? No. It takes no input. It lists only accounts over the
  heavy-use line.
- Can a caller slip text into the report? The log can hold a tool name a caller made up. The report prints only
  the library's own tool names and answer types, and only IDs of the usual form. A test feeds it a made-up name.
- It runs with the same narrow rights as the existing usage report: read-only, as the connector's own user,
  through one fixed command that takes nothing else.

The privacy page now says that heavy accounts' log lines are looked at.

## 23 November 2026: which search settings missed

The log line of a search, book lookup, verse lookup or quote check now names the settings it used: author, one
book, collection, church, tradition, years or exact phrase. It never says which author or church. The server's
private usage report adds these up for the week, so the weekly count of misses can show whether they came from
searches for one author or church (often a book the library lacks) or from searches with no setting (more likely
a weak search). Only the totals leave the server. The privacy page says so.

Question checked: does this record anything about what people search for? No.
- The log gets one of seven fixed setting names, or none. A setting's value is never added (`tests/php/http_test.php`,
  `test_log_filters_names_settings_never_values`).
- The report keeps only those seven names, so an odd log line can't slip other text into it
  (`indexer/tests/test_office_fixes.py`).
- Nothing changes for sign-in, the daily limits or the documents used by permission.

A review (Claude) read the change before release. It found no privacy issue and no fault. It noted one unclear
label in the weekly summary, fixed before release.

## 22 November 2026: password sign-in and a 12-month log limit

To list the library in ChatGPT's app directory, OpenAI's reviewers need a sign-in with no emailed code. So the
sign-in page (WorkOS) now offers a password as well as the email code, Google and GitHub. WorkOS only lets one
password setting apply to everyone, so anyone can now set a password. One reviewer account was made for
OpenAI. Its password is kept off GitHub, in a private file on the library's own computer.

Questions checked:
- Does a password make an account easier to take over? WorkOS holds the passwords, scrambled. It refuses weak
  ones and ones found in known data breaches. Every new account still has to confirm its email address first.
  Cloudflare's human check comes before sign-in. The connector never sees a password.
- What can someone do with a stolen login? The same as its owner: read the library within one person's daily
  limits. Nothing in the library can be changed through it.
- The reviewer account: it is never blocked as a second account or paused for heavy reading by itself, so a
  review can't be cut off halfway. Its daily limits are the same as everyone's, and it can still be blocked by hand.

The connector's request log (no email addresses and no search words) is now deleted after 12 months. When a
month's file starts, files more than 11 months older are removed. Nothing else in the folder is touched. Test:
`tests/php/http_test.php` (`test_log_keeps_twelve_months`). The privacy page says so.

## 21 November 2026: the nightly build and a books copy left on a branch

The nightly build only builds the reviewed main version of the books. On 21 November it built nothing, because a
working session had left the server's copy of the books on its own branch. Now a copy left on another branch with
nothing unsaved is switched back to main before the build, and main is brought up to date as before. The branch
keeps its own changes, and the build still sees only main. A copy with unsaved or new files still stops the
build. Tests cover each case (`indexer/tests/test_ready_main.py`).

## 20 November 2026, evening: counting searches that found nothing

The connector's log line for each tool call now also says what kind of answer it gave: a match, "no close
match", "not found", a corrected name, a refusal of bad input, or a call stopped by a limit, time or a fault. It
reads this from the start of the answer, never from the search words, and logs only the one label. Once a day the
server's private usage report adds these labels up per tool, and counts searches made within two minutes of the
same person's last one. Only the totals leave the server: no person IDs and no search words. The privacy page
says so.

Question checked: does this record anything about what people search for? No.
- The label is one of eight fixed words. Search words are still never logged (the troubleshooting switch is off).
- The person ID was already in the log. The new counts use it to spot quick repeat searches, inside the report
  only, and print totals.
- Nothing changes for sign-in, the daily limits or the documents used by permission.

A review (Claude) read the change before release. **It found 3 issues and all were fixed before release:** calls
stopped by a limit or a fault were not labeled (now counted apart from refused input), a test could fail for a
few minutes after midnight UTC, and the weekly summary was too long for the alert it goes in. Tests:
`tests/php/http_test.php`, `tests/php/mcp_test.php`.

## 20 November 2026, later: the tradition filter and Bible-verse order

Two changes:

- A search limited to one tradition ("Lutheran") now also finds writers of that tradition (Luther), using the
  library's public list of authors. Before, it found only church records.
- The Bible-verse tool now lists commentaries and sermons on the verse first. It tells them apart by each
  passage's heading and its book's title.

Question checked: does either let someone make the server do much more work, or see anything new? No.
- The tradition filter reads the list of authors once, a small table already used for every result.
- The verse tool reads at most 150 headings per request, in one database query. In testing, a verse not looked
  up before took about 1 second on a slow disk, against 0.15 seconds before; repeats are fast.
- Neither change touches sign-in, the daily limits or the documents used by permission (their per-search and
  daily limits apply as before). Both only change which public passages come first or are included.

A review (Claude) read the change before release. **It found 3 issues and all were fixed before release:** a few book titles were taken as the wrong Bible book ("the Rev. Mr. ..." as Revelation), a verse not looked up before could take over 4 seconds (now capped at 150 headings), and one error message still said "church records" for a tradition search. Tests: `tests/php/church_test.php`, `tests/php/subject_test.php`.

## 20 November 2026: search fixes after a round of testing

Nine AI testers (Claude) ran about 500 searches on a private copy of the library to find where search did badly.
These were fixed:

- Author names written with "St." or a place ("St. Augustine", "Augustine of Hippo") now find the writer.
- One writer filed under two spellings ("John Calvin", "Jean Calvin") is found under either.
- "God's" also finds the old spelling "Gods".
- A short text named in a question (a creed, a catechism) is now looked at.
- Year filters also count later editions of writers who lived in those years.

Question checked: does any of this let someone make the server do much more work, or get more than before? No. The reranker still reads the same 50 passages, so a search
costs the same. The extra work is small and has fixed limits. For a text named in a question it is at most 12 title
lookups, one keyword search and one meaning scan of at most 20,000 passages. For a phrase with possessives it is
at most 4 forms of the phrase. In testing the median search took 13.6 seconds, against 13.1 before. The test
runtime is several times slower than the server.

A review (Claude) read the change before release. **It found 2 issues and both were fixed before release.**

| Issue | Status |
|---|---|
| An author name with "St." that fits several writers ("St. John") matched every one of them. | **Fixed:** only a name that fits one writer is accepted; otherwise the answer lists the writers and asks which (`tests/php/tools_test.php`). |
| A misspelt title word was searched as the nearest word in the library, so a writer the library lacks ("Packer") could come back as another ("Parker"). | **Fixed:** the answer now opens with NOT FOUND AS ASKED and says what was searched instead (`tests/php/tools_test.php`). |

## 19 November 2026, later: a church's own documents first

When someone names their church, the connector now lists that church's own present-day documents (shown by
permission) ahead of the older records of the bodies it came from, in search, exact-phrase search, Bible citations
and the list of works. Question checked: does this let anyone get more of those documents than before? No. The
same limits apply: at most 3 passages of one such document in a request, and 100 a day for one person. Exact-phrase
search lists at most 3 matches of each such document and 20 in all, which is no more than it gave before.

A review (Claude) read the change before release. **It found 2 issues and both were fixed before release; 1 thing
is accepted.**

| Issue | Status |
|---|---|
| Once a person had used the day's 100 passages, the places given to their church's own documents came back empty, and a search could return an error instead of the older records. | **Fixed:** that person's church documents are not moved up until the next day, and a note says why (`tests/php/church_test.php`). |
| Exact-phrase search listed all of a church's own matches first, so the limits above left page 2 empty. | **Fixed:** only the matches the limits allow are listed first, then the older records (`tests/php/church_test.php`). |
| A member of a church with documents in the library meets the daily limit of 100 sooner, since those documents now come first. | **Accepted:** the limit is part of the terms on which the documents are shown. After it, the older records are still searched, with a note. |

## 19 November 2026: a daily reading limit

Question checked: could someone have an AI app copy the whole library through the connector? One signed-in account
could make 500 requests a day. `read_passage` gives up to 21 passages a request, and `search_library` in exact mode
gives up to 20 a request in book order, paging through a work. So one account could gather about 10,500 passages a
day, enough to copy everything in about 443 days.

The change adds a daily reading limit for each person: 2,000 passages in full a day, from `read_passage` and
exact-mode search together. That is 500 requests at `read_passage`'s default of 4 passages, so ordinary use stays
under it. Reading whole books meets it after about 100 requests. One account would now need about 6.4 years to
copy everything. The connector keeps a count for each made-up ID each day, never which passages; the counts are
deleted after a week like the other limit counts. A day is marked when a request is refused for the limit.
Homebox reads the last 7 days of these counts through a method only the owner's key can call. It pauses an
account that keeps being refused (sign-in is refused with its own message, until Matt lets it back in) and tells
Matt.

A review (Claude) read the change before release. **It found 10 issues and all were fixed before release; 4
things are accepted.** Four were in the connector's code and six in the private homebox script that reads the
counts.

| Issue | Status |
|---|---|
| Exact-mode search could page through a book in order, 20 full passages a request, without being counted. | **Fixed:** it shares the same daily reading limit (`tests/php/reading_test.php`). |
| A "paused" list that wasn't a list made the whole member file unreadable, which would have let blocked accounts back in. | **Fixed:** a bad "paused" list is logged and pauses nobody; the block list still works (`tests/php/oauth_test.php`). |
| Reaching the limit exactly (500 ordinary reads) marked the day, as if the person had been stopped. | **Fixed:** only a refused request marks a day. |
| A read of a document used by permission was counted before it was trimmed or refused, so it used up more than it gave. | **Fixed:** only the passages actually given are counted. |
| Six issues in the homebox script: it wasn't scheduled; some alerts would repeat every half hour; a pause alert could be lost if sending it failed; a change made while the list was being sent could be overwritten; an unreadable pause file would have let everyone back in; and its test would have been published with the rules it keeps private. | **Fixed:** it runs from cron every 30 minutes; each thing is said once; an alert that fails is sent again on the next run; one run at a time; a bad pause file stops the push, so the server keeps its list; the test stays private. |
| The owner-only method (`library/reading`) must not answer anyone else, or say that it exists. | **Checked:** only a request with the owner's URL key gets it. A signed-in account, a personal link and the website's search get the same "Method not found" as any unknown method. It returns counts and made-up IDs, no names, emails or text. |
| The check comes before a request and the count after it, so requests already under way when the limit is reached still finish. | **Accepted:** a signed-in account can make 30 requests a minute, so one burst could go over by at most about 630 passages, once a day. |
| If the count can't be written, passages are still given. | **Accepted:** as for the request limit, the library keeps working when its counter store fails; the failure is logged. |
| Search in the normal mode is not counted: 500 searches of up to 20 passages each could gather up to 10,000 passages a day. | **Accepted:** those answers are ranked by the words asked and can't be paged, so they can't walk through a book in order. |
| Many accounts with unrelated email addresses could each read up to the limit. | **Accepted, watched:** about 330 accounts would be needed to copy everything in a week. Homebox alerts Matt when everyone together reads far more than usual in a day. |

## 16 November 2026, later: the Browse page's search in the books

The Browse page's box now looks in the books by itself when the words typed match no author or title: after a pause
of 1.2 seconds in typing, never twice for the same words. Enter looks in the books at once for any words. It uses the
same `/search` address, limits and display code as the search box on every page (reviewed 16 November). A review read
the page's new code. **It found 3 small issues and fixed all of them; 1 thing is accepted.** Everything the page shows
from the catalog and from the server is put in as plain text.

| Issue | Status |
|---|---|
| A link to the Browse page with words in it searched by itself even inside another site's frame, so another site could spend its visitors' daily searches (and a share of everyone's). | **Fixed:** inside a frame, or a window another page opened, it waits for the visitor to press Enter or type. |
| After the server said there had been too many searches, the page kept asking each time typing paused. Those refusals cost nothing, but the page went on asking. | **Fixed:** it stops asking by itself until the wait is over (for the rest of the visit if the day's limit is reached); Enter still asks and shows the server's message. |
| A book's "Read at" link was made from the catalog without checking that it is a web address. The catalog is the library's own, so nothing could happen today. | **Fixed:** only web addresses become links. |
| A plain link (not a frame) to the Browse page with words in it runs one search when it opens. | **Accepted:** that is what share links are for; it costs one search from the visitor's own limit. |

## 16 November 2026: the library search on the website

The website now has a search box on every page: anyone can search the books without signing in. It replaces the
quotation checker, which was taken off the website the same day; the checker's address on the server (`/check`) was
switched off in the same release. Before the search went live, a separate review read its code (the new `/search`
address, the parts it shares with the checker, and the page that shows the answers) and tried the slowest searches it
could make on the real server. **It found 2 small issues and fixed both before release; 3 things are accepted.**

The search uses the checker's protections: it answers only the library's own website; each visitor and everyone
together have limits a minute and a day; at most 3 searches run at once, each stopped after 12 seconds (the slowest
search the review could build took under 7); its search-ranking allowance is its own, at most a fifth of the daily
budget, so it can't use up what signed-in people rely on; documents shown by permission are never returned; the words
searched are not logged; answers kept for a day are sealed with a key made from the words. The page puts every piece of
the server's answer in as plain text, opens only web links, gives up after 30 seconds, and waits for a click before
running a shared search inside another site's frame or a window another page opened.

| Issue | Status |
|---|---|
| Two items in the server's answer (a book's year, and a message the server doesn't send yet) were put on the page without being made safe first. The server never sends web code there, so nothing could happen today. | **Fixed:** both are made safe like everything else. |
| Adding `?preview` to the address showed sample answers instead of real ones, so a link could show answers the library didn't give. | **Fixed:** removed. |
| A page that sends you to a shared search with an ordinary link, or opens it in a new window that can't reach back, runs that search at once. | **Accepted:** that is what share links are for; it costs one search from the visitor's own daily limit. |
| A kept answer comes back faster than a new search, so someone who guesses the exact words could tell that somebody searched them in the last day. | **Accepted:** they learn nothing about who searched, and must guess the words exactly. |
| A script can still use up the day's total for everyone (3,000 searches). | **Accepted:** the search is then busy until midnight UTC; spending stays capped. |

## 14 November 2026: the quotation checker on the website

The website's [quotation checker](https://christianopenlibrary.org/quote.html) is the first part of the connector
anyone can use without signing in. Before it went live, a separate review read its code (the new `/check` address,
its limits, and the page that calls it). **It found 8 issues. All 8 were fixed before release.**

| Issue | Status |
|---|---|
| A crafted quotation could keep a check running for 15 seconds, and enough of them at once could tie up the server's workers, slowing the connector for everyone. | **Fixed:** at most 2 checks run at once, each stopped after 12 seconds, so most of the server always stays free; at most 4 gaps ("...") in a quotation. |
| Per-visitor limits counted each IPv6 address separately, and one connection can have billions of them. | **Fixed:** an IPv6 address counts by its network (/64). |
| Another website could put the page in a frame with a quotation in the link, making its own visitors run checks. | **Fixed:** inside another site's frame, the page waits for a click. |
| The checks had no search allowance of their own, so in theory they could use up the shared daily search budget. | **Fixed:** together they count as one person. |
| Visitor codes could outlast a day if nobody used the checker. | **Fixed:** they are swept with the connector's other counters, every minute. |
| A short line of a document shown by permission (a name after the matched words) could be returned. | **Fixed:** nothing from those documents is returned but where the words are. |
| Asterisks in a quotation or in a book's text could be shown as differences. | **Fixed:** differences are marked with characters no text contains. |
| Links on the page weren't checked before use. | **Fixed:** only web addresses are used. |
| Another page could open the checker in a new window with a quotation in the link and keep reloading it, using up a visitor's daily checks or everyone's. | **Fixed:** in a window another page opened, the page waits for a click. The server's limits for each visitor cap anything else. |
| A quotation cut at the length limit in the middle of an emoji left the page stuck on "Searching". | **Fixed.** |
| The page built a search pattern from the year in the server's answer; a wrong answer could have frozen the page. | **Fixed:** no pattern is built from the answer. |
| A share link's quotation and name were read again from the box, so a link could ask about something slightly different from what it showed. | **Fixed:** they are used as given. |
| Every check put the quotation in the address bar, so it went into the browser's history. | **Fixed:** only a share link carries it. |
| A check could wait a long time if the server stalled. | **Fixed:** the page gives up after 30 seconds. |
| A share link can put a made-up name in the heading ("Not found in the works of ..."). It cannot change the verdict. | **Accepted:** the name is shown as the link gave it. |

Also fixed: a check that ran out of time could say "not found" without saying it was cut short; the website now
asks you to try again instead.

Added before release: answers are kept for a day, so a share link opened by many people is checked only once. Each
is stored encrypted, with a key made from the words checked, so the stored answers can't be read, or even matched to
a quotation, without the exact words. A kept answer still counts against each visitor's own limit.

Changed 16 November: kept answers are now tied to the code release, so a new release starts with none and can't
show an answer worked out by older code. A release also stops if any test fails, and after each one the live checker
is tried on quotations whose right answers are known.

Changed 16 November: the deploy smoke test has an allowance of its own (the same limits as one visitor). It identifies
itself with a code made from the connector's secret key, which only the maintainer holds; a wrong code counts as an
ordinary visitor. Before, its checks after each release counted against the maintainer's home address.

## 14 November 2026: everything changed since 10 November

A second review, by the same method, covered everything changed between 10 and 14 November: holding back
books that trip the check for text aimed at an AI, the documents shown by permission of church bodies, the
quotation checker, the server's new reporting tools, the publishing of this public copy, and the owner's
tools that screen the library's email, GitHub and X. **It found 23 issues, grouped below. All 23 are fixed and live**
(connector code `e553c63` and later). As before, it read code and settings; nothing was attacked.

| Issue | Status |
|---|---|
| The limit on how much of a document shown by permission one person could read applied only to reading a passage, not to search, citations or the quotation checker. | **Fixed:** at most 3 passages of such a document per search, and 100 a day per person across every tool. |
| The quotation checker said "found word for word" when one word differed by a letter in a scanned book, which can be a misreading or a real difference. | **Fixed:** it now says the word differs and to check the scan, or "worded differently" when both are ordinary words. |
| A quotation of single words joined by "..." counted as found word for word. | **Fixed:** "found with words left out". |
| A held-back book could come back by itself when its files changed. | **Fixed:** it stays out until the owner reviews it. |
| Allowing a flagged line was tied to its place in the book, not its words. | **Fixed:** a changed line is checked again. |
| File names and source numbers weren't checked for text aimed at an AI. | **Fixed** |
| The books repository's pull-request check runs the pull request's own copy of the check, and printed file names unescaped. | **Fixed:** names are escaped, and a pull request that changes the checks themselves is marked unchecked and must be read by a person. |
| Church names in search notes weren't made safe for display. | **Fixed** |
| A made-up address could reach the database through the cost card. | **Fixed** |
| A malformed block list would have unblocked everyone. | **Fixed:** the update is refused. |
| The server's error report showed text a caller had chosen. | **Fixed:** only known names, clipped. |
| A process could hide a listening port from the server's break-in check by naming itself after a trusted service. | **Fixed:** the check compares the service's full system path. |
| The scan that keeps secrets out of this public copy missed some kinds of keys, and nothing kept out text of the documents shown by permission. | **Fixed:** more patterns, every settings file checked, and copying refused for any file or run of text from those documents. |
| The owner's screening tools could, from a stranger's post or email, reach tools they had no need for; one odd answer could stop them; and a stopped one went unnoticed. | **Fixed:** they can use only the tools they need, check every answer, and report when one stops. |
| Smaller items on the servers (backup order and folders, arguments to two allowed commands, how one check reads numbers, alert wording). | **Fixed** |

## 10 November 2026: the whole connector (code version `dbf6057`)

### Summary

**No way was found for someone on the internet to:**
- get past sign-in;
- read anything private;
- change the library;
- run code on the server.

**The review raised 14 leads. Independent checking kept 13 as weaknesses and rejected one.** Most were about availability: things that could slow the service down or stall the nightly book updates. The rest were safety nets that weren't working as intended.

| Status | Count |
|---|---|
| Fixed and live | 11 |
| Partly fixed, with the remaining risk accepted | 2 |
| Rejected on checking (tightened anyway) | 1 |

None of the 13 was proven by running it, because the review only read the code. They were fixed as if they were real.

### What was reviewed

- **Sign-in:**
  - the email and GitHub sign-in through WorkOS, and how the connector checks each token;
  - personal-link keys and the owner key.
- **Public pages:** the cost card and the sign-in discovery documents.
- **Limits:** per-person limits, shared limits, and the cap on search spending.
- **The MCP protocol layer**, and every tool.
- **What reaches your AI app:** the text the connector returns, including book text and anything you typed.
- **The server:**
  - the sandbox the connector runs in;
  - its outbound proxy;
  - the Cloudflare Tunnel;
  - the restricted account that receives updates.
- **The nightly build** that turns the books repository into the search index, which treats book text as untrusted.

### How it was reviewed

The review was carried out by Claude, Anthropic's AI, following a structured security-audit method for AI reviewers:

- **Mapping:** four agents mapped the code: the product, who can do what, every place outside input comes in, and how it's deployed.
- **Hunting:** six reviewers each took specific boundaries and looked for ways across them.
- **A coverage check** looked for anything the reviewers had missed.
- **Independent checks:** each lead went to a separate reviewer whose job was to disprove it.
- **What was checked:** reviewers also re-checked the leads left open by the first review, against the current code.

Nothing was tested against the live service. The review read the code and configuration. A few points depend on server settings the code can't show; the owner checks those.

### What was found, and what was done

| Issue | Who could do it | Effect | Status |
|---|---|---|---|
| Deploys to the new server had stopped running the check that refuses book text aimed at an AI. | Someone whose text gets merged into the books repository | Planted instructions could reach AI apps without the check | **Fixed** |
| Text you typed (a search, a word to define, a page number) came back as-is, so it could show up as a live link or image in an AI app. | Instructions planted in a conversation | An AI app that displays tool results could load an outside image | **Fixed** |
| Book text could still hold "reference-style" links. | Someone whose text gets merged | A disguised link in a result (needs a click) | **Fixed** |
| Sign-in accepted a token that named no audience. | Someone holding another app's token from the same sign-in service | Use the connector as that person (read-only) | **Fixed.** Tokens must now name this connector. |
| While the sign-in service's key list was unreachable, fake tokens could make every request wait on it. | Anyone | Slow or stalled service during an outage there | **Fixed:** retries are limited to once a minute. |
| Anyone could fill the month's request log, after which errors stopped being recorded. | Anyone | Lost records, not lost service | **Fixed:** errors are always recorded. |
| A blocked GitHub user could lift the block by renaming their account. | A blocked user | Their access returns | **Fixed:** blocks use GitHub's permanent account number. |
| One malformed line in a book could stall the nightly build for hours. | Someone whose text gets merged | New books stop going live | **Fixed** |
| A footnote cited many times was copied without limit. | Someone whose text gets merged | The build could run out of memory | **Fixed:** capped per book. |
| The nightly build trusted whatever branch the books folder was on. | Someone with a pull request, if the folder was left on its branch | Unreviewed text goes live | **Fixed:** builds only from clean, reviewed `main`. |
| The owner key on the new server was the same one the retired first server used. | Anyone who had seen the old server's settings | Owner access, which uses up shared limits | **Fixed:** a new key is installed and the old one no longer works. |
| The account that receives updates could have written outside its upload folder, and could change its own restrictions. | Only someone who already holds the deploy key | An unrestricted login on the server | **Rejected:** the only holder of that key already has full access to the server, so nothing is gained. Tightened anyway: uploads can't follow links, and the account's key and command are locked by the system. |
| Search phrases made of many common words cost a lot to run. | A signed-in user | Slower searches for others | **Partly fixed:** a phrase may hold at most 16 different common words and 24 in all. Per-person limits apply. The cost of the worst phrase still allowed hasn't been measured on the full library. |
| Sign-up is open, so many free accounts could use up the shared daily limits. | Someone making many accounts | Smart search pauses for the day (keyword search keeps working), or calls are refused until the next day | **Partly addressed:** the shared daily call limit was raised tenfold. Free accounts together can use at most 80% of the shared limits. Accounts can be blocked. Search spending stays capped. |

The two partly addressed items are inherent to a free, open service. Spending can't run away, because the daily cap stops the paid search service. The worst case is a degraded day.

### Not yet reviewed

The coverage check named seven areas this review didn't reach. They're listed here so nobody reads silence as a pass. Two were dealt with directly afterwards, as noted:

- **Member sync:** the hourly job that syncs the member and block lists makes one request per account, so many sign-ups could slow it. *Since fixed:* the job now stops after 10 minutes and never overlaps itself, and a run that is cut off leaves the server's list as it was.
- **Stored book text at serve time:** the cost of preparing very unusual stored text for display. One case found here is already fixed.
- **Re-running the server installer** as root over folders the deploy account owns.
- **The installer bundle:** three small files in it come from the owner's other server rather than this repository.
- **Withdrawn dictionaries:** whether entries from a withdrawn dictionary leave the index.
- **Small builds:** how dictionary sources are chosen when a build has far fewer books than usual.
- **Outside inputs to the build:** the Python packages it uses, and the dictionary and Bible source files that don't come through the books repository. *Since done:* the package versions are now recorded in `requirements.txt`, and an audit on 10 November 2026 found no known vulnerabilities in them. The source files are still unreviewed.

## The earlier review

The first review (8–9 November) covered the first version, which ran on a WordPress site.
- **Fixed since then:** 17 of its leads were re-checked against the current code and found fixed. Examples are limits on oversized inputs and books, safer handling of book files and their metadata, and markup removed from book text before it reaches AI apps.
- **No longer apply:** the leads tied to WordPress, because the connector no longer runs there.

## Limits of these reviews

- It's a review of the source and configuration, not a penetration test, and nothing was run against the live service.
- Some protections are settings outside the code, and the owner checks those. They include Cloudflare's settings, the sign-in service's settings and the server's installed configuration.
- No review finds everything. If you find something, please tell us privately; see [SECURITY.md](../SECURITY.md).
