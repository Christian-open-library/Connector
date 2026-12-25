# Security reviews

The library's reviews of the AI connector and website, newest first. All were carried out with Claude, Anthropic's AI. None was an outside audit.

## In short

- **No way was found for someone on the internet to** get past sign-in, read anything private, change the library or run code on the server.
- **Every issue found is fixed and live,** except two that are partly fixed. Both are about a free, open service's shared daily limits. Spending is capped.
- **What the connector holds:** public-domain books and some documents shown by permission of the church bodies that own them. It keeps no copy of your conversations or documents and doesn't log what you search for. Sign-in accounts are held by WorkOS. Details: [what happens to your question](https://christianopenlibrary.org/privacy.html).

## Reviews

- **24 December 2026:** Daily limits were tightened. The privacy page and the printed-page screen were corrected on who receives what.
- **23 December 2026:** E-mail addresses are now taken out of the library's own alerts.
- **21 December 2026:** Narrowing a search on the website was reviewed, and its limits were set.
- **18 December 2026:** The request log was fixed so that it keeps counting in a busy month.
- **17 December 2026:** Reading on and full screen in the page view were reviewed. No issue was found.
- **16 December 2026:** A change to how searches reach Voyage AI was checked. What is sent stayed the same.
- **15 December 2026:** Daily reading limits were tightened. New Bible sources were checked.
- **13 December 2026:** Everything since 10 December was reviewed. Small fixes were made to the website, the page view and the server.
- **12 December 2026:** Links given with a gift now leave out more of the texts that can't be used commercially.
- **11 December 2026:** Links that leave some texts out were reviewed.
- **10 December 2026:** Everything since 4 December was reviewed. One issue in copied citations was fixed.
- **8 December 2026:** The page view was opened to everyone. Its limits stayed the same.
- **6 December 2026:** The page view in ChatGPT was reviewed.
- **4 December 2026:** Page links, the page finder and connector links were reviewed. Two issues were fixed, and one earlier statement here was corrected.
- **3 December 2026:** Keys for church tools were reviewed. None are in use.
- **29 November 2026:** Lifting the per-person limits on the founder's account was reviewed.
- **24 November 2026:** The library now looks at how very heavy accounts use it. It never sees what they searched for or read.
- **23 November 2026:** The log now notes which kinds of search settings were used, never what was put in them.
- **22 November 2026:** Password sign-in was reviewed. The request log is now deleted after 12 months.
- **21 November 2026:** The nightly update was made more reliable.
- **20 November 2026:** Search changes and new daily counts were reviewed. The issues found were fixed before release.
- **19 November 2026:** A daily reading limit was added. The issues found were fixed before release, and a few small risks were accepted.
- **16 November 2026:** The website's search was reviewed. The issues found were fixed, and a few small risks were accepted.
- **14 November 2026:** The website's quotation checker, since retired, and everything new since 10 November were reviewed. The issues found were fixed.
- **10 November 2026:** The whole connector was reviewed. The issues found were fixed, except the two partly fixed ones above.
- **8 and 9 November 2026:** The first version was reviewed. Its issues were fixed or no longer apply.

## Limits of these reviews

- They read the code and settings. They are not a penetration test.
- Some protections are settings outside the code, and the owner checks those. A few parts of the server's setup and the nightly update have not been reviewed.
- Part of the connector's code is public. The search, quote-checking and page-matching code is not, but the reviews cover it.
- No review finds everything. If you find something, please tell us privately. See [SECURITY.md](../SECURITY.md).
