# FA-27 verification

- Date: 2026-11-24
- Base: develop at 4826dc5, in sync with origin/develop (fetched before work)
- Commit range covered: the single FA-27 commit that adds this file (no earlier FA-27 commits)
- Claimed-commit integrity: not applicable (the issue claims no commit)
- Overall: READY for deploy go (deploy needs Alan's go)

## Code review

- `php -l` clean on every changed PHP file; `sh -n` clean on `drip-controller/entrypoint.sh`.
- No secrets in the change set: scanned the diff and new files for tokens, keys and
  email addresses; only fixture identities (`@example.test`) found.
- Secrets read from env only (`FREEMIUS_TOKEN_*`, `FREEMIUS_HMAC_*`); licence keys
  (`secret_key`) are not stored; the log gets counts only.
- Critical: 0. Warnings: 0. Follow-ups (not blocking): drop the `hmac_secret`
  column once env secrets are deployed; set tokens for products 5065 and 5623;
  resolve 3 duplicate `freemius_user_id` attributes in Listmonk.

## Guards for nightly apply (HOSTING Manager, 24 Nov)

| Guard | Where | Evidence |
|---|---|---|
| More than 20 would be blocklisted: apply none, report | `LicenceReconciler::applyBlocklist` | tests 6-9 |
| Per-address report of each blocklisting and why | `licence_reconcile_actions`, Segments page | test 5 |
| Blocklist only, never delete or unsubscribe | only `blocklistSubscriber` is called | test 4 |
| Never touch anyone with consent | consent === true never reaches the blocklist | test 3 |
| Nightly cron applies | `entrypoint.sh` cron line `--apply`; `LICENCE_RECONCILE_APPLY=false` kill switch | reviewed |

## Tests

`php drip-controller/tests/licence-reconciler-test.php` (fake Listmonk client, fixture data):

```
PASS 12 under the cap: 12 blocklisted
PASS only no-consent holders blocklisted
PASS consenting, blocklisted and unsubscribed holders untouched
PASS no deletes, unsubscribes or other writes
PASS each blocklisting recorded with reason
PASS 20 at the cap: all 20 applied
PASS 21 over the cap: none applied
PASS over the cap reported
PASS over the cap: nothing recorded
PASS report only writes nothing
PASS LICENCE_BLOCKLIST_CAP=3 stops 4
All passed
```

Mutation checks (can the evidence fail?):
- Cap check disabled (`if (false)`): 4 failed (the three over-cap tests and the env cap test).
  The 7 survivors assert behaviour under the cap or without apply, which the mutation
  does not change: legitimate.
- Reason replaced with a constant: 1 failed (the reason record test). Survivors do not
  assert the reason: legitimate.

Not covered by automated tests: the Freemius sync and webhooks, and the Segments
page. These were exercised end to end earlier against local databases (since deleted
under the no-customer-data rule); there is no test suite in this repo for them.

## Acceptance criteria

| Criterion | Status |
|---|---|
| Nightly sync, idempotent and resumable | Met: cursor stored per page, unfinished runs resume (`LicenceHistory::startRun`) |
| Webhooks update licence history | Met: `LicenceHistory::applyWebhook()` shares `recompute()` with the sync |
| Reconcile report (dry run) | Met: report-only by hand; nightly applies with the guards above |
| Segments with sample and hold-out | Met: Segments page; hold-out kept only in `segment_sample_members` |
| No keys or tokens logged or stored | Met: see code review |
| CHANGELOG | Met: entries under [Unreleased]; VERSION unchanged (1.1.0-alpha.1) |
