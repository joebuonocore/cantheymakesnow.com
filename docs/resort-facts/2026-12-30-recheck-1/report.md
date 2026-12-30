# Resort facts recheck, 2026-12-30 (part 1)

30 resorts checked: 20 with proposals (hours, night skiing or season dates, new or changed), 10 with nothing to change. Several also have facts still unknown.

## Read before approving

- **Steinberg am Rofan:** the site says it opened Dec 19. The tourist office now gives Jan 9 to Mar 1, with 0 of 3 lifts open today. https://www.achensee.com/en/live/snow-report/
- **Holiday hours are overridden by weekday hours (code behavior):** in `LiftHours`, the usual `byDay` still applies inside a dated period that has none of its own. Caberfae (Jan 17 would end at 5 PM, not 8 PM) and Winghills (Feb 13 and 20 would end at 18:00, not 19:00) are fixed here by giving those periods their own `byDay`.
- **The same problem probably affects Sommet Edelweiss (Mar 29), Morin Heights and Olympia (Mar 25 to 29).** I did not change those, because their dated schedules were not re-read.
- **check-sources.py was not run** (the command was refused), including the final check of every cited page. Please run it before applying. I checked robots.txt by hand only for the new hosts.
- **Newly found to bar ClaudeBot:** hunthollow.com, kanasuta.com, snoway.jp, niigata-nippo.co.jp, france3-regions.franceinfo.fr. None is cited in this proposal. You may want to add them to the list in RUN.md. I read two snoway.jp pages, and one page each on hunthollow.com, niigata-nippo and franceinfo, before checking their rules.
- **Weaker sources:** Crotched night skiing is from a search result. Mont-Kanasuta night skiing is from an undated tourist office page. Hakkoda hours are from the prefecture tourism site.

## New

- Moya Hills: opens Dec 31. https://www.moyahills.jp/
- Urabandai: opens Dec 31. https://www.urabandai-ski.jp/
- Hakkoda International: hours 9:00 to 16:00. https://aomori-tourism.com/spot/detail_4316.html
- Hakkoda International: open as of Dec 29. https://www.hakkouda-p.com/cn21/pg110.html
- Mont-Kanasuta: night skiing Fri and Sat to 9 PM. https://tourismerouyn-noranda.ca/en/repertoire/what-to-do/centre-plein-air-mont-kanasuta/
- Crotched Mountain: night skiing Tue to Sat to 9 PM. https://www.crotchedmtn.com/the-mountain/about-the-mountain/mountain-info.aspx
- Sky Valley: no night skiing. https://weathernews.jp/ski/spot/36309/
- Yuzawa Nakazato: closes Mar 28, no night skiing. https://weathernews.jp/ski/spot/35411/
- Les Angles: opened Dec 12, lifts running Dec 29. https://www.hauteurdeneige.com/hauteur-de-neige/les-angles.html
- Miyagi Zao Eboshi: opened Dec 1. https://surfsnow.jp/open/
- Winghills Shiratori: opened Dec 18. https://surfsnow.jp/open/
- Kazawa: opened Nov 21. https://surfsnow.jp/open/
- Sommet Edelweiss: open Dec 30. https://www.sommets.com/en/ski-mountains/sommet-edelweiss/
- Sommet Gabriel: open Dec 30. https://www.sommets.com/en/discover-les-sommets/sommet-gabriel/
- Sommet Morin Heights: open Dec 30. https://www.sommets.com/en/discover-les-sommets/sommet-morin-heights-winter/
- Sommet Olympia: open Dec 30. https://www.sommets.com/en/discover-les-sommets/sommet-olympia/

## Changed

| Resort | Old | New | Source |
|---|---|---|---|
| Koide | Not open yet, as of Dec 28 | Still put off, as of Dec 30 | https://www.sp-koide.org/ |
| Moya Hills | 9:00 to 17:00 and night every day | Dec 31 ends 16:00, no night that day | https://www.moyahills.jp/ |
| West Mountain | Opens Jan 2 | Opens Jan 4 (tentative) | https://westmountain.com/hours/ |
| Sky Valley | Opening Dec 28 not confirmed | Open | https://skyvalley.jp/ |
| Caberfae Peaks | Holiday days fall back to usual weekday hours | Dated hours hold on every holiday day | https://caberfaepeaks.com/home/operating-hours/ |
| Winghills Shiratori | Saturday 18:00 overrides dated hours | Feb 13 and 20 to 19:00; Saturdays from Feb 28 to 16:30 | https://winghills.net/snow/lift/ |
| Powder Ridge | Closed Thu and Fri; Wed from 3 PM | Daily from 11 AM to 9 PM, Thu to 7 PM (lifts and night) | https://powderridgepark.com/hours-directions/ |
| Steinberg am Rofan | Dec 19 to Feb 28 | Jan 9 to Feb 28 (dates and hours season) | https://www.achensee.com/en/live/snow-report/ |

Nothing to change: Hunt Hollow, Col d'Ornon, La Berra, Little Ski Hill, Sky Tavern, Turini Camp d'Argent, Bryce, Kirchschlag, Passo Tonale (night page matches; https://www.pontedilegnotonale.com/it/cosa-fare-ponte-di-legno-tonale/sport/sci-notturno-trentino/), Yunomaru (https://yunomaru.co.jp/), Crotched season dates and hours.

## Unknown

- Hunt Hollow: closing day, night hours. https://www.iskiny.com/mountains/hunt-hollow-ski-club/
- West Mountain: closing day, daily hours, regular nights (only Feb 13 to 9 PM is posted). https://westmountain.com/events/
- Moya Hills: closing day. https://www.moyahills.jp/
- Hakkoda International: night skiing. https://www.hakkouda-p.com/cn21/pg110.html
- Mont-Kanasuta: daytime hours, whether it has opened. https://tourismerouyn-noranda.ca/en/repertoire/what-to-do/centre-plein-air-mont-kanasuta/
- Sky Valley: closing day (only "mid to late March"). https://weathernews.jp/ski/spot/36309/
- Sky Tavern: closing day, night skiing. https://www.skytavern.org/sky-tavern-calendar
- Col d'Ornon: whether it has opened. https://www.oisans.com/col-dornon/
- Crotched Mountain: closing day, whether it reopened Dec 30. https://www.skicentral.com/crotchedmountain-skireport.html
- La Berra: opening day, night skiing. https://www.laberra.ch/fr/
- Little Ski Hill: closing day, day it opened. https://payettelakesskiclub.org/pages/little-ski-hill
- Turini Camp d'Argent: whether it has opened, closing day. https://www.explorenicecotedazur.com/sortir/neige-et-ski/stations-de-montagne/turini-camp-dargent/
- Bryce Resort: closing day. https://bryceresort.com/mountain-info/hours
- Kirchschlag bei Linz: season dates (site certificate error). https://schilifte-kirchschlag.at/
- Powder Ridge: closing day, current status. https://powderridgepark.com/hours-directions/
- Sommet Edelweiss, Gabriel, Morin Heights, Olympia: closing day. https://www.sommets.com/en/what-to-do/skiing-snowboarding/schedules-skiing-snowboarding/
- Kazawa: night skiing. https://weathernews.jp/ski/spot/34214/
- Yunomaru: night skiing. https://weathernews.jp/ski/spot/34848/
- Winghills Shiratori: night skiing (Saturday twilight hours only). https://winghills.net/snow/lift/
