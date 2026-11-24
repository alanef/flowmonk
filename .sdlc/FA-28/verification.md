# FA-28 verification

- Date: 2026-11-24
- Base: develop at ddc75c4 (FA-27), in sync with origin/develop
- Commit range covered: the single FA-28 commit that adds this file
- Overall: READY; ships with FA-27, and the deploy waits for Alan's go

## Change

`DripProcessor::processDueDrips`:
- A due step more than `DRIP_MAX_OVERDUE_DAYS` (default 14) overdue is set to
  stage `expired` with `next_send` null and is not sent.
- Sends stop at `DRIP_MAX_SENDS_PER_RUN` (default 50); the rest stay due.
- With DRY_RUN nothing changes, but would-be expiries are counted.

Other changes: `expired` is added to the terminal-stage lists in SequenceDatabase
(the queue and stats screens) and to SequenceManager::isInactiveStage. The run
summary now reports Expired and Deferred. `DRIP_` is added to the cron env pattern
so the settings reach the cron job.

## TDD

Before the fix, `php drip-controller/tests/drip-overdue-guard-test.php` gave 11 failed.
After the fix:

```
PASS 400 days overdue sends nothing
PASS 400 days overdue becomes expired with no next send
PASS expired is counted
PASS expired row stays unsent across a second run
PASS 0 and 13 days overdue send
PASS 15 days overdue expires
PASS sent rows advance normally
PASS 60 due: 50 sent this run
PASS 10 deferred and counted
PASS deferred rows stay due
PASS deferred rows send on the next run
PASS env limits: 1 sent, 1 deferred, 1 expired
PASS dry run sends nothing
PASS dry run leaves the overdue row as it was
PASS dry run still reports what would expire
All passed
```

The FA-27 reconciler tests still pass (11/11).

## Can the evidence fail?

- **Expiry check disabled:** 8 failed. The 7 survivors test the cap, normal
  advancing and dry run, which don't depend on expiry, so they are legitimate. One
  earlier survivor ("expired row stays unsent on the next run") could not detect the
  defect; I rewrote it to check across two runs, and it now fails under the mutation.
- **Cap disabled:** 5 failed, which are the cap tests. The survivors test expiry and
  dry run, which don't depend on the cap.

## Not verified

- I have not read the live SQLite overdue count, because SSH to the host was refused
  in this session. It is the first read-only step of the deploy:
  `SELECT product_id, COUNT(*), MIN(next_send) FROM subscriber_drips WHERE is_active=1 AND next_send < strftime('%Y-%m-%dT%H:%M:%SZ','now','-14 days') AND stage NOT IN ('complete','error','stopped','expired','none','imported') GROUP BY product_id;`
- Lint is clean (`php -l` on all changed PHP, `sh -n` on entrypoint.sh).
