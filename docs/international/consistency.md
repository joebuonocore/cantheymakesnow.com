# One site, five countries: what's consistent, what isn't, what we can build now

Status: findings, 2026-12-27, and what came of them. Release 1 (code) is live (2b34f1a); release 2 (resorts, passes, facts) is built, and goes out with the privacy change (`docs/privacy.md`). Section 6 has the before and after; sections 1 to 4 are as found, before the work.

Joe's questions (2026-12-27):
1. What can we fully build now, so North America, Japan and Australia/New Zealand match?
2. What limits us on Open-Meteo's free plan, and can we use the free option we had instead?
3. Do we have every resort that meets our minimum size?
4. Some resorts show snowmaking as a percentage, some in acres. Can that be consistent?

## Short answers

1. **Nearly all of it.** What has to wait: most AU/NZ season dates and lift hours (published from about April), a check of their live lift readers against "open" values in June, and three NZSki resorts whose site refuses automated reads.
2. **The free plan is enough** for these five countries, once we stop wasting calls. The free option we had is NOAA, and it only answers for the US.
3. **No, in no country but New Zealand.** 94 public, running areas at the size rule are missing: 39 US, 51 Canada, 3 Japan, 1 Australia.
4. **Yes.** Show the share of terrain first everywhere, labelled, with acres second. 53 resorts need one more number.

## 1. Weather: Open-Meteo's free plan

**The limits** (open-meteo.com/en/pricing and /en/terms, read 2026-12-27): 600 calls a minute, 5,000 an hour, 10,000 a day, 300,000 a month. Free use is for non-commercial sites, and "subscriptions or advertising" make a site commercial. Attribution is required.
- 300,000 a month is about 9,700 a day in a 31-day month, so 10,000 every day would be slightly over.
- A free site run by a company (the footer says "A free project by Albright Labs") isn't one of their examples either way. Joe should be comfortable with that, or ask them.

**What we use:** about 9,400 calls a day by the refresh rules (394 resorts, base and summit, plus 709 outlooks). That's an estimate; no full day has been logged yet.

**Waste we can remove** (measured from the X-RateLimit-Cost header, 2026-12-27):
- Each forecast asks for 16 fields and costs 1.6 calls. Ten fields cost 1.0. The five daily fields can be worked out from the hourly ones, and "feels like" from temperature and wind.
- A deploy clears the saved forecasts, so all 394 are fetched again: about 1,260 calls each time. They can live in the `kept` cache store added for the call count.

| Rule (daily calls) | Now | With 94 more resorts |
|---|---|---|
| Today's rules, 1.6 a call | 9,387 | about 10,200, over the limit |
| Ten fields; every open resort every 3 h; outlook every 12 h | 7,254 | 8,309 |
| Ten fields; priority every 3 h, the rest every 4 h | 6,278 | 7,117 |

- **3 to 4 hours is as fresh as it needs to be:** the global models behind it update about every 6 hours. Today quiet resorts wait 6 to 7.5 hours.
- In the northern summer most resorts are closed and usage falls to about a third.
- **The Alps still don't fit** (about 870 areas: roughly 16,500 a day). That remains the reason to pay. The Standard plan was announced at $29 a month for 1M calls; today's pricing page showed no figure to us.

**Other free sources checked**
- **NOAA (api.weather.gov), what we had first:** answered for Killington; "Data Unavailable For Requested Point" for Whistler, Niseko, Thredbo and Coronet Peak.
- **MET Norway:** free, worldwide, 20 requests a second, no daily cap. Outside the Nordics it has no snowfall amount, wind gusts or chance of precipitation, which "Should I go?" uses. Good as a fallback when Open-Meteo is down, not as the main source.
- **Running Open-Meteo ourselves:** no call limits, but it asks for 8 GB of memory at least (16 recommended) and 100 GB of disk. Our shared server has 7.8 GB and 88 GB free. A second server would likely cost more than their plan.

## 2. Resorts that meet the size rule

