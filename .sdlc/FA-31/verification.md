# FA-31 verification

**Commit range covered:** the FA-31 commit on feature/FA-31-hold-list (base 4826dc5),
and its merge into develop.
**Status:** APPROVED WITH NOTES

## Requirements
| Requirement | Evidence |
|---|---|
| Empty or unset changes nothing | tests: empty spec, unset env; unset hold sends that domain; webhook handles it as before |
| Case-insensitive; address exact; domain suffix-exact | 7 matching checks, including look-alike and parent domains |
| Webhook: after HMAC, 200, no Listmonk, no drip, any event | 5 event types incl. license.cancelled and install.trial.cancelled; positive control on the same path |
| Freelib intake held (added 8 Dec at HM's request) | same `{"success":true}` body, no Listmonk call, no subscriber, stops before FreelibGuard; positive control: a non-held opt-in on the same path reaches FreelibGuard |
| Licence history still recorded | develop only (FA-27): hold check after the licence-history write; "held address: licence history still recorded" passes on develop (skipped on the 4826dc5 branch, which has no licence history) |
| Existing rows stopped, never sent | held trial_1 row becomes stopped with no next_send; no send and no Listmonk lookup; dry run changes nothing |
| No dunning reminders, no early blocklist | existing record goes quiet until started_at + 21 days; a new one starts quiet |
| Logs carry the domain only | drip, dunning and webhook log assertions |

## Mutation survivors (each hook disabled in turn)
- Webhook hook off: 6 fail. Survivors are the drip, dunning and matching checks (other hooks) and the positive controls, which are legitimate.
- Drip hook off: 4 fail. The dry-run checks survive because dry run never sends. Legitimate: the dry-run "unchanged row" check holds for any implementation, and it is a negative control.
- Dunning advance off: 3 fail. Dunning init off: 2 fail. Survivors are the other hooks' checks.
- Freelib hold off (hold limited to Freemius again): 2 fail ("stops before FreelibGuard" and the positive control, which counts relative to it). The "no Listmonk call, no subscriber" check survives because FreelibGuard independently drops the fixture domain (no MX). That's legitimate: it pins the outcome, and "stops before FreelibGuard" is the check that detects the missing hold.
No unjustified survivors.

## Notes
- Production DOI list settings and the four existing prober rows weren't read. Production reads need Alan's go.
