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
| GDPR, Article 3 (EDPB Guidelines 3/2018) | A site being reachable from the EU isn't enough; aiming at people there or monitoring them is. Tracking with cookies can be monitoring | Probably doesn't apply today. **It would once we cover the Alps** |
| ePrivacy, Article 5(3) (EDPB Guidelines 2/2023) | Covers more than cookies: a script that sends information back from the browser can count | Analytics' cookieless signals could count, so nothing is sent before Allow |
| Quebec Law 25 (the regulator's guidance) | Functions that identify, locate or profile must be off by default; it names web analytics. The law's own text wasn't readable (403) | Unclear whether it reaches us; we cover Quebec resorts, so we ask |
| Japan, Telecommunications Business Act (law firm summaries) | A published notice, not consent | `/privacy` lists what goes to whom |
| Google Maps terms | Follow Google's EU consent policy | The map waits for a click in Europe |

**Not checked:** the UK regulator's site (it blocks automated reading; treated like the EU), Australia, New Zealand, US state laws.

Sources: [EDPB 3/2018](https://www.edpb.europa.eu/our-work-tools/our-documents/guidelines/guidelines-32018-territorial-scope-gdpr-article-3-version_en), [EDPB 2/2023](https://www.edpb.europa.eu/our-work-tools/documents/public-consultations/2023/guidelines-22023-technical-scope-art-53-eprivacy_en), [CAI, collecting personal information](https://www.cai.gouv.qc.ca/protection-renseignements-personnels/information-entreprises-privees/collecte-renseignements-personnels_entreprises), [Google consent mode](https://support.google.com/analytics/answer/9976101), [Google Maps Platform terms](https://cloud.google.com/maps-platform/terms), [Google EU user consent policy](https://www.google.com/about/company/user-consent-policy/), [IAPP on Japan's rule](https://www.iapp.org/news/a/japan-to-enact-external-data-transmission-rule-of-amended-telecommunications-business-act).

## What we hold

| What | Where | How long |
|---|---|---|
| Alert address, resorts, units, area rounded to about a mile | Our database (DigitalOcean, New York); emails go through Brevo | Until unsubscribed, then 30 days (`Subscription::prunePending`, daily). Never confirmed: about a week |
| Corrections: message, optional email, hashed IP address | Our database | Until someone asks; no automatic limit yet |
| Web server logs: IP address, page address, browser | Our server | 52 daily files (`/etc/logrotate.d/nginx`) |
| Analytics | Google, property 463679309 | Events 2 months, users 14 months (read in Admin, 2026-12-27) |
| Settings, saved places, passes, the analytics answer (`ctms.analytics`), the map answer (`ctms.map`) | The visitor's browser | Until cleared; the analytics answer counts for a year |

## Where it lives
- The rules, and starting and stopping Analytics: `ctmsPrivacy` in `themes/site/layouts/default.htm`.
- The card: `themes/site/partials/privacy-choice.htm`, `initPrivacy()` in `site.js`. `track()` sends and keeps nothing while Analytics is off. The map: `whenMapAllowed()`.
- The emailed links (`/alerts/manage/…`) have no analytics, so no question either.

## Look again when
- **The Alps go live:** GDPR very likely applies then. Check whether we need a representative in the EU, a German or French privacy page, and a record of consent.
- We add ads, accounts, payments, or any new outside service.
- Canada or Europe passes about 10% of visitors.
- Google changes consent mode, or once a year (next: December 2027).
