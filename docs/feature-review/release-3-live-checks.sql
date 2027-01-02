-- Release 3 (How we did): read-only checks on the live database before the page goes out. MySQL.
-- Each says what it should show. 4, 5 and 6 give the page's own figures by another route: after the release,
-- php artisan ctms:track-record --dry   must print the same counts (on the same day).

-- 1. When the log really starts. The review says "since December 3": that was only verdict-check's 30-day window.
--    LogVerdicts was written on December 24, so expect the first date around December 25, and about 8 to 10 days.
SELECT MIN(date) AS first_day, MAX(date) AS last_day, COUNT(DISTINCT date) AS days, COUNT(*) AS rated, SUM(lifts_total > 0) AS with_lift_report
FROM albrightlabs_cantheymakesnow_verdict_checks;

-- 2. Rated days and lift reports by day. Look for days with far fewer than the others (a missed run), and for one
--    windy day that carries the result.
SELECT date, COUNT(*) AS rated, SUM(rating = 'closed') AS closed, SUM(lifts_total > 0) AS reports,
       SUM(lifts_total > 0 AND FIND_IN_SET('wind', COALESCE(kinds, '')) > 0) AS warned, SUM(COALESCE(holds_11, 0) > 0 OR COALESCE(holds_14, 0) > 0) AS held
FROM albrightlabs_cantheymakesnow_verdict_checks GROUP BY date ORDER BY date;

-- 3. Resorts that show holds on days we didn't warn. left_out = 1: a hold on 4 in 5 or more of at least 5 such days, so the
--    feed uses "hold" for something else and TrackRecord leaves it out (ODD_SHARE, ODD_DAYS). Look at the ones just short of it.
WITH days AS (
    SELECT c.date, c.resort_id, r.slug, FIND_IN_SET('wind', COALESCE(c.kinds, '')) > 0 AS warned, (COALESCE(c.holds_11, 0) > 0 OR COALESCE(c.holds_14, 0) > 0) AS held,
           (COALESCE(c.holds_11, 0) > 0 OR COALESCE(c.holds_14, 0) > 0 OR COALESCE(c.lifts_open_11, 0) > 0 OR COALESCE(c.lifts_open_14, 0) > 0) AS ran_or_held
    FROM albrightlabs_cantheymakesnow_verdict_checks c JOIN albrightlabs_cantheymakesnow_resorts r ON r.id = c.resort_id AND r.is_enabled = 1
    WHERE c.lifts_total > 0 AND c.rating <> 'closed' AND (c.lifts_open_11 IS NOT NULL OR c.lifts_open_14 IS NOT NULL)
)
SELECT slug, COUNT(*) AS days, SUM(held) AS held, SUM(NOT warned) AS not_warned, SUM(held AND NOT warned) AS held_not_warned,
       SUM(NOT warned) >= 5 AND SUM(held AND NOT warned) >= 0.8 * SUM(NOT warned) AS left_out
FROM days WHERE ran_or_held GROUP BY slug HAVING held > 0 ORDER BY left_out DESC, held_not_warned DESC, held DESC LIMIT 40;

-- 4. Wind: the page's figures. odd = 0 is what it shows (warned = 1: "We warned of wind"; 0: "We didn't warn"); odd = 1 is what
--    query 3's left-out feeds would add. ran_or_held = 0 rows are the days left out because nothing ran.
WITH days AS (
    SELECT c.date, c.resort_id, r.slug, FIND_IN_SET('wind', COALESCE(c.kinds, '')) > 0 AS warned, (COALESCE(c.holds_11, 0) > 0 OR COALESCE(c.holds_14, 0) > 0) AS held,
           (COALESCE(c.holds_11, 0) > 0 OR COALESCE(c.holds_14, 0) > 0 OR COALESCE(c.lifts_open_11, 0) > 0 OR COALESCE(c.lifts_open_14, 0) > 0) AS ran_or_held
    FROM albrightlabs_cantheymakesnow_verdict_checks c JOIN albrightlabs_cantheymakesnow_resorts r ON r.id = c.resort_id AND r.is_enabled = 1
    WHERE c.lifts_total > 0 AND c.rating <> 'closed' AND (c.lifts_open_11 IS NOT NULL OR c.lifts_open_14 IS NOT NULL)
), odd AS (SELECT resort_id FROM days WHERE ran_or_held AND NOT warned GROUP BY resort_id HAVING COUNT(*) >= 5 AND SUM(held) >= 0.8 * COUNT(*))
SELECT ran_or_held, resort_id IN (SELECT resort_id FROM odd) AS odd, warned, COUNT(*) AS cases, SUM(held) AS held, ROUND(100 * SUM(held) / COUNT(*)) AS pct, COUNT(DISTINCT date) AS days, COUNT(DISTINCT resort_id) AS resorts
FROM days GROUP BY ran_or_held, odd, warned ORDER BY ran_or_held DESC, odd, warned DESC;

