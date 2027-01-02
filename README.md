# Can They Make Snow?

[cantheymakesnow.com](https://cantheymakesnow.com) answers two questions for ski resorts and towns in the US, Canada, Austria, Switzerland, France, Italy, Japan, Australia and New Zealand: can they make snow right now, and is it going to snow? It takes the hourly forecast (NOAA's National Weather Service in the US, Open-Meteo everywhere else), works out the wet-bulb temperature for every hour, and turns it into a YES or NO, the next snowmaking window, new-snow totals and a 7-day outlook. Around that sit resort pages, season pass tools, trip planning, email alerts and a record of the season.

A free project by Albright Labs. The public list of every feature, a sentence or two each, is [/features](https://cantheymakesnow.com/features), kept in `plugins/albrightlabs/cantheymakesnow/data/features.json`. Add a line there when you add a feature (groups in multiples of three: a test holds it).

## What's on the site

**Forecasts**
- **Home and lookups** (`/`): search any town or ski resort in the countries above, or use your location. A YES/NO answer at the base and the summit, the wet-bulb gauge, a 48-hour chart, the next snowmaking window, new snow, weather now and the 7-day outlook. Towns answer in place with a shareable address; resorts open their own page.
- **Will it snow?** (`/will-it-snow`): the same lookup, snow first.
- **Snow forecast** (`/snow-forecast`) and **snowmaking forecast** (`/snowmaking-forecast`): resorts ranked by new snow, and by hours they can make snow, over the next 48 hours.
- **The map**: every resort and recently checked town, coloured by snowmaking or new snow.

**Resort pages** (`/resorts/{slug}`, and state pages like `/resorts/vermont`)
- "Should I go?": the next seven ski days rated Powder day, Good, Fair or Poor with plain reasons, three in detail on the resort page (with an hour-by-hour strip and the evening on night-skiing nights) and four more in short (an early look where their snow comes from the weather models). `DayVerdict` weighs new snow (how much, how light from snow to water, and when it falls), rain against snow up top (NOAA's snow level, the summit forecast or the lapse rate), wind at each mountain's learned limit (`WindLimits`, `ctms:learn-wind-limits` weekly, from the gusts and lift holds `ctms:log-verdicts` records), wind chill, fog, sun after a storm, ice and spring snow, trails open (`LiftAlerts::trailsLately`), snowmaking and holiday crowds (`Holidays`, a note only). Night skiing hours are in `data/night-skiing.json` (`NightSkiing`), researched from the resorts' sites. Every resort keeps its week (`last_verdict`) for the cards, planners, emails and alerts. Days past NOAA's snow amounts are an early look, with snow from the model outlook.
- A runs and lifts map (difficulty, "snowmaking tonight", terrain or satellite) from OpenSkiMap.
- About: the resort's history, trails by difficulty, snowmaking facts, lifts by exact type with names, vertical drop, and lifts through the years.
- This season: the daily snowmaking calendar, snowmaking and snowfall charts and season bests.
- Live lift and trail status, webcams, season passes that cover the resort, nearby resorts, and "Suggest a correction".
- `/resorts` lists every resort by state.

**Season passes**
- **Passes compared** (`/passes`): Epic, Ikon, Indy, Mountain Collective and the regional passes of each country side by side, and a pass finder for your own resorts.
- **Pass pages** (`/passes/{pass}`): the resorts we track on a pass, its blackout dates, and a date checker.
- **Pass planner** (`/passes/planner`): the resorts and days you'll ski, against every product. Passes that cover it all come first, cheapest first, with the best pair of passes when no single one does.
- **Best on your passes**: the card on the home and forecast pages ranks your saved passes' resorts by new snow and snowmaking over the next 24, 48 or 72 hours or 7 days, with each day's rating, within a distance you choose, in miles or hours of driving.

**Planning**
- **Trip planner** (`/trip-planner`): pick days and an area (a town and distance, or a state), optionally your pass, and get resorts ranked by how good those days look, then new snow and snowmaking. Must-haves (night skiing, train or bus, sleep in the lot, uphill, vertical), and ticked results go to Compare.
- **Compare** (`/compare`): up to four resorts side by side: the best day, each day's rating, the mountains (size, lifts, hours, night skiing, trains), your pass and the drive.
- **My resorts** (`/my-resorts`): resorts you saved or checked recently, with what's open today and your pass's blackout days, kept in your browser. Ones opened on two different days also show on the home page by themselves.
- **Your settings, once**: where you start from, how far, and your passes, on the home page or My resorts; every tool reads them.
- **After "Should I go?"**: nearby hills rated higher on the same days, and a one-field good-day email.
- **Trip watch** (on `/trip-planner`): dates weeks ahead, what's known about them now, and emails as the forecast reaches them.
- **How we did** (`/how-we-did`): our warnings and forecasts beside what followed; "Were you there?" on resort pages.

**Email**
- **Resort alerts**: snowmaking windows and powder forecasts for one resort.
- **Area alerts**: powder at any resort within a distance of a place, optionally only resorts on your passes.
- **The Thursday weekend email**: where to ski this weekend near you, with Saturday's and Sunday's ratings.
- **Good-day alerts**: the evening before a day rated Good or Powder, at a resort or in an area, on the days of the week you pick.
- **Pass sale alerts**: when passes go on sale, prices are about to rise and sales are about to end.
- **Lift alerts**: when lifts start running again at a resort you follow.

Every list is double opt-in, with manage and one-click unsubscribe links (`/alerts`).

**The season and history**
- **The season** (`/season`): the daily snowmaking index across all resorts and the season leaderboards. **State of the season** (`/season/week/{week}`) is one page per completed week, ranked by region. Japan has its own (`/season/week/{week}/japan`, from the week of Dec 28, 2026), and so do Europe (`/europe`) and Australia and New Zealand (`/australia-new-zealand`, from April), each in its own time zone.
- **Early season** (`/early-season`): resorts ranked by snowmaking hours so far.
- **Lost ski areas** (`/lost-ski-areas`): closed ski areas in every country we cover, by country and state, with pages for the ones with a history or mapped runs. Japanese names OpenSkiMap has wrong are corrected in `data/lost-names.json`.
- **Snowmaking guide** (`/snowmaking-guide`), **the science** (`/snowmaking-science`) and **the history of snowmaking** (`/snowmaking-history`).

**Tools and the rest**
- **Website widget** (`/embed`): a resort's forecast card for other sites (`embed.js`).
- Share cards for every lookup (`/share.png`), °F/°C and the country switch (`classes/Scopes.php`: North America by default, the US, Canada, Europe or one of its four countries, Japan, or Australia and New Zealand).
- **The size rule, the same in every country:** 2 or more lifts and 100 m or more of vertical on ski lifts (sightseeing ropeways don't count), open to the public, running this season; one ticket is one resort. Checked against OpenSkiMap in December 2026: `docs/international/missing-resorts.json` has the 186 areas at the rule we weren't tracking: the 106 added and the 80 left out, with why; `updates/seeds/resorts-2027.json` is the 106 it added. Resorts tracked before the rule stay. A resort that closes for good is switched off in a migration and added to `Resort::RETIRED`, which sends its page to its state's.
- **Japan:** 299 resorts in 25 prefectures (`updates/seeds/resorts-japan.json`, the best-known 47, `resorts-japan-2.json` and 17 in `resorts-2027.json`, every other area at North America's bar of 2+ lifts and 100 m+ vertical that said it's operating this winter; lodge and top-lift points from OpenSkiMap), forecast by Open-Meteo. Prefectures use our own two-letter codes (`Resort::PREFECTURE_NAMES`), never shown: `stateLabel` prints the prefecture's name. Japanese resorts rank only with Japan chosen in the switch (`data-cc="jp"`, `data-scope="jp"`); navigation to them (footer, directory, region links) always shows (`data-cc-nav`). Japanese holidays are in `Holidays`.
- **Europe:** Austria, Switzerland, France and Italy at North America's bar (`updates/seeds/resorts-europe.json`), forecast by Open-Meteo. States and regions use ISO codes ("AT-7", "FR-73"; `classes/Europe.php`), never shown. Villages that share one mapped ski area (Tignes and Val d'Isère) each get the runs and lifts nearest them (`village` in `data/resort-ids.json`). How the list was built is in `docs/international/europe`.
- **Australia and New Zealand:** resorts at North America's bar (`updates/seeds/resorts-anz.json`), forecast by Open-Meteo, with our own two-letter state and region codes (`Resort::AU_STATE_NAMES`, `NZ_REGION_NAMES`). Their winter is June to early October, so `Hemisphere` gives them their own season start (April 1) for the logs and stats, the spring-snow rule runs September to December, and with no published dates November to May counts as the off-season. Their holidays (King's Birthday, Matariki, school holidays) are in `Holidays`.
- **Open-Meteo budget:** `OpenMeteoBudget` does all the asking and has each plan's limits. **Free** (no key): 10,000 calls a day, so forecasts every 3 hours at priority resorts and 4 at the rest, the outlook every 12. **Paid** (Standard, 1 million a month): every 3 hours, the outlook every 12; past 27,000 calls a day quiet resorts wait 12 hours, and past 30,000 only priority resorts are fetched, which keeps a normal month under a million. Closed for the season: every 12 hours and 24, on both. Each request asks for ten fields, which counts as one call. The day's count and the resorts' saved forecasts are in their own cache store (`kept`, `config/cache.php`), so a deploy's `cache:clear` doesn't reset them. If Open-Meteo refuses a request, nothing is asked until the time it gives, and one email says so. If it doesn't answer at all three times in a row, nothing is asked for five minutes. When it has been down for 12 hours (at once for a place with no saved forecast), `MetNorwayForecast` fills in, without snow amounts, gusts or chance of rain, so days aren't rated on it.
- **Season status:** `SeasonStatus` decides whether a resort is open for the season (from its lift feed where it has one, else the planned days in `data/seasons.json`); days outside it are rated "Closed". A twice-monthly run keeps hours, night skiing and season dates current (`docs/resort-facts/`).
- **Lift hours and night skiing** in the resort page's sidebar, where the resort publishes them (`data/lift-hours.json` with `LiftHours`, `data/night-skiing.json` with `NightSkiing`), researched from the resorts' own sites, or a ski report site (SkiCentral, Weathernews, SURF&SNOW) where theirs can't be read; "Should I go?" rates each day over the resort's own lift hours.
- **Answers from those facts:** `SeasonFacts` works out what's true at a resort today (open or not and how we know, hours, nights, season, the way there without a car), and everything reads from it, so pages can't disagree: the quick answers on resort pages (`ResortAnswers`), the columns and answers on state and region pages, and the "which resorts" pages, `/open-now`, `/night-skiing`, `/ski-by-train` and `/most-snowmaking`, with versions for Europe and Japan, and `/overnight-parking` and `/uphill-skiing` for the US and Canada (`ResortLists`). No fact, no answer: a resort we can't confirm is counted as that. Only a day the resort gives as its opening or closing day is called published: the first day of its posted hours, a tentative day or a closing day alone each say what they are. In April `/open-now` turns to who's still open.
- `/features` (every feature in a sentence or two), `/how-it-works`, `/privacy`, and `/sitemap` (the readable version of `sitemap.xml`).

## Where the data comes from

| What | Source |
| --- | --- |
| US forecasts | NOAA National Weather Service gridpoint forecasts (`classes/NoaaClient.php`) |
| Forecasts outside the US | Open-Meteo (`classes/OpenMeteoForecast.php`, `OpenMeteoBudget`; the paid Standard plan. The free one is for non-commercial use) |
| Search suggestions, geocoding, the map | Google Maps JavaScript API, Places API (New), Geocoding API |
| Runs, lifts, trail and lift counts | OpenSkiMap, built on OpenStreetMap (© OpenStreetMap contributors, ODbL), imported monthly |
| Resort facts (year opened, owner) | Wikidata |
| Lifts through the years, resort histories | Each resort's Wikipedia article; for some histories the resort's own page, a ski museum or local news (summaries in our own words, linked) |
| Lost ski areas | Skimap.org's list, via OpenSkiMap |
| Live lift and trail status | The resorts' own feeds and status pages (MtnPowder, Boyne, Powdr, Aspen Snowmass and others; in Japan the yukiyama service, 41 resorts, and seven resorts' own pages; five in Australia and New Zealand, read April to November; some recipes adapted from Liftie, BSD licence). Sites whose terms forbid reuse are left out (docs/international/consistency.md) |
| Station readings, and snow on the ground except in Switzerland | Japan Meteorological Agency (Public Data License 1.0), Environment and Climate Change Canada, GeoSphere Austria and MeteoSwiss (both CC BY 4.0) (`classes/StationReadings.php`) |
| Backup forecast outside the US | MET Norway (`classes/MetNorwayForecast.php`; NLOD and CC BY 4.0) |
| Snowmaking facts | Resorts' own sites, press releases, news and Wikipedia, gathered by hand with sources (`data/snowmaking.json`) |
| Lift hours, season dates, night skiing | Resorts' own sites, then tourist offices, ski report sites and local news, each with its link (`data/lift-hours.json`, `data/seasons.json`, `data/night-skiing.json`; how they're gathered and rechecked: `docs/resort-facts`). Sites whose robots.txt bars Claude are never read or cited |
| Webcams | Links to each resort's own webcam page (`data/webcams.json`) |
| Parking, sleeping in the lot, uphill, dogs, own lunch, grills, pond skims, cheap stays (US and Canada) | The resort's own page, or whoever manages the land, read twice and linked (`data/ski-culture.json`, `docs/resort-facts/RUN-CULTURE.md`) |
| Hostels "on the map" | OpenStreetMap, unchecked and labelled so (`data/map-hostels.json`, `php artisan ctms:import-hostels`) |
| Trains and buses | The resort's, tourist office's or transit agency's page, linked (`data/getting-there.json`) |
| Season passes | The pass companies' own sites, or a member resort's or ski guide's where the pass's can't be read, entered by hand per season (`data/passes/2026-27.json`). Ikon, Indy and Mountain Collective are checked weekly for changes; Epic and the regional passes by hand |
| Drive times | Computed once from OpenStreetMap (ODbL) with OSRM, from US ZIP areas (Census) and Canadian postal areas, Japanese, Australian and New Zealand towns, and the larger towns around the Alps and Pyrenees (GeoNames) to each resort within 6 hours (`docs/drive-times`, `data/drive-times`) |

