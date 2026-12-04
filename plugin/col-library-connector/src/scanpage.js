// Find a passage on its Internet Archive scan: which page it is on, and where on that page. Nothing is fetched until
// someone asks to see a page. It asks first the library's own server, which keeps its own copy of where every word
// sits on each scanned page (made from the archive's reading of the scans), so the page is found without waiting on
// the archive. Where the library's copy can't say, it asks archive.org directly from the reader's browser: only
// archive.org services that let a web page call them are used (the item's metadata, its search inside the book, and
// its IIIF page pictures). The picture of the page always comes from the archive. No script is loaded from archive.org.
//
//   ScanPage.find(ids, text, phrase, say) -> Promise of null or {
//     id, leaf      the scan and its file number (the picture is ScanPage.picture(id, leaf, width, w, rot))
//     w, h          the page's size in the scan's own pixels (no picture is drawn wider than w)
//     rot           0, or 90 or 270 for a page scanned sideways: w, h and marks are of the page turned upright, and
//                   picture() turns it so
//     ours          found in the library's own copy (its marks are exact: refine() leaves them be)
//     marks         [[x, y, w, h], ...] as fractions of the page, one per line
//     start, end    whether the marks begin at the sentence's first words, and end at its last
//     whole         start and end both
//     phrase        five words that were found there (for a link that searches the scan)
//   }
//   ScanPage.refine(img, marks) and ScanPage.column(img, marks) then read the loaded picture (see below).
//   ScanPage.about(id) and ScanPage.printed(id, leaf) give the archive's own title, author, year and volume for a scan,
//   and the number printed on one of its pages ('' if it hasn't one it is sure of).
//
//   ids     the work's Internet Archive items, the one its link names first (a work in volumes lists every volume)
//   text    the passage as the search gave it, with [[ ]] around the sentence to mark
//   phrase  five words to fall back on (the ?q= of the scan link)
//   say     optional: an object whose .why says, when no page is found, why not ('archive error' when the
//           archive didn't answer; also 'no words to ask', 'not found', 'not proof', 'ambiguous', 'no run in place'),
//           and .own why the library's own copy couldn't say ('not in our copy', 'not found', 'no answer', ...)
//
// It marks only lines between words it found on the page, and shows no page unless it found the words there and can
// tell where (not when one bit of the sentence alone is found, in more than one place on the page). (Where
// found words run over a line break and the search can't say where on the line they begin or end, that one end is
// placed by counting letters.)
(function () {
  var MAX_ASKS = 6;   // searches inside one scan for one passage, at most
  var meta = {};

  // A request that gets no answer in WAIT ms is given up: some of the archive's servers hang for minutes.
  var WAIT = 15000;
  function json(url) {
    var stop = window.AbortController ? new AbortController() : null, timer = stop ? setTimeout(function () { stop.abort(); }, WAIT) : 0;
    return fetch(url, { credentials: 'omit', signal: stop ? stop.signal : undefined }).then(function (r) {
      if (!r.ok) throw new Error(r.status);
      return r.json();
    }).then(function (d) { clearTimeout(timer); return d; }, function (e) { clearTimeout(timer); throw e; });
  }
  function none() { return null; }
  // The item's servers: search inside a book only answers on a server that holds it. The archive names one; the
  // item is kept on two (d1 and d2), which are looked up only when the one named doesn't answer. A failed lookup
  // isn't kept, so the next try asks again.
  function item(id) {
    var base = 'https://archive.org/metadata/' + encodeURIComponent(id) + '/';
    if (!meta[id]) {
      var got = meta[id] = Promise.all([json(base + 'server'), json(base + 'dir')]).then(function (d) {
        if (!d[0].result || !d[1].result) throw new Error('no item');
        return { servers: [d[0].result], good: null, dir: d[1].result, base: base };
      });
      got.catch(function () { if (meta[id] === got) delete meta[id]; });
    }
    return meta[id];
  }
  function others(m) {
    if (!m.more) m.more = Promise.all([json(m.base + 'd1').catch(none), json(m.base + 'd2').catch(none)]).then(function (d) {
      d.forEach(function (x) { if (x && x.result && m.servers.indexOf(x.result) < 0) m.servers.push(x.result); });
    });
    return m.more;
  }
  function inside(id, phrase, t) {
    return item(id).then(function (m) {
      var tried = [];
      function ask() {
        var s = m.good && tried.indexOf(m.good) < 0 ? m.good : m.servers.filter(function (x) { return tried.indexOf(x) < 0; })[0];
        if (!s) throw new Error('no server answered');
        tried.push(s);
        return json('https://' + s + '/fulltext/inside.php?item_id=' + encodeURIComponent(id) + '&doc=' + encodeURIComponent(id) +
          '&path=' + encodeURIComponent(m.dir) + '&q=' + encodeURIComponent('"' + phrase + '"')).then(function (d) {
          // An answer with an error and no matches is the archive's own search failing, not "none found".
          if (!d || (d.error && !(d.matches && d.matches.length))) throw new Error('search failed');
          m.good = s;   // this one answers: ask it first from now on
          return d;
        }, function () { return others(m).then(ask); });
      }
      return ask();
    }).then(function (d) { return (d && d.matches) || []; }, function () { if (t) t.err++; return []; });
  }
  function words(s) { var o = {}; (String(s).toLowerCase().match(/\p{L}{3,}/gu) || []).forEach(function (w) { o[w] = 1; }); return o; }
  function overlap(a, b) { var n = 0; for (var w in a) if (b[w]) n++; return n; }
  var PUNCT = /^[.,;:!?"'()\[\]‘’“”©-]+|[.,;:!?"'()\[\]‘’“”©-]+$/g;
  // Every run of five plain words (size, if given; letters of any alphabet only, Greek too, with any apostrophe
  // inside: two or more, or "a", "I" or "O") in the
  // text, in order. Words joined by a hyphen or dash count as separate words, as the scan's search counts them, and
  // marks on their own are passed over. A run stops at anything else (a number, a misread word with a mark in it),
  // since the search would not match across it. The list also says whether a run begins at the text's first word (start) and one ends at its
  // last (end): if not, marks can't reach that end of the sentence. A number at either end (a page number caught in
  // the text, a "1." starting a list) doesn't count as part of the sentence there.
  function windows(s, size) {
    size = size || 5;
    var out = [], run = [], n = 0, from = -1, to = -1, first = -1, lastWord = -1, said = [''];
    out.lead = []; out.tail = [];   // the sentence's letters before each run, and after it
    String(s).split(/[\s\u2010-\u2015-]+/).forEach(function (tok) {
      var core = tok.replace(PUNCT, '');
      if (!core) return;
      var num = /^\d+$/.test(core);
      if (!num) { if (first < 0) first = n; lastWord = n; }
      said.push(said[n] + letters(core));
      if (!/^(?:\p{L}[\p{L}\p{M}'’]*\p{L}|[aAIO])$/u.test(core)) { run = []; n++; return; }
      run.push(core.replace(/’/g, "'"));
      if (run.length > size) run.shift();
      if (run.length === size) { out.push(run.join(' ')); out.lead.push(said[n - size + 1]); out.tail.push(n + 1); if (from < 0) from = n - size + 1; to = n; }
      n++;
    });
    out.tail = out.tail.map(function (k) { return said[n].slice(said[k].length); });
    out.start = from >= 0 && from === first;
    out.end = to >= 0 && to === lastWord;
    return out;
  }
  // The first, the last, and a few between, spread along the sentence.
  function pick(all) {
    var n = all.length <= 2 ? all.length : Math.min(MAX_ASKS, Math.max(2, Math.ceil(all.length / 5) + 1)), out = [];
    out.lead = []; out.tail = [];
    for (var i = 0; i < n; i++) {
      var j = n < 2 ? i : Math.round(i * (all.length - 1) / (n - 1));
      if (out.indexOf(all[j]) < 0) { out.push(all[j]); out.lead.push(all.lead[j]); out.tail.push(all.tail[j]); }
    }
    return out;
  }
  // Each place a run was found in one answer, with its words line by line when the answer's text shows the line
  // breaks (some scans' text puts two spaces between words and one at the end of a line); otherwise lines is null.
  function places(boxes, text) {
    var segs = [], re = /<IA_FTS_MATCH>([\s\S]*?)<\/IA_FTS_MATCH>/g, m, wide = /\S  \S/.test(text || '');
    while ((m = re.exec(text || ''))) segs.push([m[1], letters(text.slice(0, m.index).replace(/<\/?IA_FTS_MATCH>/g, '')), letters(text.slice(re.lastIndex).replace(/<\/?IA_FTS_MATCH>/g, ''))]);
    return boxes.map(function (b, i) {
      var ok = segs.length === boxes.length;
      var lines = wide && ok ? segs[i][0].trim().replace(/  +/g, '\u0001').split(' ').map(function (l) { return l.replace(/\u0001/g, ' '); }) : null;
      return { b: b, lines: lines, lead: ok ? segs[i][1] : null, tail: ok ? segs[i][2] : null };
    });
  }
  function letters(s) { return String(s).toLowerCase().replace(/\u017f/g, 's').replace(/[^\p{L}\p{N}]/gu, ''); }
  // Whether two texts end alike (or, with first, begin alike): their last ten letters (or as many as both have, if
  // three or more) differ in under a third of them, which leaves room for misread letters and words split at a
  // line's end.
  function alike(a, b, first) {
    var n = Math.min(10, a.length, b.length);
    if (n < 3) return true;
    a = first ? a.slice(0, n) : a.slice(-n); b = first ? b.slice(0, n) : b.slice(-n);
    var d = [], i, j;
    for (j = 0; j <= n; j++) d[j] = j;
    for (i = 1; i <= n; i++) {
      var p = d[0]; d[0] = i;
      for (j = 1; j <= n; j++) { var t = d[j]; d[j] = Math.min(d[j] + 1, d[j - 1] + 1, p + (a[i - 1] === b[j - 1] ? 0 : 1)); p = t; }
    }
    return d[n] * 3 < n;
  }
  function median(a) { a = a.slice().sort(function (x, y) { return x - y; }); return a[Math.floor(a.length / 2)]; }
  // Whether box a comes before box b in reading order on one page.
  function before(a, b) { var mid = (a.t + a.b) / 2; return mid < b.t || (mid <= b.b && a.l <= b.l); }

  function find(ids, text, phrase, say) {
    say = say || {};
    var t = { err: 0, seen: 0 };
    // Old print's long s (ſ) is an s to the archive's search, and in the windows below.
    text = String(text || '').replace(/\u017f/g, 's'); phrase = String(phrase || '').replace(/\u017f/g, 's');
    var m = /\[\[(.+?)\]\]/.exec(text), span = m ? m[1] : '';
    var all = windows(span), short = false;
    // A sentence too short for five plain words in a row: runs of four, or three, found only where the passage's
    // own words stand round them on the page (see place).
    for (var n = 4; !all.length && n >= 3; n--) { all = windows(span, n); short = all.length > 0; }
    var asks = pick(all), ends = { first: all.start, last: all.end };
    asks.short = short;
    // The passage's words either side of the sentence: where a run is on the page more than once (a verse quoted
    // twice), the place with those words round it is the one.
    if (m) { asks.pre = letters(text.slice(0, m.index)); asks.post = letters(text.slice(m.index + m[0].length)); }
    if (!asks.length && phrase) { asks = [phrase]; ends = { first: false, last: false }; }
    if (!asks.length) return (m ? own(ids, span, text.slice(0, m.index), text.slice(m.index + m[0].length), phrase, say) : Promise.resolve(null))
      .then(function (f) { if (!f) say.why = 'no words to ask'; return f; }, function () { say.why = 'no words to ask'; return null; });
    var near = words(String(text).replace(/\[\[|\]\]/g, ''));
    var i = 0;
    function next() {
      if (i >= ids.length) { say.why = t.err ? 'archive error' : t.seen ? 'not proof' : 'not found'; return Promise.resolve(null); }
      var id = ids[i++];
      return Promise.all(asks.map(function (q) { return inside(id, q, t); })).then(function (got) {
        // The page that holds the most of the asked runs; between pages with as many, the one whose paragraph shares
        // the most words with the passage.
        var pages = {};
        got.forEach(function (list, k) {
          list.forEach(function (x) {
            t.seen++;
            var p = x.par[0], e = pages[p.page] || (pages[p.page] = { p: p, runs: {}, near: 0 });
            (e.runs[k] = e.runs[k] || []).push(places(p.boxes, x.text));
            e.near = Math.max(e.near, overlap(near, words(x.text)));
          });
        });
        var best = null;
        Object.keys(pages).forEach(function (n) {
          var e = pages[n], c = Object.keys(e.runs).length;
          if (!e.near && c < 2) return;   // one common phrase alone, in some other paragraph: not proof enough
          if (!best || c > best.c || (c === best.c && e.near > best.near)) { best = e; best.c = c; }
        });
        if (!best) return next();
        // When the runs found don't show how tall a line of print is (no line breaks in the text, and either every run
        // about as tall as the others, all on one line or all across a break, or fewer than a quarter short), two more
        // searches for the first two words and the last two, short enough to sit on one line, show it.
        var hs = [], said = false;
        Object.keys(best.runs).forEach(function (k) { best.runs[k].forEach(function (os) { os.forEach(function (o) { hs.push(o.b.b - o.b.t); if (o.lines) said = true; }); }); });
        hs.sort(function (a, b) { return a - b; });
        if (said || (hs[hs.length - 1] > hs[0] * 1.5 && hs[Math.floor(hs.length / 4)] <= hs[0] * 1.5)) return place(id, best, asks, span, ends, say);
        var cal = [asks[0].split(' ').slice(0, 2).join(' '), asks[asks.length - 1].split(' ').slice(-2).join(' ')];
        return Promise.all(cal.map(function (q) { return inside(id, q, t); })).then(function (short) {
          best.short = [];
          short.forEach(function (list) { list.forEach(function (x) { if (x.par[0].page === best.p.page) x.par[0].boxes.forEach(function (b) { best.short.push(b.b - b.t); }); }); });
          return place(id, best, asks, span, ends, say);
        });
      });
    }
    // The library's own copy first; the archive's search when ours can't say.
    var ours = m ? own(ids, span, text.slice(0, m.index), text.slice(m.index + m[0].length), asks[0], say) : Promise.resolve(null);
    return ours.then(function (f) { return f || next(); }).catch(function () { say.why = 'script error'; return null; });
  }

  // The library's own copy of where every word sits on each scanned page (built from the archive's own reading of the
  // scan), asked at the library's server: POST /scan {id, w: the sentence, b, a: the passage's words before and
  // after it}. It answers {leaf, w, h, rot, lines: [[l, t, r, b], ...], start, end} or 404 {why}. Any other answer, or
  // none within OWN_WAIT ms, and the archive is asked instead. Only the scans of the work are asked about (a work in
  // volumes, its first few), all at once; the first in order that has the sentence is shown.
  var OWN = 'https://mcp.christianopenlibrary.org/scan', OWN_WAIT = 4000, owned = {};
  function ownAsk(body) {
    if (owned[body]) return owned[body];
    var stop = window.AbortController ? new AbortController() : null, timer = stop ? setTimeout(function () { stop.abort(); }, OWN_WAIT) : 0;
    var got = owned[body] = fetch(OWN, { method: 'POST', credentials: 'omit', headers: { 'Content-Type': 'text/plain;charset=UTF-8' }, body: body,
      signal: stop ? stop.signal : undefined }).then(function (r) {
      return r.json().then(function (d) { clearTimeout(timer); return r.ok && d && d.lines && d.lines.length ? d : { why: (d && d.why) || 'status ' + r.status }; });
    }).catch(function () { clearTimeout(timer); delete owned[body]; return { why: 'no answer' }; });
    return got;
  }
  function own(ids, span, pre, post, phrase, say) {
    var split = function (x) { return String(x).split(/\s+/).filter(Boolean); };
    var b = split(pre).slice(-15).join(' '), a = split(post).slice(0, 15).join(' '), w = span, cut = false;
    var size = function (x) { return window.TextEncoder ? new TextEncoder().encode(x).length : x.length * 3; };
    // The server takes 4096 bytes at most: a very long sentence is sent shortened (and so isn't marked to its end).
    while (w.length > 40 && size(JSON.stringify({ id: ids[0] || '', w: w, b: b, a: a })) > 3800) { w = w.slice(0, Math.floor(w.length * .8)); cut = true; }
    var list = ids.slice(0, 6);
    return Promise.all(list.map(function (id) { return ownAsk(JSON.stringify({ id: id, w: w, b: b, a: cut ? '' : a })); })).then(function (got) {
      for (var i = 0; i < got.length; i++) if (got[i].lines) return shape(list[i], got[i], cut, phrase);
      say.own = got.map(function (d) { return d.why; }).join(', ');
      return null;
    });
  }
  function shape(id, d, cut, phrase) {
    var W = d.w, H = d.h;
    var marks = d.lines.map(function (l) { return [l[0] / W, l[1] / H, (l[2] - l[0]) / W, (l[3] - l[1]) / H]; });
    // A tall letter can reach into the line above: where two lines' marks overlap, they meet halfway.
    for (var k = 1; k < marks.length; k++) {
      var p = marks[k - 1], c = marks[k];
      if (p[1] + p[3] <= c[1]) continue;
      var mid = (p[1] + p[3] / 2 + c[1] + c[3] / 2) / 2, bot = c[1] + c[3];
      p[3] = Math.max(0, Math.min(p[3], mid - p[1]));
      c[1] = Math.max(c[1], mid); c[3] = Math.max(0, bot - c[1]);
    }
    marks.exact = true;   // every word's own box: refine() leaves these as they are
    var end = d.end && !cut;
    return { id: id, leaf: d.leaf, w: W, h: H, rot: d.rot || 0, marks: marks, start: !!d.start, end: end, whole: !!d.start && end, phrase: phrase, ours: true };
  }

  // Lay the found runs out in reading order, skipping any that sit before the last one kept (a phrase met again
  // elsewhere on the page) or further on than the sentence could reach. Then fill line by line from the first word
  // found to the last, like a text selection.
  function place(id, e, asks, span, ends, say) {
    var W = e.p.page_width, H = e.p.page_height;
    // The page's line height: from runs whose line breaks are known; otherwise from the runs found, unless those are
    // all much taller than the two-word searches (every run crossed a line break).
    var occ = {}, known = [], hs = [];
    Object.keys(e.runs).forEach(function (k) {
      occ[k] = [].concat.apply([], e.runs[k]);
      occ[k].forEach(function (o) { hs.push(o.b.b - o.b.t); if (o.lines) known.push((o.b.b - o.b.t) / o.lines.length); });
    });
    var lh;
    if (known.length) lh = median(known);
    else {
      hs.sort(function (a, b) { return a - b; });
      lh = hs[Math.floor(hs.length / 4)];
      var sh = e.short && e.short.length ? median(e.short) : 0;
      if (sh && lh > sh * 1.75) lh = sh * 1.15;
    }
    // Letter width, from runs on one line.
    var per = [];
    Object.keys(occ).forEach(function (k) { occ[k].forEach(function (o) { o.k = k; if (o.lines ? o.lines.length === 1 : o.b.b - o.b.t < lh * 1.3) per.push((o.b.r - o.b.l) / asks[k].length); }); });
    var perChar = per.length ? median(per) : W * .55 / 50;
    // How many lines a run's box covers. In close-set print a box over two lines can be under twice a line's height;
    // it then also shows by being far wider than its letters (it runs from the start of one line to the end of the
    // other).
    function count(o) {
      if (o.lines) return o.lines.length;
      var h = o.b.b - o.b.t, wide = o.b.r - o.b.l > asks[o.k].length * perChar * 1.8;
      return h >= lh * 1.6 || (h >= lh * 1.3 && wide) ? Math.max(2, Math.min(3, Math.round(h / lh))) : 1;
    }
    // A run that crosses a line break comes back as one box over its lines: from the start of the last line to the
    // end of the first. Split it into lines. Where it begins on the first line and ends on the last is a guess from
    // the letters (cut), until it is asked for below.
    function lines(o) {
      var b = o.b, n = count(o);
      if (n < 2) return [b];
      var ph = (b.b - b.t) / n, out = [];
      for (var j = 0; j < n; j++) {
        var t = b.t + ph * j, said = o.lines ? o.lines[j] : '';
        out.push({ l: j === 0 ? b.r - Math.max(1, said.length * perChar) : b.l, t: t, r: j === n - 1 ? b.l + Math.max(1, said.length * perChar) : b.r, b: t + ph,
          cut: j === 0 || j === n - 1, said: said });
      }
      return out;
    }
    // Each box is one place a run was found (a paragraph can hold it twice), in reading order.
    // A place whose paragraph has other words just before it or just after it than the sentence has (the same words
    // in another sentence) is not this sentence.
    // Where a run is still in more than one place, the places whose words round it also match the passage's
    // words before and after the sentence are kept, if any are.
    var found = asks.map(function (q, k) {
      var os = (occ[k] || []).filter(function (o) {
        return !asks.lead || o.lead == null || (alike(asks.lead[k], o.lead) && alike(asks.tail[k], o.tail, true));
      });
      var fits = function (o) { return o.lead != null && alike(asks.pre + asks.lead[k], o.lead) && alike(asks.tail[k] + asks.post, o.tail, true); };
      // A short run proves nothing alone: it must have the passage's words round it, on one side at least.
      if (asks.short) os = os.filter(function (o) {
        return fits(o) && (Math.min((asks.pre + asks.lead[k]).length, o.lead.length) >= 3 || Math.min((asks.tail[k] + asks.post).length, o.tail.length) >= 3);
      });
      else if (os.length > 1 && asks.pre != null) {
        var wide = os.filter(fits);
        if (wide.length) os = wide;
      }
      return os.map(lines).sort(function (a, b) { return a[0].t - b[0].t || a[0].l - b[0].l; });
    });
    var cap = Math.ceil(Math.max(span.length, 40) * perChar / (W * .55)) + 2;
    // Lay the runs out from one place a run was found: each later run at its first place after the last one kept (or,
    // where runs overlap, after where it begins), as long as the sentence could reach that far.
    function chain(k0, first) {
      var kept = [first], prev = first, last = first[first.length - 1], lastAsk = k0;
      for (var k = k0 + 1; k < asks.length; k++) {
        var bx = found[k].filter(function (o) { return before(last, o[0]) || before(prev[0], o[0]); })[0];
        if (!bx || (bx[bx.length - 1].b - first[0].t) / (lh * 1.1) > cap) continue;
        kept.push(bx); prev = bx; last = bx[bx.length - 1]; lastAsk = k;
      }
      return { kept: kept, firstAsk: k0, lastAsk: lastAsk, tall: last.b - first[0].t };
    }
    // Start from each place in turn and keep the layout that holds the most runs (then the most compact, then the
    // first), so a phrase met twice on the page doesn't send the marks to the wrong sentence.
    var best = null;
    found.forEach(function (opts, k) {
      opts.forEach(function (o) {
        var c = chain(k, o);
        if (!best || c.kept.length > best.kept.length || (c.kept.length === best.kept.length && c.tall < best.tall)) best = c;
      });
    });
    if (!best) { say.why = 'no run in place'; return null; }
    // Only one run kept, and the page has it (or another run) in more than one place: no way to tell which. Show nothing
    // rather than guess.
    if (best.kept.length === 1 && found.reduce(function (n, f) { return n + f.length; }, 0) > 1) { say.why = 'ambiguous'; return null; }
    var kept = best.kept, firstAsk = best.firstAsk, lastAsk = best.lastAsk, last = kept[kept.length - 1][kept[kept.length - 1].length - 1];
    // Where the first run was cut by a line break, find where it begins by asking for its first few words on their
    // own (on that line, the copy nearest its end); likewise its last few words for where the last run ends.
    var head = kept[0][0], tail = last, jobs = [];
    function edge(box, words, fromEnd) {
      var n = words.length, tries = [], lh2 = box.b - box.t;
      if (box.said) tries.push(box.said.split(' '));
      else for (var c = n - 1; c >= 2; c--) tries.push(fromEnd ? words.slice(n - c) : words.slice(0, c));
      return Promise.all(tries.map(function (t) { return inside(id, t.join(' ')); })).then(function (got) {
        for (var i = 0; i < got.length; i++) {
          var hit = [].concat.apply([], got[i].filter(function (x) { return x.par[0].page === e.p.page; }).map(function (x) { return x.par[0].boxes; }))
            .filter(function (b) { return b.b - b.t < lh2 * 1.6 && Math.abs(b.t - box.t) < lh2 * .6; })
            .sort(function (a, b) { return fromEnd ? Math.abs(a.l - box.l) - Math.abs(b.l - box.l) : Math.abs(a.r - box.r) - Math.abs(b.r - box.r); })[0];
          if (hit) { if (fromEnd) box.r = hit.r; else box.l = hit.l; return; }
        }
        // Not found on its own: the guess from the letters stands, or else the one word nearest the break.
        if (box.said) return;
        if (fromEnd) box.r = box.l + words[n - 1].length * perChar; else box.l = box.r - words[0].length * perChar;
      });
    }
    if (head.cut) jobs.push(edge(head, asks[firstAsk].split(' '), false));
    if (tail.cut && tail !== head) jobs.push(edge(tail, asks[lastAsk].split(' '), true));
    return Promise.all(jobs).then(function () { return lay(id, e, kept, firstAsk === 0 && ends.first, lastAsk === asks.length - 1 && ends.last, asks[firstAsk]); });
  }
  function lay(id, e, kept, atStart, atEnd, phrase) {
    var W = e.p.page_width, H = e.p.page_height;
    var boxes = [].concat.apply([], kept);
    // Lines: boxes taken from the top down by their middles; a box whose middle is within half a line of the line
    // above's belongs to it.
    var lh = median(boxes.map(function (b) { return b.b - b.t; })), rows = [];
    boxes.slice().sort(function (a, b) { return a.t + a.b - b.t - b.b; }).forEach(function (b) {
      var mid = (b.t + b.b) / 2, row = rows[rows.length - 1];
      if (row && mid - row.mid < lh * .5) {
        row.l = Math.min(row.l, b.l); row.r = Math.max(row.r, b.r); row.t = Math.min(row.t, b.t); row.b = Math.max(row.b, b.b);
        row.mid = (row.mid * row.n + mid) / ++row.n;
      } else rows.push({ l: b.l, r: b.r, t: b.t, b: b.b, mid: mid, n: 1 });
    });
    var frac = function (l, t, r, b) { return [l / W, t / H, (r - l) / W, (b - t) / H]; };
    var out = [];
    if (rows.length === 1) out.push(frac(rows[0].l, rows[0].t, rows[0].r, rows[0].b));
    else {
      var L = Math.min.apply(null, rows.map(function (r) { return r.l; })), R = Math.max.apply(null, rows.map(function (r) { return r.r; }));
      // Line spacing: the smallest step between found lines that is more than half a line. Lines between found
      // ones are filled in at that spacing, like a text selection.
      var step = Infinity, ds = [];
      for (var n = 1; n < rows.length; n++) { var d = rows[n].mid - rows[n - 1].mid; if (d > lh * .6) { step = Math.min(step, d); ds.push(d); } }
      // Each of those steps is a whole number of lines; the spacing is the steps' total over that number.
      var many = ds.reduce(function (a, d) { return a + Math.max(1, Math.round(d / step)); }, 0);
      if (many) step = ds.reduce(function (a, d) { return a + d; }, 0) / many;
      var top = rows[0].mid, end = rows[rows.length - 1].mid, count = Math.max(1, Math.round((end - top) / step));
      for (var j = 0; j <= count; j++) {
        var m = top + (end - top) * j / count;
        var row = rows.filter(function (r) { return Math.abs(r.mid - m) < step / 2; })[0];
        out.push(frac(j === 0 ? rows[0].l : L, row ? row.t : m - lh / 2, j === count ? rows[rows.length - 1].r : R, row ? row.b : m + lh / 2));
      }
      // A box can reach up into the line above (a tall letter, a misread mark). Where two lines' marks overlap, they
      // meet halfway between the lines' middles instead.
      for (var k = 1; k < out.length; k++) {
        var a = out[k - 1], c = out[k];
        if (a[1] + a[3] <= c[1]) continue;
        var cut = (a[1] + a[3] / 2 + c[1] + c[3] / 2) / 2;
        a[3] = Math.max(0, Math.min(a[3], cut - a[1]));
        var bot = c[1] + c[3];
        c[1] = Math.max(c[1], cut); c[3] = Math.max(0, bot - c[1]);
      }
    }
    return {
      id: id, leaf: e.p.page, w: W, h: H, marks: out,
      start: atStart, end: atEnd, whole: atStart && atEnd, phrase: phrase
    };
  }

  // The page picture, w pixels wide, from the Internet Archive's IIIF image server. It won't draw a scan larger than
  // it is: give the scan's own width (`full`, the page width find() returns) and w is kept to it.
  // A page scanned sideways (rot 90 or 270, from find) is turned upright, and is then w pixels wide.
  function picture(id, leaf, w, full, rot) {
    w = Math.round(Math.min(w || 1000, full || Infinity));
    rot = rot === 90 || rot === 270 ? rot : 0;
    return 'https://iiif.archive.org/iiif/' + encodeURIComponent(id) + '$' + leaf + '/full/' + (rot ? ',' + w : w + ',') + '/' + rot + '/default.jpg';
  }

  // The picture drawn small enough to read quickly, and any thin rules down it (the line between two columns). Read
  // once per picture.
  function sheet(img) {
    if (img._scan) return img._scan;
    var W = Math.min(900, img.naturalWidth), H = Math.round(img.naturalHeight * W / img.naturalWidth);
    var c = document.createElement('canvas'); c.width = W; c.height = H;
    var g = c.getContext('2d', { willReadFrequently: true });
    g.drawImage(img, 0, 0, W, H);
    var all = g.getImageData(0, 0, W, H).data, down = new Array(W).fill(0), run = new Array(W).fill(0), now = new Array(W).fill(0), off = new Array(W).fill(0), rule = [];
    for (var q = 0, x = 0; q < all.length; q += 4, x = x + 1 === W ? 0 : x + 1) {
      if (all[q] * .3 + all[q + 1] * .59 + all[q + 2] * .11 < 110) { down[x]++; off[x] = 0; if (++now[x] > run[x]) run[x] = now[x]; }
      else if (++off[x] > 2) now[x] = 0;
    }
    // A rule: ink most of the way down with paper either side, or one unbroken line many lines of print long that
    // print close beside it doesn't hide.
    for (x = 3; x < W - 3; x++) if ((down[x] > H * .2 && down[x - 3] < down[x] * .25 && down[x + 3] < down[x] * .25) ||
      (x >= 8 && x < W - 8 && run[x] > H * .08 && run[x - 8] < H * .04 && run[x + 8] < H * .04)) rule.push(x);
    return (img._scan = { g: g, W: W, H: H, gap: Math.round(W * .03), rule: rule });
  }
  // For each column of pixels in a band of the page, the share of the band's height dark against the paper. Rules
  // are left out.
  function shares(s, y0, y1) {
    var W = s.W, h = Math.max(1, y1 - y0), px = s.g.getImageData(0, y0, W, h).data, luma = [], out = [];
    for (var k = 0; k < px.length; k += 4) luma.push(px[k] * .3 + px[k + 1] * .59 + px[k + 2] * .11);
    var sorted = luma.slice().sort(function (a, b) { return a - b; }), paper = sorted[Math.floor(sorted.length * .7)];
    for (var x = 0; x < W; x++) { var n = 0; for (var y = 0; y < h; y++) if (luma[y * W + x] < paper * .72) n++; out.push(n / h); }
    s.rule.forEach(function (x) { for (var d = -2; d <= 2; d++) out[x + d] = 0; });
    return out;
  }
  // Which columns of pixels have ink in a band of the page: at least `share` of the band's height.
  function inked(s, y0, y1, share) {
    var h = Math.max(1, y1 - y0);
    return shares(s, y0, y1).map(function (f) { return f * h >= Math.max(1, h * share) - 1e-9; });
  }
  // From x, the last inked column before a rule, a gutter, or a gap wider than a few letters (or than `gap`).
  function walk(s, col, x, dir, stop, gap) {
    var last = x, blank = 0;
    for (x += dir; x >= 0 && x < s.W; x += dir) { if (s.rule.indexOf(x) >= 0 || stop[x]) break; if (col[x]) { last = x; blank = 0; } else if (++blank > (gap || s.gap)) break; }
    return last;
  }
  // The lines around the marks, from a few above to a few below, and the gutters in them: paper all the way down,
  // wider than most of a line's height (far wider than the space between two words), with print close by on both
  // sides. A gutter can be narrower than the few letters' gap that otherwise ends a line.
  function around(s, marks) {
    var lh = marks[0][3] * s.H, last = marks[marks.length - 1];
    var y0 = Math.max(0, Math.round(marks[0][1] * s.H - lh * 5)), y1 = Math.min(s.H, Math.round((last[1] + last[3]) * s.H + lh * 5));
    var f = shares(s, y0, y1), h = Math.max(1, y1 - y0), col = f.map(function (v) { return v * h >= Math.max(1, h * .02) - 1e-9; });
    var stop = [], end = col.lastIndexOf(true), win = Math.max(4, Math.round(lh * 3));
    var dense = function (a, b) { a = Math.max(0, a); b = Math.min(s.W, b); for (var t = 0, x = a; x < b; x++) t += f[x]; return b > a && t / (b - a) >= .05; };
    for (var x = col.indexOf(true); x >= 0 && x < end; x++) {
      if (col[x]) continue;
      for (var x2 = x; x2 < end && !col[x2]; x2++);
      if (x2 - x >= Math.max(4, lh * .7) && dense(x - win, x) && dense(x2, x2 + win)) for (var k = x; k < x2; k++) stop[k] = true;
      x = x2;
    }
    return { col: col, stop: stop };
  }
  // The inked column nearest x, or -1.
  function near(col, x) {
    for (var d = 0; d < col.length; d++) { if (col[x + d]) return x + d; if (col[x - d]) return x - d; }
    return -1;
  }

  // Once the picture is in, stretch each marked line to where its printing really begins and ends, by looking at the
  // ink along that line. The first line still starts at the first word found and the last still ends at the last
  // word found. A gap wider than a few letters (the gutter between two columns) stops the stretch. The picture must
  // be loaded with crossOrigin = 'anonymous'. If the picture can't be read, the marks stay as they were.
  function refine(img, marks) {
    if (marks.length < 2 || marks.exact) return marks;
    try {
      var s = sheet(img), W = s.W, H = s.H, stop = around(s, marks).stop;
      return marks.map(function (m, i) {
        var y0 = Math.max(0, Math.round(m[1] * H)), y1 = Math.min(H, Math.round((m[1] + m[3]) * H));
        var col = inked(s, y0, y1, .06), l = Math.round(m[0] * W), r = Math.round((m[0] + m[2]) * W);
        // Start from ink known to be on the line: the first word found, the last word found, or the middle.
        var seed = near(col, i === 0 ? l + 2 : i === marks.length - 1 ? r - 2 : Math.round((l + r) / 2));
        if (seed < 0) return m;
        // Old print can leave more than a line's height between sentences: a line goes on over a gap that wide.
        var gap = Math.max(s.gap, Math.round((y1 - y0) * 1.6));
        var L = i === 0 ? l : walk(s, col, seed, -1, stop, gap), R = i === marks.length - 1 ? r : walk(s, col, seed, 1, stop, gap) + 1;
        if (R <= L) return m;
        return [L / W, m[1], (R - L) / W, m[3]];
      }).reduce(function (all, m, i) {
        // The archive sometimes reads one printed line as two, half a line apart. Two marks with no paper between
        // them are one printed line, and become one mark, as wide as both, found or stretched.
        var p = all[all.length - 1];
        if (p && oneLine(s, p, m)) {
          var o = [p, m, marks[i - 1], marks[i]], l = Math.min.apply(null, o.map(function (x) { return x[0]; })), t = Math.min(p[1], m[1]);
          all[all.length - 1] = [l, t, Math.max.apply(null, o.map(function (x) { return x[0] + x[2]; })) - l, Math.max(p[1] + p[3], m[1] + m[3]) - t];
        } else all.push(m);
        return all;
      }, []);
    } catch (e) { return marks; }
  }
  // Whether two marks lie on one printed line. Across the width they share, find the row of the picture with the
  // most ink inside each mark. Two printed lines always have a thin row between them; one line doesn't.
  function oneLine(s, a, b) {
    var x0 = Math.round(Math.max(a[0], b[0]) * s.W), x1 = Math.round(Math.min(a[0] + a[2], b[0] + b[2]) * s.W);
    var y0 = Math.max(0, Math.round(a[1] * s.H)), y1 = Math.min(s.H, Math.round((b[1] + b[3]) * s.H));
    if (x1 - x0 < s.W * .1 || y1 - y0 < 3) return false;
    var w = x1 - x0, h = y1 - y0, px = s.g.getImageData(x0, y0, w, h).data, luma = [], ink = [];
    for (var k = 0; k < px.length; k += 4) luma.push(px[k] * .3 + px[k + 1] * .59 + px[k + 2] * .11);
    var paper = luma.slice().sort(function (u, v) { return u - v; })[Math.floor(luma.length * .7)];
    for (var y = 0; y < h; y++) { var n = 0; for (var x = 0; x < w; x++) if (luma[y * w + x] < paper * .72) n++; ink.push(n / w); }
    var most = function (t, e) {
      t = Math.max(0, Math.round(t * s.H) - y0); e = Math.min(h, Math.round(e * s.H) - y0);
      for (var y = t, best = t; y < e; y++) if (ink[y] > ink[best]) best = y;
      return best;
    };
    var pa = most(a[1], a[1] + a[3]), pb = most(b[1], b[1] + b[3]), top = Math.min(ink[pa] || 0, ink[pb] || 0);
    if (top < .05) return false;
    for (var y = Math.min(pa, pb); y <= Math.max(pa, pb); y++) if (ink[y] < top / 3) return false;
    return true;
  }

  // The printed column that holds the marks, as [left, right] fractions of the page's width: the ink around them,
  // from a few lines above to a few below, out to the margin or the gutter. Null if the picture can't be read.
  function column(img, marks) {
    if (!marks.length) return null;
    try {
      var s = sheet(img), W = s.W, a = around(s, marks), col = a.col;
      var l = Math.min.apply(null, marks.map(function (m) { return m[0]; })), r = Math.max.apply(null, marks.map(function (m) { return m[0] + m[2]; }));
      var seed = near(col, Math.round((l + r) / 2 * W));
      if (seed < 0) return null;
      var L = Math.min(walk(s, col, seed, -1, a.stop), Math.round(l * W)), R = Math.max(walk(s, col, seed, 1, a.stop) + 1, Math.round(r * W));
      return R - L > W * .15 ? [L / W, R / W] : null;
    } catch (e) { return null; }
  }

  // The scan's own record at the Internet Archive: title, author, year and volume as the archive gives them.
  var abouts = {};
  function about(id) {
    if (!abouts[id]) abouts[id] = json('https://archive.org/metadata/' + encodeURIComponent(id) + '/metadata').then(function (d) {
      var m = d.result || {}, one = function (v) { return [].concat(v || '')[0] + ''; };
      return { title: one(m.title), creator: one(m.creator), date: one(m.date), volume: one(m.volume) };
    }, function () { return null; });
    return abouts[id];
  }
  // The number printed on a page of the scan; otherwise ''. Only numbers the archive read on the pages count (it also
  // fills in the pages between, which goes wrong where a plate or a misread number lies between them). A number read
  // on the page counts if another read near it is in step (a misread number seldom is). A page whose number wasn't
  // read takes its number from the nearest reads either side, if those two are in step with no page missing between.
  // "Near" and "between" count the scan's pages in the archive's own order, which leaves out covers and the like.
  var numbers = {};
  function value(n) {
    n = String(n).toLowerCase();
    if (/^\d+$/.test(n)) return +n;
    if (!/^[ivxlc]+$/.test(n)) return NaN;
    var v = { i: 1, v: 5, x: 10, l: 50, c: 100 }, t = 0;
    for (var k = 0; k < n.length; k++) t += v[n[k]] < (v[n[k + 1]] || 0) ? -v[n[k]] : v[n[k]];
    return t;
  }
  function printed(id, leaf) {
    if (!numbers[id]) numbers[id] = item(id).then(function (m) {
      return json('https://' + (m.good || m.servers[0]) + m.dir + '/' + encodeURIComponent(id) + '_page_numbers.json');
    }).then(function (d) {
      var at = {}, read = [];
      if (d && d.confidence >= 50) (d.pages || []).forEach(function (p, i) {
        at[p.leafNum] = i;
        // Newer files give how sure the reading is; older ones list what was read on the page.
        var seen = 'pageProb' in p ? typeof p.pageProb === 'number' && p.pageProb >= 50 : Array.isArray(p.ocr_value) && p.ocr_value.indexOf(p.pageNumber) >= 0;
        if (p.pageNumber && seen && !isNaN(value(p.pageNumber))) read[i] = String(p.pageNumber);
      });
      return { at: at, read: read };
    }, function () { return { at: {}, read: [] }; });
    return numbers[id].then(function (o) {
      var i = o.at[leaf], read = o.read, n = read[i], a = -1, b = -1, d;
      if (i == null) return '';
      if (n) {
        for (d = -12; d <= 12; d++) if (d && read[i + d] && value(read[i + d]) - value(n) === d) return n;
        return '';
      }
      for (d = 1; d <= 12 && (a < 0 || b < 0); d++) { if (a < 0 && read[i - d]) a = i - d; if (b < 0 && read[i + d]) b = i + d; }
      if (a < 0 || b < 0 || !/^\d+$/.test(read[a]) || !/^\d+$/.test(read[b]) || value(read[b]) - value(read[a]) !== b - a) return '';
      return String(value(read[a]) + i - a);
    });
  }

  window.ScanPage = { find: find, picture: picture, refine: refine, column: column, windows: windows, about: about, printed: printed };
})();
