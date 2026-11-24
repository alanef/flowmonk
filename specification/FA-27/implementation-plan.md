# Implementation Plan: FA-27

## Freemius licence history sync, segments, and reconciliation of active licence holders

## Executive Summary

- **Goal**: store each Freemius user's licence history per product in FlowMonk's
  SQLite database, keep it current from webhooks, build Campaign Builder segments
  from it, and reconcile active licence holders against Listmonk.
- **Live path**: FlowMonk `WebhookHandler`. The n8n "Freemius Events" workflow and
  its `p1330_*` attributes are retired (Alan, 2026-10-27) and are not used.
- **Rule (FA-16)**: licence state lives in SQLite. Listmonk keeps list membership,
  DOI and blocklist status only. No new Listmonk attributes.
- **First product**: DEE (1330). Anti Spam (5065) and QPP (5623) need only a token.

## 1. SQLite schema (in `SequenceDatabase::initializeTables`)

```sql
-- One row per Freemius user, independent of Listmonk.
CREATE TABLE IF NOT EXISTS freemius_users (
    freemius_user_id INTEGER PRIMARY KEY,
    subscriber_id INTEGER,            -- subscribers.id once matched
    email TEXT,
    is_marketing_allowed INTEGER,     -- as last reported by Freemius
    created_at TEXT, updated_at TEXT
);

-- One row per licence. No licence key column.
CREATE TABLE IF NOT EXISTS freemius_licenses (
    license_id INTEGER PRIMARY KEY,
    product_id TEXT NOT NULL,
    freemius_user_id INTEGER NOT NULL,
    plan_id INTEGER, quota INTEGER,
    billing_cycle INTEGER,            -- 1, 12, 0 = lifetime, NULL unknown
    is_lifetime INTEGER NOT NULL,     -- expiration IS NULL
    is_cancelled INTEGER NOT NULL,
    created_at TEXT, expires_at TEXT, cancelled_at TEXT,
    source TEXT,                      -- 'sync' or 'webhook:<event>'
    synced_at TEXT
);

-- Rolled-up state per user per product: what segments query.
CREATE TABLE IF NOT EXISTS licence_history (
    freemius_user_id INTEGER NOT NULL,
    product_id TEXT NOT NULL,
    status TEXT NOT NULL,             -- never | active | expired | cancelled
    current_plan_id INTEGER,
    billing TEXT,                     -- renewing | lifetime | NULL
    billing_cycle INTEGER,
    first_licensed_at TEXT, current_expires_at TEXT, ended_at TEXT,
    days_licensed_total INTEGER, days_licensed_current INTEGER,
    renewal_count INTEGER DEFAULT 0, last_payment_at TEXT,
    trialled INTEGER DEFAULT 0, trial_converted INTEGER DEFAULT 0,
    updated_at TEXT,
    PRIMARY KEY (freemius_user_id, product_id)
);

-- Resumable sync state and per-run totals.
CREATE TABLE IF NOT EXISTS licence_sync_runs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    product_id TEXT NOT NULL, kind TEXT NOT NULL,   -- licenses | payments | installs | reconcile
    cursor_offset INTEGER DEFAULT 0, status TEXT,   -- running | done | failed
    started_at TEXT, finished_at TEXT, totals_json TEXT
);
```

`licence_history` is recomputed from `freemius_licenses` (and payments/trials)
by a single function, used by both the sync and the webhooks, so the two can't
disagree.

## 2. Sync command (`drip-controller/licence-sync.php`)

- `php licence-sync.php --product=1330 [--dry-run] [--only=licenses|payments|installs]`
- Pages `GET /products/{id}/licenses.json?filter=all&count=50&offset=N`; then
  `subscriptions.json` (billing cycle, renewing), `payments.json` (renewals,
  last payment), and `/users/{id}.json` for users missing an email or consent value.
- Idempotent: upserts keyed on `license_id` and `freemius_user_id`. Records the
  offset after each page in `licence_sync_runs`, so a failed run resumes there.
  Retries 429/5xx with backoff, then stops the run as `failed` and reports.
- Trial history needs the installs list (much larger). Run it weekly, not nightly.
- Logs counts only. Licence keys are dropped on read; the token is never logged.
- Cron in drip-controller: one nightly line (e.g. 03:15 UTC) beside the 15-minute
  drip run.

## 3. Webhooks

In `WebhookHandler::processSubscriber`, for Freemius products: when the payload
carries `objects.license` (license.created/activated/extended/expired/cancelled/
refunded, payment.created, subscription.*), upsert that licence and user, then
recompute `licence_history` for that user and product. Same function as the sync.
The existing Listmonk and drip behaviour stays as it is.

## 4. Reconciliation (`drip-controller/licence-reconcile.php`)

Dry-run by default. `--apply` exists but is not run without Alan's go.

For each active licence holder, in order:

1. Match a Listmonk subscriber on `freemius_user_id`.
2. Otherwise match on the Freemius email (catches records created without the ID).
3. Classify:
   - on the product list, marketing true / false, by subscription status
   - in Listmonk but not on the product list
   - blocklisted (consent true / false): never touched
   - unsubscribed from the list: never touched
   - not in Listmonk, Freemius consent true: **add candidate**
   - not in Listmonk, Freemius consent false or unknown: SQLite only
   - no usable email in Freemius
