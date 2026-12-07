-- FA-30 Gate 2 read-only counts (after the deploy and one report-only licence-sync).
-- SELECT only. Output is counts; no emails or names.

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
