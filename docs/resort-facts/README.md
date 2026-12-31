# Resort facts

How the site keeps each resort's lift hours, night skiing and season dates current:

- **The data:** `data/lift-hours.json` (with dated `periods`), `data/night-skiing.json` (with `none`: resorts that publish no night skiing) and `data/seasons.json` (planned opening and closing days), all in `plugins/albrightlabs/cantheymakesnow/`. Each entry has the source page it came from.
- **The run:** twice a month all year (the 1st and 15th; January's first on the 5th), `~/albright-outreach/launchers/resort-facts.sh`, started by `~/Library/LaunchAgents/com.albrightlabs.resort-facts.plist`. Stale facts are rechecked in each hemisphere's season months; missing ones at any time.
  1. It builds a worklist from the site's own data (`php artisan ctms:resort-facts-worklist`): hills waiting to open and planned openings or closings in the next 30 days first, then resorts with no hours, then no season dates, then entries not checked in 60 days, 40 resorts a run (runs of about 30 to 40 finish reliably; 60 stopped partway). Resorts without a website on file get little done, so the worklist uses the approved sites in `data/resort-ids.json` too.
  2. A locked-down Claude run follows `RUN.md`, checking each resort's own site. It writes `proposed.json` and `report.md` in `docs/resort-facts/YYYY-MM-DD/` and changes nothing else.
  3. The launcher checks the proposal (`apply.py` without `--write`, into `check.txt`), renders the report, opens it and sends a notification.
- **Applying (only on Joe's OK):** `python3 -I docs/resort-facts/apply.py docs/resort-facts/YYYY-MM-DD --write` merges the valid entries into the data files and skips anything that fails a check. Then run the tests, look at the preview, commit the named files and push.
- **Run it by hand:** `LIMIT=5 bash ~/albright-outreach/launchers/resort-facts.sh` (a small test), or with no LIMIT for a full run. `COUNTRY=JP` (or `ANZ`, `EU`, `AT`, `CH`, `FR`, `IT`) or `SLUGS=a,b,c` narrows the worklist, and `DAY=2027-01-05-jp` names the folder, for checking a batch of new resorts.

## How the site uses the season dates

`open` in `seasons.json` is a day the resort's own site (or a dated ski report, by its source) showed it open without saying since when. A new ski report host goes in `ResortAnswers::REPORTS`, so the page names it. It counts as open until April (October in the south), unless a closing day says otherwise. `openSource` is the page that showed it, when that isn't the entry's `source`; `tentative` lists the days (`opens`, `closes`) its page calls tentative; `off` is the day its site said it isn't running this season; `waiting` with an earlier `opens` means it opened and closed again ("Closed for now").

`SeasonStatus` decides whether a resort is open for the season on a day:

- **From its lift feed, where it has one (128 resorts):** lifts turning means open; every lift marked closed for the season, or no lifts for 7 days from March on (September in the south) after opening, or its published closing day, means closed; no opening logged this season means not yet. A feed whose own time has stopped says nothing (with some, it's when a lift last changed), except from April (October in the south): still answering, every lift shut, and none seen open for a week, it means closed, unless a published closing day is still to come. So those are worth having.
- **Otherwise, from the planned days here.** A resort that says it isn't open yet and gives no day has `waiting`, the date of that notice: it counts as not open for 10 days; after that its days are rated but marked "check first", and it's left out of the weekend, good-day and area emails and lists of open resorts. Each run looks again at those unchecked longest.

Days outside the season are rated "Closed" in "Should I go?". The pass card, trip planner and Thursday email leave a resort out when it's closed on every day they cover.

## Parking, camping and house rules

`data/ski-culture.json` holds what US and Canadian resorts say about sleeping in the lot, winter camping, parking, uphill skiing, dogs, your own lunch, grills, pond skims and cheap stays. `SkiCulture` puts it into words and lets old prices (12 months) and old facts (18 months) go.

- **The run, by hand only:** `KIND=culture SLUGS=a,b,c DAY=2027-10-01-culture-1 bash ~/albright-outreach/launchers/resort-facts.sh`, about 20 resorts at a time. It follows `RUN-CULTURE.md` in two passes: one proposes (`proposed.json`), a second reads every claim again on its page (`verdicts.json`).
- **Settling:** where the two disagree, read the page and put the right fields in `settled.json` (`{"slug/overnight/1": {"car": false}}`), or `null` to drop the fact. Anything not confirmed and not settled is left out, and a fact found wrong or gone is removed even if an earlier year had it.
- **Applying:** `python3 -I docs/resort-facts/apply-culture.py docs/resort-facts/FOLDER --write`, then `php artisan cache:forget resort-facts-2` (`ResortLists::CACHE`), the tests and the preview.
- **When:** every October for everything, prices first, and a short run in February or March for pond skim dates.
- **Hostels on the map:** `php artisan ctms:import-hostels`, every October too.
