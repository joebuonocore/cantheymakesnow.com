# The rest of Japan

Status: Approved 2026-12-26; built (237 added, 284 then; 299 since 2026-12-28, 25 prefectures).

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
### 1a. Spend fewer weather calls (needed first)
- **Tiered forecast refresh in `classes/OpenMeteoForecast.php`:** the cache time depends on the resort:
  - 2 h for priority resorts (`Resort::priorityIds()`: most looked up this week, subscribed, or about to change);
  - 6 h for the rest;
  - 12 h for resorts closed for the season (`SeasonStatus::on`).
  - The models only update every 3–6 hours, so little is lost.
  - Cache times are staggered by resort id, so expiries spread across hours and stay under 600 calls a minute.
- **Outlooks in `console/RefreshResorts.php::refreshOutlooks`:** every 6 h for priority resorts and 12 h for the rest (`OUTLOOK_HOURS` becomes per tier).
- **A daily cost guard:** a running total of `X-RateLimit-Cost` per UTC day, kept in the cache.
  - Above 8,000, quiet resorts move to 12 h.
  - Above 9,300, only priority resorts fetch; the rest use their last forecast, which is already supported as stale.
  - One log line a day with the total, plus a warning email if the guard trips.
- **Projection after plans 1 and 2:** about 6,700 a day.
  - Outlooks: about 1,750.
  - Forecasts: about 1,700 for priority resorts, 3,150 for quiet ones and 130 for closed ones.

### 1b. Pick, name and check the resorts
- **Candidate list:** a script turns the geojson into the 284 candidates: id, Japanese name, prefecture, lat/lon, lifts, vertical, website, Wikidata id.
- **Research, by sonnet subagents in batches** (two at a time, with `sleep 90` and retries for rate limits, as in the first Japan round). For each candidate:
  - the English name: Wikidata's English label, else the name on the resort's own English page, else a Hepburn romanization of its own name, never invented;
  - the slug;
  - whether it's operating in 2026-27, from its own site (closed areas are dropped);
  - whether it's a sub-area of a resort we already have, such as Shiga Kogen's other areas or Hakuba's linked areas (merged or skipped).
  - Expect about 250 to 270 to remain.
- **New prefecture codes in `models/Resort.php` `PREFECTURE_NAMES`:**
  - HY Hyogo, HS Hiroshima, FU Fukui, IS Ishikawa, OY Okayama, YN Yamanashi, SH Shiga;
  - EH Ehime, TT Tottori, OI Oita, SA Saga, KU Kumamoto, AI Aichi, SM Shimane.
  - Add them to `REGIONS['japan']['codes']` and `site.js` `PREFECTURES`.
  - None clash with a US or Canadian code; the existing uniqueness test guards this.
- **Seed:** `updates/seed_japan_resorts_2.php` + `updates/seeds/resorts-japan-2.json`, version 1.24.0 in `version.yaml`, the same pattern as `seed_japan_resorts.php`.
- **OpenSkiMap links:** overrides go in `data/resort-ids.json` where the name match would miss.

### 1c. Facts for the new resorts
- **Lift hours, night skiing and season dates:** use the resort-facts run.
  - `ctms:resort-facts-worklist` gains `--country=JP` and `--slugs=`.
  - Run the launcher by hand in batches of about 60 (`LIMIT=60 COUNTRY=JP`), then `apply.py --write` after checking each proposal.
  - Japan has a lot of night skiing (ナイター); RUN.md already lists the Japanese terms.
- **Histories and train access:** subagents, as in round one. Histories go in `data/histories.json` (en or ja Wikipedia only); train access goes in `data/getting-there.json`.
- **Passes:** check Epic, Ikon, Indy and Mountain Collective for the new resorts and append them to `data/passes/2026-27.json` without reordering.
- **Drive times:** rerun `docs/drive-times/japan-matrix.py` for the new destinations (same 2,190 town origins), and update the `seed_drive_times_japan` data.

### 1d. After deploy (server)
- Run `ctms:import-ski-areas`, `ctms:import-terrain`, then `ctms:refresh-resorts --all` (about 900 calls once).
- Submit to IndexNow.
- Check the next day's weather-call total in the log.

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

These candidates met the bar on OpenSkiMap but weren't added: closed this season or for good, or with no live official site to confirm they run. The twice-monthly resort-facts run doesn't check them; add any that reopen in a new seed. Since added, 2026-12-27, after a second look (`resorts-2027.json`): Awasuno, Fairy Land Kaneyama, Hiruzen Bear Valley, Komagane, Memuro, Miyagi Zao Shichikashuku, Nihonmatsu Shiozawa, Northern Arc, Nomugitoge, Taiheizan, Taira, Tengamori, Wakamatsu Shimin and Yogo Kogen.

