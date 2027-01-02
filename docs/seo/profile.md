# SEO profile: cantheymakesnow.com

Kept by the seo-loop skill. Facts here are specific to this site; the rules are in the skill's rulebook.md and the process in its playbook.md. Set up 2026-12-15.

## Site

- URL: https://cantheymakesnow.com
- Owner: ours (Albright Labs side project). Joe approves every change.
- Tests don't hold product work (Joe, 2026-12-25): features and page changes ship when they're ready, even on pages under test. Log the overlap on the affected experiment rows, and log title or description changes as their own experiments.
- Goal: readers who come back. Search and AI answers should bring people to resort forecasts, the guides and the tools; alert sign-ups are the only real conversion.
- Page types: home; 1,591 resort pages (/resorts/{slug}: 353 US, 130 Canada, 299 Japan, 215 Austria, 209 France, 190 Switzerland, 164 Italy, 9 Australia, 22 New Zealand); state, province, prefecture and region hubs (/resorts/{state}), with country and region pages above them (/resorts/japan, /resorts/tohoku, /resorts/western-canada and others); /resorts index; season passes (/passes, 51 pass pages, /passes/planner); lost ski areas (/lost-ski-areas, state lists, 87 area pages); live rankings (/snow-forecast, /snowmaking-forecast, /early-season, /season); tools (/compare, /trip-planner, /will-it-snow, /embed widget, /alerts); guides (/snowmaking-guide, /snowmaking-science, /snowmaking-history, /how-it-works); /sitemap, /privacy.
- Seasons or peaks: November to March. Demand follows cold snaps: "can they make snow" searches fall in warm spells.
- Local business: no.
- Markets and languages: US, Canada (since 2026-12-16), Japan, Australia and New Zealand (since 2026-12-26), in English.
- YMYL topics: no.

## Setup that matters for SEO

- CMS and stack: October CMS 4 on Laravel 12, PHP 8.3. Pages are Twig files in `themes/site/pages`; data and SEO helpers in the plugin `plugins/albrightlabs/cantheymakesnow` (`classes/Sitemap.php`, `components/Locations.php`). Titles and descriptions are `meta_title` / `meta_description` in each page file; resort and state titles are built in the plugin.
- Deploys: push to `main` deploys to production through Envoyer (project 125067). Since 2026-12-11 the site runs on the albright.software server (Forge site 3546348). No staging. Check the live HTML after each release (rulebook §5.3).
- Web root is the repository root, so private files must be blocked by nginx. On 2026-12-15 the old server's deny rules were added to the new server's nginx config: /docs/, /storage/, /vendor/, composer files, root .md files and plugin/theme source return 404. Keep docs/seo/ blocked if the server moves again.
- Sitemap: https://cantheymakesnow.com/sitemap.xml, built by `classes/Sitemap.php`, real last-modified dates; a test fails if a public page is missing. 302 URLs on 2026-12-15; 579 on 2026-12-19 (about 560 after the lost-area changes: small-state lists fold into the index).
- robots.txt: a static file in the web root (nginx serves it). Blocks /admin and the ?address= and ?lat= lookup URLs.
- Structured data: home has WebSite, Organization and WebApplication; resort pages SkiResort, BreadcrumbList and FAQPage (dated quick answers); guides Article, BreadcrumbList and FAQPage. FAQ rich results ended May 2026, so FAQ data earns nothing in Google but matches the visible text.
- IndexNow / Bing: IndexNow live since 2026-10-25 (daily `ctms:indexnow` at 11:00 UTC). Bing Webmaster Tools added by import from Search Console.
- Pages kept out of search on purpose: /embed?resort= and /compare?r= variants canonicalize to their base page (51 "alternate page" URLs in Search Console, expected); /my-resorts is noindexed.
- AI access policy: robots.txt allows every crawler, training crawlers included. Search Console's generative AI control not checked yet (assumed off). No CDN.
- Authors and entity: Organization markup; no bylines or author pages.

## Data sources

| Source | Access | Notes |
| --- | --- | --- |
| Search Console | Chrome, reading only | `sc-domain:cantheymakesnow.com`. Date ranges work in the URL: `&start_date=YYYYMMDD&end_date=YYYYMMDD&breakdown=page|query|country`. The generative AI report is `/performance/search-analytics/ai?...`. |
| GA4 | Chrome, reading only | Account 150984134, property 463679309 (G-2QX58NHYF6). Internal traffic filtered (`?internal=on`). GA4 has a native "AI Assistant" channel here. Key events since 2026-12-06: lookup, compare_resorts, embed_copy (usage, not conversions); alert_signup to be marked after the first real sign-up. |
| Bing Webmaster Tools | Chrome, reading only | Search Performance and AI Performance (Copilot citations). |
| Leads by channel | none | Alert subscribers are the only conversion; not recorded by channel. |

## Measurement

