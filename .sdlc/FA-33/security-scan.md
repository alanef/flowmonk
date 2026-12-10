# Security Scan Report: FA-33

**Date:** 2026-12-10
**Scanned by:** AI Assistant (an independent reviewer agent given the code, not the implementer's conclusions; findings re-checked by the implementer)
**Files analysed:** 14

## Commit Range Covered

**Commit range covered:** `5c1369a..d816b2d` (local branch `feature/FA-33-log-references`, not yet on `origin/develop`)

| SHA | Subject |
|-----|---------|
| 5c1369a | feat(FA-33): name subscribers in logs by id; keep logs 14 days |
| 7dfa02a | fix(FA-33): keep stdout echo for manual runs; cron wrapper turns it off |
| d816b2d | fix(FA-33): close remaining log paths found in security review |

Fixes made after the review are in d816b2d and were re-tested. This file is committed after d816b2d; that commit adds evidence only.

## Summary

| Severity | Found | Fixed |
|----------|-------|-------|
| Critical | 0 | 0 |
| High | 1 | 1 |
| Medium | 3 | 3 |
| Low | 5 | 4 |

**Recommendation:** PASS_WITH_NOTES

## Findings (all fixed in d816b2d unless stated)

- **High, data protection:** `DripProcessor.php:70` overdue-expiry warning used the address. The first sweep missed array access. Now `LogRef::row()`, and the sweep covers array access.
- **Medium:** undated `cron.log` / `licence-sync.log` were outside retention. Now pruned by age.
- **Medium:** webhook name-change line logged names; dry-run logged the payload. Now "name changed"; payload line removed.
- **Medium:** API error text could carry an address into a log. `LogRef::redact()` now runs on every line in `Logger` and `WebhookHandler::log()`.
- **Low:** sweep too narrow; `--email` unvalidated; wrapper didn't create the log dir; non-numeric retention gave 1 day. All fixed.
- **Low, open:** four pre-existing items outside the changed behaviour, recorded on the YouTrack issue for follow-up.

## Instrument validation

There's no earlier fix of this class in the repo to take a control from. Instead, the instrument was validated against the pre-change code. With the original sources and only `LogRef` plus the test added, the test fails: 8 address-bearing lines in the drip and dunning logs, 8 in the webhook log, and the sweep names each offending call site. Thirteen single-guard mutations were each caught by the named test. Survivors were only the "fixtures were processed" positive control, which no mutation affects.

## Checklist Status

- [x] OWASP Top 10 reviewed
- [x] Secret exposure checked: none (`fixture-secret` is test-only)
- [x] Input validation reviewed
- [x] Dependencies checked: none added
- [x] Auth/authz reviewed: unchanged
- [x] Data protection reviewed

## Next Steps

After deploy: remove the existing log files and any backups now rather than waiting for retention, and set container log retention for campaign-list-builder.
