-- FA-30 read-only counts for the FlowMonk SQLite DB (drip-controller's DATABASE_PATH).
-- SELECT only. For HOSTING Manager to show Alan; run only on Alan's go.
-- Output is counts and sequence settings; no emails or names.

-- Q1. Live trial sequences, the true delays (works today, no FA-27 needed)
SELECT plugin_id, step_order, stage, delay_days, enabled, subject
FROM sequences
WHERE type = 'trial' AND plugin_id IN ('5065', '1330', '5623')
ORDER BY plugin_id, step_order;

-- Q1b. Trial drips queued now, by product and step (works today)
SELECT d.product_id, d.stage,
       COUNT(*)                                                          AS queued,
       SUM(julianday(d.next_send) <= julianday('now'))                   AS due_now,
       SUM(julianday(d.next_send) <  julianday('now', '-14 days'))       AS overdue_over_14d,
       SUM(julianday('now') - julianday(d.started_at) > 14)              AS trial_started_over_14d_ago,
       MIN(date(d.started_at)) AS oldest_start, MAX(date(d.started_at)) AS newest_start
FROM subscriber_drips d
WHERE d.product_id IN ('5065', '1330', '5623')
  AND d.status = 'trial' AND d.is_active = 1
  AND d.stage LIKE 'trial\_%' ESCAPE '\'
  AND d.next_send IS NOT NULL
GROUP BY d.product_id, d.stage
ORDER BY d.product_id, d.stage;

-- Q2. Paying customers still queued for trial steps.
-- NEEDS FA-27's tables filled: after the FA-27 deploy and one licence-sync run.
-- Before that, freemius_users and licence_history don't exist in production.
SELECT d.product_id, d.stage,
       COUNT(DISTINCT d.id)                                                      AS paying_queued,
       COUNT(DISTINCT CASE WHEN julianday(d.next_send) <= julianday('now', '+7 days') THEN d.id END) AS due_within_7d
FROM subscriber_drips d
JOIN subscribers s     ON s.id = d.subscriber_id
JOIN freemius_users u  ON LOWER(u.email) = LOWER(s.email)
JOIN licence_history h ON h.freemius_user_id = u.freemius_user_id
                      AND h.product_id = d.product_id
                      AND h.status = 'active'
WHERE d.product_id IN ('5065', '1330', '5623')
  AND d.status = 'trial' AND d.is_active = 1
  AND d.stage LIKE 'trial\_%' ESCAPE '\'
  AND d.next_send IS NOT NULL
GROUP BY d.product_id, d.stage
ORDER BY d.product_id, d.stage;

-- Q2b. Converters who finished the trial path and never got the premium sequence
-- (the trial-convert.php population). Also needs FA-27's tables.
SELECT d.product_id, d.stage, COUNT(DISTINCT d.id) AS paying_left_on_trial
FROM subscriber_drips d
JOIN subscribers s     ON s.id = d.subscriber_id
JOIN freemius_users u  ON LOWER(u.email) = LOWER(s.email)
JOIN licence_history h ON h.freemius_user_id = u.freemius_user_id
                      AND h.product_id = d.product_id
                      AND h.status = 'active'
WHERE d.product_id IN ('5065', '1330', '5623')
  AND d.status = 'trial'
  AND (d.stage LIKE 'trial\_%' ESCAPE '\' OR d.stage IN ('complete', 'expired'))
GROUP BY d.product_id, d.stage
ORDER BY d.product_id, d.stage;

-- Q3. FA-28: rows the first drip run after deploy will expire (more than 14 days overdue), all sequences
SELECT d.product_id, d.status,
       COUNT(*) AS will_expire
FROM subscriber_drips d
WHERE d.next_send IS NOT NULL
  AND julianday(d.next_send) < julianday('now', '-14 days')
  AND d.stage NOT IN ('complete', 'error', 'stopped', 'expired', 'deleted', 'none', 'imported')
GROUP BY d.product_id, d.status
ORDER BY d.product_id, d.status;
