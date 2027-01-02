# Plan: releases 3 and 4

Planned January 1, 2027, with releases 1 and 2. Built at the same time in their own copies, and released after 1 and 2 are live, with their own preview and yes.

## Release 3: show our work (`track-record.js`)

### How we did (/how-we-did)
Each answer first, then the numbers, the dates and what they can't tell:
- **Wind:** on days we warned lifts might stop, how often was a lift on hold? (27% against 5%, December 25 to January 2.)
- **New snow:** what we said one, two and three days ahead against the last forecast before it fell. That's forecast against forecast, not a ruler, and the page says so.
- **Snowmaking hours:** the same.
- **Ratings:** how often a day's rating moved between three days ahead and the morning.
- **What skiers said,** once there are enough answers.

Rules: no number from fewer than 30 cases; always the count beside the share; misses shown as plainly as hits; never "accurate" without saying at what. Worked out once a day, not for each visitor.

### On resort pages
- **What changed:** "Saturday was Fair in yesterday's forecast", only when a day's rating moved.
- **This mountain's record on wind,** from five warnings on.

### Did you go?
- From 2 PM on a day, and the day after: "Were you at Camelback today? Great, Good, OK, Poor." One tap, no account, no name.
- We keep the resort, the day and the answer. Nothing about who: the browser remembers it has answered, and the limit on requests we already have stops floods.
- Shown from five answers on, and never mixed into the ratings until we've looked at whether they can be trusted.

## Release 4: trip watch (`trip-watch.js`)

**For:** "We're going February 14 to 17." The trip planner stops at seven days, the pass planner knows nothing of the weather.

- **Watch dates** any time this season, for up to four resorts or everything near a town. From the trip planner ("Going later?"), the pass planner and Compare.
- **Straight away, what's known now:** which of your passes cover those dates, blackout days, holiday crowds, planned opening and closing days, night skiing.
- **Then emails, few and useful:** a first look when the trip comes within seven days; one when every day has a forecast (trips of two to six days); one when a day's rating changes; and the evening before. At most one a day for each trip, about 5 PM there. Then it ends and we delete it.
- Same double confirm, manage page and one-click stop as every alert. Three trips at most per address.

## Order
3 and 4 merge after 1 and 2 are live: whole suite, fresh reviewers in rounds, Joe's preview and yes, push.

**Did it work?** 28 days after: answers to "Did you go?" (any at all is new), trips watched, and how many come back from those emails.
