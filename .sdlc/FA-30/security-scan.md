# Security Scan Report: FA-30

**Date:** 2026-12-07  
**Scanned by:** AI Assistant  
**Files analysed:** 11

## Commit range covered

f2fd080 (plan and read-only SQL) plus the uncommitted FA-30 implementation working tree on develop at a21d71f+f2fd080; re-run if the implementation commit differs from this tree

Check: `git log --format='%h %s' origin/develop | grep -E "^[0-9a-f]+ [a-z]+\([^)]*\bFA-30\b[^)]*\):"`. FlowMonk subjects use `FA-NN:` rather than a conventional scope, so that grep returns nothing here; use `git log --oneline | grep 'FA-30:'` instead. Anything it lists that is not above landed after this scan.

## Summary

| Severity | Count |
|---|---|
| Critical | 0 |
| High | 0 |
| Medium | 0 |
| Low | 1 |
| Info | 3 |

**Recommendation:** PASS_WITH_NOTES

## Findings

- **Low / A04: Insecure Design**: `shared/src/SequenceDatabase.php:hasActiveLicence`. Conversion matches a subscriber to a Freemius user by email (case-insensitive). A Freemius account opened with someone else's address and holding an active licence would move that person's trial drip to the premium sequence. Effect is a different, still consented, email sequence; no data is disclosed and no Listmonk status changes. *Recommendation:* Accept. Same email match FA-27 already uses for product_list_members; revisit only if Freemius user ids are stored on subscribers.
- **Info / A01: Broken Access Control**: `campaign-list-builder/src/WebhookHandler.php:transformPayload`. Unauthenticated freelib webhooks now reach licenceStatus() with a payload-supplied user id. The lookup is keyed on the freelib product id, and licence-sync only fills licence_history for Freemius products, so the result is always null and status cannot become premium. The new restart rule narrows what a scripted freelib event can do (it no longer restarts an existing sequence unless the status differs). *Recommendation:* None. Keep licence_history limited to Freemius products.
- **Info / Data Protection**: `drip-controller/src/DripProcessor.php:checkTrial`. New log lines include the subscriber email, following the existing [$email] pattern in DripProcessor. No licence keys, tokens or payment amounts are logged. trial-convert.php prints and logs counts only. *Recommendation:* None for this change.
- **Info / A08: Data Integrity**: `campaign-list-builder/src/WebhookHandler.php:decideDripInit`. Pre-existing, unchanged: install.installed always re-initialises the drip, so a reinstall restarts the sequence for its status. Out of FA-30 scope. *Recommendation:* Raise separately if reinstall restarts become a complaint.

## Suppression class (validated)

- Instrument: `grep -E '(listmonk|client)->[a-zA-Z]*(delete|Delete|blocklist|Blocklist|update|Update|create|Create|add|Add|enable|Enable)[A-Za-z]*\(' over the FA-30 diff and new files`
- Control: 29a96ea^:drip-controller/src/DunningProcessor.php (last fix of the suppression class: expired dunning deleted instead of blocklisted) - instrument flags 1, so it can see the class
- Result: 0 Listmonk writes added
- TrialConvert filters status='trial' and trial/complete/expired stages; DripProcessor checkTrial runs only on trial stages. Test 'stopped (unsubscribed) row is never touched' covers it. Converted drips send through sendAndAdvance, which still stops blocklisted, disabled and unsubscribed subscribers before any send.

## Unvalidated sweeps

- SQL built by string interpolation: zero hits in changed PHP (all new queries use prepare/execute or take no input). No fix of this class exists in the repo history, so the sweep has no control and is UNVALIDATED.
- Secrets in logs or output: zero new token, key or secret references. No prior fix of this class to use as a control: UNVALIDATED.

## Checklist

- [x] OWASP Top 10 reviewed
- [x] Secret exposure checked
- [x] Input validation reviewed
- [x] Dependencies checked (none changed)
- [x] Auth/authz reviewed
- [x] Data protection reviewed