-- 5. New snow, the same resort days one, two and three days ahead. said/held: "Did it hold?"; fell/we_said: "Had we said so?"
--    (Days with an hour logged from the backup forecast are left out by the command and not here: see 7.)
SELECT ahead, COUNT(*) AS resort_days, SUM(us) AS in_us, COUNT(DISTINCT date) AS days, SUM(said >= 1) AS said, SUM(said >= 1 AND last >= 1) AS held,
       SUM(last >= 1) AS fell, SUM(said >= 1 AND last >= 1) AS we_said, SUM(said >= 6) AS said6, SUM(said >= 6 AND last >= 6) AS held6
FROM (
    SELECT n.ahead, d.date, ROUND(d.snow_in, 1) AS last, r.state IN ('AL','AK','AZ','AR','CA','CO','CT','DE','FL','GA','HI','ID','IL','IN','IA','KS','KY','LA','ME','MD','MA','MI','MN','MS','MO','MT','NE','NV','NH','NJ','NM','NY','NC','ND','OH','OK','OR','PA','RI','SC','SD','TN','TX','UT','VT','VA','WA','WV','WI','WY') AS us,
           ROUND(CASE n.ahead WHEN 1 THEN a.snow_in WHEN 2 THEN b.snow_in ELSE c.snow_in END, 1) AS said
    FROM albrightlabs_cantheymakesnow_resort_days d
    JOIN albrightlabs_cantheymakesnow_resorts r ON r.id = d.resort_id AND r.is_enabled = 1
    JOIN albrightlabs_cantheymakesnow_forecast_snapshots a ON a.resort_id = d.resort_id AND a.target_date = d.date AND a.issued_on = d.date - INTERVAL 1 DAY
    JOIN albrightlabs_cantheymakesnow_forecast_snapshots b ON b.resort_id = d.resort_id AND b.target_date = d.date AND b.issued_on = d.date - INTERVAL 2 DAY
    JOIN albrightlabs_cantheymakesnow_forecast_snapshots c ON c.resort_id = d.resort_id AND c.target_date = d.date AND c.issued_on = d.date - INTERVAL 3 DAY
    JOIN (SELECT 1 AS ahead UNION SELECT 2 UNION SELECT 3) n
    WHERE d.hours_logged >= 23 AND LEAST(a.hours_covered, b.hours_covered, c.hours_covered) >= 23
      AND a.snow_in IS NOT NULL AND b.snow_in IS NOT NULL AND c.snow_in IS NOT NULL
) t GROUP BY ahead ORDER BY ahead;

-- 6. Snowmaking hours: within 2 hours, on days with 1 to 23 cold-enough hours in any of the forecasts, and on every day.
--    (Resorts with no snow guns are left out by the command, from data/snowmaking facts, and not here: a little lower here.)
SELECT ahead, SUM(mixed) AS mixed, SUM(mixed AND ABS(said - last) <= 2) AS mixed_close, COUNT(*) AS every_day, SUM(ABS(said - last) <= 2) AS every_close, COUNT(DISTINCT date) AS days
FROM (
    SELECT n.ahead, d.date, (d.sm_hours BETWEEN 1 AND 23 OR a.sm_hours BETWEEN 1 AND 23 OR b.sm_hours BETWEEN 1 AND 23 OR c.sm_hours BETWEEN 1 AND 23) AS mixed, CAST(d.sm_hours AS SIGNED) AS last, CAST(CASE n.ahead WHEN 1 THEN a.sm_hours WHEN 2 THEN b.sm_hours ELSE c.sm_hours END AS SIGNED) AS said
    FROM albrightlabs_cantheymakesnow_resort_days d
    JOIN albrightlabs_cantheymakesnow_resorts r ON r.id = d.resort_id AND r.is_enabled = 1
    JOIN albrightlabs_cantheymakesnow_forecast_snapshots a ON a.resort_id = d.resort_id AND a.target_date = d.date AND a.issued_on = d.date - INTERVAL 1 DAY
    JOIN albrightlabs_cantheymakesnow_forecast_snapshots b ON b.resort_id = d.resort_id AND b.target_date = d.date AND b.issued_on = d.date - INTERVAL 2 DAY
    JOIN albrightlabs_cantheymakesnow_forecast_snapshots c ON c.resort_id = d.resort_id AND c.target_date = d.date AND c.issued_on = d.date - INTERVAL 3 DAY
    JOIN (SELECT 1 AS ahead UNION SELECT 2 UNION SELECT 3) n
    WHERE d.hours_logged >= 23 AND LEAST(a.hours_covered, b.hours_covered, c.hours_covered) >= 23 AND c.issued_on >= '2026-12-08'
) t GROUP BY ahead ORDER BY ahead;

