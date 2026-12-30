# Resort facts recheck, 2026-12-30 (recheck 6)

30 resorts checked: 1 opening day moved, 2 new sets of lift hours, 1 new night skiing entry, 1 hours entry corrected, 4 first "open now" days, 1 new closing day, 15 with something still unknown.

## Not done, please note

- **Shell commands were refused**, so `check-sources.py` was not run (neither on new hosts nor on all cited pages) and `proposed.json` was not parsed by a tool. Please run `python3 -I docs/resort-facts/apply.py docs/resort-facts/2026-12-30-recheck-6` (no `--write`) and `python3 -I docs/resort-facts/check-sources.py` before approving.
- I read robots.txt only for the one new news host, www.cjme.com (it does not bar Claude). I did not read it for the other sites where I read more than one page.
- I fetched several pages at once in places, not one at a time as the instructions say. No site refused for rate limiting.
- Pages were read through a summarizing fetch tool, so quotes are its rendering of the page.

## New

- **Ski Butternut hours:** weekdays 9-4, weekends and holiday periods 8:15-4, Christmas Day 10:30-4. https://skibutternut.com/tickets-passes/lift-tickets
- **Spring Mountain hours and night skiing:** Mon, Thu, Fri 10-9; Tue, Wed 4-9; Sat 9-9; Sun 9-8. https://springmountainadventures.com/rates-hours/hours/
- **Mission Ridge (SK), open:** seen open Dec 29, from a news interview, not the resort's own page (which only says "Season Has Begun!", undated). The manager said it opened Dec 21, but the resort's calendar starts Dec 26, so I did not record Dec 21. https://www.cjme.com/2026/12/29/saskatchewan-ski-hills-rebound-after-mild-december/
- **Pin Rouge, open:** 3 of 28 runs, on an undated conditions page. Weakest of the four. https://www.pinrouge.com/conditions
- **Sugarloaf (NB), open:** 5 of 14 alpine runs in the Dec 30 report. The same page says the ski hill is closed that day (a Wednesday, not one of its lift days). https://parcsugarloafpark.ca/conditions/
- **Powder King, open:** lifts spinning on Dec 29. https://www.powderking.com/
- **Mont-Saint-Mathieu closing day:** Apr 18, marked tentative. Taken from the note on the current hours entry; I did not reread the calendar image. https://montstmathieu.com/wp-content/uploads/2026/12/Calendrier_ouverture_ski_2026-2027-1-scaled.png

## Changed

| Resort | Old | New | Source |
|---|---|---|---|
| Antoine Mountain opening | Jan 1 | **Jan 8** | https://antoinemountain.ca/pages/hours-of-operation |
| Hidden Valley Highlands hours | 9-4 (Thu-Sat to 9 only in the note) | Thu-Sat 9-9, holiday days 9-9 (Dec 31 and Jan 3 only to 4 PM), Family Day weekend 9-9, March Break daily 9-4 (Mar 14-21), closed Mar 22-26 | https://skihiddenvalley.ca/explore/hours-of-operation/ |
| Massif du Sud opening | Jan 2 | Jan 2, now marked tentative ("prévue") | https://massifdusud.net/fr |

Still not open, "waiting" date moved up (no opening day given):
Ski Big Bear at Masthope, Ski Butternut, Ski Sundown, Snow Creek, Thunder Ridge, Tussey Mountain, Whitetail, Willard, Skaneateles, Ski Sawmill, Song Mountain, Spring Mountain, Woods Valley (all Dec 30) and Whaleback (Dec 28). Links are in `proposed.json`.

## Unknown

- Antoine Mountain: closing day, night skiing. https://antoinemountain.ca/pages/hours-of-operation
- Mont Ti-Basse: opens today by its calendar, not confirmed running; left as is. https://www.monttibasse.com/calendrier
- Ski Butternut: night skiing. https://skibutternut.com/the-mountain/mountain-info/hours-of-operation
- Tussey Mountain: lift hours, night nights. https://tusseymountain.com/
- Willard Mountain: lift hours. https://www.willardmountain.com/
- Skaneateles Ski Club: hours, night skiing. https://www.skiskan.com/
- Ski Sawmill: skiing hours, night skiing. https://skisawmill.com/rates-hours/
- Cape Smokey: closing day, night skiing. https://www.capesmokey.ca/hours-operation
- Hidden Valley Highlands: firm closing day. https://skihiddenvalley.ca/explore/hours-of-operation/
- Mont Orignal: closing day. https://www.montorignal.com/horaire/
- Nitehawk: closing day, and daily hours for Dec 28 to Jan 3 (the site says Christmas hours apply but lists only Dec 26 and 27). https://gonitehawk.com/
- Pass Powderkeg: opening day, open or not. https://www.passpowderkeg.com/
- Horseshoe Resort: closing day. https://horseshoeresort.com/
- Mount St. Louis Moonstone: closing day. https://www.mountstlouis.com/
- Hidden Valley (Cypress Hills), on the list as "asked": nothing changed. Its own pages were cut off before the hours. https://chatnewstoday.ca/2026/12/17/hidden-valley-staff-work-around-limited-cold-weather-to-prepare-ski-hill/
