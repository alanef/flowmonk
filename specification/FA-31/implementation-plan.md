# FA-31: hold list (FLOWMONK_HOLD)

Requirements: see FA-31. Built on production tag 4826dc5 so it can ship alone, then
merged into develop for the FA-27/28/30 joint deploy.

## Design
- `shared/src/HoldList.php`: parses `FLOWMONK_HOLD`. Addresses are matched exactly and
  domains suffix-exactly, both case-insensitive. `domainOf()` is used for logs.
- `WebhookHandler::handle()`: Freemius path only, after the HMAC check (and on develop
  after the FA-27 licence-history write). A held address gets a 200 "skipped" response,
  with no Listmonk call and no SQLite subscriber or drip. This covers every event type.
  `handle()` takes an optional raw payload so the whole path can be tested.
- `DripProcessor::processDrip()`, the only send path in a normal run: a held row becomes
  `stopped` with next_send null, before any Listmonk call. Dry run reports only. The
  legacy `processSubscriber()` (manual flags only) skips held addresses too.
- `DunningProcessor`: a held address starts in `dunning_quiet`, and an existing record
  moves to `dunning_quiet` with next_reminder = started_at + 21 days. It gets no
  reminder and is never blocklisted sooner than the normal schedule.
- `entrypoint.sh` exports `FLOWMONK_HOLD` for cron.

## Not built
- Blocklisting the named addresses in Listmonk (option A) waits for Alan's go.
- The disposable-domain list on the Freemius path is an option for Alan.
- Freelib opt-ins: out of scope (FreelibGuard screens them).
- Log lines that predate this change still name the address for every subscriber, for
  example the day-21 expiry. Hold-specific lines carry the domain only.
