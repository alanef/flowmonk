-- FA-30 Gate 3: trial step delays from cumulative days to gaps (5065, 1330, 5623).
-- Run: docker exec -i $DC sqlite3 -bail /data/drip-config.db < specification/FA-30/gate3-trial-gaps.sql
-- Same effect as typing the values into the sequence editor, whose save is a plain UPDATE of
-- sequences.delay_days (no cache, trigger or audit row). One transaction; -bail stops at the
-- first failed guard and the open transaction is rolled back, so it either changes all 15
-- rows or nothing. Prints only "guard ok" lines and the final counts.
BEGIN IMMEDIATE;
CREATE TEMP TABLE want (plugin_id TEXT, stage TEXT, old_delay INTEGER, new_delay INTEGER, day INTEGER);
INSERT INTO want VALUES
  ('5065','trial_1',0,0,0),  ('5065','trial_2',3,3,3),  ('5065','trial_3',14,11,14), ('5065','trial_4',27,13,27), ('5065','trial_5',30,3,30),
  ('1330','trial_1',0,0,0),  ('1330','trial_2',3,3,3),  ('1330','trial_3',7,4,7),    ('1330','trial_4',11,4,11),  ('1330','trial_5',13,2,13),
  ('5623','trial_1',0,0,0),  ('5623','trial_2',3,3,3),  ('5623','trial_3',7,4,7),    ('5623','trial_4',11,4,11),  ('5623','trial_5',13,2,13);
-- A row in this table must hold 1; inserting 0 fails the CHECK and -bail stops the script.
CREATE TEMP TABLE guard (name TEXT, ok INTEGER CHECK (ok = 1));
-- Before: exactly these 15 trial steps, all enabled, at the old values, and nothing else in the trial sequences
INSERT INTO guard SELECT 'before: 15 steps at old values', COUNT(*) = 15
  FROM sequences s JOIN want w ON w.plugin_id = s.plugin_id AND w.stage = s.stage
  WHERE s.type = 'trial' AND s.enabled = 1 AND s.delay_days = w.old_delay;
INSERT INTO guard SELECT 'before: no other trial steps', COUNT(*) = 15
  FROM sequences WHERE type = 'trial' AND plugin_id IN ('5065','1330','5623');
UPDATE sequences SET delay_days = (SELECT w.new_delay FROM want w WHERE w.plugin_id = sequences.plugin_id AND w.stage = sequences.stage)
  WHERE type = 'trial' AND plugin_id IN ('5065','1330','5623')
    AND stage IN (SELECT stage FROM want WHERE want.plugin_id = sequences.plugin_id);
INSERT INTO guard SELECT 'update: 15 rows changed or kept', changes() = 15;
-- After: "Day from start" as the editor computes it (running total over enabled steps in step_order)
INSERT INTO guard SELECT 'after: day from start matches', COUNT(*) = 15 FROM (
  SELECT s.plugin_id, s.stage, SUM(s.delay_days) OVER (PARTITION BY s.plugin_id ORDER BY s.step_order) AS day_from_start
  FROM sequences s WHERE s.type = 'trial' AND s.enabled = 1 AND s.plugin_id IN ('5065','1330','5623')
) d JOIN want w ON w.plugin_id = d.plugin_id AND w.stage = d.stage AND w.day = d.day_from_start;
SELECT name || ': ok' FROM guard;
COMMIT;
