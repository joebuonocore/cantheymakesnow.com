# Can They Make Snow? Design system

How the site looks and why, so new pages match the old ones. The source of truth is `themes/site/assets/css/custom.css`; this file says which parts to reuse. When the two disagree, fix one of them.

The site is a tool (Operate mode): people come to answer a question ("can they make snow?", "should I go?") and leave. Precision and consistency come first; personality lives in the details (the snowflake, the plain copy, the tier blues).

## Principles

1. **Answer first.** Every page leads with the answer in words (YES / NO, a rating, a sentence with a date), then the evidence. A resort with no snowmaking (`SnowmakingFacts::natural()`) is always NO, in every list, count and card; its weather panel says "cold enough for snow guns", never "snowmaking".
2. **One card style.** Sections are soft filled cards (`--surface`, `--radius`, no border, no shadow). Tiles inside a card are a step lighter (`--tile`). Space separates sections, not divider lines.
3. **Same layout for every resort.** A section never moves or changes shape because one resort has more data than another. Missing data gets a dash or a short "not reported" line, never a collapsed layout.
4. **No uneven side-by-side cards.** Cards in a row are the same height (grid with `align-items: stretch`), or the row becomes a main column plus a sticky sidebar (`.resort-layout`). Avoid long plain stacks of full-width cards too: group them.
5. **Colour carries meaning, never alone.** Every coloured mark has a word, number or symbol beside it.
6. **Light and dark are both first-class.** Every colour token has a dark step chosen for the dark surface, not an automatic flip.

## Tokens

### Colour

| Token | Light | Dark | Use |
| --- | --- | --- | --- |
| `--brand` | `#1f63b8` | `#5b9be6` | Links, primary buttons, YES, focus ring |
| `--brand-strong` | `#174f95` | `#7db0ec` | Hover and pressed |
| `--surface` | `#f3f5f8` | `#262a2f` | Section cards |
| `--tile` | `#fff` | `#31363c` | Tiles inside cards, toggles' pressed state |
| `--notice` / `--notice-tile` | brand 13% on white / `#fff` | brand 20% on the page / near-black blue | The few things that have to be noticed: the season band on resort pages and the weekend email's card. Tiles and fields on it use `--notice-tile` (set `--tile` to it there); the grey `--tile` looks muddy on blue. In dark mode, links right on it are `--brand-strong` |
| `--text-muted` | 62% black | 68% white | Secondary text, labels, units |
| `--chart-grid` | 12% black | 14% white | Hairlines, meter tracks, table rules |
| `--answer-yes` / `--answer-no` | `#2a78d6` / `#6b6a64` | `#6da7ec` / `#a9a8a1` | The snowmaking answer |

**Snowmaking tiers** (an ordinal blue ramp, checked with the dataviz palette validator in both modes; warm tiers are greys): `--tier-ideal`, `--tier-great`, `--tier-marginal`, `--tier-too_warm`, `--tier-no_chance`. Dark mode re-steps the ramp so the coldest tier stays the most salient.

**New snow on the map** (one hue, 4 steps with their own label ink): `--snow-1` to `--snow-4`, `--snow-ink-1` to `--snow-ink-4`.

**"Should I go?" ratings** are drawn one way everywhere: the day bar (`.rating-bar`), whose height and colour both carry the rating (`--rate-{powder,good,fair,poor}-bar`, Poor 22%, Fair 46%, Good 72%, Powder 100%; Closed hatched). Badges with the word (`.verdict-pill`, `--sm`, and Compare's `.day-rating`) are neutral pills tinted from the text colour, each led by the bar in miniature (`.rating-key__cell`, the same swatch as the key), so a badge, a bar and the key always match and no rating shouts. The older tinted pairs (`--rate-*-bg`, `--rate-*-ink`) are kept only for a few text accents (a blacked-out pass line, the planner's part-covered dot). These are the only status colours; don't reuse them for series in charts. The pass planner's "Covers N of M days" badge uses the swatch as a small meter (filled to the share covered).

