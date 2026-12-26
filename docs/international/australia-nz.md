# Australia and New Zealand

Status: Approved 2026-12-26; built (31 resorts: 9 in Australia, 22 in New Zealand).

One of three plans (docs/international/: japan.md, australia-nz.md, alps.md).

## Context
Joe wants to grow the site's countries in three separate plans:
1. **Japan:** finish it.
2. **Australia and New Zealand:** right after Japan.
3. **The Alps:** later.

His answers:
- **Japan:** the same bar as North America (2+ lifts and 100 m+ vertical).
- **Alps:** France, Switzerland, Austria and Italy, at the same bar (about 870 areas).
- **Alps timing:** held until he decides on Open-Meteo's paid plan (likely about $29 a month).

Plans 1 and 2 must fit Open-Meteo's free 10,000 calls a day, and the site stays non-commercial (memory: international-and-outlook).

What the data shows (OpenSkiMap's `ski_areas.geojson`, scratchpad copy of Dec 25):
- **Japan:** about 490 operating areas with a lift, and 329 at the bar. We have 45 of those 329, plus 2 smaller areas: **284 new**.
  - Names are in Japanese script (only 1 is in Latin letters).
  - 273 have a website and 133 have a Wikidata entry.
  - They span 27 prefectures, 14 of them new to us.
- **Australia:** 10 at the bar (NSW 4, Victoria 4, Tasmania 2), all with English names and websites.
- **New Zealand:** 23 at the bar (Canterbury 13, Otago 4, Manawatū-Whanganui 2, and one each in Marlborough, Waikato, Taranaki and Tasman), including club fields.
- **Weather calls today, about 4,900 a day:**
  - snow outlooks: 441 resorts × 4 a day, cost 1 each;
  - Open-Meteo forecasts: about 28 a day per resort, for 126 resorts (Canada and Japan; forecasts are cached 2 hours, at base and summit).
  - At today's rates, 284 more Japanese resorts would cost about 8,000 more a day, so plan 1 has to start by spending less.

Execution order: save the three plans as `docs/international/{japan,australia-nz,alps}.md`, build plan 1, then plan 2. One review and preview at the end, then both are pushed as separate commits. Plan 3 stays a document.

---

## The plan
### 2a. Countries and codes
- **Codes in `models/Resort.php`:**
  - `AU_STATE_NAMES`: NW New South Wales, VC Victoria, TS Tasmania.
  - `NZ_REGION_NAMES`: CB Canterbury, OT Otago, MW Manawatū-Whanganui, ML Marlborough, WK Waikato, TK Taranaki, TM Tasman.
- **Country helpers:** `countryOf()` becomes a lookup from code to country over the per-country name lists. `SUBDIVISION_NAMES`, `COUNTRY_ORDER` (AU 3, NZ 4), `countryCodes('ANZ')` and REGIONS 'australia-nz' follow, and `stateLabel()` shows full names, as for Japan.
- **Country switch:** one new choice, **AU/NZ** ("Australia & NZ" on phones), the same pattern as Japan:
  - `data-country="anz"`, rows `data-cc="au|nz"`, `data-scope="anz"`;
  - affected: `layouts/default.htm`, `partials/country-note.htm`, `home-guide.htm` scopes, and `site.js` `country()`, `countryOf()` and `ccShown()`.
- **First-visit defaults, with no saved choice:** `Asia/Tokyo` opens Japan, and Australian and NZ time zones open AU/NZ, with °C and cm. Saved choices always win, and North American behaviour is unchanged.
- **Forecasts:** `SnowReport` `JAPAN_BOX` becomes a list of boxes that send coordinates straight to Open-Meteo (Japan, Australia, NZ). The geocoder and `AreaResolver` accept AU and NZ, so "Queenstown" or "Jindabyne" searches work.

### 2b. A southern-hemisphere season
- **A new `classes/Hemisphere.php`:** `of($state)`, `seasonStart($country, $date)` (Jul 1 in the north, Jan 1 in the south), `seasonLabel` ("2026-27" or "2027") and `seasonMonths`.
- **Used in place of the fixed months in:**
  - `LiftStatus::season`, `SeasonHistory::seasonStart` and `RefreshStatus`;
  - `SeasonWeek::SEASON_MONTHS` (the south uses Apr–Nov);
  - the `Passes` strip window (the south uses May 1–Oct 31);
  - `SeasonStatus::LATE_SEASON_MONTH` (the south uses Sep);
  - the `DayVerdict` spring rule (the south uses Sep–Dec instead of Mar–Jun);
  - `Locations::seasonWatch` (the early-season watch).
- **Typical-season fallback in `SeasonStatus`, southern hemisphere only:** with no feed and no planned dates, the resort is "Closed for the season (usually opens in June)" from Nov to May. Without this, Thredbo would get day ratings in December. The facts run replaces it with real dates once announced.
- **`Holidays.php`, from data tables for 2027–2028:**
  - Australia: King's Birthday weekend (2nd Monday in June, not QLD or WA), and NSW and Victorian school holidays in winter and spring.
  - New Zealand: King's Birthday (1st Monday in June), Matariki, and the July and spring school holidays.
- **Facts run:** the LaunchAgent runs year-round on the 1st and 15th. The worklist takes each hemisphere's resorts in their season months (north Oct–Apr, south Apr–Oct), plus missing facts at any time.

### 2c. Resorts and facts
- **Selection and research:** the same selection script, and research to confirm each is operating (Selwyn and the club fields especially) and its proper name (Tūroa, Ōhau).
- **Seed:** `seed_anz_resorts.php` + `seeds/resorts-anz.json` (in 1.24.0 or 1.25.0).
- **Facts:** lift hours, night skiing (Buller, Coronet Peak, Perisher and others), season dates, getting there (Skitube to Perisher, the Queenstown, Wanaka and Christchurch shuttles), histories, and passes (Epic Australia, Ikon, Mountain Collective, and NZ passes where a published list exists; verified, never assumed).
- **Drive times:** Geofabrik `australia` and `new-zealand` extracts, OSRM graphs in `~/osrm-drive-times/{australia,nz}`, GeoNames `cities500` town origins (codes `A<id>` and `Z<id>`), and a seeder `seed_drive_times_anz.php`.
  - `docs/drive-times/japan.sh` and `japan-matrix.py` become `country.sh <cc>` and `country-matrix.py <cc>`.

### 2d. Copy and docs
- **Taglines and titles:** "North America, Japan, Australia and New Zealand" in the home tagline and titles (logged in the SEO experiment log as an overlap note).
- **Docs:** how-it-works (southern seasons, sources), README, DESIGN (the switch), and features.json (groups at multiples of 3).
- **Memory:** international-and-outlook and open-work.

## Verification
- **Unit tests:**
  - subdivision codes unique across all countries;
  - Hemisphere season start and label;
  - southern `SeasonStatus` fallback;
  - AU and NZ holidays;
  - southern `DayVerdict` spring rule;
  - forecast cache tiers and the cost guard;
  - worklist `--country` and `--slugs`.
- **SiteTest:**
  - a new prefecture page;
  - an AU resort in December shows "Closed for the season", with no day ratings;
  - the AU/NZ switch filters lists;
  - Queenstown drive times.
- **Locally:** run `import-ski-areas` (match count for the new resorts), `import-terrain`, and a refresh with the cost line in the log. Then check the full suite passes.
- **Chrome:** new Japanese resort pages, Thredbo and Coronet Peak pages, the AU/NZ switch on desktop and phone, dark and light, and first-visit defaults with a faked time zone.
- **After deploy:** server imports and refresh, IndexNow, the daily weather-call total under 8,000 the next day, and the error count unchanged.

## Left out (2026-12-26)

- Mt Mawson (Tasmania): a volunteer club field that didn't open in 2026 for lack of snow.
- Temple Basin (Canterbury): a walk-in club field; unclear whether it opened in 2026.

## Season dates

Most Australian and New Zealand resorts announce their dates from about April. Until a resort publishes them, November to May shows "Closed for the season: usually opens in June". The twice-monthly resort-facts run looks for missing dates every time, so they'll arrive as the resorts post them.

## Follow-ups (from the parity check, 2026-12-26)

- **May 2027: live lift status.** Their status pages are offline in summer, so readers for Thredbo, Perisher, Falls Creek, Hotham (Vail), Mt Buller, NZSki (Coronet Peak, The Remarkables, Mt Hutt), Cardrona and Treble Cone get built when the pages come back. Same approach as Japan: a shared feed where the resorts use one, else a reader per page (`LiftStatus`, `LiftieScrape`).
- **June 2027: weekly "State of the season" pages** for Australia and New Zealand (`SeasonWeek::COUNTRIES`, their season months from `Hemisphere`).
- **April onward:** season dates and lift hours from the twice-monthly facts run, as the resorts publish them.