-- 7. Logged hours with no snow amount, by day (the backup forecast, around December 28). Each makes its resort's day count as
--    "no snow amounts". Expect few days. And logged hours with no temperature should all be before December 7.
SELECT DATE(hour) AS utc_day, SUM(snow_in IS NULL) AS no_snow_amount, COUNT(DISTINCT CASE WHEN snow_in IS NULL THEN resort_id END) AS resorts
FROM albrightlabs_cantheymakesnow_resort_hours GROUP BY utc_day HAVING no_snow_amount > 0 ORDER BY utc_day;
SELECT MAX(hour) AS last_hour_without_temperature FROM albrightlabs_cantheymakesnow_resort_hours WHERE base_temp_c IS NULL AND summit_temp_c IS NULL;

-- 8. The page says each day's first forecast is "usually made soon after midnight". Hour of the day it was made, at Eastern
--    resorts (standard time). Expect nearly all at 0. If not, change that sentence in themes/site/pages/how-we-did.htm.
SELECT HOUR(CONVERT_TZ(s.created_at, '+00:00', '-05:00')) AS made_at_hour, COUNT(DISTINCT s.resort_id, s.issued_on) AS forecasts
FROM albrightlabs_cantheymakesnow_forecast_snapshots s JOIN albrightlabs_cantheymakesnow_resorts r ON r.id = s.resort_id
WHERE r.time_zone = 'America/New_York' GROUP BY made_at_hour ORDER BY made_at_hour;

-- 9. Ratings kept with forecasts: none before the release of the base, then most resorts every day. Ratings that moved
--    shows by itself once there are 30 resort days over 5 different days (about a week after the base is live).
SELECT issued_on, COUNT(DISTINCT resort_id) AS resorts, SUM(rating IS NOT NULL) AS rated FROM albrightlabs_cantheymakesnow_forecast_snapshots
WHERE issued_on >= '2026-12-31' GROUP BY issued_on ORDER BY issued_on;

-- 10. How many resort pages would show a wind record (5 warned days with a lift report), and what it would say.
WITH days AS (
    SELECT c.date, c.resort_id, r.slug, FIND_IN_SET('wind', COALESCE(c.kinds, '')) > 0 AS warned, (COALESCE(c.holds_11, 0) > 0 OR COALESCE(c.holds_14, 0) > 0) AS held,
           (COALESCE(c.holds_11, 0) > 0 OR COALESCE(c.holds_14, 0) > 0 OR COALESCE(c.lifts_open_11, 0) > 0 OR COALESCE(c.lifts_open_14, 0) > 0) AS ran_or_held
    FROM albrightlabs_cantheymakesnow_verdict_checks c JOIN albrightlabs_cantheymakesnow_resorts r ON r.id = c.resort_id AND r.is_enabled = 1
    WHERE c.lifts_total > 0 AND c.rating <> 'closed' AND (c.lifts_open_11 IS NOT NULL OR c.lifts_open_14 IS NOT NULL)
), odd AS (SELECT resort_id FROM days WHERE ran_or_held AND NOT warned GROUP BY resort_id HAVING COUNT(*) >= 5 AND SUM(held) >= 0.8 * COUNT(*))
SELECT slug, SUM(warned) AS warned, SUM(warned AND held) AS held, SUM(NOT warned) AS others, SUM(NOT warned AND held) AS others_held
FROM days WHERE ran_or_held AND resort_id NOT IN (SELECT resort_id FROM odd) GROUP BY slug HAVING warned >= 5 ORDER BY warned DESC;
