# Security Scan Report: FA-28

**Date:** 2026-12-07  
**Scanned by:** AI Assistant  
**Files analysed:** 6

## Commit range covered

a21d71f..a21d71f

Check: `git log --format='%h %s' origin/develop | grep -E "^[0-9a-f]+ [a-z]+\([^)]*\bFA-28\b[^)]*\):"`. FlowMonk subjects use `FA-NN:` rather than a conventional scope, so that grep returns nothing here; use `git log --oneline | grep 'FA-28:'` instead. Anything it lists that is not above landed after this scan.

## Summary

| Severity | Count |
|---|---|
| Critical | 0 |
| High | 0 |
| Medium | 0 |
| Low | 0 |
| Info | 1 |

**Recommendation:** PASS

## Findings

- **Info / A05: Security Misconfiguration**: `drip-controller/entrypoint.sh`. The cron env pattern now also exports DRIP_* to /etc/environment. Only two integer settings use the prefix; no secret is named DRIP_*. *Recommendation:* Keep secrets off the DRIP_, LICENCE_ and TRIAL_ prefixes (FREEMIUS_* reach cron through busybox crond, not the file).
- Env values are parsed with ctype_digit and fall back to defaults, so a bad value cannot reach the DateTime modifier.
- SQL changes add a literal 'expired' to existing NOT IN lists; no new input reaches SQL.
- Expiry writes only stage and next_send on the drip row; no Listmonk writes (same instrument and control as FA-30: zero hits).
- Logs follow the existing [$email] pattern; no tokens or keys.

## Unvalidated sweeps

- SQL interpolation and secrets-in-logs: no prior fix of either class in this repo, so no control: UNVALIDATED.

## Checklist

- [x] OWASP Top 10 reviewed
- [x] Secret exposure checked
- [x] Input validation reviewed
- [x] Dependencies checked (none changed)
- [x] Auth/authz reviewed
- [x] Data protection reviewed