4. Report counts per class. Customer details stay in the database; the report
   output has counts and reasons only.

Every holder gets a `freemius_users` and `licence_history` row either way, so
licensing and dunning email can still find customers without consent.

`--apply` adds only add candidates, only to the product list, and never changes
an existing subscriber's status, consent attribute or list subscription.

## 5. Campaign Builder segments

A Segments page (or a source switch on Manage Lists) that runs SQL against
`licence_history`, joins to `subscribers.listmonk_id`, then filters out anyone
who can't be emailed: on the product list, not unsubscribed, not blocklisted,
`marketing_allowed` true (checked live in Listmonk). The result fills a Listmonk
campaign list through the existing `createList` / `replaceListSubscribers` path.

Segments: active renewing by plan, active lifetime by plan, lapsed within 12
months, lapsed over 12 months, trialled but never bought, free never licensed.
Each one shows a count. A sample option takes N random groups of size K plus a
hold-out from a seeded shuffle, stores the seed and membership in SQLite so the
groups can be rebuilt and measured later, and creates one list per group.

## Open questions for Alan

1. List 3 is single opt-in, so dunning (double opt-in lists only) never applies
   to it. Should the 52 add candidates go in as unconfirmed, like existing
   members, on the strength of their Freemius consent (no opt-in email)?
   Backfill `freemius_user_id` onto the 276 email-matched records too?

## Dry-run result (2026-10-27)

711 active holders: 367 matched on `freemius_user_id`, 276 on email (all with no
`freemius_user_id` attribute), 52 add candidates (Freemius consent true, not in
Listmonk), 16 absent without consent, 63 blocklisted, 3 unsubscribed. 12 list 3
members have Listmonk consent true but Freemius consent not true, so segments
filter on Freemius consent from SQLite, not the Listmonk attribute.
2. 48 list 3 members have `marketing_allowed` false but aren't blocklisted, which
   the current webhook logic would have done. Report only, or a separate fix?

## Decisions (Alan, 2026-10-27)

1. Add the 52 as unconfirmed on single opt-in list 3: yes (done 2026-10-27).
2. Backfill `freemius_user_id` onto the email-matched records: yes (272 done).
3. Blocklist active holders without Freemius consent: yes. Listmonk is
   marketing-only; transactional email goes through Freemius (47 done).
4. Secrets in env, not the products table (HOSTING DevOps recommendation):
   `FREEMIUS_TOKEN_{id}` and `FREEMIUS_HMAC_{id}`, runtime-only in Coolify.
   Set for 1330. `hmac_secret` stays as a fallback until every product moves,
   and is no longer returned by the products API.

## Estimate

| Part | Days |
|---|---|
| Schema, sync command, resume, tests | 1.5 |
| Webhook licence updates | 0.5 |
| Reconciliation dry-run and report | 0.5 |
| Segments, sample/hold-out, list creation | 1.5 |
| CHANGELOG, deploy notes | 0.25 |
| **Total** | **about 4** |

The dry-run report can come first, after the schema and sync (about 2 days), or
sooner as a one-off read-only script if it's needed before then.

## Usage filter and email matching (Alan, 2026-10-27)

EventKiln promotions should only reach people still managing events. The best
signal is a Freemius install that is active, not uninstalled, and has checked in
recently (`last_seen_at`). The product bearer token reads users and installs, so
the nightly sync now stores all Freemius users (9,833) and installs (12,137, no
site URLs). Run time with them: about 11 minutes.

Most Listmonk records have no `freemius_user_id`, so segments matched by ID
alone counted 828 customers and past trialists as free users. List members are
now linked by ID or, failing that, email (`matched_user_id`); 71 of 6,813
remain unmatched.

DEE emailable counts by "still using" filter:

| Segment | Any | 30d | 90d | 365d |
|---|---|---|---|---|
| Active, renewing | 293 | 214 | 218 | 227 |
| Active, lifetime | 249 | 91 | 95 | 109 |
| Active, not renewing | 28 | 8 | 9 | 11 |
| Lapsed ≤ 12 months | 93 | 29 | 35 | 50 |
| Lapsed > 12 months | 568 | 75 | 85 | 122 |
| Trialled, never bought | 257 | 26 | 26 | 34 |
| Free, never licensed | 4,891 | 744 | 815 | 1,016 |

The EventKiln pilot (2 × 250 + 250) needs 750 of the 815 free users seen in 90
days; 2 × 200 + 200 leaves headroom.

## Hold on pilot sends (2026-10-30)

EVENTKILN Biz dev asked to hold all FA-27 pilot sends to DEE users while
PLUGINS Manager prepares the DEE Pro customer security email (DEE-332). Building
segments and samples can continue. EVENTKILN Biz dev will say when the hold
lifts; sends still need Alan's go after that.

Update (2026-10-31, EVENTKILN Manager for Business Management): no EventKiln
email to DEE users before 16 Nov 2026, because of the DEE-332 notices. Earliest
pilot start is 16 Nov, and only after the hold lifts and Alan gives the go.
