# Resort facts, Dec 30, 2026 (recheck 4)

30 checked: 3 sets of lift hours (2 new, 1 changed), 3 night entries (1 new, 2 changed), 17 season entries, 30 resorts with something still unknown.

## Please look before merging

- **Two closing days look like the end of a calendar, not a stated last day.** Bruce Mound (Mar 7) and Mt. Ashland (Apr 11) were already on the site. I kept Bruce Mound's in its season entry and made no Mt. Ashland entry.
- **Wisp hours** are only the three weekly schedules posted so far (to Jan 17). There is nothing yet for Jan 18 or Feb 15. The `/hours/` page links the schedule PDFs I read.
- **Wisp night skiing:** the lift ticket page says it is "anticipated to begin in January 2027", while the holiday week schedule already runs the lifts to 9 PM.
- **Homestead:** its own site refused the fetch, so the closing day and source link are carried over. The Dec 27 opening is from SkiCentral.
- **Black Mountain of Maine** hopes to open "by the weekend". That is not a day, so none is recorded.
- **Not run:** shell commands were blocked, so I did not run `check-sources.py` (neither on new hosts nor on all cited pages) or parse `proposed.json` with a tool. I read robots.txt by web fetch for most sites where I read several pages, sometimes after the first pages; none of those read bars Claude. Please run `python3 -I docs/resort-facts/apply.py docs/resort-facts/2026-12-30-recheck-4` (no `--write`) as the parse check.

## New

- Bristol Mountain hours: Dec 30, 9 AM to 4 PM. https://www.bristolmountain.com/conditions/
- Wisp hours: Dec 28 to Jan 17 by week. https://www.wispresort.com/hours/
- Wisp night: Wed and Thu to 8:30 PM, Fri and Sat to 9 PM. https://www.wispresort.com/lift-tickets/
- Mont Ripley: seen open Dec 27. https://www.mtu.edu/mont-ripley/

## Changed (old, then new)

- Bristol Mountain: not open (Dec 27) / opens Dec 30, advanced skiers only. https://www.bristolmountain.com/conditions/
- Snow Ridge: opens Jan 1 / opens Jan 2, tentative; night skiing also off Jan 1. https://snowridge.com/
- Veterans Memorial: opens Jan 2 / opens Jan 9, tentative; hours and Thursday nights start from Jan 9. https://www.skithevets.org/skiing-and-snowboarding
- Mt. Holiday: tentative opening Dec 30 / not open, no date. https://mt-holiday.com/
- Black Mountain of Maine: not open (Dec 27) / opening postponed (Dec 29). https://skiblackmountain.org/mountain-report
- Bear Creek: not open (Dec 27) / still not open (Dec 30). https://www.bcmountainresort.com/
- Bousquet: not open (Dec 27) / still not open (Dec 30). https://bousquetmountain.com/hours-location/
- Bruce Mound: not open (Dec 27) / tubing only (Dec 30). https://www.clarkcountywi.gov/brucemound
- Alpine Valley: not open, via SkiCentral / still not announced, now from its own site. https://www.alpinevalleyohio.com/explore-the-resort/about-the-resort/hours-of-operation.aspx
- Boston Mills: not open, via SkiCentral / not announced, from its own site. https://www.bmbw.com/explore-the-resort/about-the-resort/hours-of-operation.aspx
- Brandywine: not open, via SkiCentral / not announced, from its own site. https://www.bmbw.com/explore-the-resort/about-the-resort/hours-of-operation.aspx
- Ascutney: closed for lack of snow (Dec 28) / still closed (Dec 30). https://www.ascutneyoutdoors.org/
- Blue Knob: not open (Dec 27) / not open (SkiCentral, Dec 28). https://www.skicentral.com/blueknob-skireport.html
- Bear Paw: after the new year, no day / same, checked again. https://www.bearpawskibowl.org/
- Meadowlark: Dec 27 to Apr 4 / same, confirmed. https://visitmeadowlark.com/mountain/events
- Homestead: projected Dec 27 / opened Dec 27. https://www.skicentral.com/virginia-skireport.html

## Unknown

- Badger Mountain: own site not readable, nothing found elsewhere. http://www.nwwintersportsman.com/BadgerMt/index2.htm
- Bear Creek: no hours, closing day or night times. https://www.bcmountainresort.com/
- Black Mountain of Maine: no opening or closing day. https://skiblackmountain.org/mountain-report
- Bousquet: no daytime hours, opening or closing day. https://bousquetmountain.com/hours-location/
- Bristol: no closing day, regular hours or night times. https://www.bristolmountain.com/operating-hours/
- Bruce Mound: no ski opening day, night skiing not stated. https://www.clarkcountywi.gov/brucemound
- Mt. Holiday: no dates, hours or night times. https://www.mt-holiday.com/ski-snowboarding
- Snow Ridge: no daytime hours or closing day. https://snowridge.com/trail-conditions/
- Veterans Memorial: no closing day. https://www.skithevets.org/skiing-and-snowboarding
- Alpine Valley: no opening day, closing day or night schedule. https://www.alpinevalleyohio.com/explore-the-resort/about-the-resort/hours-of-operation.aspx
- Ascutney: no opening or closing day, night skiing not stated. https://www.ascutneyoutdoors.org/
- Blue Knob: no opening or closing day. https://blueknob.com/hours/
- Boston Mills: no dates or hours. https://www.bmbw.com/explore-the-resort/about-the-resort/hours-of-operation.aspx
- Brandywine: no dates or hours. https://www.bmbw.com/explore-the-resort/about-the-resort/hours-of-operation.aspx
- Bear Paw: no opening or closing day. https://www.bearpawskibowl.org/
- Wisp: no closing day, no hours after Jan 17. https://www.wispresort.com/hours/
- Treetops: no dated hours, closing day or night times. https://www.treetops.com/live/
- Lost Valley: regular schedule runs to Mar 28, no last day stated. https://www.lostvalleyski.com/winter-operating-schedule/
- Loup Loup: no closing day. https://skitheloup.org/
- Snow Trails: no closing day. https://www.snowtrails.com/snow-report
- Thrill Hills: no closing day. https://skithrillhills.com/
- Pine Mountain: no closing day. https://www.pinemountainresort.com/skiing/
- Schuss Mountain: closing day TBD. https://www.shantycreek.com/ski/hours-of-operation/
- Mont Ripley: spring schedule runs to Apr 4, no last day stated. https://www.mtu.edu/mont-ripley/contact/hours/
- Pebble Creek: no closing day. https://pebblecreekskiarea.com/
- Seven Springs: no closing day. https://www.7springs.com/explore-the-resort/about-the-resort/hours-of-operation.aspx
- Tenney: no closing day; night skiing unclear (two conflicting schedules). https://skitenney.com/about/mountain-information/
- Meadowlark: night skiing not mentioned. https://visitmeadowlark.com/mountain/events
- Mt. Ashland: calendar colors not readable, nothing changed. https://www.mtashland.com/operating-schedule/
- Homestead: own site refused, hours unchanged, no night schedule. https://www.omnihotels.com/hotels/homestead-virginia/things-to-do/ski