**North star: weekly returning users.** People who come back are the point of the site (saved resorts, alerts, the Thursday email, "Should I go?"). Read it in GA4 under Reports > Retention (returning users, by week) or an exploration with "New / established" as the dimension and weeks as rows. Exclude the countries under Known exclusions. Baseline: take it in the first weekly run after 2026-12-19. Taken 2026-12-28 from GA4's User acquisition report, which has an exact "Returning users" column: 141 (Dec 19–25), 166 (Dec 12–18), 19 (Nov 21–27), all countries. Use that column every week; the "about 87" in the 2026-12-21 report was an estimate and too low.

**Events** (site.js `track()`; names are stable, change them only with a note here):

| Event | When | Parameters | Key event |
| --- | --- | --- | --- |
| `lookup` | A forecast lookup | `lookup_type` (resort, location, place) | Yes (usage) |
| `alert_signup` | An alert sign-up is accepted | `placement`: home, snow, trip or season for the weekend email's own card, else form; `alert_type`: resort, area, weekend (weekend email only), area_weekend (both), pass_news (sale alerts); `good_day`: 1 when good-day alerts were ticked | Yes (marked 2026-12-19) |
| `location_saved` | A visitor sets where they travel from (pass card) | `method`: typed or device | No |
| `pass_best_distance` | The pass card's distance changes | `radius` (miles, or hours with `unit` h; 0 for any), `unit` (mi or h) | No |
| `pass_best_window` | The pass card's window changes | `window` (hours: 24, 48, 72, 168) | No |
| `favorite_saved` | A resort or place is saved | `place_type` | Yes (starred 2026-12-28) |
| `pass_saved` | A season pass is added | `pass_id`, `pass_count` | Yes (starred 2026-12-28) |
| `pass_plan` | A plan is checked in the pass planner | see site.js | No |
| `pass_best_more`, `resort_sort` | "View more" on the pass card; a sort order picked for saved resorts | see site.js | No |
| `verdict_seen` | "Should I go?" half in view, once per resort page view | `rating` | No |
| `webcam_click`, `official_site_click` | Outbound from the resort glance card | `link_domain` | No |
| `compare_resorts`, `embed_copy`, `correction_suggested` | As named | | compare and embed yes (usage) |

**Email visits:** every link in alert and weekend emails carries `utm_source=email&utm_medium=email&utm_campaign=alert|weekend` (not the manage or unsubscribe links), so email-driven sessions show under that source/medium.

## Known exclusions

- **Ontario, Quebec and Europe count low from the day the privacy card shipped (built 2026-12-27; see `docs/privacy.md` for the reasons).** Visitors there are in GA4 only if they choose Allow, and visitors anywhere who turn it off or send Global Privacy Control aren't in it at all. For Canada, trust Search Console clicks over GA4 users.
- GA4 visits from Singapore, China and Vietnam (bots; 93, 42 and 27 users in the 28 days to 2026-12-13). On 2026-12-21 the bots showed as Beijing on Windows (32 users, 0 seconds, 6% engagement).
- **Not bots: Ashburn, Newark and Alexandria on iOS.** They're real iPhone users whose traffic Apple's iCloud Private Relay routes through data-centre cities. Ashburn had 70 users on Dec 14–20, 62 of them on iOS, with 61% engagement and a 39% key-event rate. Keep them in every count.
- Joe is near Lehighton, PA and checks Pocono resorts (Camelback, Blue Mountain, Jack Frost, Shawnee) himself; GA4 filters his devices, Search Console can't. Treat single-digit click changes on those pages with care.
- Big-name resorts (Stowe, Breckenridge, Park City, Alta, Vail) rank at positions 35 to 50 against the resorts' own sites and big brands; tracked, not chased (rulebook §2.1, grow where competition is thin).

## Baseline

| Window | Clicks | Impressions | Position | Note |
| --- | --- | --- | --- | --- |
| 2026-12-06 to 12-12 (7 days) | 317 | 10,000 | 10.4 | 168 clicks and 3,470 impressions from Google's AI features; 305 clicks from the US |
| 2026-11-15 to 12-12 (28 days) | 437 | 15,000 | 14.1 | 300 pages indexed; 0 independent linking sites |
| 2026-11-29 to 12-05 (7 days) | 61 | 2,240 | 20.9 | before the Dec 5 release took effect |

## History