## Where things live

- `plugins/albrightlabs/cantheymakesnow`: everything the site knows and does.
  - `classes/`: the logic, one class per job.
    - Forecasts: `WeatherService` (wet-bulb math, tiers, windows), `NoaaClient`, `OpenMeteoForecast`, `SnowReport` (the full report for a lookup), `SnowBoard` (rankings, worked out once a request and shared for a minute), `SnowOutlook`, `DayVerdict` ("Should I go?").
    - Resorts: `ResortHub` (the About section), `Terrain`, `LiftCensus`, `LiftHistory`, `ResortHistory`, `LiftStatus` and `LiftieScrape`, `SnowmakingFacts`, `WebcamLinks`.
    - Passes: `Passes`, `PassPages`, `PassPlanner`, `PassCheck`.
    - Ratings elsewhere: `DayRatings` (every resort's next days, kept five minutes), `NextDay` (the rating beside a resort's name, Twig `ratingPill(slug)`), `Nearby`, `CompareFacts` (/compare).
    - Checking ourselves: `TrackRecord` (How we did, what changed since yesterday, each mountain's wind record), `DayVotes` (Were you there?).
    - Trips: `TripWatch` (when to write and what counts as a change), `traits/TripAlerts`.
    - Planning and email: `TripPlanner`, `TripFilters` (the must-haves, `?has[]=night&vert=1000`), `AreaResolver`, `AreaAlerts`, `AlertRules`, `LiftAlerts`, `WeekendPicks`.
    - The season: `SeasonHistory`, `SeasonWeek`, `LostSkiAreas`, `SnowmakingHistory`.
    - The site: `Sitemap`, `IndexNow`, `ShareImage`, `Embed`, `Throttle`, `Units`.
  - `components/`: `WeatherData` (lookups), `Locations` (pages, maps, planners), `Alerts` (sign-up, manage, unsubscribe).
  - `console/`: the artisan commands (below). `routes.php`: the JSON, image and widget routes.
  - `data/`: hand-kept data (passes, snowmaking facts, lift history, histories, webcams, the snowmaking timeline, the features list).
  - `models/`: `Resort`, `ResortHour` (the hourly forecast log), `Location`, `Subscriber`, `Subscription`.
  - `views/mail/`: the email templates.
  - Backend: the **Locations** menu, with lookup locations and the **Resorts** list (base and summit coordinates are editable), and the **Subscribers** menu for alerts. Off everywhere since December 30, 2026 (`/admin` is "Page not found"); `config/backend.php` says how to open it for a while.
- `themes/site`: the pages, partials, `assets/css/custom.css` and `assets/js/site.js`, and a script and style file per feature in `assets/js/parts` and `assets/css/parts` (they use `CTMS.kit` and start with `CTMS.ready`). There's no build step.
- `/embed/{slug}.json` is read by widgets on other sites: add keys, never change or remove one.
- `DESIGN.md`: the site's design rules (layout, spacing, copy).
- `docs/`: plans and records, not served by the site.
  - `privacy.md`: what we collect, why, and when to look again.
  - `international/`: the countries, the size rule and what limits us.
  - `resort-facts/`: the twice-monthly check of hours, night skiing and season dates.
  - `drive-times/`: how the drive-time table is made.
  - `seo/`: the SEO profile, experiment log, backlinks and weekly reports.
  - `resort-hub/`: the resort page plan and outreach.
  - `newsletter/`: the newsletter plan.
  - `design/`: the spacing audit script.

## Scheduled jobs

The server runs Laravel's scheduler every minute (`* * * * * php artisan schedule:run`). Times are Eastern unless noted.

| Command | When | What it does |
| --- | --- | --- |
| `ctms:refresh-resorts` | Hourly at :02, plus `--priority` at :17, :32 and :47 | Refreshes every resort's stored forecast; the extra runs cover resorts near the snowmaking line, with snow due, or most viewed |
| `ctms:rollup` | Hourly at :50 | Rolls the hourly log up into daily totals and season bests |
| `ctms-resort-facts` (a scheduled task, not a command) | Every 10 minutes | Works out every resort's season facts for the state pages and lists (`ResortLists::warm`) |
| `ctms:season-awards` | Hourly at :55 | Settles a completed month's snow awards, once (from January 2027) |
| `ctms:refresh-status` | :08 and :38 | Live lift and trail status, 6 AM to 6 PM at each resort (Australia and New Zealand April to November) |
| `ctms:refresh-stations` | :12 and :42 | The latest weather station readings in Japan, Canada, Austria and Switzerland |
| `ctms:send-alerts` | Hourly | Snowmaking, powder and lift alerts |
| `ctms:send-weekend` | Hourly on Thursday and Friday UTC | The weekend email, at 4 PM Thursday where each subscriber is |
| `ctms:send-good-days` | Hourly at :10 | Good-day alerts, 5 to 9 PM local the evening before |
| `ctms:log-verdicts` | Hourly at :45 | Each resort's rating for the day, and lifts open and on hold at 11 AM and 2 PM (resorts with a lift feed). `ctms:verdict-check --days=30` reports how often the ratings matched |
| `ctms:send-pass-news` | Daily 10 AM | Pass sale alerts |
| `ctms:indexnow` | Daily 11 AM (server time) | Asks IndexNow search engines to recrawl changed pages |
| `ctms:learn-wind-limits` | Mondays 6:30 AM | Learns each mountain's own wind limit from the logged gusts and lift holds |
| `ctms:track-record` | Daily 10:25 UTC | Works out /how-we-did; `--dry` only prints the workings |
| `ctms:send-trips` | Hourly at :15 | Trip watch emails, 5 to 9 PM local, and deletes trips that are over (`--dry-run`, `--force`; on a local copy always `--dry-run`, which sends nothing) |
| `ctms:check-passes` | Mondays 9:15 AM | Checks the pass websites for changes to the pass data |
| `ctms:import-ski-areas` | Monthly, the 3rd | Matches resorts to OpenSkiMap and Wikidata, and saves profile facts |
| `ctms:import-terrain` | Monthly, the 3rd | Runs and lifts from OpenSkiMap (`--lifts-only` to redo lifts) |
| `ctms:import-lost-ski-areas` | Monthly, the 3rd | Closed ski areas from OpenSkiMap |
| `ctms:prune-cache` | Daily, 08:40 UTC | Clears expired entries from the file cache, which Laravel only does when one is asked for again |
| `ctms:prune-pending` (a scheduled task, not a command) | Daily 4:20 AM | Deletes unconfirmed sign-ups whose link has expired, and addresses 30 days after they unsubscribe |

The email commands take `--dry-run` and `--email=…`. `ctms:send-alerts` also takes `--resort=slug`, and `--force` (alerts and the weekend email) ignores quiet hours and spacing. Locally, set `MAIL_MAILER=log` to write emails to the log instead of sending them.

## Tests

```bash
php artisan plugin:test AlbrightLabs.CanTheyMakeSnow
```

The tests use an in-memory database and cache, and fake NOAA and Open-Meteo, so they never touch the network.

## Releasing

Pushing to `main` deploys to production through Envoyer: `composer install --no-dev`, `october:migrate`, then cache and config clears. Check the live site after each release. There's no staging site.

# Installation

## Requirements
October CMS 4 (Laravel 12) on PHP 8.2 or newer, MySQL, and Composer with the October CMS gateway credentials in `auth.json`. PHP GD with FreeType for the share cards.

## Steps

1. Clone the repository.
   ```bash
   git clone https://github.com/joebuonocore/cantheymakesnow.com
   ```
2. Add `auth.json` to the project root with the October CMS gateway credentials.
3. Install dependencies.
   ```bash
   composer install
   ```
4. Create a MySQL database and set its connection in `.env`.
5. Finish the setup.
   ```bash
   php artisan key:generate
   php artisan theme:use site
   php artisan october:migrate
   ```
6. Fill the resort data: the seeded resort list comes with the migrations. Then run `php artisan ctms:refresh-resorts`, `ctms:import-ski-areas`, `ctms:import-terrain` and `ctms:import-lost-ski-areas`. Run `ctms:rollup` after the first refreshes.
7. Add Laravel's scheduler to cron (see Scheduled jobs).

## Settings (`.env`)

**Email** (Brevo):

```ini
MAIL_MAILER=smtp
MAIL_HOST=smtp-relay.brevo.com
MAIL_PORT=587
MAIL_USERNAME=support@albrightlabs.com
MAIL_PASSWORD=
MAIL_FROM_ADDRESS=noreply@cantheymakesnow.com
MAIL_FROM_NAME="${APP_NAME}"
```

**Google Maps.** Use two keys so the browser key can be restricted by HTTP referrer and the server key by IP:

```ini
# Geocoding API. Restrict by IP.
GOOGLE_MAPS_SERVER_KEY=
# Maps JavaScript API and Places API (New). Restrict by HTTP referrer.
GOOGLE_MAPS_BROWSER_KEY=
# A vector Map ID for Advanced Markers. DEMO_MAP_ID is used when it's missing (fine locally only).
GOOGLE_MAPS_MAP_ID=
```

If the two keys aren't set, the code falls back to `GOOGLE_MAPS_API_KEY`. Move off it: a shared key in the browser exposes the server quota.

**Links.** Absolute links (share URLs, `og:image`, the sitemap, email links) are built from the request, so in production set:

```ini
APP_URL=https://cantheymakesnow.com
LINK_POLICY=force
```

**Other settings:**
- `CTMS_ADMIN_EMAIL`: where corrections and pass-data changes are sent, and warnings about Open-Meteo's limits or key.
- `OPEN_METEO_KEY`: the key of Open-Meteo's paid plan. With it, forecasts outside the US refresh every 3 hours and the outlook every 12. Without it (or if it's refused, for an hour at a time) the site uses the free plan. It stays on the server: never put it in a page, a log or the repository.
- `CLIENT_IP_HEADER`: behind Cloudflare or another proxy, the header with the visitor's IP (for example `CF-Connecting-IP`), so visitors don't share one rate limit.
- `OG_FONT_PATH`: a `.ttf` for the share cards. The default is Inter Bold, bundled under the SIL Open Font License.

