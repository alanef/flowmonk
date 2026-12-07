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


-- Q1c. Why due trial rows aren't sending (read-only, counts only).
-- The runner rechecks every due row every 15 minutes:
--   - unconfirmed DOI subscription: next_send pushed 15 minutes ahead each time,
--     so the row is never more than about 30 minutes overdue;
--   - Freemius marketing consent false in Listmonk: skipped with next_send unchanged,
--     so the row sits due and grows older every run;
--   - three failed sends: skipped with next_send unchanged.
-- This query can only split them by how overdue they are and by failures; the consent
-- flag lives in Listmonk, not SQLite.
SELECT d.product_id, d.stage,
       COUNT(*)                                                                   AS due_now,
       SUM(julianday('now') - julianday(d.next_send) <= 30.0 / 1440)              AS overdue_under_30min_doi_hold,
       SUM(d.failures >= 3)                                                       AS failed_3_times,
       SUM(d.failures < 3 AND julianday('now') - julianday(d.next_send) > 30.0 / 1440) AS overdue_longer_consent_or_other,
       SUM(s.listmonk_id IS NULL)                                                 AS no_listmonk_id,
       ROUND(MAX(julianday('now') - julianday(d.next_send)), 1)                   AS oldest_overdue_days
FROM subscriber_drips d
JOIN subscribers s ON s.id = d.subscriber_id
WHERE d.product_id IN ('5065', '1330', '5623')
  AND d.status = 'trial' AND d.is_active = 1
  AND d.stage LIKE 'trial\_%' ESCAPE '\'
  AND d.next_send IS NOT NULL AND julianday(d.next_send) <= julianday('now')
GROUP BY d.product_id, d.stage
ORDER BY d.product_id, d.stage;
