# FA-27 + FA-28 + FA-30 deploy runbook

Code: FlowMonk `develop` at c613bf4 or later. There are four gates, and each needs Alan's go
before it starts. All query output is counts and settings only. Copy no rows that name a person.

Placeholders: `$DC` is the drip-controller container and `$CLB` is the campaign-list-builder
container (find them with `docker ps` on the Coolify host). The DB is `/data/drip-config.db`.
Read-only SQL: `docker exec -i $DC sqlite3 -readonly -header -column /data/drip-config.db`
(sqlite3 is in the drip-controller image).

## Gate 1: Q1 and Q1b, read-only (current code, nothing deployed)

    sed -n '1,25p' specification/FA-30/production-counts.sql | docker exec -i $DC sqlite3 -readonly -header -column /data/drip-config.db

- **Q1:** the live trial delays for 5065, DEE and QPP. If 5065 reads 0/3/14/27/30, the delays are
  written as days from the start and Gate 3 is needed. If they are already gaps, Gate 3 is a no-op.
- **Q1b:** trial drips queued now, by step.

## Gate 2: deploy (in this order)

1. **Coolify env on drip-controller, before anything starts:**
   - `LICENCE_RECONCILE_APPLY=false`: the nightly licence-sync cron runs with `--apply`, and this
     forces it to report-only, so no Listmonk blocklisting happens until Alan has seen a report.
   - `DRY_RUN=true`: the drip runner and dunning send nothing and write nothing while we look.
     Free and premium drips also pause; FA-28 expires anything more than 14 days late, so
     a short pause causes no burst.
   - Leave `TRIAL_STEP_GRACE_HOURS` and `DRIP_*` unset; the defaults are 24h, 14 days and 50 per run.
2. **Deploy campaign-list-builder.** The FA-27 tables are created and the webhook starts recording licences.
3. **Check Listmonk responds.** Restart it if not (known Coolify issue, FlowMonk CLAUDE.md).
4. **Deploy drip-controller.** With DRY_RUN on, the 15-minute runs only log what they would do.
5. **Fill FA-27's tables once, report-only:**

       docker exec $DC php /app/licence-sync.php

   It writes the Freemius snapshot into SQLite and only reports the Listmonk reconcile.
6. **Run Q2, Q2b and Q3 read-only:**

       sed -n '26,$p' specification/FA-30/production-counts.sql | docker exec -i $DC sqlite3 -readonly -header -column /data/drip-config.db

   - Q2: payers still queued for trial steps.
   - Q2b: payers left on a finished trial path.
   - Q3: the rows the first live run will expire under FA-28.
7. **Look at the 5065 trial sequence in the editor.** Check that the new "Day from start" column renders.
   This is the UI check /tk-verify couldn't do.

## Gate 3: the sequence delays (data change in the editor)

For each product Q1 showed with cumulative days, edit each trial step's delay to the gap from
the previous step. For 5065: 0, 3, 11, 13, 3. Then confirm "Day from start" reads 0/3/14/27/30.
This must happen before Gate 4, because the re-anchoring reads these delays.

## Gate 4: trial-convert --apply, then live

1. Report first (changes nothing):

       docker exec $DC php /app/trial-convert.php

   It prints counts: converted_to_premium_1 (paid in the last 14 days, gets the premium
   welcome), converted_no_email, reanchored, already_anchored, trial_skipped and trial_expired.
2. On Alan's go: `docker exec $DC php /app/trial-convert.php --apply`
3. **Set `DRY_RUN=false` on drip-controller and restart it.** At that point sends resume:
   - at most 50 per run;
   - FA-28 expires anything more than 14 days overdue (Q3);
   - payers are moved off trial at send time.
4. The first live run's summary line in `/var/log/drip` gives Converted, Trial skipped, Trial
   rescheduled, Expired and Deferred counts. Report them to Alan.
5. Leave `LICENCE_RECONCILE_APPLY=false` until Alan has reviewed a reconcile report. Turning on
   blocklisting is a separate go.

## Rollback

- Redeploy the previous images.
- The new tables and the `expired` stage are additive. Old code ignores the tables, but it treats
  `expired` rows as active stages and would try to send them, so on rollback keep DRY_RUN=true
  until someone has decided what to do with them.
