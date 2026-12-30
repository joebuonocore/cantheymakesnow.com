# Resort facts recheck, 2026-12-30 (recheck 7)

28 resorts checked: 2 new opening days, 1 opening day now marked tentative, 2 sets of lift hours changed, 1 night skiing entry changed, 1 new "no night skiing", 18 still waiting to open, 27 with something still unknown.

## Not done, please note

- **`check-sources.py` was refused**, so it was not run, neither at the start nor on all cited pages. I read robots.txt for the sites with the fetch tool instead. None barred Claude from the pages used (winsport.ca has no robots.txt).
- In some batches a site's robots.txt and its page were requested at the same time, not robots.txt first, and several pages were fetched at once, against the instructions.
- **`proposed.json` was not parsed by a tool.** Please run `python3 -I docs/resort-facts/apply.py docs/resort-facts/2026-12-30-recheck-7` (no `--write`) and `python3 -I docs/resort-facts/check-sources.py` before approving.
- Pages were read through a summarizing fetch tool, so quotes are its rendering of the page.

## New

- **Table Mountain opening day:** Dec 30 (today), from the front page banner. Lifts not confirmed running. https://www.tablemountain.ca/
- **Sir Sam's opening day:** Dec 31. The notice has no year or posting date. https://www.sirsams.ca/resort-information
- **Val d'Irène, no night skiing:** 0 night trails of 0 listed. https://valdi.ski/en/

## Changed

| Resort | Old | New | Source |
|---|---|---|---|
| Table Mountain hours | No clock times; closed Dec 27 and 28 | Lifts 10 to 4:30 from Dec 30, Tue to Sun, daily Feb 13 to 21, closed Jan 5 | https://www.tablemountain.ca/lifts-rentals/ |
| WinSport hours | Feb 15 and Mar 26 treated as weekdays, 11 to 9 | 9 to 5 on both (the page says holidays are 9 to 5 but doesn't name these days; please check) | https://www.winsport.ca/explore-winsport/general-information/hours-of-operation/ |
| WinSport night | Weekdays to 9 PM | Same, except Feb 15 and Mar 26 | same page |
| Ski La Tuque opening | Jan 2 | Jan 2, marked tentative | https://www.ville.latuque.qc.ca/fr/loisirs-et-culture/ski-la-tuque/informations-generales |

Summit Lake's Dec 26 opening day is unchanged. Still not open, "waiting" date moved to Dec 30: Fairview, Glen Eden, Hockley Valley, Le Valinouët, Mont Castor, Mont Ste-Marie, Mont-Bélu, Mont-Comi, Mount Dufour, Murray Ridge, Poley, Ski Ben Eoin, Ski Wentworth, Val d'Irène, Whispering Pines, White Hills, Crabbe (from SkiCentral) and Mount Jamieson. Links are in `proposed.json`.

## Unknown

- Fairview: opening, closing, hours, night skiing. https://www.skifairview.com/hours
- Glen Eden: opening, closing. https://gleneden.on.ca/
- Hockley Valley: opening, closing, hours, night skiing nights. https://hockley.com/ski-snowboarding/
- Le Valinouët: opening, closing, night skiing. https://valinouet.qc.ca/contact/
- Mont Castor: opening. https://www.montcastor.ca/
- Mont Ste-Marie: opening, closing, night skiing. https://montstemarie.com/pages/hours
- Mont-Bélu: opening, closing, hours, night skiing. https://www.montbelu.com/horaire-tarifs
- Mont-Comi: opening, night skiing. https://mont-comi.ca/horaire/
- Mount Dufour: opening, closing, night skiing. https://www.mountdufour.com/index.php/the-mountain/hours-of-operation
- Murray Ridge: opening, closing, night skiing. https://www.murrayridge.com/
- Poley Mountain: opening, closing, night skiing. https://poleymountain.com/hours/
- Ski Ben Eoin: opening, closing, hours, night skiing. https://www.skibeneoin.com/
- Ski La Tuque: closing. https://www.ville.latuque.qc.ca/fr/loisirs-et-culture/ski-la-tuque/informations-generales
- Ski Wentworth: opening, closing. https://skiwentworth.ca/hours-of-operation
- Table Mountain: closing. https://www.tablemountain.ca/lifts-rentals/
- Thunderhill: opening. Says it is open over the Christmas break, with no dates; left as is. https://skithunderhill.myshopify.com/
- Val d'Irène: new opening day. The homepage showed 2 of 36 trails open on Dec 28 beside the postponed notice; worth a look. https://valdi.ski/en/
- Whispering Pines: opening, closing, night skiing. https://www.skiworsley.com/calendar
- White Hills: opening, closing. https://www.whitehillsresort.com/snow-report
- Crabbe Mountain: opening, closing. https://www.crabbemountain.com/mountain-report/
- Mont Béchervaise: status, opening day, night skiing; left as is. https://www.montbechervaise.ca/
- Sir Sam's: closing, night skiing. https://www.sirsams.ca/resort-information
- Mount Jamieson: opening, closing, regular hours, night skiing. https://www.mountjamieson.ca/
- Salmo: open or not. Dec 26 is still listed, beside an undated post saying more snow is needed; left as is. https://www.skisalmo.com
- Summit Lake: closing, night skiing time. An undated front page post says "opening Monday, December 28", possibly from an old year; worth a look. https://skisummitlake.com/
- Ski Chantecler: opening, closing, night skiing. https://www.skichantecler.com/en/our-schedule/
- Sasquatch Mountain: whether night skiing has started; left as is. https://sasquatchmountain.ca/hours/