- Ani Yuguchinai (阿仁湯口内スキー場): unknown: city page 404; no info found
- Awasuno (あわすのスキー場): unknown: no official site found
- Fairy Land Kaneyama (フェアリーランドかねやまスキー場): unknown: site certificate expired; no 2026-27 info found
- Family Snow Park Bandai X2 (ファミリースノーパーク ばんだい×2): unknown: site gave TLS error; no 2026-27 info found
- Geihoku Kokusai (芸北国際スキー場): unknown: site shows only 2024-25
- Gokase Highland (五ヶ瀬ハイランドスキー場): closed: operator gave up ski business, notice July 8 2026
- Grand Sunpia Inawashiro Resort (グランドサンピア猪苗代リゾートスキー場): unknown: last operated 2020 per fan site; no official notice
- Grandee Hatoriko (グランディ羽鳥湖スキーリゾート): unknown: official site 503; ski info sites list it as suspended since 2024
- Hanamiyama (花見山スキー場) (Hanamiyama (花見山スキー場)): unknown: site certificate expired; no 2026-27 info
- Hida Funayama Snow Resort Arkopia (ひだ舟山スノーリゾートアルコピアスキー場くるみ): closed: closed March 2023; history site, not official
- Hiruzen Bear Valley (ひるぜんベアバレースキー場): unknown: OSM site 404; no official 2026-27 info
- Itsukamachi (五日町スキー場): closed-season: closed 2024-25; absent from 2026-27 Niigata list
- Komagane (駒ヶ根スキーリゾート): unknown: OSM link is Senjojiki, not this area; no 2026-27 info
- Kuriko International Ski & Resort (栗子国際スキー場): closed: last operated 2016 per fan history site; no official notice found; in Yamagata, not Fukushima
- Makado Onsen (まかど温泉スキー場): closed-season: operator suspends this season
- Memuro (メムロスキー場): unknown: old page 404; no 2026-27 info
- Mikata Snow Park (ミカタスノーパーク): unknown: no official site found
- Miyagi Zao Shichikashuku (みやぎ蔵王七ヶ宿スキー場): unknown: OSM site dead; no official site found
- Nihonmatsu Shiozawa (二本松塩沢スキー場): unknown: site certificate error; no 2026-27 info found
- Northern Arc Resort (ノーザンアークリゾート): unknown: site certificate error
- ogna-hotaka (): same resort as another OpenSkiMap area: 武尊スキー場, Katashina Ogna Hotaka Snow Resort
- OkuDaisen (奥大山スキー場): unknown: only 2024-25 closure notice seen
- Shinshu-Matsumoto Nomugitoge (信州松本 野麦峠スキー場): unknown: OSM site dead; none found
- Shirao (しらおスキー場): closed: closed June 30, 2018
- Ski & Board Resort Tsuguro Kogen (津黒高原スキー場): unknown: no official ski site found
- Ski Park Kanbiki (スキーパーク寒曳): closed: closed 2018; history site, not official
- Snow Resort Nekoyama (猫山スキー場): closed: third-party listing says closed; nekoyama.net now unrelated
- Sonei Kunohe (村営くのへスキー場): unknown: no official site found
- Taiheizan Ski Area Opus (太平山スキー場　オーパス): unknown: site certificate error; no 2026-27 info found
- Taira (たいらスキー場): unknown: site certificate error; no 2026-27 info
- Tengamori (天下森スキー場): unknown: OSM site dead; no 2026-27 info found
- Tenzan (天山スキー場): closed: operator bankrupt, closed since 2022
- Wakamatsu Shimin (北見若松市民スキー場): unknown: site certificate expired
- White Valley (ホワイトバレースキー場): closed-season: closed 2026-27 for equipment renewal
- yanaizu onsen (柳津温泉スキー場): unknown: OSM link is an old blog; no 2026-27 info found
- Yogo Kogen Resort (余呉高原スキー場): unknown: OSM site unreachable; actually in Shiga; no 2026-27 info found

## Parity with North America (2026-12-26)

- **Live lift status:** 36 resorts through the yukiyama service (`LiftStatus` source `yukiyama`; ids from the resorts' own sites and Yukiyama Web's area pages). Areas that keep no names in the feed (Shiga Kogen) or haven't updated it this season are left off.
- **Webcams** for 96 resorts (links to the resorts' own pages only), **snowmaking facts** where published (few Japanese resorts give figures), **lift histories** where Wikipedia has a dated lift table.
- **Weekly "State of the season" pages** at `/season/week/{week}/japan`, ranked by region, from the week of Dec 28, 2026.
- **Lift hours, night skiing and season dates:** about 100 of the 237 new resorts so far; the rest hadn't posted them (many delayed openings for lack of snow). The twice-monthly facts run keeps looking.

