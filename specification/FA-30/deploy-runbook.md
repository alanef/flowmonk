# FlowMonk 1.1.0 deploy runbook (FA-27, FA-28, FA-30, FA-32, FA-33)

Code: FlowMonk release 1.1.0, which is `develop` with FA-32 and FA-33 merged. Production runs
`master` at **1837502** (FA-31). That is the rollback target.

- `develop` and `master` are pushed straight before Gate 2, not earlier.
- FA-32 and FA-33 need no new env vars; their defaults apply:
  - FA-32: `FREELIB_*_DAILY_LIMIT` 5/20/200;
  - FA-33: `LOG_RETENTION_DAYS` 14.
- FA-32 adds a nullable `site_hash` column to `freelib_submissions` when the app starts.
  The rollback code names its insert columns, so it ignores that column.

## Rules for the whole runbook

- There are four gates. Each needs its own go from Alan, given one at a time.
- Query output is counts and sequence settings only. Copy no row that names a person.
- **Coolify only** for env vars, deploys and restarts, Listmonk included. No `docker restart`
  and no compose by hand. `docker exec` is used only to run the read-only queries, the backups
  and the two PHP scripts below.
- Both services are one compose app: one Coolify resource, one tag. A deploy or restart brings up
  campaign-list-builder and drip-controller together. They share the `shared-data` volume (the DB
  is `/data/drip-config.db` in drip-controller).
- **The container user.** drip-controller has no `USER`; busybox crond runs its jobs as root.
  `docker exec` without `-u` runs as that same user, so the scripts below act exactly as the
  15-minute cron does.
  - The DB keeps SQLite's default rollback journal: `-journal` files are created and deleted
    within each write, so nothing new stays behind.
  - The only files these steps leave in `/data` are the two backups. They are made in
    drip-controller as root, and nothing else needs to write them.
  - Never exec into campaign-list-builder for these steps.
- `$DC` is the drip-controller container: Coolify > the app > drip-controller, or `docker ps` on
  the host.
- Read-only SQL: `docker exec -i $DC sqlite3 -readonly -header -column /data/drip-config.db < FILE`
  (sqlite3 is in the image).

## Gate 1: Q1, Q1b and Q1c, read-only

**Done.** HOSTING DevOps ran every Gate 1 query read-only:
- **Q1 and Q1b:** 7 Dec, about 19:54 UTC, then re-run at 7b52793.
- **Q1c:** 10 Dec, 14:39 UTC, under DevOps's standing read role (HOSTING Manager, 10 Dec), so it
  needed no separate go from Alan.

**Q1c result: PASS.** Every due trial row is a trial_1 row more than 14 days overdue. None is
inside the 30-minute double opt-in hold, none failed three times, and every one has a Listmonk id.
Gate 4 re-anchors them and expires them; none is sent. The counts are kept privately.

    docker exec -i $DC sqlite3 -readonly -header -column /data/drip-config.db < specification/FA-30/gate1-counts.sql

- **Result:** all three products' trial delays are cumulative (5065 0/3/14/27/30; 1330 and
  5623 0/3/7/11/13), so Gate 3 covers all three.
- **Q1c** (new) splits the due-but-unsent trial rows by likely cause. Run it before Gate 2;
  see "Stuck trial_1 rows" below.

## Gate 2: backup, then deploy

1. **Back up the DB inside the volume** (a consistent copy, even while cron is writing):

       docker exec $DC sqlite3 /data/drip-config.db ".backup /data/drip-config.pre-gate2.db"
       docker exec $DC sqlite3 -readonly /data/drip-config.pre-gate2.db "PRAGMA integrity_check; SELECT COUNT(*) FROM subscriber_drips;"

   Expect `ok` and a row count. The copy is customer data: it stays in the volume, never on the
   host or a laptop, and is deleted at the end (see Clean-up).
2. **Set env vars in Coolify** (app level is fine; campaign-list-builder reads neither):
   - `DRY_RUN=true`: the drip runner and dunning send nothing while we look. Free and premium
     drips pause too. FA-28 expires anything more than 14 days late, so a short pause causes no
     burst.
   - `LICENCE_RECONCILE_APPLY=false`: the nightly licence-sync cron runs with `--apply`, and this
     forces it to report-only. No Listmonk blocklisting happens until Alan has seen a report.
   - Leave `WEBHOOK_DRY_RUN=false`, so webhooks keep recording licences.
   - Leave `TRIAL_STEP_GRACE_HOURS`, `TRIAL_CONVERT_RECENT_DAYS` and `DRIP_*` unset; the defaults
     are 24h, 14 days, 14 days and 50 per run.