| Date | Change | What it taught |
| --- | --- | --- |
| 2026-12-30 | Resort facts as answers: quick answers on every resort page, open today, lift hours and nights on state and region pages, ten "which resorts" pages (b006d5d, E-026 to E-029); October CMS 4.4.16 earlier that day | IndexNow got only the 199 new and changed hub pages (the daily run sends the resort pages anyway): no rush of crawling, load under 1 |
| 2026-12-29 | The Alps: 778 resorts in Austria, France, Italy and Switzerland (3bbe37e, E-025) | Telling IndexNow about 2,025 pages at once brought a burst of crawling: 15 of 100 test loads got the busy page for a few minutes. Send big batches at a quiet hour |
| 2026-12-19 | Resort hub releases (histories, snowmaking facts, lift status and history, webcams, sidebar layout), lost ski areas (R10), then a design, security and SEO pass: breadcrumbs and footer on the lost pages, thin lost pages given facts or folded into the index, no-snowmaking answers first, Canada named in titles and descriptions, info tips out of headings, Organization and breadcrumb data | — (E-009, E-010) |
| 2026-12-16 | Canada: 61 resorts, provinces and /resorts/canada, forecast by Open-Meteo (2b35e4d); 10-day model snow outlook on resort pages (b00d7e3) | — |
| 2026-12-16 | Region pages (6), /resorts?states= combined view (noindex), early-season ?states= filter (82f0bfe) | Built for a backlink request (NYSkiBlog asked for a NY + VT link) |
| 2026-12-15 | nginx deny rules restored after the server move | A server move can silently drop web-server rules: check private paths after every move |
| 2026-12-11 | Moved to the albright.software server | — |
| 2026-12-07 | /snowmaking-science and /snowmaking-history (cited sources); indexing requested | — |
| 2026-12-07 | Elevation-aware wet-bulb | — |
| 2026-12-06 | Season stats, /season leaderboards, daily history logging | Original data nobody else keeps free is the site's best linkable asset |
| 2026-12-05 | 132 more resorts (251 in 34 states), /snowmaking-guide, dated quick answers with FAQ data, footer links to every state | Clicks went from 61 to 317 a week; the guide became the top page within a week |
| 2026-11-30 | Visual /sitemap; sitemap.xml with real last-modified dates; sitemap test | Guard SEO basics with tests |
| 2026-11-19 | Four outreach emails to ski blogs and clubs | No replies; cold email rarely earns links |
| 2026-11-17 | Resort titles "{Name} Snow Forecast & Snow Report" | Titles should use searchers' words |
| 2026-11-16 | Example links to robots-blocked ?address= URLs nofollowed | Internal links to blocked URLs show as errors |
| 2026-11-10 | State pages, leaderboards, widget, "Will it snow?" | Hubs give long-tail pages a place in the structure |
| 2026-10-25 | /resorts/{slug} URLs, JSON-LD, IndexNow, Bing | One stable URL per entity comes first |

## Open checks

| Date | Check |
| --- | --- |
| 2026-12-22 | /resorts/maryland indexed? (E-002; indexing requested 2026-12-15). Done 2026-12-21: yes |
| 2026-12-28 | Have favorite_saved and pass_saved shown in GA4 yet? Done 2026-12-28: yes. Dec 19–25 had 11 pass_saved (9 users) and 2 favorite_saved (2 users). Both can be starred as key events now |
| 2027-01-05 | E-015: the guide's click-through rate since the revert; Google's snippets show "28°F (−2°C)" style units; the 5 weak pages at 3+ internal links |
| 2027-01-13 | Search Console's "Not found (404)" (email of 2026-12-30): six addresses, crawled Dec 29: five region codes (/resorts/it-42, fr-43, it-34, fr-26, ch-vs), probably shown for a short time around the Alps release, and /lost-ski-areas/kyoto/hieizan, listed but without a page of its own. Redirected (301) since 2026-12-30 (d50cca8), and "Validate fix" started the same day, with Joe's yes. Has it passed? The other groups then were normal: 744 alternate pages (Compare and Widget links), 506 crawled but not indexed (mostly Alps pages, a day old) |
| 2027-01-05 | The pass pages (/passes, epic, ikon, mountain-collective) out of "Crawled, currently not indexed"? If not, that's for E-008 to solve before its Jan 15 read. Done 2026-12-28: yes, all four are out and getting impressions. /passes/indy is "Discovered, currently not indexed", never crawled (E-023) |
| 2027-01-16 | E-009 read (overlapped: Kentucky's third link and the shorter lost-area titles shipped early, 2026-12-25, E-017) |
| 2027-01-19 | E-011 read (confounded: NOAA in US resort titles and the bigger verdict band shipped 2026-12-25, E-017 and E-018) |
| 2027-01-02 | E-003: AI referral sessions and resort click-through rate at 28 days |
| 2027-01-12 | E-004 and E-005 at 28 days |
| 2027-01-13 | E-006: region pages indexed and getting impressions |
| 2027-01-13 | E-007: Canadian pages indexed; Canadian clicks vs the Dec 6–12 baseline |
| 2027-01-15 | E-008 read (overlapped: the planner and sale-alert links and the drive-time pass finder shipped 2026-12-25, E-018) |
| 2027-01-30 | E-033 at 28 days: /how-we-did indexed, trips watched, answers given |
| 2027-01-30 | E-032 at 28 days: saves, sign-ups, Compare and trip planner users, weekly returning users |
| 2027-01-26 | E-025 at 28 days: European pages indexed and getting impressions; Google's crawl rate and any 503s in Search Console's crawl stats after Dec 29 |
| 2027-01-22 | E-017 (titles) and E-018 ("Should I go?" and the resort band) at 28 days |
| 2027-01-20 | E-012: /passes/planner indexed and getting impressions |
| When it happens | Star favorite_saved and pass_saved as GA4 key events once they first show (alert_signup marked 2026-12-19) |
| Monthly | Search Console's generative AI control and AI impression share (not shown for this property yet) |
