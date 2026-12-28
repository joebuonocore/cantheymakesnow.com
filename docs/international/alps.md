# The Alps

Status: built on the `alps` branch, 778 resorts (docs/international/europe/decisions.md has what was decided); this is the plan as written on 2026-12-26. Open-Meteo's paid plan, which this waited for, is in place since 2026-12-27; the Alps fit at a forecast every 3 hours (consistency.md, section 7). Approved by Joe on 2026-12-27 as the next release: Austria, Switzerland, France and Italy at the size rule. Read `docs/privacy.md` first: GDPR very likely applies once we cover Europe.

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
- **Before starting:** Joe subscribes to Open-Meteo API Standard (1M calls a month, commercial licence) and the key goes in `.env`. Then update the memory note on terms.
- **Scope:** France, Switzerland, Austria and Italy at the bar, about 870 areas (AT 240, CH 206, FR 209, IT 216). Linked areas are listed resort by resort, the way skiers name them (for example, Courchevel, Méribel and Val Thorens).
- **Codes:** two-letter codes stop working at this size (Tirol and Ticino are both "TI"). Add a `resorts.country` column and key subdivisions by country plus code. This is a migration and a pass over `countryOf` users.
- **Country switch:** with six or more choices it becomes a menu (North America, US, Canada, Japan, Australia & NZ, Alps with France, Switzerland, Austria, Italy).
- **The rest:**
  - drive times from an Alps road extract, with origins in FR, CH, AT, IT and southern DE;
  - train access (big in CH and AT);
  - holidays: French zones A, B and C, German states, UK half-term, Swiss sports weeks;
  - passes: Epic, Ikon, Mountain Collective, Magic Pass, Dolomiti Superski, Ski Arlberg and other regional passes;
  - names in their official local form;
  - lift feeds later.
- **Research:** the largest job yet, done through the facts run in batches.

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