3. **Deploy:** push `develop`, then `master` at the 1.1.0 release commit, which is a
   fast-forward of `release/1.1.0`. Coolify auto-deploys `master`, so this push *is* the deploy.
   It must not happen before steps 1 and 2. Confirm in Coolify that the deployment finished at
   that commit. Both services come up together. The FA-27
   tables are created when they start.
4. **Check Listmonk responds** (known: it can crash when campaign-list-builder redeploys). If it
   doesn't, restart Listmonk in Coolify.
5. **Fill FA-27's tables once, report-only:**

       docker exec $DC php /app/licence-sync.php

   It writes the Freemius snapshot into SQLite and only reports the Listmonk reconcile. Output:
   counts.
6. **Run Q2, Q2b and Q3, read-only:**

       docker exec -i $DC sqlite3 -readonly -header -column /data/drip-config.db < specification/FA-30/gate2-counts.sql

   - Q2: payers still queued for trial steps.
   - Q2b: payers left on a finished trial path.
   - Q3: rows the first live run will expire under FA-28.
7. **Open the 5065 trial sequence in the editor** and check that the "Day from start" column
   renders. /tk-verify couldn't do this check, because the editor only runs in production.

## Gate 3: the sequence delays (SQL by HOSTING DevOps, folded into Gate 4a)

Change each trial step's delay to its gap from the previous step. Then check that the "Day from
start" column shows the days the emails were written for.

HOSTING Manager decided (10 Dec) that DevOps makes this change by SQL, in the same sitting as
Gate 4a, on Alan's yes in DevOps's window. This is equivalent to the editor, whose save is a plain
`UPDATE sequences SET delay_days = ...` with no cache, trigger or audit row. The runner re-reads
`sequences` on every run.

1. Read-only check first (the "before" values):

       docker exec -i $DC sqlite3 -readonly -header -column /data/drip-config.db < specification/FA-30/gate3-verify.sql

2. Change, in one guarded transaction:

       docker exec -i $DC sqlite3 -bail /data/drip-config.db < specification/FA-30/gate3-trial-gaps.sql

   The script refuses, changing nothing, unless every one of these holds:
   - exactly the 15 trial steps below exist, all enabled, at the "Now" values;
   - there are no other trial steps for these products;
   - afterwards, "Day from start" (a running total by `step_order`) matches.

   Success prints four `...: ok` lines and exits 0. Any `CHECK constraint failed` means it
   refused. Stop and report; don't adapt the script.
3. Run the read-only check again. `day_from_start` must read as in the last column below.

The script was tested in the 1.1.0 image (sqlite 3.54) against fixture data: a clean run, a second
run, one value different, a step disabled, `step_order` out of order and an extra trial step. Every
case except the clean run refused and left the data unchanged. Rollback, if needed: run the same
UPDATE with the old and new values swapped, or type the old values into the editor.

| Product | Now (cumulative) | Set to (gaps) | Day from start should read |
|---|---|---|---|
| 5065 | 0 / 3 / 14 / 27 / 30 | 0 / 3 / 11 / 13 / 3 | 0 / 3 / 14 / 27 / 30 |
| 1330 | 0 / 3 / 7 / 11 / 13 | 0 / 3 / 4 / 4 / 2 | 0 / 3 / 7 / 11 / 13 |
| 5623 | 0 / 3 / 7 / 11 / 13 | 0 / 3 / 4 / 4 / 2 | 0 / 3 / 7 / 11 / 13 |

Edit trial steps only; free and premium sequences keep their gaps. This must happen before
Gate 4, because the re-anchoring reads these delays.

## Gate 4: second backup, trial-convert --apply, then live

1. **Back up again:**

       docker exec $DC sqlite3 /data/drip-config.db ".backup /data/drip-config.pre-convert.db"
       docker exec $DC sqlite3 -readonly /data/drip-config.pre-convert.db "PRAGMA integrity_check;"

2. **Report first** (changes nothing):

       docker exec $DC php /app/trial-convert.php

   It prints these counts:
   - converted_to_premium_1: paid in the last 14 days; they get the premium welcome;
   - converted_no_email;
   - reanchored and already_anchored;
   - trial_skipped and trial_expired.
3. On Alan's go: `docker exec $DC php /app/trial-convert.php --apply`
4. **Set `DRY_RUN=false` in Coolify and restart the app in Coolify.** Both services restart, so
   check Listmonk again and restart it in Coolify if needed. From then on:
   - at most 50 sends per run;
   - FA-28 expires anything more than 14 days overdue (Q3);
   - payers are moved off trial at send time;
   - no trial step goes out more than 24h after its day.
5. Report the first live run's summary line in `/var/log/drip/drip-YYYY-MM-DD.log` to Alan: Converted, Trial
   skipped, Trial rescheduled, Expired and Deferred.
