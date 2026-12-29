# Newsletter plan

**See build-plan.md (December 29, 2026) first: it replaces the build list below with a much smaller one.** Saved 2026-12-17. Discussed with Joe; nothing built yet. Build only after Joe says go, and plan the build in plan mode first.

## The idea

A short weekly email, in season, for skiers and riders in the US and Canada. It leads with the site's own snow data, which nobody else has, then adds a few resort and industry stories.

- **Audience (recommended, Joe to confirm):** skiers deciding where to go, since they are the people already using the site. Industry news is one section, not the focus.
- **When:** Thursday mornings, Eastern time, so it lands before weekend plans. December to early April.
- **Length:** readable in about two minutes.

## What we know (2026-12-17)

- **Traffic:** 317 Google clicks and 711 organic sessions in the week of Dec 6 to 12 (SEO report, 2026-12-15).
- **Email list today:** 12 alert subscribers, 8 active, 4 of them confirmed in the last 7 days (live database). They agreed to alerts only.
- **Others in the space:**
  - [The Storm Skiing Journal](https://www.stormskiing.com/): over 20,000 subscribers. It covers the business of lift-served skiing and [says it doesn't cover weather](https://www.stormskiing.com/about).
  - SAM (Ski Area Management): trade news by email.
  - SnowBrains: a news site.
  - OpenSnow: forecasts. This is from memory, not checked.
  - Nothing found yet for a short weekly "where to ski and what's new" email for regular skiers. The search was quick, so this isn't proof of a gap.
- **What only we have:**
  - snowmaking hours logged by the hour;
  - season stats;
  - monthly awards from January 2027.

## Each issue

1. **Where to ski this weekend.** Generated from our database:
   - the most new snow (NOAA in the US, Open-Meteo in Canada);
   - the best conditions;
   - resorts that can make snow every night;
   - all grouped by region (Northeast, Mid-Atlantic, Midwest, Rockies, West, Canada).
2. **Number of the week.** One stat or chart from the season data, such as the snowmaking index, the longest window, or an award winner from February.
3. **News.** Three to five resort or industry stories from the past 7 days. Each gets one or two sentences in our own words and a link to the source. We never reprint text or images.
4. **Reader question.** One question to answer by reply; good replies get a mention in the next issue, with permission. Replies are how the community starts, and a forum can wait.
5. **Footer:**
   - why the reader is getting it;
   - manage and unsubscribe links;
   - our postal address.

## How each issue gets made

- **Wednesday:** a site command builds sections 1 and 2 from the database into a draft issue in the backend.
- **Wednesday:** a scheduled Claude run (a Mac LaunchAgent, like `seo-loop.sh`) reads the source list and drafts the news section.
  - A story goes in only with a source page the run actually opened.
  - In the pilot, Joe or a live session pastes the news section into the draft. Automate that only after the pilot.
- **Thursday:** Joe reads the draft, sends a test to himself, then presses Send. Nothing is ever sent without Joe pressing Send.
- **Claude Duet:** optional. It could gather news from resort press emails collected under a Gmail label. Start without it, and try it if press emails become a main source.

### Starting source list (to review; we only link and summarize)

- **Operators' newsrooms:** Vail Resorts, Alterra Mountain Company, Boyne Resorts, POWDR.
- **US state associations:** Ski Vermont, Ski New Hampshire, Ski Areas of New York, Pennsylvania Ski Areas Association, Colorado Ski Country USA, Ski Utah.
- **Canadian associations:** Canada West Ski Areas Association, Association des stations de ski du Québec, Ontario Snow Resorts Association.
- **Industry:** National Ski Areas Association, Snowsports Industries America, SAM headlines.
- **Independent:** The Storm, SnowBrains, Lift Blog.
- **Weather:** NOAA Climate Prediction Center 6 to 10 and 8 to 14 day outlooks.

## Subscribers and consent

- **A separate opt-in from alerts.** Add `newsletter_confirmed_at` and `newsletter_unsubscribed_at` to subscribers, so it shares the email, token and manage page. Use the same confirm-by-email step as alerts; that also covers Canada's consent rules (CASL).
- **Existing alert subscribers aren't added.** Invite them with one line in an alert email and a checkbox on the manage page.
- **Each list stops on its own.** Leaving the newsletter keeps alerts, and the reverse. "Unsubscribe from everything" still stops all email.
- **Legal:**
  - a postal address in the footer, as the US CAN-SPAM rules require (a PO box is fine);
  - a one-click unsubscribe header, reusing the code in `SendAlerts::send()`;
  - a privacy page update.

## Sending and measuring

- **Brevo, which already sends the alerts.**
  - Check the plan's daily sending limit before the list grows past it. A paid plan, or spreading sends over more than one day, is a cost decision for Joe.
  - Send from a queue in batches, recording each subscriber's send so nobody gets an issue twice.
- **From and reply-to:** an address people can reply to, since replies build the community. Joe decides which address.
- **Measure:**
  - opens and clicks (Brevo);
  - site visits (UTM tags, seen in GA4);
  - unsubscribes and replies.
  The privacy page says so.

## On the site

- **A `/newsletter` page:** what the newsletter is, a sample issue, and the sign-up.
- **A sign-up box on:**
  - the snow forecast and snowmaking forecast pages;
  - resort pages, under the snow outlook;
  - the alerts page;
  - the site footer.
- **Web copies of issues:** each issue gets one, linked from the email. Decide later whether the archive is indexed, because the data in it goes stale.

## Phases

0. **Interest test (2 weeks).** Build only the `/newsletter` page, the sign-up box and real confirmed sign-ups. Joe sets the go and park numbers first. A proposal: go at 25 or more confirmed sign-ups in 2 weeks; park under 10.
1. **Pilot: 4 issues.** The data sections come from the command; the news is written in a live session; Joe sends from the backend. Track opens, clicks, unsubscribes and replies.
2. **Decide.** If it's worth continuing, automate the weekly draft and add the archive pages. If not, tell subscribers and stop.
3. **Later:**
   - choosing regions per subscriber;
   - an awards issue in early February;
   - sponsors, only after the commercial decision. Taking money makes the site commercial, which needs Open-Meteo's paid plan or MET Norway.

## Build list (for the plan-mode plan)

- **Migration v1.13.0:**
  - the newsletter columns on subscribers;
  - a `newsletter_issues` table: subject, preview text, sections, status (draft, sent), sent time, counts;
  - a sends table, so each subscriber gets each issue only once.
- **Sign-up:** the form partial (reusing the alerts throttle and confirm flow), the `/newsletter` page and the manage-page toggle.
- **Email template:** `views/mail/newsletter.htm` on `layout-ctms`, with the postal address in the footer.
- **Backend:** a Newsletter issues screen to list, edit, preview, "send a test to me", and "send to all" with a confirm step.
- **Commands:**
  - `ctms:newsletter-draft`, for the data sections;
  - `ctms:newsletter-send {issue}`, queued and batched, with the unsubscribe headers.
- **Tests:**
  - sign-up needs confirming;
  - leaving the newsletter keeps alerts;
  - sends skip unconfirmed and unsubscribed people;
  - each subscriber gets one send per issue.
- **Privacy page.**
- **After the pilot:** the scheduled drafting run, and the source list in `docs/newsletter/sources.md`.

## Open decisions for Joe

1. **Audience:** skiers first (recommended) or industry.
2. **The newsletter's name.**
3. **The from and reply-to address.**
4. **The postal address for the footer.**
5. **Go and park numbers** for the interest test.
6. **Brevo:** the plan and cost once the list passes the free limit.
7. **Claude Duet:** try it for press emails, or skip.
8. **Sponsors:** not for now.