The rule: 2 or more lifts, 100 m or more of vertical, open to the public, running this season (OpenSkiMap, copy of 2026-12-25, checked against the resorts' own sites).

| | At the rule on the map | Not matched to ours | To add | Part of ours or a duplicate | Private | Closed or not a ski area | Unconfirmed |
|---|---|---|---|---|---|---|---|
| US | 321 | 66 | 39 | 9 | 5 | 7 | 6 |
| Canada | 135 | 65 | 51 | 0 | 8 | 3 | 3 |
| Japan | 335 | 53 | 3 | 13 | 0 | 12 | 25 |
| Australia | 10 | 1 | 1 | 0 | 0 | 0 | 0 |
| New Zealand | 23 | 1 | 0 | 0 | 0 | 0 | 1 |

- **Japan's three:** Daisen White Resort (now Daisen Mountain Resort, 13 lifts), Oku Kannabe, Kagamiganaru.
- **Left out by a closer look:** Gozaisho and Rokkosan. Their sightseeing ropeways count as lifts; the ski slopes rise about 57 m and 31 m. The rule should count ski lifts and runs only.
- **Shiga Kogen** is 18 areas under one name. Okushiga, Yokoteyama and Kumanoyu are reported to sell their own tickets (not verified).
- **Evidence:** 16 of the US and about 15 of the other adds rest on older or undated pages. Check each before it goes live. Birch Hill (AK) said it was closed in 2025-26.
- **The other direction:** 60 US, 9 Canadian and 2 Japanese resorts we track are under the rule (mostly small hills added for the passes or in the first seed). Keep them.
- Full lists with evidence: `docs/international/missing-resorts.json`.

## 3. Feature by feature

| | North America (394) | Japan (284) | AU/NZ (31) | Can we build it now? |
|---|---|---|---|---|
| Webcams | 81% | 31% | 74% | Yes: 67 more Japanese homepages mention one |
| Lift hours | 65% | 40% | 6% | Japan yes (74 more homepages mention them); AU/NZ a few now (Mt Buller's feed has them), most from April |
| Night skiing | 42% | 14% | 0% | Japan yes (142 homepages mention it); AU/NZ check now |
| Snowmaking facts | 70% | 1% | 39% | Partly: 33 more Japanese homepages mention it |
| Histories | 64% | 54% | 100% | Yes, wherever a source exists |
| Lift build years | 13% | 3% | 13% | Little more is published |
| On a pass we track | 75% | 17% | 26% | Partly, see Passes |
| Train and bus directions | 0% | 59% | 74% | Yes for North America, where transit exists |
| Live lifts / trails | 19% / 11% | 13% / 0% | 0% / 0% | Yes: Japan about 20% / 17%, AU/NZ 29% / 16% |
| Live station reading | US only | none | none | Japan and Canada yes; AU/NZ no |
| Lost ski areas | 579 | none | none | Yes: 219 Japan, 2 Australia, 4 New Zealand on the map |
| Regional pages | 6 US regions, 1 Canada | 1 for 284 resorts | 1 per country | Yes, code only |
| Early season ranking | yes | yes | left out | Yes, code only; it fills in from April |
| Weekly season pages | yes | from Jan 3 | none | Yes, code only; it fills in from the first southern week |
| Weekend email | Thursday 4 PM Eastern | arrives Friday 6 AM | arrives Friday 8 to 10 AM | Yes: send at 4 PM where the subscriber is |

Homepage counts come from one request to each resort's own homepage; a mention isn't proof the page has usable facts.

**Suggested regions:** Hokkaido 41, Tohoku 61, Niigata 39, Nagano 53, Kanto (Gunma, Tochigi) 24, Central (Toyama, Ishikawa, Fukui, Gifu, Aichi, Yamanashi) 34, Western Japan 32. Canada would split into West (BC, AB, SK, MB, YT) and East once it passes 100.

**Live station readings**
- **Japan (JMA AMeDAS):** free JSON, reuse allowed with a credit (Public Data License 1.0). Every resort has a temperature and humidity station within 25 km, and 272 of 284 a snow depth station. North America has no measured snow depth, so Japan would be ahead.
- **Canada (ECCC GeoMet):** free and anonymous, credit required; the licence page didn't load, so read it first. 68 of 79 resorts have a station within 40 km.
- **Australia:** the Bureau of Meteorology refuses automated reads. **New Zealand:** a 3-hourly feed only, and NIWA's terms forbid publishing. Leave both out.

**Passes** (from official pages unless marked *)
- **Most new coverage:** MacEarth (+14 Japan), Snow Resort Club (+12 more), Mt. Myoko* (+3), Naeba/Kagura/Hakkaisan (+3), NAGANO7* (+3), Chill* (+11 New Zealand), Cardrona + Treble Cone (+2).
- Together: Japan 17% to 29%, AU/NZ 26% to 68%. Most other Japanese resorts are on no shared pass, so 75% isn't reachable there.
- **No new resorts, but what locals buy:** Epic Australia, Hakuba Valley, Niseko, Takasu.
- **For the same treatment in North America:** Power Pass, New England Pass, White Mountain Superpass, Les Sommets, Ski California Gold*.
- Prices are in yen, A$ and NZ$, so the pass pages need currencies.

**Live lifts and trails**

| | Now | Buildable now |
|---|---|---|
| Japan, lifts | 36 | about 56 |
| Japan, trails | 0 | about 48 |
| AU/NZ, lifts | 0 | 9 |
| AU/NZ, trails | 0 | about 5 |

- **Japanese trails come almost free.** The yukiyama service we already read also answers for runs (`facilityType=slope`), with names, open or closed, and grooming. Checked at Niseko, Hakuba 47 and GALA. 32 of our 36 have current runs. The note in `LiftStatus.php` saying "its runs carry no names" is wrong: the names are in the Japanese version (`lang=ja`), which is why the English feed looked empty.
- **More Japanese resorts by adding an id:** GALA Yuzawa 156, Karuizawa Prince 199, Lotte Arai 449, Nekoma 88, Manza Onsen 98, Meiho 274 (lifts only), NASPA 158 (data from Dec 5), Yachiho Kogen 207 (weak, Nov 25).
- **Japanese resorts that need a small reader:**
  - Shiga Kogen: `https://system.shigakogen.gr.jp/api/lift` (JSON, all 18 areas, English names; its number codes need mapping).
  - Prince template, one reader for Furano, Kagura, Myoko Suginohara and probably Naeba: `princehotels.co.jp/ski/{resort}/winter/coursemap/?tab=lift`.
  - Rusutsu: `rusutsu.com/assets/partial/ajax/trail-and-lift/get-front.php` (JSON).
  - Nozawa Onsen, Tomamu, Sapporo Teine, Sapporo Kokusai, Kusatsu, Marunuma Kogen, Kawaba (HTML).
- **Australia and New Zealand, answering now in summer:**
  - Mt Buller: `api.mtbuller.com.au/api/lifts` and `/trails` (JSON, lift hours included).
  - Falls Creek: `fallscreek.com.au/wp-content/uploads/FCSnowReport_2021.json`.
  - Cardrona and Treble Cone: JSON from `cardrona-treblecone.com/api/snowreport/get-snow-report`.
  - Thredbo, Perisher, Mt Hotham, Charlotte Pass, Turoa (HTML). Mt Dobson: trails only.
- **Checked 2026-12-27 (robots.txt, terms, a saved copy of each page):**
  - **Built:** Shiga Kogen, Rusutsu, Nozawa Onsen, Tomamu, Sapporo Teine, Kusatsu, Marunuma, and five more through yukiyama (GALA Yuzawa, Karuizawa Prince, Lotte Arai, Nekoma, Manza Onsen). That makes 48 Japanese resorts with live lifts, most with runs too. In the south: Cardrona, Treble Cone, Turoa, Mt Hotham (lifts only) and Charlotte Pass.
  - **Terms forbid reuse, left out:** Mt Buller, Falls Creek, Perisher, Kawaba. Each could be asked for permission.
  - **Challenges automated visitors, left out:** the Prince Hotels resorts (Furano, Kagura, Myoko Suginohara, Naeba) and NZSki (Coronet Peak, The Remarkables, Mt Hutt).
  - **Not live or out of date:** Sapporo Kokusai (a daily schedule), Meiho (last updated in April), Yachiho Kogen.
  - **Thredbo:** its page is in summer mode (bike lifts); read it again in June.
  - **yukiyama's terms** are written for its app's users and forbid copying the service; they don't mention the feed. Its feed is what the resorts' own sites show.
- **In June:** check the southern readers against "open" and "hold", which nobody has seen yet.

## 4. Snowmaking: percent or acres

290 resorts have an entry. 146 give only a percentage, 53 only acres, 12 both, 79 neither (guns, a water source or "none").
- **Percentages don't all mean the same thing:** 43 are a share of terrain, 35 a share of trails, 80 don't say. Killington shows why it matters: 600 of 1,509 acres is about 40% of terrain, while Wikipedia says 71% of trails.
- **The fix:** one headline everywhere, the share of terrain ("40% of terrain"), with acres under it ("600 of 1,509 acres"). For the 53 acres-only resorts, look up skiable acres from the resort and divide, marked "about". Label the others "of trails", or plain "coverage" when the source doesn't say.
- **Where it shows:** Compare (`compare.htm`), the resort page (`resort-profile.htm`), and the text in `SnowmakingFacts` (`shortLine`, `sentence`).
- **Hectares:** Japan, Australia and New Zealand use them, but acres always show as acres. They should follow the °F/°C switch, like snow and temperature.

## 5. Fixed on 2026-12-27

Trip planner days and state list, early season buttons, Compare and widget pickers, closed resorts listed as open in the evening, the old Open-Meteo wording, and the call count that reset on every deploy.

## 6. Before and after (2026-12-27, evening)

Share of each country's resorts. North America's "before" is of 394 resorts and its "after" of 483, so a small drop can mean more resorts rather than fewer facts.

| | North America | Japan | AU/NZ |
|---|---|---|---|
| Resorts | 394 → 483 | 284 → 299 | 31 |
| Webcams | 81% → 71% | 31% → 32% | 74% → 77% |
| Lift hours | 65% → 93% | 40% → 99% | 6% → 52% |
| Night skiing, yes or no | 42% → 48% | 14% → 46% | 0% → 6% |
| Snowmaking facts | 70% → 62% | 1% → 11% (2% with facts a page shows; the rest only say it's not published) | 39% |
| Histories | 64% → 64% | 54% → 65% | 100% |
| On a pass we compare | 75% → 65% | 17% → 28% | 26% → 68% |
| Train or bus directions | 0% → 17% | 59% → 56% | 74% |
| Live lifts | 19% → 16% | 13% → 16% | 0% → 16% |
| Station readings | US → US and Canada | none → yes | none |
| Lost ski areas | 579 → 804 in all five countries | | |
| Regional pages | 7 → 9 | 1 → 5 | 1 per country |

"Night skiing, yes or no" now counts resorts we know have none, which the first column didn't.

**What still differs, and why**
- **AU/NZ season dates and night skiing:** published from about April. Thredbo, Perisher, Coronet Peak, The Remarkables, Mt Hutt, Cardrona and Treble Cone have 2027 dates.
- **Japanese webcams:** at least 15 resorts only have a YouTube live stream, which we don't link.
- **Japanese snowmaking:** most resorts only say they have snow guns, not how much they cover.
- **Trains and buses in North America:** only where a scheduled service was confirmed for this winter. Not confirmed: Hunter, Windham, Sunday River, Sugarloaf, Stevens Pass, Crystal, Taos, Purgatory, Jay Peak, Blue Mountain, Sun Peaks and others.
- **Chill Pass:** no price (its site blocks automated reading and other sources disagree). **NZ Superpass:** left out until its 2027 price is published.

**Also found and fixed along the way**
- **Echo Valley (Nagano)** was listed as open; it hasn't run since 2020-21. **Uonuma Ohara (Niigata)** closed for good in 2019. Both pages now go to their prefecture's. The Japanese resorts were then compared with a national list of this winter's status (surfsnow.jp/close) and, where it doesn't name them, with their own pages: no other closures. Eight have no notice for this winter either way (all but Uonuma Ohara, whose site refused us, ran last winter): Hakkoda International, SOL-FA Oda, Wakasa Hyonosen, Yokone, Hanagasa Kogen, Nakazato Snow Wood, Uonuma Ohara, Fairy Land Kaneyama. Look again in January.
- **Hills open part of the week** (172 of them) were treated as open every day. `days` in `data/lift-hours.json` now says which, and "Should I go?" shows Closed on the rest, except around public holidays.
- **Hills not open yet:** 132 on Dec 28, all of them waiting for snow with no opening day given, were treated as open. `waiting` in `data/seasons.json` holds the date of that notice, and the page says "Not open yet: no opening day given as of" that day, for ten days. Kaida Kogen Mia isn't running in 2026-27 (its closing day is set before the season).
- **Checked hill by hill on Dec 27 and 28:** every resort in the US, Canada and Japan without a live lift feed and with no closed days on file, 543 in all, on its own site (`docs/resort-facts/2026-12-27-sweep-na` and `-sweep-jp`). 72 refused us and about 40 don't say enough; those still count as open daily.
- **The pass planner** compared yen with dollars; it now names the cheapest pass in each currency.
- **Open-Meteo's daily limit was reached on Dec 27** (about 17:30 UTC). The old 16-field requests cost 1.6 each and that day's deploys each cleared the saved forecasts (about 1,260 calls a time); release 1 fixed both, but went live after the calls were gone. Refused requests were also being counted, and the MET Norway backup made the log say "0 errors". Now a refusal stops the asking until the time Open-Meteo gives, costs nothing in the count, and sends one email. The live site recovered at midnight UTC.

## 7. The paid plan (2026-12-27)

Joe subscribed to Open-Meteo's Standard plan ($29 a month or $319 a year: 1 million calls a month, no limit by the day, commercial use allowed). `OPEN_METEO_KEY` is in the live site's environment settings; `OpenMeteoBudget` has both plans' numbers.
- **Until the Alps release:** forecasts outside the US every 2 hours and the outlook every 6, about 435,000 calls a month (live on 2026-12-28: about 11,000 calls a day). **From the Alps release:** every 3 hours and 12, about 23,000 calls a day in winter, 720,000 a month. Section 1's budget is history, and is what the site falls back to if the key stops working.
- **The Alps fit:** about 870 more areas with forecasts every 3 hours and the outlook every 12 would be about 750,000 a month in all. With the outlook every 6 hours it's about 850,000 (28,000 a day, past the 26,000 where we slow down); forecasts every 2 hours would go over.
- **It doesn't change:** how often the models themselves update (every 1 to 6 hours), or anything listed under "What still differs" above.
