# FA-30: Trial drips scheduled from trial start, conversion detected, no trial emails to payers

Issue: FA-30. Related: FULLWORKS_SUPPORT-2195. Depends on FA-27 (licence_history), and ships with FA-27 and FA-28.
Planned 7 Dec 2026 against develop at a21d71f. Production was not read; the facts below come from code and from HOSTING DevOps's note.

## 1. Check against reality

- **HDO's claims, checked in code:**
  - DripProcessor::sendAndAdvance schedules the next step as now plus delay_days (SequenceManager::calculateNextDate): a gap, not an offset. Confirmed.
  - WebhookHandler::isStatusChangeEvent lists `install.trial_started`, not `install.trial.started`, and has no `payment.created` or `license.extended`. Confirmed.
  - determineStatus() returns 'trial' whenever trial_plan_id is set. Confirmed.
  - processDrip checks nothing about licences before sending. Confirmed.
- **Unverified:**
  - the live 5065 trial delays (0/3/14/27/30): production lives in the SQLite `sequences` table, and config/sequences.php is only a seed with 3 trial steps at 0/3/7;
  - the DEE and QPP live trial steps;
  - the number of payers affected.
  Query Q1 below answers the first two, and Q2 answers the payer count.
- **Already built:** FA-27 (not deployed) already feeds payment and licence webhooks into licence_history through LicenceHistory::applyWebhook, before the drip logic runs. A nightly sync backs it up. That is the conversion signal this fix needs, so none of it has to be rebuilt.
- **Origins:** one customer case (FULLWORKS_SUPPORT-2195), one origin. The mechanism is shown by the code, not by the count. How widespread it is stays unknown until Q2 runs.

## 2. Design

**Keep delay_days as a gap everywhere.** Free and premium timing doesn't change. Trial steps are anchored on the trial start:
the send time of step n is started_at plus the sum of the delays for steps 1 to n.

A late send then doesn't push later steps back, and any one late send costs no more than its own delay. The 5065 data is corrected to gaps (0/3/11/13/3), which gives days 0/3/14/27/30.

- The alternative, making trial delays offsets from the start, avoids changing the data but gives one column two meanings in the sequence editor. Not recommended.
- The sequence editor gets a read-only "day N from start" column for trial steps, so the mistake is visible next time.

**A late trial step is never sent.** If a trial step's anchored time is more than 1 day in the past (TRIAL_STEP_GRACE_HOURS, default 24):
- skip forward to the first step whose time is still ahead;
- if none is ahead, set stage 'expired' with next_send null.

This is stricter than FA-28's 14-day rule, and FA-28 still applies to everything else.

**Conversion is checked at send time and on the webhook:**
- **At send time (the authority).** Before sending any `trial_*` step, DripProcessor looks for an active licence_history row for the drip's product. It joins subscribers.email to freemius_users.email, and licence_history.status must be 'active'. FA-27's recompute already excludes unconverted trial licences.
  - If one is found, the drip becomes status 'premium', stage 'premium_1', next_send now, and nothing from the trial is sent.
  - This also catches payers that a missed webhook let through, after the nightly sync.
- **On the webhook.**
  - Add `install.trial.started`, `payment.created` and `license.extended` to the status-change events. Keep `install.trial_started` in case the old name was ever sent.
  - After applyWebhook, status comes from licence_history when there is a row (active means premium), else from determineStatus().
  - Only re-initialise the drip when the status actually differs from the drip's current status. Today, any `license.*` event mid-trial restarts trial_1 and resets started_at.
- **Existing converters** (status 'trial' with an active licence, including those already at complete, expired or stopped by sequence end): a one-off script moves them to premium_1.
  - The script has a report-only mode (default) and an `--apply` mode, and only runs `--apply` on Alan's go.
  - It never touches stopped-by-unsubscribe, blocklisted or deleted rows. It moves only rows whose stage is a trial stage, complete or expired.

