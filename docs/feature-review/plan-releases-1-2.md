# Plan: releases 1 and 2, built together

From the review of January 1, 2027 (2027-01-01.md). Joe, January 1: "plan release 1 and 2 together now and implement at once", split across agents. Nothing goes live before Joe has previewed it and said yes.

**What it's for:** turn a visit into a habit. Today about 1 in 100 engaged visitors saves a resort or signs up.

## Rules for every part
1. **Nothing leaves the browser that doesn't today.** Places and passes are posted, never put in an address by us, never kept on the server except in an email alert someone asked for.
2. **No guesses.** A fact we don't have is "not known", never "no". A rating marked "?" keeps its "?".
3. **Said once.** One small thing to do next, not three. No pop-ups, nothing that covers the page or steals focus.
4. **Both units, both colour schemes, phone first, keyboard and screen readers.** House style: DESIGN.md. Plain words, no em dashes in site copy.
5. **Pages stay fast:** no more than 10% slower than before, no forecast fetched because someone looked at a list.

## Common base (built first)
- The CMS visit log stays off in code, and its old cookie is dropped from browsers that have it.
- **Ratings are kept each day** for the days ahead (`forecast_snapshots.rating`, `.score`), so release 3 can say what changed.
- `DayRatings`: every resort's place and its rating for each of the next days, from what's stored, kept five minutes. Lists, boards, Compare and "nearby" all read it, so they can't disagree.
- `partials/rating-pill.htm`; `CTMS.kit` (shared script helpers); a script and a style file for each part; `SiteTestCase` for page tests.

## Release 1: regulars

### A. Your hills and your settings (`setup.js`)
- **Your resorts fills itself.** A resort opened on two or more different days joins saved ones on the home page, marked "You check this often", with Save and "Not this one". Counted in the recent list the browser already keeps, and cleared with it.
- **One place to set up:** where you start from, how far you'll go, your passes. On the home page and My resorts; after that it's one line with "Change". It replaces the pass prompt on the home page, and no longer needs a pass.
- **A town typed anywhere can become the starting point:** "Use Philadelphia everywhere?" under trip planner and pass finder results, once.
- **My resorts** says more per card: open today, lifts open, hours, your pass and its blackout days.
- **Menu:** Passes in, My resorts shown on computers too, "Will it snow?" moves to the phone menu's extras and the footer.

### B. What to do after "Should I go?" (`next-step.js`)
- **Nearby on the same days:** this resort and up to three hills within 100 miles rated higher on at least one of the three days, with their ratings, distance, and the drive from you. None higher: say so in a sentence. "Compare these".
- **"Email me the evening before a good day here":** one field, weekends or any day, right there. Someone who already gets other alerts for the resort gets a link that adds only this.
- **The full alert form** leads with good days, ticked. With saved passes: "Not on days my pass is blacked out", kept and respected when sending.
- **The weekend card** uses saved passes, in its preview too.

## Release 2: joined-up planning

### C. Compare (`compare.js`)
- Ratings for the week first, with a sentence naming the best day.
- **The mountains:** open today (lifts, trails), hours today, vertical, summit, trails by difficulty, lifts, night skiing, snowmaking coverage, train or bus, sleeping in the lot, uphill, your pass, the drive from you.
- Add saved and recent resorts with one tap, remove from the table, "Which pass covers these?"

### D. Trip planner (`trip.js`)
- **Must have:** night skiing, train or bus, sleep in the lot, uphill; and a smallest vertical. Says how many were left out because we don't know.
- Each result says its size and what it has that you asked for.
- Tick results and compare them; "Which pass covers these days?"

### E. Lists and boards (`lists.js`)
- Today's or the next day's rating beside every resort in the lists, the boards, the state tables and the pass pages.
- On the six list pages: nearest to you first, and only resorts on your passes.
- Small fixes: /features on the seven days, open resorts on the lost ski areas index, a way from /embed to the forecasts.

## Order, checks, release
1. Base on the working branch. 2. A to E at once, each in its own copy. 3. Merged, docs written, the whole suite, widths 320 to 1440, both schemes, keyboard. 4. Fresh reviewers in rounds until one finds nothing. 5. Joe previews. 6. With a yes: push, live checks, IndexNow for changed hubs only.

**Tests running on these pages** (E-009 to E-031) overlap; noted in the experiment log, not waited for (Joe, December 25). The weekend card's January 26 count stays separate: new good-day sign-ups are `alert_type: good_day`, `placement: verdict`.

**Did it work?** 28 days after release, against December 4 to 31: engaged users who save or sign up (about 1 in 100; aim for 4), users of Compare and the trip planner (93 and 24; aim for twice that), weekly returning users (141).
