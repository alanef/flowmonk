# Changelog

All notable changes to FlowMonk are documented here, in
[Keep a Changelog](https://keepachangelog.com) format. FlowMonk follows
[semver](https://semver.org); the current version is in `VERSION`.

## [Unreleased]

## [1.1.0] - 2026-12-10

### Changed
- Logs name subscribers by id (`sub#12` for FlowMonk's record, `lm#345` for
  Listmonk's), or by domain where no id exists yet, instead of by email address.
  Covers the drip and dunning runs, the `drip-runner --email` option and
  webhooks. As a safety net, any address still reaching a log line (in an API
  error message, say) is written as `[address at <domain>]`. Name changes are
  logged as "name changed", and the dry-run webhook no longer logs the payload
  (FA-33).
- Log files are kept for `LOG_RETENTION_DAYS` days (default 14, was 30). Cron
  output now goes to dated files (`cron-YYYY-MM-DD.log`,
  `licence-sync-YYYY-MM-DD.log`), which are pruned with the rest. Cron no longer
  writes every log line twice. The old undated `cron.log` and
  `licence-sync.log` are removed once they pass the limit. A non-numeric
  `LOG_RETENTION_DAYS` falls back to 14 (FA-33).

### Fixed
- `drip-runner --email` rejects anything that isn't a single valid address
  instead of passing it into the Listmonk query.
- An unknown dunning stage now logs a warning instead of stopping the run with
  an undefined-method error.
- Paying customers no longer get "trial ending" emails, and trial emails now go
  out on the right day (FA-30, from support ticket FULLWORKS_SUPPORT-2195). Three
  causes:
  - Each step's delay was counted from the previous send. A trial sequence written
    as days from the start (0/3/14/27/30) went out on days 0/3/17/44/74, after the
    trial had ended.
  - A card-trial conversion (`payment.created`, `license.extended`) wasn't treated
    as a status change, and the trial-start event was listened for under the wrong
    name (`install.trial_started` instead of `install.trial.started`).
  - Nothing checked for a payment before sending.

  Changes:
  - Trial steps are now due on the trial start plus the delays up to that step. A
    late send no longer pushes later steps back.
  - A trial step more than 24 hours past its day (`TRIAL_STEP_GRACE_HOURS`) is
    skipped, never sent late.
  - Before any trial email is sent, an active licence in `licence_history` moves
    the drip to the premium sequence instead.
  - Webhooks take the status from the licence history.
  - A licence event during a trial no longer restarts the trial emails from the
    first step.
  - The sequence editor shows each step's day from the start.
  - `trial-convert.php` (report-only unless `--apply`) moves existing payers off
    the trial path and re-anchors the remaining trial drips.
- The drip runner no longer sends drip emails that are badly overdue (FA-28).
  It used to send every step whose time had passed, however late, all in one
  run, so a backlog after an outage, restore or import would have sent
  months-old welcome emails in a single burst through an SES account on
  probation. A step more than 14 days overdue (`DRIP_MAX_OVERDUE_DAYS`) is now
  marked `expired` and not sent, and each run sends at most 50 drips
  (`DRIP_MAX_SENDS_PER_RUN`); the rest go on the next run. The run summary
  reports Expired and Deferred. Expired steps are never caught up automatically;
  re-arming them is a deliberate change to their stage and next send.

### Security
- Free-plugin opt-ins from a shared web host can no longer be blocked by another
  site on the same server (FA-32). Before, every submission from an IP address,
  rejected junk included, counted towards one 5-a-day limit, so anyone sending from
  that IP could keep every genuine opt-in from it silently dropped. Now only accepted
  opt-ins count: 5 a day per site and IP, 20 a day per IP, plus a 200-a-day ceiling on
  all submissions from one IP. All three can be changed in Coolify
  (`FREELIB_SITE_DAILY_LIMIT`, `FREELIB_IP_DAILY_LIMIT`, `FREELIB_FLOOD_DAILY_LIMIT`).
  Cheap checks now run before DNS, and submissions over the ceiling aren't stored.
  Each reason is logged (`ip_site_limited`, `ip_limited`, `flood_ceiling`, `invalid`,
  ...) without the address. The response is unchanged for every outcome.
- New `FLOWMONK_HOLD` setting: a list of domains and addresses that FlowMonk never
  adds to Listmonk or emails. A prober took card-free pro trials with throwaway
  addresses, and genuine Freemius webhooks pass the signature check, so they
  created Listmonk subscribers and started trial emails straight away; mail to
  such addresses risks bounces and complaints. Webhooks for a held address (any
  event, including cancellations, and free-plugin opt-ins) are acknowledged and
  ignored, so no Listmonk subscriber or opt-in email is created; drips already
  queued for one are stopped without sending; double opt-in reminders are not
  sent. Empty or unset changes nothing.
- Free-plugin (freelib) opt-in webhooks are now screened before a subscriber is
  created. These submissions can't be signed (the plugin code is public), so
  anyone could sign up any address and trigger a double opt-in email plus four
  reminders, which is the main source of spam-complaint risk. Submissions are now
  dropped if the source IP has sent 5 in the last 24 hours, the same address
  (ignoring +tags and Gmail dots) was accepted for the same plugin in the last
  30 days, the address is a role account (admin@, noreply@, postmaster@,
  webmaster@ and similar; info@, contact@, hello@, sales@, support@ and office@
  are still allowed), the domain is disposable, or the domain has no MX.
  Dropped submissions get the same response as accepted ones.
- Freelib opt-ins for an address that is blocklisted in Listmonk are ignored,
  instead of re-adding it to the list.
- The products API (`/api/products`, `/api/drip/products`) no longer returns each
  product's webhook HMAC secret. It was sent to the browser in plain JSON, so
  anyone with the web UI login could read it and forge Freemius webhooks. The
  API now returns only whether a secret and an API token are configured.
- Freemius webhook secrets are read from `FREEMIUS_HMAC_{product_id}` first,
  falling back to the products table, so secrets can move out of the SQLite
  database and its backups.

### Changed
- Subscribers who never confirm double opt-in are now blocklisted in Listmonk
  at day 21 instead of deleted. Deleting them let the same address be signed up
  again and receive another five emails; the blocklist acts as a permanent
  suppression record. The drip-runner summary reports these as "Blocklisted".
- Shared-inbox addresses (info@, contact@, hello@, office@, sales@, support@,
  enquiries@, inquiries@, mail@, team@) still receive the original opt-in email
  but no reminders, and are blocklisted at day 21 if unconfirmed. On a larger
  business the person reading a shared inbox usually never signed up and is the
  likeliest to report the reminders as spam; on a one-person site the owner can
  still confirm from the first email.

### Added
- Dunning events (initiated, reminder sent, confirmed, unsubscribed, blocklisted,
  expired) are recorded, and the stats page shows which email each subscriber
  confirmed after, so the value of each reminder can be measured.
- The stats page shows free-plugin opt-in submissions for the last 30 days by
  receiving host (campaign.email.fw9.uk or the legacy verify.workflow.fw9.uk)
  and outcome, to inform when the legacy host can be retired.
- Freemius licence history (FA-27). A nightly sync (`licence-sync.php`, 03:15 UTC)
  stores each product's licences, subscriptions, payments and trials in SQLite
  and rolls them up per user: status (never, active, expired, cancelled), plan,
  renewing or lifetime, billing cycle, first licensed, expiry, end date, days
  licensed, renewals, last payment, and trial history. Licence keys are never
  stored. Each product needs `FREEMIUS_TOKEN_{product_id}`; products without one
  are skipped. Interrupted runs resume from the last stored page.
- Freemius webhooks that carry a licence, subscription, payment or trial update
  the same licence history between nightly runs, and marketing opt-in/out events
  update the stored consent.
- Nightly reconciliation of active licence holders against Listmonk. It reports
  holders missing from Listmonk or the product list, records found only by email,
  and holders without marketing consent. With `--apply` or
  `LICENCE_RECONCILE_APPLY=true` it adds missing holders who allow marketing
  (single opt-in lists only, so no opt-in email), backfills `freemius_user_id`,
  and blocklists holders whose Freemius consent isn't true. Blocklisted and
  unsubscribed subscribers are never changed, and nobody is deleted or
  unsubscribed. The nightly cron applies; run by hand it reports only unless
  `--apply` is given, and `LICENCE_RECONCILE_APPLY=false` forces report only.
- A cap on reconcile blocklisting: if more than 20 holders (or
  `LICENCE_BLOCKLIST_CAP`) would be blocklisted in one run, none are, and the
  run's totals show `blocklist_cap_exceeded`. A batch that size points to a
  Freemius or API fault, not real consent changes, and blocklisting can't be
  undone from FlowMonk.
- Each address the reconcile blocklists is recorded with its reason
  (`freemius_consent_false` or `freemius_consent_unknown`) and listed on the
  Segments page, so every blocklisting can be checked; the log keeps counts only.
- Segments page: a product list split by licence history (active renewing,
  active lifetime, active not renewing, lapsed within or over 12 months,
  trialled never bought, free never licensed), by plan, with emailable counts.
  It draws seeded random A/B groups plus a hold-out: groups become Listmonk
  campaign lists, and the hold-out is kept only in FlowMonk so it can't be mailed.
- The licence sync also stores every Freemius user (email and marketing consent)
  and every install of the product (active, uninstalled, version, last check-in;
  no site URLs), with the same API token. Install webhooks keep them current
  between runs.
- Segments link Listmonk subscribers to Freemius by email when they have no
  `freemius_user_id`. Most older records have none, so customers were being
  counted as free users: on DEE, 828 of the "free, never licensed" segment were
  in fact customers or past trialists.
- Segments page "Still using the plugin" filter: only people with an active
  install that checked in with Freemius in the last 30, 90 or 365 days. Samples
  record the filter used. For DEE, about 800 of the 5,700 free users are still
  active within 90 days; most of the rest have uninstalled or not been seen for
  over a year.

### Fixed
- Editing a product in Drip Config without re-entering its HMAC secret no longer
  erases the stored secret. The form always opens with the field blank, so any
  edit broke that product's webhooks (every one rejected with a 500).

## [1.0.0] - 2026-10-04

Baseline: the state of FlowMonk when this changelog was introduced.
