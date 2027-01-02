# Privacy: what we do, why, and when to look again

Decided 2026-12-27. This is our reading of the sources below, not legal advice. What visitors are told is on `/privacy`; keep the two in step.

## The decision
- **Ask first in Europe, Ontario and Quebec.** Google Analytics isn't loaded until the visitor chooses Allow. Ontario is included because browsers can't tell its time zone from Quebec's.
- **No banner elsewhere.** Analytics runs unless the visitor turns it off or the browser sends Global Privacy Control.
- **Everyone** can change it from "Privacy choices" in the footer or on `/privacy`. We ask again after a year.
- **In Europe the Google map waits for a click.** Place search loads Google only once they type.
- **Second safeguard:** Google's consent settings deny Analytics cookies where Google itself places the visitor in the EU/EEA, the UK, Switzerland or Quebec, whatever their clock says.

## Why
Traffic, Nov 27 to Dec 26, 2026: 1,600 active users in Analytics (1,244 US, 59 Canada of which 7 Quebec, 7 EU and UK); 733 search clicks (680 US, 37 Canada, 7 EU and UK).

| Rule | What it says | For us |
|---|---|---|
| GDPR, Article 3 (EDPB Guidelines 3/2018) | A site being reachable from the EU isn't enough; aiming at people there or monitoring them is. Tracking with cookies can be monitoring | Very likely applies from the day the Alps go live: we cover resorts there, in euros and francs, and count visits |
| ePrivacy, Article 5(3) (EDPB Guidelines 2/2023) | Covers more than cookies: a script that sends information back from the browser can count | Analytics' cookieless signals could count, so nothing is sent before Allow |
| Quebec Law 25 (the regulator's guidance) | Functions that identify, locate or profile must be off by default; it names web analytics. The law's own text wasn't readable (403) | Unclear whether it reaches us; we cover Quebec resorts, so we ask |
| Japan, Telecommunications Business Act (law firm summaries) | A published notice, not consent | `/privacy` lists what goes to whom |
| Google Maps terms | Follow Google's EU consent policy | The map waits for a click in Europe |

**Not checked:** the UK regulator's site (it blocks automated reading; treated like the EU), Australia, New Zealand, US state laws.

Sources: [EDPB 3/2018](https://www.edpb.europa.eu/our-work-tools/our-documents/guidelines/guidelines-32018-territorial-scope-gdpr-article-3-version_en), [EDPB 2/2023](https://www.edpb.europa.eu/our-work-tools/documents/public-consultations/2023/guidelines-22023-technical-scope-art-53-eprivacy_en), [CAI, collecting personal information](https://www.cai.gouv.qc.ca/protection-renseignements-personnels/information-entreprises-privees/collecte-renseignements-personnels_entreprises), [Google consent mode](https://support.google.com/analytics/answer/9976101), [Google Maps Platform terms](https://cloud.google.com/maps-platform/terms), [Google EU user consent policy](https://www.google.com/about/company/user-consent-policy/), [IAPP on Japan's rule](https://www.iapp.org/news/a/japan-to-enact-external-data-transmission-rule-of-amended-telecommunications-business-act).

## What we hold

| What | Where | How long |
|---|---|---|
| Alert address, resorts, passes, days, units, area rounded to about a mile, what was sent and when | Our database (DigitalOcean, New York); emails go through Brevo | Until unsubscribed, then 30 days (`Subscription::prunePending`, daily). Never confirmed: about a week |
| Trips to watch: dates, resorts or area, passes, and the ratings we last wrote about | Our database; emails go through Brevo | The day after the trip (`ctms:send-trips`), or when removed. Never confirmed: about a week |
| "Were you there?": how many gave each answer, per resort and day. Not who, when or in what order (`DayVotes`) | Our database | For good: they're only counts |
| Corrections: message, optional email, hashed IP address | Our database, and emailed to us through Brevo | Until someone asks; no automatic limit yet |
| Opens and clicks on our emails | Brevo, which adds the tracking itself (seen in a sent email, 2026-12-27). By reports it can't be turned off per email or on a standard plan; "anonymous" tracking in the account's settings stops it naming the person. Checked with Joe's account 2026-12-29: that setting exists but covers the whole account, which also sends for client sites; /privacy tells people opens and clicks are recorded | Brevo's own limits |
| Counts of lookups, sign-ups and corrections per IP address, to stop abuse (`Throttle`) | Our server's cache | A minute, an hour or a day; for answers to "Were you there?" 35 hours |
| Web server logs: IP address, page address, browser | Our server | 52 daily files (`/etc/logrotate.d/nginx`) |
| Analytics | Google, property 463679309 | Events 2 months, users 14 months (read in Admin, 2026-12-27) |
| Settings, saved places, passes, the analytics answer (`ctms.analytics`), the map answer (`ctms.map`) | The visitor's browser | Until cleared; the analytics answer counts for a year |

## What we use it for, and on what ground (GDPR, Articles 6 and 30)

| Use | Whose data | Ground | Who else gets it | Leaves Europe? |
|---|---|---|---|---|
| Alerts by email | People who sign up and confirm | Their permission; every email can stop it | Brevo (France) | Yes: stored in New York |
| Analytics in Europe, Ontario and Quebec | Visitors who choose Allow | Their permission; the switch on `/privacy` takes it back | Google | Yes |
| Analytics elsewhere | Visitors | Our interest in knowing which pages are used | Google | Not from Europe |
| Google map and place search | Visitors who choose "Show the map", or type in the search box | Permission for the map; for search, what they asked for | Google | Yes |
| Corrections | People who send one | Our interest in getting facts right | Brevo | Yes |
| Server logs and abuse counts | Every visitor (IP address) | Our interest in keeping the site up and safe | DigitalOcean | Yes: New York |

No other company sees a visitor who just reads a page in Europe: styles and scripts come from our own server (Bootstrap was on jsDelivr until the Alps release).

## Kept out of logs and Analytics
- Passes and the starting point are posted (`data/place.json`, `data/drive.json`, `passes/best.json`), so the pass card and saved lists keep them out of the request log. The trip planner, pass finder, pass planner and Compare are ordinary shareable addresses, so what's picked there is in the address, the log and Analytics' page address.
- A looked-up place is rounded to two decimals before any weather service gets it, typed or shared.
- Analytics gets a page address without the place, and the title "A place looked up", because the page's own title names it. After a lookup on the page it's switched off until the next page.
- A browser that blocks storage can't remember an answer, so it isn't asked and gets no Analytics.
- An answer given in another tab, or on a later page before going Back, applies at once (`pageshow` and `storage` in `initPrivacy()`).

## Where it lives
- The rules, and starting and stopping Analytics: `ctmsPrivacy` in `themes/site/layouts/default.htm`.
- The card: `themes/site/partials/privacy-choice.htm`, `initPrivacy()` in `site.js`. `track()` sends and keeps nothing while Analytics is off. The map: `whenMapAllowed()`.
- The emailed links (`/alerts/manage/…`) have no analytics, so no question either.

## Look again when
- **Someone asks about Europe:** GDPR very likely applies once the Alps are live. A site outside the EU and UK usually has to name a representative there; Joe decided on 2026-12-27 to launch without one, knowing that. Never claim to have one. Look at this again if a regulator or visitor asks. Still to check: a German or French privacy page, and a record of consent.
- We add ads, accounts, payments, or any new outside service.
- Canada or Europe passes about 10% of visitors.
- Google changes consent mode, or once a year (next: December 2027).

## What the browser keeps since releases 1 and 2 (January 2027)

None of it is sent to us as such; /privacy names each in words.

- `ctms.recents`: each entry also has `days` (different days it was opened on) and `last`. A resort opened on two days, the last within a month, is asked for by name (`/embed/{slug}.json`) to draw it on the home page, like a saved one.
- `ctms.notMine`: up to 50 resorts they told us not to suggest. `ctms.nearNo`: up to ten places (rounded) they didn't want as a starting point.
- `ctms.list` (this tab only): nearest first, only my passes.
- Alerts: a resort's good-day alert can now keep pass products (`subscriptions.passes`), as an area's could. The link that adds good days to alerts already on carries a key, not the passes (kept a week in our own cache).

## The CMS's own visit log (found and stopped January 1, 2027)

October CMS keeps "internal traffic statistics" unless told not to. From November 11, 2026 it saved each page view with the full IP address, a visitor number and the browser, with no end date, and set a five-year cookie, `oc_clid`, for everyone, Europe included. /privacy didn't mention it, and nobody used it: the admin pages that show it are off.

- **Stopped** on the live site on January 1, 2027 (evening, Eastern). `config/dashboard.php` keeps it off for every copy of the site, and a test checks it.
- **Erased:** the IP address, visitor number and browser of all 70,316 saved views. The page and the time remain, which say nothing about who.
- **The cookie** is dropped from a browser that still has it, on its next visit (`Plugin::boot`). That code can go in 2032, when the last of them would have run out.
- After an October update, check that no new module has started counting visits: the cookies a fresh browser gets should be `october_session` only.
