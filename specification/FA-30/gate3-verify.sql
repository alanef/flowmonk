-- FA-30 Gate 3 check, read-only: each trial step's gap and "Day from start" as the editor shows it.
-- Run: docker exec -i $DC sqlite3 -readonly -header -column /data/drip-config.db < specification/FA-30/gate3-verify.sql
-- Before Gate 3: delay_days 5065 0/3/14/27/30, 1330 and 5623 0/3/7/11/13 (cumulative), so
--   day_from_start is too high: 5065 0/3/17/44/74, 1330 and 5623 0/3/10/21/34. This is what Gate 3 fixes.
-- After Gate 3:  delay_days 5065 0/3/11/13/3, 1330 and 5623 0/3/4/4/2;
--   day_from_start 5065 0/3/14/27/30, 1330 and 5623 0/3/7/11/13.
SELECT plugin_id, stage, step_order, enabled, delay_days,
       SUM(CASE WHEN enabled = 1 THEN delay_days ELSE 0 END) OVER (PARTITION BY plugin_id ORDER BY step_order) AS day_from_start
FROM sequences
WHERE type = 'trial' AND plugin_id IN ('5065','1330','5623')
ORDER BY plugin_id, step_order;
