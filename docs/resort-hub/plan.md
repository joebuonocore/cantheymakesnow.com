# Resort hub plan

Saved 2026-12-18 from a discussion with Joe; nothing built yet. The work is split into releases that each go live on their own (see "Releases, in order"). Every release is planned in plan mode before it is built, previewed locally, and pushed only with Joe's OK.

## The idea

**Joe's ideas (2026-12-18):**

- **A resort database** for the countries we cover (US and Canada so far), with as much detail as possible on each resort, including its history, curated from as many sources as possible.
  - Current and past trail maps, so you can see how a resort has changed over the years.
- **Topographic maps** showing elevation and terrain.
- **Run and lift status**, like the Slopes iOS app has, even though Slopes isn't affiliated with every resort.
- **Status alerts:** the newsletter or daily alerts could tell people when runs and lifts change status.
- **Season passes, added by Joe**, so people can shop as informed as possible. This includes blackout dates, which the pass websites publish every year.

**The principle: no silos.** The resort database is the hub. Each resort record stores the IDs it has in outside sources (Wikidata, OpenStreetMap and OpenSkiMap, Skimap.org, Liftie, the passes it's on), and every feature reads from that one record:

- the maps;
- run and lift status;
- the alerts;
- the newsletter;
- the season stats and awards.

None of this has to be done at once.

## What we have today (2026-12-18)

- **Resorts:** 312, US and Canada.
  - Each has a name, slug, state or province, base and summit coordinates, base and summit elevation and a time zone.
  - Each also has its forecast fields: snowmaking now, 24/48/72-hour snow, the 7-day forecast and the 10-day outlook.
  - They are seeded from `plugins/albrightlabs/cantheymakesnow/updates/seeds/resorts.json`.
- **Elevation checks** already use OpenStreetMap lifts and the USGS elevation service.
- **Our own history:** the hourly forecast log, season stats and the snowmaking index; monthly awards start with January 2027 (see the stats-and-awards plan).
- **Alerts:** powder and snowmaking alerts, per resort and by area.
- **Newsletter:** planned in `docs/newsletter/plan.md`, not built.

## 1. The resort database (the hub)

- **Wikidata:** facts such as the year it opened and the owners. It's CC0, so it can be reused freely.
- **Wikipedia:** history. Its text is CC BY-SA, so we summarize in our own words and link to it, never copying text.
- **OpenStreetMap:** lifts and runs. Its license (ODbL) requires credit, and any data set we build from it has to be shared under the same terms.
- **[Skimap.org](https://skimap.org/):** an archive of over 33,000 trail maps, including 11,546 for the US and 3,980 for Canada, going back more than 90 years. This is the "how a resort changed over the years" archive.
  - The maps belong to the resorts and the artists, so we link to each resort's map history rather than host the images.
  - To check: whether Skimap.org offers a data feed of its ski areas and their IDs.
- **Curated across sources:** each fact keeps its source and the date we checked it.

## 2. Topographic maps

- **[OpenSkiMap](https://wiki.openstreetmap.org/wiki/OpenSkiMap):** built on OpenStreetMap. It has every run and lift as map lines with difficulty, and its data can be downloaded as GeoJSON.
  - It inherits OpenStreetMap's ODbL terms (credit, and share-alike for any data set we build from it).
  - Coverage and accuracy vary by region, because the data is community-contributed.
- **Elevation data:** USGS for the US (3DEP, already used for elevation checks) and Natural Resources Canada for Canada.
- **The result:** a terrain map of each resort with runs, lifts and elevations, showing the runs and lifts over shaded relief.

## 3. Run and lift status

- **Slopes:**
  - [Slopes' list](https://blog.getslopes.com/live-lift-trail-status-new-feature-for-an-epic-season/) (updated Nov 15, 2025) shows live status for 60+ resorts in North America (plus one in Japan).
  - Lift status is free; trail status needs Slopes Premium.
  - Slopes doesn't say where the data comes from. It adds resorts a few at a time, because each "takes a few spins, runs, and weeks to test". That points to separate work for each resort, not one shared feed.
- **[Liftie](https://liftie.info/about):** an open-source lift-status reader with a public API ([GitHub, original](https://github.com/FATMAP/liftie); a maintained fork is pirxpilot/liftie).
  - It asks for the credit line "Lift status provided by Liftie", and a User-Agent header that names our app and a contact.
  - Each resort is set up one by one, using either the resort's own JSON feed or its status page.
- **Paid feeds** that cover full lift and trail status:
  - the [OnTheSnow / Mountain News partner API](https://partner.docs.onthesnow.com/api-reference/resort-snowreport), with an API key;
  - [The Weather Company's Snow and Ski Conditions API](https://developer.weather.com/docs/openapi/snow-and-ski-conditions-3-0);
  - [SnoCountry](https://en.wikipedia.org/wiki/Snocountry), whose conditions feeds go to partners.
- **Realistic path:** start with lift status through Liftie, plus the resorts that publish their own status data, and grow from there.

### Decided 2026-12-19: free sources

Joe chose free sources, so the site stays non-commercial. What we found (research notes from the build):

- **Built (R5):** four platforms with public JSON, 36 resorts:
  - MtnPowder: 17, lifts and trails, with update times;
  - Boyne Resorts: 10, lifts and trails, no times;
  - Powdr: 5, lifts and trails;
  - Aspen Snowmass: 4, lifts, plus trails from its grooming report.
  - Each resort's feed is in `data/resort-ids.json` ("status").
- **Possible later:**
  - about 9 single-resort JSON feeds (Jackson Hole, Bolton Valley, Alta, Bogus Basin, Bridger Bowl and others);
  - about 50 resorts whose status pages could be scraped, following Liftie's parsers (BSD-3-Clause; keep its notice if any code is adapted). These are less reliable.
- **Not possible:**
  - **Vail Resorts:** its sites (35 of ours) block servers, and we don't work around that.
  - **Liftie's own API** sits behind a Cloudflare challenge.
  - **About 240 resorts** have no known free source.

### The decision that shapes this: free sources or a paid feed

- **Free:** keeps coverage partial and the site non-commercial.
- **Paid:** covers every resort, but would likely need ads or other money to cover it. That makes the site commercial, which changes our Open-Meteo terms: their paid plan, or a switch to MET Norway (see the international-and-outlook notes).
- **When:** not needed now, but it must be decided before the lift-status release.

## 4. Status alerts

- **Alerts:** build on the alert system we already have, with new alert types such as "lifts at Killington opened" or "new terrain open after the storm".
- **Newsletter:** its "Where to ski this weekend" section can use the same status data.

## 5. Season passes

Pass coverage so people can shop as informed as possible, and filter by pass. For example: "Ikon resorts that can make snow tonight". Pass lists are public, so this is easy and useful.

- **Passes to cover (to confirm when planning the release):**
  - Epic: Epic Pass, Epic Local, Epic Day Pass and Epic's regional passes;
  - Ikon: Ikon Pass, Ikon Base and Ikon Session;
  - Indy Pass;
  - Mountain Collective;
  - regional and reciprocal passes that matter in the US and Canada, such as the Power Pass and the Freedom Pass.
- **For each pass product:**
  - which resorts it covers;
  - days included at each (unlimited or a number);
  - **blackout dates for each resort, from the pass websites, every year**;
  - reservation rules;
  - price and the dates prices go up;
  - who it's for (adult, child);
  - a link to the official page;
  - the date we checked.
- **Yearly upkeep:** next season's passes go on sale in spring, and the blackout dates are published with them. Refresh then, and check again in the fall.

## 6. Ideas that connect these to what only we have

1. **Runs colored by snowmaking now.** We already forecast wet-bulb temperature at the base and summit. With each run's elevation we can show which runs are cold enough for snowmaking tonight. Nobody else can show that.
2. **An opening-day record and predictor.**
   - Status data tells us when each resort actually opens.
   - Over seasons it pairs with our snowmaking hours, for example: "In years with this much cold by Dec 1, this resort opened around Dec 10".
   - It feeds the awards.
3. **Lift history:** when each lift went in, was replaced or was removed.
   - Lift Blog keeps a database of US lifts, so it could be a partner or a link.
   - This ties into the trail map archive as one timeline.
4. **Lost ski areas.** Closed resorts get history pages of their own. NELSAP (the New England Lost Ski Areas Project) and DCSki are already on our outreach list, so working with them could earn links.
5. **Snowmaking details per resort:** the share of terrain covered by snowmaking, and water sources, where resorts publish them. That explains why some resorts open first in cold snaps.
6. **Season passes:** section 5.
7. **Webcam links** on resort pages. Linking is fine; embedding needs the resort's permission.
8. **"Suggest a correction"** on resort data: better data, and a start on community.

## Releases, in order

Each release goes live on its own and is useful without the ones after it. Later releases build on earlier ones where noted.

| # | Release | What visitors get | Builds on |
| --- | --- | --- | --- |
| R1a | **Season passes, led by "your pass"** | The pass data (Epic, Ikon, Indy, Mountain Collective) and the 82 pass resorts we didn't track; /passes and a page per pass; on resort pages a line for the visitor's own pass, product chips and the full table folded away; "Best on your pass" on the home page and forecast boards; the trip planner limited to your pass, with blacked-out days marked | Nothing |
| R1b | **Blackout calendars** | A season strip (Nov–Apr) for each product with blackout days shaded; a date picker on pass pages that fades resorts blacked out that day on the map and list; sort a pass's resorts by snow or snowmaking. Replaces "Check a date" | R1a |
| R1c | **Pass finder** | On /passes: pick the resorts you ski (or near me) and see which products cover them, with days, blackouts and price; shareable link. Before 2027–28 sales open in spring | R1a |
| R1d | **Weekly pass check** | A weekly job reads Ikon's, Indy's and Mountain Collective's published data; when nothing changed the "checked" date moves forward, when something did it emails Joe. Epic stays a manual check | R1a |
| R2 | **Resort profiles (the hub)** | Facts from Wikidata (year opened, owners), a short history in our words with a Wikipedia link, a link to the resort's trail map history on Skimap.org, webcam links, and "Suggest a correction"; behind the scenes, each resort's IDs in outside sources | Nothing |
| R3 | **Terrain maps** | Each resort's runs and lifts over shaded relief, with elevations (OpenSkiMap, USGS, Natural Resources Canada) | R2 (OpenSkiMap IDs) |
| R4 | **Runs colored by snowmaking now** | Which runs are cold enough for snowmaking tonight, from our base and summit forecasts and each run's elevation | R3 |
| R5 | **Lift status** | Live lift status through Liftie and resort feeds; the opening-day record starts | R2 (Liftie IDs); the free-or-paid decision |
| R6 | **Status alerts** | Alerts when lifts open or new terrain opens | R5 and the alerts we have |
| R7 | **Newsletter: where to ski** | The newsletter's weekend section uses status and passes | R5, R1 and the newsletter plan |
| R8 | **Snowmaking details** | Snowmaking coverage and water sources per resort, where published | R2 |
| R9 | **History timelines** | Lift history (with Lift Blog as a partner or link) and trail maps by year, as one timeline | R2 |
| R10 | **Lost ski areas** | History pages for closed resorts, with NELSAP and DCSki | R2, R9 |
| R11 | **Opening-day predictor** | (Checked 2026-12-29: docs/opening-day/plan.md. Build for autumn 2027.) "Likely to open around…" from our snowmaking hours and past opening days; ties into the awards | R5, plus a season of opening days |

**R1 reworked (2026-12-18):** Joe found the first version of R1 (long tables of every pass, product and resort) not digestible or interactive enough. People arrive with their own question: where to ski on the pass they have, when they can't use it, and which pass to buy. So R1 now leads with the visitor's own pass, saved in the browser like °F/°C, and uses it to filter the live forecasts. The planned pass-family filter for lists and the map was replaced by this.

**Shipped:** R1a (ea87b67) and R1b (905cf1e) on 2026-12-18; R1c on 2026-12-19, with fixed column widths in the pass tables and a hover tip on the season strips; R1d on 2026-12-19 (`ctms:check-passes`, Mondays 9:15 ET; it emails `CTMS_ADMIN_EMAIL`, set in the server's .env; Epic is checked by hand monthly).

**Shipped in one batch (2026-12-19):**
- **R2:** profiles from OpenSkiMap and Wikidata, with `ctms:import-ski-areas` run monthly and overrides in `data/resort-ids.json`.
- **R3:** the "Runs & lifts" mode on the resort page map, with `ctms:import-terrain` run monthly.
- **R4:** "Snowmaking tonight" run colours.
- **R5:** live status from four platforms, with `ctms:refresh-status` every 30 minutes from 6 AM to 6 PM local time. Opening days are recorded from the first season we watch from its start (2027-28).
- **Not built:** OSM tags snowmaking coverage (R8) at too few ski areas to use.

**Batch 2 (built 2026-12-19):**
- **R6, lift and terrain alerts:** `resort_status_days` logs what was open each day; `LiftAlerts` compares today with the previous 7 logged days (opening after a closed spell, a lift that hadn't run, or 3+ new trails; needs 3 earlier days). Sent 9 AM to 1 PM local, at most once a day per resort. Opt-in: off for existing followers; ticked by default for new sign-ups at resorts with a status feed.
- **R8, snowmaking details:** researched for all 394 resorts, with every value sourced; in `data/snowmaking.json`. Shown in the About card, as a quick answer, on the "Where can they make snow?" board and in the compare table. Rechecked yearly.

**Batch 3 (2026-12-19):**
- **More status feeds:** 10 resorts read from their own sites (Jackson Hole, Alta, Killington, Bolton Valley, Bogus Basin, King Pine, Shawnee PA, Whistler Blackcomb, Bridger Bowl, RED Mountain), so 46 in all. The source is `id` = URL in `data/resort-ids.json`, with a parser per site in `LiftStatus`.
- **Histories (from R2):** 254 resorts get 2–3 sentences in our own words from their Wikipedia article (`data/histories.json`, `HistoryNotes`), at the top of the About card. 35 resorts whose article has no real history get none.
- **Resort page layout:** a main column (status, season, the resort, passes, FAQ, the forecast) and a sticky sidebar (the resort at a glance and "On this page"), so cards of different heights never sit side by side.
- **Map:** lifts are yellow (open), grey dashed (closed) or white (no status), with a dark casing and chairs, so they can't pass for green runs.

**Batch 4 (2026-12-19):**
- **Lifts open on your passes:** "8 of 19 lifts open" in the "Best on your passes" card and on the pass pages (`LiftStatus::openBySlug`). Live status covers 38 of 71 Ikon resorts, 10 of 24 Mountain Collective, 3 of 178 Indy and 1 of 44 Epic.
- **Webcams (from R2):** a link to each resort's own webcam page in the glance card (`data/webcams.json`), found from the resorts' own sites. Links only; the images belong to the resorts.
- **R9a, lifts through the years:** 52 resorts' current lifts by year built, from the lift tables in their Wikipedia articles (`data/lift-history.json`), each name and year checked against the article.
- **Not possible yet:** OpenStreetMap has build dates for only 22 of 4,681 US and Canadian lifts. Skimap.org's terms forbid automated reading without permission.
- **R9b, waiting on permission:** Lift Blog (every resort's lifts) and Skimap.org (trail map years). Drafts are in `docs/resort-hub/outreach.md`, for Joe to send.

**Batch 5 (2026-12-19):**
- **R10, lost ski areas:** `ctms:import-lost-ski-areas` (monthly, the 3rd at 6:40 ET) imports OpenSkiMap's closed US and Canadian ski areas (579, from Skimap.org's list) with any mapped runs and lifts. `/lost-ski-areas` has a map and the states; `/lost-ski-areas/{state}` lists each area with the nearest open resort and its live answer; `/lost-ski-areas/{state}/{area}` exists only for areas with a history (`data/lost-histories.json`, Wikipedia in our own words) or at least 3 mapped runs and lifts, so there are no thin pages. No outreach: we only link to NELSAP, Colorado Ski History and the others.
- **More status resorts:** 28 more read from their own status pages with recipes ported from Liftie (BSD-3, `NOTICE-liftie.txt`, `LiftieScrape`), lifts only; 74 in all. The other 21 of Liftie's recipes no longer read their pages (changed, or loaded by script).
- **Area alerts on your passes:** area powder alerts can be limited to the subscriber's saved passes (`subscriptions.passes`); the email says when the storm day is blacked out on them.

**Your passes:** since 2026-12-19 visitors can save up to 4 passes (`ctms.passes`). Everything pass-aware uses all of them, and a day only counts as blacked out at a resort when every saved pass that covers it is blacked out (`Passes::combinedAccess`).

**What "your passes" adds to later releases:**
- **R5:** "lifts open on your passes".
- **R6:** alerts limited to resorts on your passes. This needs the list stored with the subscriber on the server, since "your passes" otherwise live only in the browser.
- **R7 and the newsletter:** a "where to ski this weekend" section tailored to the reader's pass, if the sign-up asks for it.

**Why this order:**

- **R1a** is useful on its own and worth having before the holiday blackouts (from Dec 26). **R1c** should be live before next season's passes go on sale in spring 2027.
- **R2** is the hub that R3, R5 and R8 to R10 hang off.
- **R3 and R4** bring our snowmaking data onto the mountain itself.
- **R5 and R6** wait for the free-or-paid decision.
- **R11** needs a season of opening days, so it comes last.

## Open decisions for Joe

1. Free sources or a paid feed for lift and run status (before R5).
2. Which passes are in R1 beyond Epic, Ikon, Indy and Mountain Collective.
3. Whether to approach Lift Blog, NELSAP and DCSki as partners (R9, R10).

## Sources (checked 2026-12-18)

- [Slopes: Live lift & trail status, supported resorts](https://blog.getslopes.com/live-lift-trail-status-new-feature-for-an-epic-season/)
- [Liftie: About and API terms](https://liftie.info/about)
- [Liftie on GitHub (original)](https://github.com/FATMAP/liftie)
- [Skimap.org](https://skimap.org/)
- [OpenSkiMap on the OpenStreetMap wiki](https://wiki.openstreetmap.org/wiki/OpenSkiMap)
- [OpenStreetMap's license (ODbL)](https://wiki.openstreetmap.org/wiki/ODBL)
- [OnTheSnow / Mountain News partner API: resort snow report](https://partner.docs.onthesnow.com/api-reference/resort-snowreport)
- [The Weather Company: Snow and Ski Conditions API](https://developer.weather.com/docs/openapi/snow-and-ski-conditions-3-0)
- [SnoCountry on Wikipedia](https://en.wikipedia.org/wiki/Snocountry)