**Trail ratings** follow the North American signs: `--r-easy` (green), `--r-intermediate` (blue), `--r-advanced` (grey stands in for black on dark), `--r-expert`, `--r-freeride`, `--r-park`, each with its symbol (● ■ ◆ ◆◆). `--open` (green) is for lifts and trails open.

### Type

- System font stack (Bootstrap's `system-ui` stack), 16px base, 1.5 line height.
- `.page-title`: `clamp(1.75rem, 3vw, 2.4rem)`, weight 800, tight tracking, balanced wrapping. One per page.
- `.section-title`: 1.05rem, weight 600; a muted `<span>` after the title gives the qualifier ("Snowmaking index *share of resorts that could make snow, by day*").
- Figures in tables and meters use `font-variant-numeric: tabular-nums`.
- Small print (`.snow-board__meta`, notes): 0.78–0.8rem, muted.
- Units: every temperature, snow amount and speed is rendered in both systems (`.u-f` / `.u-c` spans, the `|temp`, `|snow` Twig filters, `Units::` in PHP); the header's °F/°C switch picks one.

### Shape and space

- `--radius: 12px` for cards, `--radius-sm: 8px` for tiles, inputs and buttons; filter and toggle pills are fully round, but rating badges use 4px corners, the same as the day-bar swatch boxes.
- Card padding `1.1rem 1.25rem 1.2rem`; tiles `0.6rem` apart.
- **Stacking rhythm:** stacked cards are `--stack` (1.25rem, 20px) apart, on every page and at every width. A group heading that introduces cards sits `--stack-group` (2rem) below the card above it and 0.6rem above its own cards. Cards and maps carry **no outer margins**: the parent spaces its children with `gap: var(--stack)` (flex or grid), or, in plain block flow, the second of two adjacent cards gets `margin-top: var(--stack)`. A margin on a card adds to its parent's gap, which is how the uneven gaps crept in before.
- **Groups on the home page:** three (search, live cards, guide), told apart by the gap alone: `--section` (3.5 to 6rem) between them, `--stack` between the cards inside, 2 to 2.75rem inside the guide. The live cards keep their card backgrounds and the other two have none; don't add bands or divider lines.
- To check: paste `docs/design/spacing-audit.js` into the console on any local page and run `await spacingAudit([...pages], 390)` (then 768). Every gap between two cards with nothing between them should be 20; the report lists any that aren't, and the gaps that have a heading or text in between.
- Meters are 6px tall, 3px radius, on a `--chart-grid` track.
- Breakpoints (Bootstrap's): 576, 768, 992, 1200, 1400. Most layouts change at 992 (one column below).

## Layouts

- **The app page** (`partials/app.htm`): search, saved chips, result, then a map card. On the home page the map sits beside the lists.
- **The split** (`.split`): the answer hero and the 48-hour chart side by side from 992px; `.split--outlook` puts the 7-day outlook beside "Right now" and the snowfall card.
- **Resort pages** (`.resort-layout`): below the hero and the outlook, a main column for sections whose length varies by resort (lifts and trails, season, profile, passes, FAQ) and a sticky sidebar with the resort at a glance and "On this page". On phones it's one column with the glance card just before "About".
- **Wide pages** (`.wide-page`): boards, tables and season pages, full page width, with `.season-boards` grids (three across from 1100px, two with the third full width from 720px).
- **Features** (`/features`, from `data/features.json`): the How it works layout (sticky "On this page" beside the main column), one card per group, its features as tiles three across or one (never two). Every group has a multiple of three features, so no row is part-filled; a test holds it.

## Components

| Component | Class | Notes |
| --- | --- | --- |
| Section card | `.answer-card`, `.outlook`, `.season`, `.resort-about`, `.verdict`, `.list-card` | `--surface`, `--radius`, standard padding |
| Tile | `.hub-tile`, `.verdict-day`, `.snowfall__total` | `--tile`, `--radius-sm`; label (muted, 0.78rem) over value (1.6rem, 600) |
| Ranked list | `.top-list` | Numbered rows, name + muted state, value right-aligned and bold |
| Table | `.state-table` | Hairline rows, muted small headers, numbers tabular, the first column a `th` |
| Field inside a card | `.form-control`, `.form-select` | `--tile` background inside any card (the "Tiles and fields inside a card" rule in custom.css). A new card class must be added to that rule's list, or its fields vanish into the card |
| Folded table | `details.forecast__table` | The table view behind every chart ("Index table", "Snowfall table") |
| Meter | `.open-meter`, `.outlook__meter`, `.rating-open__meter` | 6px track; a 6px dot is the smallest non-zero bar |
| Bar chart | `.season-bars` / `.season-bar` | Values on top, labels below, the best bar marked `.is-best` |
| Pill | `.verdict-pill` (`--sm` for lists) | The rating's swatch, then the word, on a neutral pill |
| Link chip | `.link-chip` | Outbound links (webcams, website, Wikipedia) with the external icon and "(opens in a new tab)" for screen readers |
| Segmented toggle | `.seg-toggle`, `.units-toggle` | Pressed button on `--tile` with a soft shadow |
| Info tip | `.info-tip` in `.heading-tip` | Never inside an `h1`/`h2`; sits after the heading |
| Notice | tinted background, no side stripe | e.g. the alerts notice |
| Map legend | `.map-key` | Tier swatches with words; the snow mode uses `--snow-*` |

### Privacy card
`.privacy-card` (`partials/privacy-choice.htm`): one question at the bottom edge, `--surface-raised` with a border and shadow, never a full-width bar or an overlay that blocks the page. Its two answers are the same button at the same size: don't make Allow blue. It shows before paint from `html[data-privacy-ask]`. `.map-ask` fills a map's box with one line and one button where the map waits for a click.

### Same layout on every resort

A section never changes shape because one resort has less data:
- **About {resort}:** always four blocks in fixed places, Trails by difficulty | Snowmaking, then Lifts | Vertical (one column on phones, same order). A block we have nothing for keeps its heading and says so in one muted line (`.hub-empty`). One gap (`--hub-gap`) between the history, the blocks and Lifts through the years.
- **This season:** the Day by day calendar and both weekly charts always show (zero bars when there's nothing yet), as three tiles of equal height; the charts' bars grow to fill.
- **Two-column lists** (Lifts through the years) are split so the left column is never the shorter (`LiftHistory::columns`), read down the left first.

### "Should I go?" (resort pages)

`partials/resort-verdict.htm`, data from `DayVerdict`. A full-width card under the hero:
- the best day in one bold line (`.verdict__summary`), then the "today" strip (`.verdict__facts`, label muted, value bold) in two groups that share a line where both fit and take one each where they don't: the weather now, and what going takes (lift hours on the first day shown, how far it is from you, your pass that day);
- three equal day tiles in a grid (`repeat(auto-fit, minmax(13rem, 1fr))`, so they stack on phones) that share one set of rows (subgrid, seven rows, no row gap, spacing as margins), so the crowds line, hour strip and night line sit at the same height in every tile. Each tile: day name and date, the rating pill, up to three reasons as a short dotted list, holiday crowds as a muted line of their own (never a reason), the hour strip, a night-skiing line on nights the resort runs (`Night skiing to 9 PM`, a small pill, the first reason), and a pass line that site.js fills when the visitor's saved pass is blacked out;
- the **hour strip** (`ol.hour-strip`): equal cells, one per lift hour (seven, 9 AM to 3 PM, where a resort publishes none), an hour label over a small cell coloured by what the hour looks like (`--look-*`: snow blue, rain green, a mix or freezing rain purple, wind holds hatched grey, fog light grey, sun amber, some sun half amber, cloud grey, after dark indigo at hills that open in the evening) over the temperature; the hour, look, temperature and gusts in its title, the look in visually hidden text;
- "Later this week" (`.verdict__later`): days four to seven as four equal cells (two across on phones), each a small cell (the bar in its own `--surface` track at its rating's height, centred with the text) beside the day, its rating and first reason; hatched when the saved passes are blacked out;
- the strip's key (`.verdict__key`), then a muted note naming the inputs and linking to How we rate a day.

### "Should I go?" beyond resort pages

The same ratings in three forms:

- **Day bars** (`.rating-bar`, built by `ratingBar()` in site.js or inline in Twig): height and colour both carry the rating (Poor 22%, Fair 46%, Good 72%, Powder 100%, in the `--rate-*-bar` colours chosen for each theme, 3:1 or more on a light cell), paler for the early look (a day whose snow comes from the weather models), and a hatched cell (`.is-hatched`, `li.is-blacked`) when the visitor's passes are blacked out (the dates on hover). Used on the pass card (a cell per day across the card's full width, the same for every window: one, two, three or seven equal cells), the trip planner and My resorts (a bar at the top of each day box, above the snow and hours). The key (`.rating-key`: a miniature of each kind of cell, then its name; `partials/rating-key.htm` or `ratingKey()`) always sits beside them.
- **Day pills on the home "Your resorts" card** (`.my-home__pill`, "Sat Good"): neutral pills, each led by the key's swatch (`.rating-key__cell`: the pass card's bar in miniature, so the rating's colour and height match the bars), then the first day's reason, then the answer now and the 48-hour snow in two columns of their own. The rows share one set of columns (subgrid), each pill column as wide as its widest pill; below 1200px the reason goes under the pills.

Saved resorts sort the same way on the home card and My resorts ("Saved"): a small "Sort by" menu at the right of the heading (`.resort-sort`, wrapping under it on phones), with Your order, Best conditions (the next three days' scores, then snow), Nearest (only once a starting point is set; drive time in hours mode, else miles), Most new snow and A to Z, kept in `ctms.resortSort`. With a starting point each resort shows its distance after the state, kept on one line with it. The home card shows the top six by the chosen sort.
- **Rating words** (`.day-rating`) in Compare's 7-day table.
- **Closed** (a day outside the resort's season, `SeasonStatus`): the pill and rating word are plain grey (`--tile` and muted text), the bar is an empty hatched cell like a blacked-out day, and the resort page's card opens with the season band (`.verdict__season`, `SeasonStatus::band()`): a calendar page with the opening day (`.date-leaf`; hatched like every Closed mark when there's no day, a question mark when we can't confirm it's open), the answer in bold ("Not open yet: opens Saturday, Dec 19"), a muted second line ("The resort's planned opening day, in 3 days", or "From Vail's lift report"), and its source as a link chip at the right (under the text on phones). It sits on `--notice` so it can't be taken for a day tile.

On the pass card each resort reads the same way in every card: name, then state and distance on their own line (never split), then "On [pass]" (muted, with more than one pass), one detail line, then the day bars across the foot of the tile, so a row of tiles lines them up. The number on the right is new snow over the window, labelled "new snow" under it as on the trip planner. Home tiles are at least 17rem wide (two across on a tablet). The card holds up to 12 resorts and shows one row of tiles (three rows in a list) until "View more (N)", a quiet full-width button under them that becomes "View less".

The pass card's window switch (24 h · 48 h · 72 h · 7 days) is a `.seg-toggle` first on its location line; the title follows it ("next 7 days").

Distance is one menu, not a second switch: "Miles" (or "Distance" in km for °C) and "Drive time" option groups, then "Any distance". The trip planner's "Within" menu uses the same two groups. In drive time, rows say "2 h 40 min drive" and the card adds "Drive times assume no traffic or snow".

### Country switch, Japan, Australia and New Zealand

The header switch is a `.seg-toggle`: "N. Am." (the default, US and Canada), "US", "CA", "JP", "AU/NZ"; in the phone menu and the on-page `.country-filter` it reads "N. America / US / Canada / Japan / Aus & NZ". Browsing lists render every country with `data-cc` on each row ("au" and "nz" both belong to the "anz" choice), and lists with their own top five or counts render a version per choice (`data-scope="both"`, `"us"`, `"ca"`, `"jp"`, `"anz"`). With no choice, Japanese, Australian and New Zealand rows stay hidden; navigation to them (footer, directory, region links, pickers) carries `data-cc-nav` so it always shows. A Japanese resort shows its prefecture's name where a US resort shows its state code ("Niseko United Hokkaido"), a New Zealand one its region ("Coronet Peak Otago") and an Australian one its state's short form ("Thredbo NSW"; Twig `stateLabel`, site.js `stateLabel()`). Canada and Japan are pages with regions under them (`Resort::REGIONS` with a `parent`): their regions' links show once the country is chosen (Canada's always), and the last visible link of a country (`data-cc-last`) has no separator after it. Heights, distances and areas follow the °F/°C switch like temperatures do (Twig `height`, `distance`, `area`; `<option data-mi>` in lists). A first visit with a Japanese, Australian or New Zealand time zone, and nothing saved, opens on that choice in °C (inline script in `layouts/default.htm`); any pick is saved and wins from then on.

### The weekend email's card

`.weekend-signup` (`partials/weekend-signup.htm`): the only card on `--notice`, and the only one with a heading larger than a card title, since it's the one thing on the page we ask for. Words, a preview of this week's email (the first three picks near the visitor), then the form; `wide` (home, season) puts the preview beside the form from 1200px. Where nothing's worth going for, or there's no forecast, the preview says what's in every email, so the card never changes shape.

**One table everywhere:** the preview, the sample on /alerts and the email itself show the same thing, a resort a row with Saturday and Sunday rated (`.weekend-table`, `partials/weekend-table.htm`; site.js builds it for a visitor's own place). The email (`views/mail/weekend.htm`, `.wk-*` in `layout-ctms.htm`) redraws it with what email apps support: the rating mark is a small box whose top border is the empty part. Change one, change all three. The email also has a plain-text part.

### Footer

The last block: our own notice ("© 2026 Albright Labs LLC") on a line of its own, then other people's data and the credits their licences ask for, one a line.

### Quick answers (resort, state and region pages)

`.resort-faq` with `.resort-faq__list`: a question in bold, its answer in one or two dated sentences that make sense quoted alone (they name the resort or state), two columns read down the left first from 42rem wide, one on phones. Resort pages have up to eleven, state and region pages up to five; a question we can't answer isn't shown. An answer can end with a link to the list for its own part of the world ("More night skiing in Japan →"). Days are given as dates, never "today" alone, so an answer stays true when it's quoted; a state's or list's lead says "are open" only for lift reports and "should be open" for dates, names the hills shut today, and says which ones we found no answer for; size counts name OpenStreetMap.

### "Which resorts" pages and the state table

`partials/resort-list.htm`: the question as the heading, a dated one-line answer (`.page-head__summary`), links to the other parts of the world, "Opening soon" where there is any, chips to jump to a state (a row per country), then one `.list-card` table per state, and "How we know". The state and region pages' own table (`partials/state-table.htm`) sits full width under the map and lists: whether they can make snow comes right after the name, hours and nights wrap, and below 992px the name stays put while the rest scrolls sideways. Picking a country in the switch opens that part of the world's own page (`data-place`); a link or list for one part of the world carries `data-for` ("NA", "EU", "JP", "ANZ") and shows only for it.

**Open today** is one word everywhere (`partials/open-word.htm`): "14 of 22 lifts" and "Yes" from its lift report and "Should be" from dates in the answer blue; "0 of 12 lifts" in lift hours, "Check first", "Not today" and "Not confirmed" plain; "Opens Jan 9", "Not yet", "Closed for now" and "Closed" muted; a dash (read out as "not known") where we have nothing. Colour is never the only sign.

### Lift hours and night skiing (resort sidebar)

Two rows at the top of the glance card's `dl.resort-facts`, "Lifts" and "Night skiing". Each leads in bold with today when it isn't simply the usual hours ("9 AM to 3 PM daily through Dec 31", "Closed today", "Until 9 PM tonight"), then one muted line each (`.resort-facts__line`): "Usually …", the dates that differ in the next two weeks, who can ski there at a private club, and "Season …"; then a small "hours" link to where they came from: the resort's own page, or a ski report site where we couldn't read it (`.resort-facts__src`). Hills with only dated hours or nights read "If it's open by then: …" before they open, and "Nights posted so far: …" where more will follow. A hill that isn't open yet shows only its usual week, led by "Once it opens:" (or "In season:" once it's closed), with the private-club and season lines. Night skiing's dates read "Regular nights …", since holiday nights can fall outside them. `LiftHours::summary()` and `NightSkiing::summary()` work it out day by day from the rules the ratings use. Nothing shows when the resort publishes nothing; the sidebar appears for these rows even without a profile.

### Parking, camping and house rules (US and Canadian resort pages)

`partials/resort-culture.htm`, after Season passes: one `dl.rules-list`, a row a subject, the subject on the left and what the resort says on the right (stacked where the card is under 34rem). The answer leads in bold and says who it's for ("Yes, in an RV or van, with a booking."), then the rest in plain sentences, then its source. One date for the whole section in its title when every row shares it, else on each row. No rule lines, icons or colour for yes and no: the words carry it. A missing rule reads "No published rule that we could find. Ask the resort first." and only for sleeping in the lot and uphill. Uphill is never called open. The two lists built from these: `/overnight-parking` by answer (yes, a campground, no), `/uphill-skiing` by state with jump links and "Not allowed" last; on phones their two narrow columns lead the last one (`.resort-list__lead`). Hostels from the map come last, under a line saying nobody has checked them. The wording lives in `SkiCulture`, so the list pages, quick answers and state pages say the same.

### Area alert sign-up (`partials/alerts-area-form.htm`)

Where, what, email, top to bottom. "Near" and "Within" are labelled fields of one height (as in the trip planner), on the same two columns (2 to 1) as the email and its button, so all the edges line up (`.alerts-columns`); stacked where the card is under 27rem. Between them one even row for each kind of email: a tick, its name in bold, a few words, then its own choice, which drops under the words on phones. The days of the week are seven equal chips in one row there. Never a sentence with a small dropdown in the middle and a full-width box after it.

### Ratings beside a name (`partials/rating-pill.htm`, Twig `ratingPill(slug)`)

"Sat Good": the key's swatch, the day and the word, always from `DayRatings`. In tables it sits at the right of the name's cell, and under the name on phones; on boards before the amount, and under it on phones; in the short top lists under the name at every width. Explain it once a page (`rating-note`). Nothing where there's no current rating.

### After "Should I go?" (`.next-step`)

Better nearby: up to three hills, a tile each in the same columns as the days above. Each says first when it's better ("Better on Monday"), then shows its days, with only the better ones filled in. The distance has a line to itself, so the drive can replace it without moving anything. Below them the good-day email is one row: what it is at the left, the field and button at the right. Layouts change by the panel's own width in rem (container queries), so large text gets the layout it has room for.

### Your settings (`.setup`, `partials/offer-near.htm`)

A question until something is set, then one line with Change. Never beside the pass card's own controls. A tool that learns a town offers once to use it everywhere. Cards that scripts fill get their room from a small inline script before paint.

### Compare (`.compare-grid`)

Its tables share column widths and scroll together on phones, the first column fixed, with a line saying so. The answer comes first ("Best day: Saturday at Stowe, rated Good.").

### Trip planner

The form is one card on shared columns: a switch (near a place, or a state or region, never both on show), where and when on the first line, then what narrows it on the second, with the button at its end. Nothing is folded away. Three lines where the card is under 72rem, one field a line under 42rem. "Going later than this week?" below it has the same switch, columns and button; picked resorts get a line of their own under the fields.

The answer, then the list, then the map (beside it from 992px). On phones the form folds once there's an answer. `.trip-chip` is a tick box drawn as a chip, and keeps its box. `.trip-bar` sticks to the bottom edge but has its own space after the last row.

### Nearest first (`.near-bar`)

Above a list: how it's sorted, only my passes, and a town field when we don't know where they start. The state by state list stays in the page.

### How we did (`.record__row`)

Label, meter, share, then hits and misses in words. Never a share without both counts, or one from fewer than 30 cases. Each part leads with its answer and ends with what it can't tell.

### Were you there? (`.went`)

One slim card after "Should I go?". The browser picks the day before paint, so it never pushes anything down.

### Trip watch (`.trip-later`, `.trip-known__resort`)

Folded until it's wanted. Its tiles have the same rows in the same order, lined up across, and no part-filled row.

### Equations (`partials/formula.htm`, the `formula` Twig filter)

Typeset, never a line of code or a picture: `Formula` reads an equation written on one line and gives MathML, which the browser draws itself, so fractions stack, powers are raised, and it stays sharp, follows the theme and can be read aloud. Variables are green (and in italics, the same as `<var>` in the sentences around it on How it works), functions purple, numbers amber, signs muted (`--fx-var`, `--fx-fn`, `--fx-num`; 4.9:1 or better in both themes and apart to colour-blind eyes). The main equation leads, larger; then "where", one row for each thing it uses: its name, its own equation, and what it is in words, beside it where the card has 42rem and under it where it hasn't. A new equation: `{% partial 'formula' main='…' where=[…] %}`; anything it can't read is an error, and a test works the page's equations out.

### Page not found and the error page

`.lost`: the site's question and its big answer ("Can we find that page? NO"), the search box, and a trail signpost (`partials/trail-sign.htm`) to four main pages, each marked like a run: green circle, blue square, black diamond, double diamond. Page not found adds the popular resorts. The error page says "NOT NOW", offers "Try again", and uses `layouts/plain.htm`: nothing on it may ask the database, which can be what broke, so its footer has only the fixed links (`footer` with `fixed=true`).

### Your pass on a day card ("Should I go?")

`.verdict-day__pass`: a strip along the foot of the card, edge to edge, with a calendar icon. In the red of a poor day when none of the visitor's passes work, in the notice blue when another one does. No rules (lines) inside cards: a tint or space separates.

## States

- **Loading** (things site.js fills): the container stays hidden until it has content (`[data-my-home]`, `[data-pass-line]`), so nothing jumps or shows an empty frame.
- **Empty:** a short sentence in the card ("Nothing logged yet.", "No measurable snow is forecast at any of our resorts.").
- **Stale:** "Not checked recently" in muted italics (`.state-table__stale`); a stale lift feed is not used for ratings.
- **No figure:** an en dash with a visually hidden "no figure", never 0.
- **Focus:** the global `:focus-visible` ring in `--brand`; never remove it.

## Copy

- **Text fills its container.** No line-length caps (`max-width: 70ch` and the like) on paragraphs, intros, notes or articles: Joe's call, 2026-12-20. The detector's line-length warnings are expected and not acted on. (One exception: a note inside a pass-table cell on phones.)
- Plain words. Say what it means for a skier, not how it's computed ("Gusts to 52 mph up top: wind holds likely").
- No em dashes in site copy. Use a colon, a comma, parentheses or two sentences. En dashes only in ranges (Dec 7–13).
- Sentence case everywhere, including buttons and headings.
- Dates are written out ("Sun, Dec 20"); answers carry the date they're for, so they can be quoted.
- Say where numbers come from (NOAA, Open-Meteo, the resort's feed) and that they're forecasts.

## Checks before shipping a visible change

1. Light and dark mode, desktop and a 390px phone; run the spacing audit on the pages you touched.
2. The same section on three different resorts (one with a lift feed, one without, one Canadian): the layout must not change shape.
3. Keyboard: tab through the new parts; the focus ring shows.
4. Units: switch °F/°C and check every new number follows.
5. The Impeccable design detector on new templates; colours for any new chart through the dataviz palette validator.
6. Preview locally and get Joe's yes before pushing (pushing to `main` deploys).