## 3. Files

- `campaign-list-builder/src/WebhookHandler.php`: the event list; status from licence history; no re-init when the status is unchanged.
- `shared/src/SequenceDatabase.php`: `hasActiveLicence(int $subscriberId, string $productId): bool`, plus a cumulative-offset lookup for a product's trial steps.
- `drip-controller/src/SequenceManager.php`: `trialStepDueAt(started_at, productId, stage)`.
- `drip-controller/src/DripProcessor.php`: in processDrip, before the send, for trial stages:
  1. the conversion check;
  2. the stale-step skip;
  3. next_send for trial steps comes from the anchor, not from now.
- `drip-controller/trial-convert.php` (new): the one-off converter move, report or apply.
- `campaign-list-builder/templates/…sequences`: the read-only "day N" column for trial steps.
- Tests: `drip-controller/tests/trial-drip-test.php`, in the same style as the FA-28 test (mirrored container layout, fake Listmonk, fixture identities).
  - A late trial_2 send doesn't move trial_3 off its anchored day.
  - A trial step more than 24h late is skipped, and the last one becomes 'expired'.
  - A trial drip with an active licence sends no trial email and moves to premium_1.
  - An unconverted trial is unaffected.
  - The timing of free and premium sequences is unchanged (regression).
  - Dry run changes nothing.
  - The webhook tests drive WebhookHandler's status logic with fixture payloads:
    - `install.trial.started` initialises trial_1;
    - `payment.created` on a trial moves it to premium;
    - `license.created` mid-trial with no status change doesn't restart.
  - Mutation checks: turn off the conversion check and the anchor, and list the tests that survive.
- CHANGELOG under Unreleased (Fixed). CLAUDE.md: delay semantics, trial anchoring, the conversion rule.

## 4. Interaction with FA-27 and FA-28: ship together

- **FA-27 is a hard dependency.** Without licence_history, the conversion check finds nothing, which is no worse than today but doesn't fix the bug.
- **FA-28** expires anything more than 14 days overdue. FA-30's 24h trial rule sits inside that. Both mark rows 'expired', never send late, and never catch up automatically.
- **Recommendation: one deploy, in this order** (from CLAUDE.md, plus the gates):
  1. Run Q1 read-only now, if Alan allows. It doesn't need FA-27.
  2. Deploy campaign-list-builder. The FA-27 schema and webhook licence capture take effect.
  3. Check Listmonk is responding.
  4. Run licence-sync once with LICENCE_RECONCILE_APPLY=false, so it writes no Listmonk changes and fills licence_history.
  5. Run Q2 and the FA-28 overdue count, read-only, and show Alan.
  6. Fix the live sequence delays in the UI for 5065, and DEE/QPP if Q1 shows the same problem. These are data changes on Alan's go.
  7. Run trial-convert.php in report mode, and show the counts.
  8. Deploy drip-controller. From then on, the send-time check stops payers getting trial steps even before the converter move.
  9. Run trial-convert.php `--apply` on Alan's go.
- **Note on the drip-controller restart:** until step 8, the old code keeps sending trial-ending emails to payers. The DRY_RUN alternative was rejected in FA-28 to keep dunning running. If Alan wants it stopped sooner, he could temporarily disable the 5065 trial steps in the sequence UI, which is a data change on his go.

## 5. Risks

- **Email matching.** freemius_users.email may not match subscribers.email when someone changed address. Those customers stay on the trial path, the same as today. A later improvement is to use the freemius_user_id attribute in Listmonk (FA-27 backfills it).
- **Trial-end anchoring.** Steps anchored on the trial start assume a fixed trial length per product. freemius_trials.trial_ends_at could anchor the "ending" steps exactly. That's out of scope; I'd raise it as a follow-up if trial lengths vary.
- **premium_1 on conversion.** Converters get the "thank you" email straight away, possibly days after paying. That's acceptable, and better than a "trial ending" email.
