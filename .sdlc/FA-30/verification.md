# Combined Verification Report: FA-30

**Issue:** Paying customers get trial-ending emails; trial steps go out on the wrong day
**Date:** 2026-12-07
**Commit:** working tree on develop at f2fd080 (implementation committed straight after this run; see Commit Range)

## Executive Summary

| Review | Status |
|--------|--------|
| Commit Integrity | passed (f2fd080 resolves, on develop and origin/develop) |
| Code Review | PASS after two fixes made during this run |
| Acceptance Review | PASS (11/11 plan items) |
| Browser-Test Gate | not run: see below |
| Contract Sync | not-applicable (no docs/devtools contracts) |
| **Overall** | **APPROVED WITH NOTES** |

## Code Review Findings

Fixed during this run:
1. **Webhook wiring had no test.** The static rules were tested, but nothing went through
   transformPayload and processSubscriber. Added four end-to-end checks with a fake Listmonk and a
   temp DB. Removing the existing-drip re-check now fails 2 of them; ignoring licence history fails 1.
2. **Sequence editor day column counted disabled steps.** getSequencesAsConfig drops disabled
   steps, so the drip runs on the enabled ones only. The column now sums enabled steps and shows
   "(disabled)" for the others, so it matches anchoredDueAt.
3. A docblock had ended up above the wrong method in SequenceDatabase. Moved it back.

Notes (not blocking):
- A status event that really changes status still restarts the sequence for the new status,
  including on downgrade. That is the old behaviour, kept on purpose.
- install.installed still always restarts the sequence. That is old behaviour and out of scope.
- A payer whose licence has no last_payment_at gets premium with no catch-up email from
  trial-convert. This is the conservative choice.

## Can the evidence fail? (mutation checks, survivors listed)

| Mutation | Failed | Survivors that could have caught it |
|---|---|---|
| Conversion off (DripProcessor) | 6 | none. The 17 survivors assert anchoring, free, no-anchor or dry-run behaviour, which this mutation leaves alone |
| Send-time anchoring off | 1 ("next step anchored on day 14") | none. The rescheduling and skip tests run through checkTrial, which isn't mutated |
| Stale skip off | 5 | "it skips forward to trial_4 on day 27" survives because the late send then advances to trial_4 at its anchor. Its partner check, "not sent", fails, so this is legitimate |
| Wait-for-anchor off | 2 | none |
| Restart rule off (decideDripInit) | 2 | none |
| Licence status ignored (resolveStatus) | 1 | "payment during a trial moves to premium" survives because it unit-tests decideDripInit with the status given. The end-to-end check covers the wiring |
| install.trial.started removed | 2 | none |
| Existing-drip re-check removed (processSubscriber) | 2 | none (new end-to-end checks) |
| transformPayload ignores licence history | 1 | none (new end-to-end check) |
| trial-convert ignores report mode | 1 | the apply-mode checks survive. They are legitimate because apply writes in both versions |
| trial-convert payers off | 5 | none |

Fixture property check: each payer fixture has an active licence_history row for 5065 under an
uppercased or exact email. "Expired licence: trial step still sends" is the same-path positive
control for conversion: same fixture shape, only the licence status differs.

## Acceptance Review (against specification/FA-30/implementation-plan.md)

| Item | Status | Evidence |
|---|---|---|
| Trial steps anchored on started_at, delay_days still a gap | PASS | trial-drip-test 1, 2 |
| Step over 24h late skipped, never sent late; expired when nothing is ahead | PASS | trial-drip-test 3, 4, 5 |
| Active licence moves drip to premium_1 before any trial send | PASS | trial-drip-test 6, 8; expired licence 7 |
| Free and premium timing unchanged; no started_at keeps old behaviour | PASS | trial-drip-test 9, 10 |
| Dry run changes nothing, reports counts | PASS | trial-drip-test 11 |
| New webhook events; status from licence_history | PASS | webhook-trial-status-test |
| No restart unless status changes | PASS | webhook-trial-status-test (static and end-to-end) |
| trial-convert: report default, --apply, never touches stopped rows, idempotent | PASS | trial-convert-test |
| Editor "day N" column | PASS (logic checked with node; not browser-tested) | drip-sequences.php |
| Run summary counts | PASS | drip-runner.php (php -l) |
| Env vars reach cron (TRIAL_) | PASS | entrypoint.sh, .env.example |

Full suite: drip-overdue-guard 15, licence-reconciler 11, trial-convert 12, trial-drip 23,
webhook-trial-status 22. All pass. php -l is clean on every changed PHP file.

## Browser-Test Gate

The changed template is a .php file, so the gate's regex doesn't flag it. It is a UI change all the
same and was **not loaded in a browser**: the editor runs only in production on Coolify. The
column expression was checked with node against a sequence that includes a disabled step. The
deploy runbook includes a check of the 5065 trial view after the campaign-list-builder deploy.

## Commit Range Covered

FlowMonk subjects use `FA-NN:`, not a conventional-commit scope, so use
`git log --oneline origin/develop | grep 'FA-30:'`.

| SHA | Subject |
|-----|---------|
| f2fd080 | FA-30: Implementation plan and read-only production count queries |
| (next commit) | FA-30 implementation: this working tree as verified above |

Re-run if any later FA-30 commit changes code.

---
Verified by: AI Assistant
Date: 2026-12-07
