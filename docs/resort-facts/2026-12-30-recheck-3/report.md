# Resort facts recheck 3, 2026-12-30

30 checked: 21 changed or new, 14 with something still unknown (some are in both).

## Look at these before approving

- **Hurricane Ridge:** set to "waiting". Its update says "Opening is delayed" and "Poma NOT open today", but it is undated and may only mean that day's road opening. Opening was tentatively Dec 26; I could not confirm it ever happened. https://www.hurricaneridge.com/
- **Laguiole:** set to "waiting" because the station page shows it closed. The tourist office's season starts Jan 1. https://www.tourisme-en-aubrac.com/neige/station-de-laguiole/
- **Andes Tower Hills night:** based on the 8 PM Thursday and Friday hours on its calendar, not on a page that says night skiing. https://www.andestowerhills.com/calendar
- **Takasu no night skiing:** the only night option on the price page is Dynaland's. https://www.takasu.gr.jp/charge/
- **Giants Ridge opening Dec 4:** from a search result of its own hours page. Some of its other pages still say Nov 27. https://www.giantsridge.com/hours-of-operation-winter/
- **Big Boulder night and Jack Frost no night:** from a search result of jfbb.com's night page (the page itself sent us to a waiting room). https://www.jfbb.com/the-mountain/about-the-mountain/night-skiing-and-riding.aspx

## New

- Big Boulder: hours 3 to 8 PM weekdays, 8:30 AM to 8 PM weekends and holidays. https://www.jfbb.com/explore-the-resort/about-the-resort/hours-of-operation.aspx
- Big Boulder: night skiing daily to 8 PM. https://www.jfbb.com/the-mountain/about-the-mountain/night-skiing-and-riding.aspx
- Jack Frost: no night skiing. https://www.jfbb.com/the-mountain/about-the-mountain/night-skiing-and-riding.aspx
- Takasu Snow Park: no night skiing. https://www.takasu.gr.jp/charge/
- Andes Tower Hills: night Thu and Fri to 8 PM, Feb 27 and Mar 6 to 11 PM. https://www.andestowerhills.com/calendar
- Echo Mountain: night Wed to Sat to 9 PM, not started. https://echomtn.com/night-ski-snowboard
- Nubs Nob: night skiing not started. https://www.nubsnob.com/hours/

## Changed (old, then new)

- Ushidake Onsen: opens Dec 30, now put off with no new day. https://ushidake.com/ski/index.php
- Jack Frost: holiday week hours only, now 9 to 4 weekdays and 8:30 to 4 weekends from Jan 4. https://www.jfbb.com/explore-the-resort/about-the-resort/hours-of-operation.aspx
- Blue Mountain: Dec 28 hours only, now through Jan 3 (8 AM to 9 PM from Dec 30). https://www.skibluemt.com/
- Echo Mountain: 10 to 5 weekdays and 9 to 5 weekends, now Mon and Tue to 4, Sun to 4. https://echomtn.com/hours
- SOL-FA Oda: planned Dec 30, now shown open (family course). https://www.sol-fa.com/
- Takasu Snow Park: planned Dec 29, now open. https://www.takasu.gr.jp/
- Andes Tower Hills: no open date, now open Dec 30; closing now marked tentative. https://www.andestowerhills.com/downhill-conditions
- Christie Mountain: no open date, now open Dec 29; closing now marked tentative. https://www.christiemountain.com/trail-map
- Cooper Spur: no opening day, now Dec 26. https://cooperspur.com/downhill-riding/
- Mt. Baker: no opening day, now Dec 19. https://www.mtbaker.us/the-mountain/operations-hours/
- Sapphire Valley: no open date, now open Dec 29. https://www.onthesnow.com/north-carolina/sapphire-valley/skireport
- Teton Pass: no open date, now open Dec 30. https://www.skitetonmt.com/conditions.html
- Frost Fire Park: no open date, now open Dec 30. https://frostfirepark.org/
- Hurricane Ridge: no status, now waiting since Dec 29. https://www.hurricaneridge.com/
- Laguiole: no status, now waiting since Dec 30. https://www.tourisme-en-aubrac.com/neige/station-de-laguiole/
- Mt. Hood Skibowl: no open date, now open Dec 30; closing now marked tentative. https://skibowl.com/winter/
- Nubs Nob: no open date, now open Dec 29. https://www.nubsnob.com/
- Chestnut Mountain: no season entry, now open Dec 30. https://www.chestnutmtn.com/
- Giants Ridge: no season entry, now opened Dec 4. https://www.giantsridge.com/hours-of-operation-winter/
- Gunstock: no season entry, now Dec 4 to Apr 4. https://www.gunstock.com/discover/hours-of-operation/operation-hours/

Rechecked with no change to the season days: Shiramine, Dartmouth Skiway, Great Bear, Tazawako, Zao Liza World. Hidden Valley, Big Powderhorn, Big Rock and Takanbo have no new entry.

## Unknown

- Dartmouth Skiway: no closing day. https://dartmouthskiway.com/
- SOL-FA Oda: no closing day. https://www.sol-fa.com/
- Big Boulder and Jack Frost: no closing day. https://www.jfbb.com/explore-the-resort/about-the-resort/hours-of-operation.aspx
- Takasu Snow Park: no exact closing day. https://www.takasu.gr.jp/charge/
- Blue Mountain: no closing day or regular hours after Jan 3. https://www.skibluemt.com/
- Great Bear: no closing day. https://www.greatbearpark.com/
- Hidden Valley: no closing day, nothing new (site refuses us). https://www.hiddenvalleyski.com/
- Chestnut Mountain: no closing day. https://www.chestnutmtn.com/hours-of-operation/
- Giants Ridge: no stated last day. https://www.giantsridge.com/hours-of-operation-winter/
- Big Powderhorn: no closing day. https://bigpowderhorn.net/
- Big Rock: no closing day. https://bigrockmaine.com/plan-your-visit/hours-operations/
- Echo Mountain: no closing day. https://echomtn.com/hours
- Takanbo: its own site refused the fetch this time; old facts left alone. https://surfsnow.jp/guide/htm/r0816s.htm

## Checks not done

- `check-sources.py` did not run: the command was denied, so neither the new links nor the existing ones were checked by it. Please run `python3 -I docs/resort-facts/check-sources.py` before applying. New pages here are on echomtn.com and jfbb.com among others.
- northernnewsnow.com blocks ClaudeBot in its robots.txt. It came up in a search summary about Giants Ridge; I did not open its article or cite it. Consider adding it to the barred list.
- I read two pages on peninsuladailynews.com without checking its robots.txt first. Neither is cited in proposed.json.