6. Leave `LICENCE_RECONCILE_APPLY=false` until Alan has reviewed a reconcile report. Turning on
   blocklisting is a separate go.

## Stuck trial_1 rows (Gate 1 found 20 due and unsent)

**Cause.** This is not the FA-28 fault. FA-28 was about overdue backlogs being sent. These rows
are being skipped on purpose, and every 15-minute run skips them again. The runner checks
Listmonk before each send, and two of its skips leave the row due:
- **Freemius marketing consent is false:** skipped, next_send unchanged. The row stays due for
  good and nobody is emailed. Rows started 29 Nov and 2 Dec that are still due fit this.
- **Three failed sends:** skipped, next_send unchanged.

A third case, an unconfirmed double opt-in, pushes next_send 15 minutes ahead each run. Those
rows look due now but are never more than about 30 minutes overdue. Q1c separates the three.

**Under FA-28 alone,** they would stay due until 14 days late and then expire, without sending.

**At Gate 4 under FA-30:** trial-convert --apply re-anchors each row to the trial start.
- trial_1 is due on day 0, so any that started more than 24h ago is **skipped, not sent late**.
- The row moves to the first later step that is not more than 24h past its own day. If there is
  none, it becomes `expired`.
- Example, 1330 with the new gaps: a trial started 29 Nov has days 29 Nov, 2 Dec, 6 Dec, 10 Dec
  and 12 Dec. Applied on 7 Dec, it lands on trial_3 if its 6 Dec time is within 24h, otherwise on
  trial_4 for 10 Dec.
- The consent, blocklist, unsubscribe and double opt-in checks still run before every send. A
  row skipped for no consent is never emailed. It keeps being skipped forward and ends
  `expired`.
- Payers among these rows are moved to premium.

## Rollback

1. In Coolify, set `DRY_RUN=true`, then deploy `master` at **1837502**. Both services go back.
   Check Listmonk.
2. **Usually stop there.** The FA-27 tables, FA-32's `site_hash` column and the `expired` stage
   don't affect the old code. After a rollback, cron goes back to the undated `cron.log`. The
   old code also logs addresses again, so repeat the log purge below after any rollback.
   - the old code ignores the new tables;
   - its due query needs a `next_send`, and expired rows have none;
   - converted rows (status premium) and re-anchored trial rows are valid for it.
3. **Restore from a copy only if the data itself is wrong.** Use `pre-convert` to undo Gate 4's
   `--apply`; use `pre-gate2` to undo everything:

       docker exec $DC sqlite3 /data/drip-config.db ".restore /data/drip-config.pre-convert.db"
       docker exec $DC sqlite3 -readonly /data/drip-config.db "PRAGMA integrity_check;"

   A restore throws away every SQLite change since that copy: webhook subscribers, drip
   progress and sends recorded. Listmonk is untouched, so no address is re-added or re-enabled.
   Then set `DRY_RUN=false` in Coolify and restart only when Alan says.

## Clean-up

The two backups hold customer data. Delete them once Alan confirms the first week of live runs
is right, or sooner on his word:

    docker exec $DC rm /data/drip-config.pre-gate2.db /data/drip-config.pre-convert.db

## After Gate 4: log purge (FA-33), its own go

Logs written before 1.1.0 name subscribers by email address, and they sit on the drip-logs
volume. 1.1.0 stops writing addresses and prunes undated and dated logs after 14 days, so these
files would go by themselves 14 days after the deploy. The purge removes them now. Do it after
Alan has seen the first live run's summary line, because that line is in today's
`drip-YYYY-MM-DD.log`, which the purge keeps.

1. **On Alan's go,** delete the files from before the deploy day (`$DEPLOY_DAY` = `YYYY-MM-DD`
   of Gate 2):

       docker exec -e DEPLOY_DAY=YYYY-MM-DD $DC sh -c 'cd /var/log/drip && for f in drip-*.log; do d=${f#drip-}; d=${d%.log}; [ "$d" \< "$DEPLOY_DAY" ] && rm -f "$f"; done; rm -f cron.log licence-sync.log; ls'

   Expect only files dated on or after the deploy day (`drip-*`, `cron-*`, `licence-sync-*`),
   plus `runner.lock` and `last-run`. Tested under the image's busybox.
2. **Copies elsewhere** are HOSTING DevOps's to find and remove: volume backups and snapshots
   of drip-logs.
3. **Container output:** campaign-list-builder's webhook log goes to Docker's log driver, and
   older entries hold addresses. HOSTING DevOps sets a retention limit for it in Coolify and
   clears the old output. This is a separate ask, through HOSTING Manager.
