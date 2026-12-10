# Combined Verification Report: FA-33

**Issue:** Logs identify recipients by email address
**Date:** 2026-12-10
**Commit:** d816b2d (local branch `feature/FA-33-log-references`)

## Executive Summary

| Review | Status |
|--------|--------|
| Commit Integrity | not-applicable (the issue claims no commit SHAs) |
| Code Review | PASS (after fixes in 7dfa02a and d816b2d) |
| Acceptance Review | PASS: 7/7 plan items |
| Browser-Test Gate | not-applicable (no UI files) |
| Contract Sync | not-applicable (no contracts) |
| **Overall** | **APPROVED WITH NOTES** |

## Code Review Findings

- Fixed in 7dfa02a: echoing only to a terminal silenced `docker exec drip-controller php ...` run without `-t`. Cron now turns the echo off through `run-logged.sh`, and manual runs are unchanged.
- Fixed in d816b2d: the findings from the security review (see `security-scan.md`).
- Note: `LOG_STDOUT=false exec php` checked under busybox in the built image. The cron file holds no duplicate lines.

## Acceptance Review (approved plan)

| Plan item | Status | Evidence |
|---|---|---|
| Shared `LogRef` gives `sub#` / `lm#` / domain, never the address | pass | log-redaction-test 1 |
| Drip and dunning log lines use it | pass | end-to-end checks, sweep |
| `drip-runner --email` logs the domain only | pass | sweep (path not exercised end to end) |
| WebhookHandler log lines use it | pass | end-to-end webhook checks |
| Logger: no duplicate cron output; retention `LOG_RETENTION_DAYS`, default 14 | pass | tests 4 and 5; image check |
| Dated cron and licence-sync files, pruned with the rest | pass | retention test; crontab-wrapper test |
| `LOG_RETENTION_DAYS` reaches cron (`/etc/environment` grep) | pass | entrypoint.sh |

The LicenceReconciler check (plan item 4) was done: it logs no addresses. The sweep covers it.

## Tests

All 7 test files pass. The new test was seen failing against the pre-change code. Thirteen single-guard mutations each failed the test named for them. The only survivor in each was the fixture-processed positive control, which is correct.

## Commit Range Covered

**Commit range covered:** `5c1369a..d816b2d`

| SHA | Subject |
|-----|---------|
| 5c1369a | feat(FA-33): name subscribers in logs by id; keep logs 14 days |
| 7dfa02a | fix(FA-33): keep stdout echo for manual runs; cron wrapper turns it off |
| d816b2d | fix(FA-33): close remaining log paths found in security review |

No out-of-range commits. The evidence commit that adds this file changes `.sdlc/` only.

---
Verified by: AI Assistant
Date: 2026-12-10