## How things behave

- **Rate limits.** Per visitor (an IPv6 connection's /64) per minute: 20 geocodes, 60 coordinate lookups and 5 sign-ups. All are also capped per visitor per hour or day and for the whole site per day (`classes/Throttle.php`): coordinate lookups at 120 and 6,000, since each is a paid Open-Meteo call outside the US.
- **When the server is swamped.** `PageCopies` keeps a copy of each public page it sees built and serves it while more than two processes per core are waiting; past four, a page without a copy gets a quick 503 that retries. A scraper took the site down for nine minutes on 2026-12-28. The live cache is files, which only `ctms:prune-cache` clears once they expire (daily), so keep cache names fixed or bounded where you can, never one per minute.
- **When NOAA is down.** Pages use the last saved forecast for up to 6 hours past its normal life. With nothing saved, resort pages answer 503 (never 404, which would drop them from search). Scheduled jobs skip a resort that fails.
- **robots.txt and favicon.ico** are static files in the web root. `sitemap.xml` and `/sitemap` both come from `classes/Sitemap.php`. Add new pages to `Sitemap::PAGES`; a test fails if one is missing.
- **Privacy.** Saved resorts, recent places, passes, the place you travel from and the °F/°C choice live in the visitor's browser. Analytics never gets a typed place or coordinates (looked-up pages send a plain title), and the pass card posts passes and starting points, so they stay out of the request logs (the trip planner and pass finder keep them in their shareable address). Visitors in Europe, Ontario and Quebec are asked before it loads, and anyone can turn it off ("Privacy choices" in the footer); in Europe the map waits for a click. Unsubscribed addresses are deleted after 30 days. The details are on `/privacy`; the reasons, and when to look again, are in `docs/privacy.md`.
