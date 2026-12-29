# Opening-day predictor: can we build it, and when

Checked December 29, 2026 with our own log. Nothing built yet. It was R11 in docs/resort-hub/plan.md.

## The idea

On a resort's page in October and November: "Likely to open around Nov 27 (Nov 23 to Dec 1), from the snowmaking weather so far and the week ahead." Nobody else publishes this from data. It would suit the weeks when people search "when does {resort} open", and early-season reporters could quote it.

## What the data says so far

- 119 US resorts have been logged every day since November 10. For 18 of them we also have an opening day after that (some planned, some actual).
- The more hours cold enough to make snow in the first two weeks, the earlier they opened: correlation -0.81.
- Predicting each of the 18 from the other 17 is off by 4 days (median), 5.3 on average, 18 at worst. Guessing the middle date for everyone is off by 7.5 and 8.3.
- "Opens once it has had N cold hours" is a weaker rule: off by 6 days at best (N = 280).
- Before opening, resorts had 306 cold hours (median), half of them between 248 and 394.

**Verdict: worth building for autumn 2027, not now.** The signal is real, but 18 resorts in one season isn't enough to put a date in front of people, and most hills have opened for this winter anyway.

## What it needs

1. **This winter's actual opening days** for the 119 resorts, then for the 251 logged since December 5. We don't keep a day for resorts that were already open when we looked, and the lift feeds only started on December 19. News and resort posts still have them; collect them by spring with the resort-facts run (one new field, `opened`, with its source).
2. **Each resort's usual opening day** from past years, where it publishes one. A resort's habit (a fixed date, Thanksgiving) probably says as much as the weather.
3. **The whole of October and November 2027 in the log**, which happens by itself.

## How it would work

- Start from the resort's usual or announced day. Move it earlier or later by how its cold hours so far, plus the next 7 days, compare with the hours it needed before.
- Always show a range, never a single day, and say what it rests on. Show nothing where we have fewer than two past opening days and no announced one.
- An announced opening day always wins: then the line says whether the weather is on course for it.
- Check it in public: a page of last week's predictions beside what happened, as with "Should I go?".

## Steps

| When | What |
| --- | --- |
| By April 2027 | Collect the 2026-27 opening days, with sources |
| May 2027 | Fit it on about 250 resorts, and again leaving each region out. **Stop here if the typical error is over 5 days** |
| September 2027 | Build it on resort pages and /early-season, with tests and a preview |
| October 15, 2027 | Live, before the first openings |
