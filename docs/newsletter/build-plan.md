# Newsletter build plan

Written December 29, 2026, from plan.md (December 17). Nothing built yet.

## What has changed since plan.md

- **Its main section already exists.** The Thursday "where to ski this weekend" email (`ctms:send-weekend`, 4 PM local time, opt-in) went live on December 19. A second Thursday email with the same picks would compete with it.
- **The number of the week exists too:** the weekly State of the season pages, and from February 1 the monthly snow awards.
- **There are 7 subscribers in all.** The question isn't how to send a newsletter, it's whether people want one.

**Recommendation: don't build a separate newsletter. Grow the Thursday email into it.** That's about a fifth of the work in plan.md: no new list, no issues table, no backend editor, and the consent, unsubscribe and sending code are already live.

## Release 1: find out if people want it (one small release)

**Built December 29, 2026** (partials/weekend-signup.htm; the sample is `Alerts::weekendSample()`). Joe agreed to grow the Thursday email. In GA4: `alert_signup` with `alert_type` weekend and `placement` home, snow, trip or season. Count confirmed sign-ups in the database four weeks after it goes live.

1. **A sign-up people can see.** Today the weekend email is a tick-box inside the area alert form. Add a one-field card, "Where to ski this weekend, every Thursday": a town and an email. Place it on the home page, /snow-forecast, /trip-planner results and /season. It uses the same confirm-by-email step.
2. **A sample.** /alerts shows last Thursday's email for a sample town, so people see what they'd get.
3. **Count it.** `alert_signup` with `alert_type: weekend` is already a key event in GA4.

**Go or park, after 4 weeks in season:** go at 25 or more confirmed; park under 10; in between, move the card and give it another 4 weeks.

## Release 2, only on "go": make it worth opening

1. **Number of the week**, by itself: one line and a link from the newest State of the season page (or the snow awards in the first week of a month), for the reader's part of the world.
2. **Three short stories**, written by hand: a small file, `data/weekend-notes/2027-01-21.json`, with a headline, one or two sentences in our own words and the source's link. With no file that week, the section isn't there. A Claude run can draft it on Wednesdays; Joe approves the file, so nothing goes out that Joe hasn't read.
3. **A reader question** at the end, with replies going to an address Joe reads.

## Release 3, after four good issues

- A web copy of each issue, not indexed.
- An edition without a town, for people who want the whole country.
- Sponsors stay out: they'd change what "no ads" means on every page.

## Checks before the first send of release 2

- A postal address in the footer (US law asks for one in marketing email; a PO box is fine).
- /privacy: what the email is and what Brevo counts.
- Brevo's daily limit against the list's size. The account is shared with client sites.

## Decisions for Joe

| Decision | My suggestion |
| --- | --- |
| Grow the Thursday email instead of a separate newsletter? | Yes |
| Name | "The Thursday Snow Report" |
| Go and park numbers | 25 and 10 confirmed, after 4 weeks |
| Reply address | hello@ on this domain, forwarded to you |
| Postal address | A PO box, if you'd rather not use the office's |

## Notes from building release 1 (December 29, 2026)

- The card shows a real pick near a big town (Boston, Munich or Tokyo, by the visitor's country), near the trip's town on the trip planner, or near their saved starting point (`/weekend/picks.json`). It shows none when the better day isn't at least Fair.
- It asks only for a town. It covers 200 miles, or 300 where the nearest resort is further (Sydney), and says so when nothing is in reach (Miami, London) instead of confirming an email that would never come.
- For someone who already gets other alerts at that place, the link we send adds the weekend email to them.
- Before summer: a hill with an opening day and no closing day on file still counts as open in July, so a July email is possible near such hills. Add closing days in late February, or have the season rule close them after May.
- December 30: the card shows the email's first three picks as a table, and the email was redrawn to match (with the sample on /alerts), so what people see is what they get.
