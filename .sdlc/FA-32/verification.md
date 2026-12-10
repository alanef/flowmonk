# Verification: FA-32 (free-plugin opt-in quotas)

**Date:** 2026-12-08. **Verified by:** AI Assistant. **Result:** APPROVED WITH NOTES.

## Commit range covered

One commit on local branch `feature/FA-32-freelib-quota`, from develop aba627c. It is held
unpushed until the FA-27/28/30 joint deploy (HOSTING Manager, 8 Dec: no write-up of an unfixed
weakness in the public repo before its fix is live).

## Requirements (FA-32 plus HM's approval conditions, 8 Dec)

| Requirement | Evidence |
|---|---|
| Rejected submissions don't use up a genuine budget | co-tenant tests: 50 junk submissions, then a genuine opt-in from another site on the same IP is accepted; 30 junk with the victim's own URL, still accepted |
| Quota per IP and site: 5 | 6th accepted from one site is `ip_site_limited`; case, path and trailing dot don't matter; other sites and other IPs unaffected |
| Per-IP backstop: 20 | 21 sites, 20 accepted, 21st `ip_limited`; other IP unaffected |
| Any-outcome ceiling: 200 | 201st is `flood_ceiling`, not recorded, and makes no DNS call; other IP unaffected |
| All three configurable by env, with defaults | `FREELIB_*_DAILY_LIMIT` override tests; 0 or non-numeric falls back to the default |
| Cheap checks before DNS and DB writes | invalid, role, disposable, bad site URL and duplicate make no DNS call; flood check is a single indexed count before any write |
| Each rejection reason logged distinctly, no address | webhook test: `reason=invalid`, `reason=ip_site_limited`, `reason=flood_ceiling` logged; no address in the drop lines |
| Identical response for every outcome | webhook test: accepted, invalid, ip_site_limited and flood_ceiling bodies are byte-identical `{"success":true}` |
| Existing rules hold | role, disposable (subdomain too), no-MX, 30-day duplicate |
| Older plugin builds without a site URL | accepted, in their own bucket |

## Can the evidence fail?

- **Positive control on the same path:** a genuine first opt-in is accepted, through `check()`
  and through `WebhookHandler::handle()` with the same fixture shape.
- **Fixture check:** the junk fixture asserts all 50 were rejected and recorded before the
  co-tenant test is trusted.
- **Webhook tests:** they inject fake DNS through a `getFreelibGuard()` override, made protected
  for this. Without it the fixture domain fails MX and nothing is ever accepted; that happened
  in the first run and was caught by a failing test.

## Mutations

| Mutation | Failed | Survivors |
|---|---|---|
| M1: quotas count every outcome again (old behaviour) | 2 (both co-tenant tests) | site and IP quota tests survive legitimately: with only accepted rows in those fixtures, both countings agree |
| M2: site quota keyed on IP only | 2 (spill-over, IP backstop) | "6th from one site" survives legitimately: one site, so per-IP and per-site counts agree |
| M3: flood check removed | 4 | none unexplained |
| M4: DNS lookup moved before the database checks | 1 ("cost no DNS lookup") | the rest assert outcomes, which don't change |
| M5: env overrides ignored | 3 | none unexplained |
| M6: site URL shape not checked | 2 | none unexplained |

No unjustified survivors.

## Notes

- Known limits are recorded outside the repository.
- Old rows have no `site_hash` and count in the no-site bucket for at most 24h after deploy.

## Full suite

drip-overdue-guard 15, freelib-guard 26, hold-list 35, licence-reconciler 11, trial-convert 12,
trial-drip 23, webhook-trial-status 22. All pass.
