<?php
/**
 * Licence History (FA-27)
 *
 * Stores raw Freemius licences, subscriptions, payments, trials, users and installs, and
 * rolls them up into licence_history (one row per user per product). The nightly
 * sync and the webhooks both go through upsert*() and recompute(), so the two
 * paths can't disagree.
 *
 * Licence keys are never stored: only the columns listed in each upsert are kept.
 */

class LicenceHistory
{
    private PDO $db;
    private DateTimeImmutable $now;

    public function __construct(SequenceDatabase $db, ?DateTimeImmutable $now = null)
    {
        $this->db = $db->getPdo();
        // The sync holds write transactions while the web container takes webhooks
        $this->db->exec('PRAGMA busy_timeout = 15000');
        $this->now = $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    public function transaction(callable $fn)
    {
        $this->db->beginTransaction();
        try {
            $result = $fn();
            $this->db->commit();
            return $result;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    // ------------------------------------------------------------------
    // Upserts from Freemius API or webhook objects
    // ------------------------------------------------------------------

    public function upsertUser(array $u): void
    {
        $marketing = $u['is_marketing_allowed'] ?? null;
        $this->db->prepare("
            INSERT INTO freemius_users (freemius_user_id, email, first_name, last_name, is_marketing_allowed, fetched_at)
            VALUES (?, ?, ?, ?, ?, ?)
            ON CONFLICT(freemius_user_id) DO UPDATE SET
                email = excluded.email, first_name = excluded.first_name, last_name = excluded.last_name,
                is_marketing_allowed = excluded.is_marketing_allowed, fetched_at = excluded.fetched_at
        ")->execute([
            (int)$u['id'],
            isset($u['email']) ? strtolower(trim($u['email'])) : null,
            $u['first'] ?? null,
            $u['last'] ?? null,
            $marketing === null ? null : ($marketing ? 1 : 0),
            $this->stamp(),
        ]);
    }

    public function upsertPlan(string $productId, array $p): void
    {
        $this->db->prepare("
            INSERT INTO freemius_plans (plan_id, product_id, name, title) VALUES (?, ?, ?, ?)
            ON CONFLICT(plan_id) DO UPDATE SET name = excluded.name, title = excluded.title
        ")->execute([(int)$p['id'], $productId, $p['name'] ?? null, $p['title'] ?? null]);
    }

    public function upsertLicense(string $productId, array $l): void
    {
        $this->db->prepare("
            INSERT INTO freemius_licenses (license_id, product_id, freemius_user_id, plan_id, pricing_id, quota,
                                           expiration, is_cancelled, created, updated, synced_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT(license_id) DO UPDATE SET
                plan_id = excluded.plan_id, pricing_id = excluded.pricing_id, quota = excluded.quota,
                expiration = excluded.expiration, is_cancelled = excluded.is_cancelled,
                updated = excluded.updated, synced_at = excluded.synced_at
        ")->execute([
            (int)$l['id'], $productId, (int)$l['user_id'], $this->intOrNull($l['plan_id'] ?? null),
            $this->intOrNull($l['pricing_id'] ?? null), $this->intOrNull($l['quota'] ?? null),
            $l['expiration'] ?? null, !empty($l['is_cancelled']) ? 1 : 0,
            $l['created'] ?? null, $l['updated'] ?? null, $this->stamp(),
        ]);
    }

    public function upsertSubscription(string $productId, array $s): void
    {
        $this->db->prepare("
            INSERT INTO freemius_subscriptions (subscription_id, product_id, freemius_user_id, license_id, plan_id,
                                                billing_cycle, created, canceled_at, next_payment, synced_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT(subscription_id) DO UPDATE SET
                license_id = excluded.license_id, plan_id = excluded.plan_id, billing_cycle = excluded.billing_cycle,
                canceled_at = excluded.canceled_at, next_payment = excluded.next_payment, synced_at = excluded.synced_at
        ")->execute([
            (int)$s['id'], $productId, (int)$s['user_id'], $this->intOrNull($s['license_id'] ?? null),
            $this->intOrNull($s['plan_id'] ?? null), $this->intOrNull($s['billing_cycle'] ?? null),
            $s['created'] ?? null, $s['canceled_at'] ?? null, $s['next_payment'] ?? null, $this->stamp(),
        ]);
    }

    public function upsertPayment(string $productId, array $p): void
    {
        $this->db->prepare("
            INSERT INTO freemius_payments (payment_id, product_id, freemius_user_id, license_id, subscription_id,
                                           type, is_renewal, gross, created)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT(payment_id) DO UPDATE SET type = excluded.type, is_renewal = excluded.is_renewal, gross = excluded.gross
        ")->execute([
            (int)$p['id'], $productId, (int)$p['user_id'], $this->intOrNull($p['license_id'] ?? null),
            $this->intOrNull($p['subscription_id'] ?? null), $p['type'] ?? null,
            !empty($p['is_renewal']) ? 1 : 0, isset($p['gross']) ? (float)$p['gross'] : null, $p['created'] ?? null,
        ]);
    }

    public function upsertTrial(string $productId, array $t): void
    {
        $this->db->prepare("
            INSERT INTO freemius_trials (trial_id, product_id, freemius_user_id, license_id, created,
                                         trial_ends_at, canceled_at, converted_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT(trial_id) DO UPDATE SET
                license_id = excluded.license_id, trial_ends_at = excluded.trial_ends_at,
                canceled_at = excluded.canceled_at, converted_at = excluded.converted_at
        ")->execute([
            (int)$t['id'], $productId, (int)$t['user_id'], $this->intOrNull($t['license_id'] ?? null),
            $t['created'] ?? null, $t['trial_ends_at'] ?? null, $t['canceled_at'] ?? null, $t['converted_at'] ?? null,
        ]);
    }

    public function upsertInstall(string $productId, array $i): void
    {
        $this->db->prepare("
            INSERT INTO freemius_installs (install_id, product_id, freemius_user_id, is_active, is_uninstalled,
                                           is_premium, version, last_seen_at, created, synced_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT(install_id) DO UPDATE SET
                freemius_user_id = excluded.freemius_user_id, is_active = excluded.is_active,
                is_uninstalled = excluded.is_uninstalled, is_premium = excluded.is_premium,
                version = excluded.version, last_seen_at = COALESCE(excluded.last_seen_at, freemius_installs.last_seen_at),
                synced_at = excluded.synced_at
        ")->execute([
            (int)$i['id'], $productId, (int)$i['user_id'], !empty($i['is_active']) ? 1 : 0,
            !empty($i['is_uninstalled']) ? 1 : 0, isset($i['is_premium']) ? (int)(bool)$i['is_premium'] : null,
            $i['version'] ?? null, $i['last_seen_at'] ?? null, $i['created'] ?? null, $this->stamp(),
        ]);
    }

    /**
     * Store whatever licence objects a Freemius webhook carries, then recompute that
     * user's history. Returns false if the payload has nothing licence-related.
     */
    public function applyWebhook(string $productId, array $payload): bool
    {
        $objects = $payload['objects'] ?? [];
        $userId = $objects['user']['id'] ?? $objects['license']['user_id'] ?? $objects['payment']['user_id']
            ?? $objects['subscription']['user_id'] ?? $objects['trial']['user_id'] ?? null;
        $hasLicenceData = !empty($objects['license']['id']) || !empty($objects['payment']['id'])
            || !empty($objects['subscription']['id']) || !empty($objects['trial']['id']);

        if ($userId === null) {
            return false;
        }
        // install.* events: keep "still using it" current between nightly syncs
        $installStored = false;
        if (!empty($objects['install']['id']) && !empty($objects['install']['user_id'])) {
            $this->upsertInstall($productId, $objects['install']);
            $installStored = true;
        }
        if (!$hasLicenceData) {
            // Keep consent current for users we already track (e.g. marketing opt-in/out events)
            if (!empty($objects['user']['id']) && $this->isKnownUser((int)$objects['user']['id'])) {
                $this->upsertUser($objects['user']);
                return true;
            }
            return $installStored;
        }

        $this->transaction(function () use ($productId, $objects, $userId) {
            if (!empty($objects['user']['id'])) {
                $this->upsertUser($objects['user']);
            }
            if (!empty($objects['license']['id'])) {
                $this->upsertLicense($productId, $objects['license'] + ['user_id' => $userId]);
            }
            if (!empty($objects['subscription']['id'])) {
                $this->upsertSubscription($productId, $objects['subscription'] + ['user_id' => $userId]);
            }
            if (!empty($objects['payment']['id'])) {
                $this->upsertPayment($productId, $objects['payment'] + ['user_id' => $userId]);
            }
            if (!empty($objects['trial']['id'])) {
                $this->upsertTrial($productId, $objects['trial'] + ['user_id' => $userId]);
            }
            $this->recompute((int)$userId, $productId);
        });

        return true;
    }

    // ------------------------------------------------------------------
    // Roll-up
    // ------------------------------------------------------------------

    /**
     * Recompute every user that has any licence, subscription, payment or trial for the product
     */
    public function recomputeProduct(string $productId): int
    {
        $stmt = $this->db->prepare("
            SELECT freemius_user_id FROM freemius_licenses WHERE product_id = :p AND freemius_user_id > 0
            UNION SELECT freemius_user_id FROM freemius_trials WHERE product_id = :p AND freemius_user_id > 0
            UNION SELECT freemius_user_id FROM freemius_subscriptions WHERE product_id = :p AND freemius_user_id > 0
            UNION SELECT freemius_user_id FROM freemius_payments WHERE product_id = :p AND freemius_user_id > 0
        ");
        $stmt->execute([':p' => $productId]);
        $userIds = $stmt->fetchAll(PDO::FETCH_COLUMN);

        foreach (array_chunk($userIds, 500) as $chunk) {
            $this->transaction(function () use ($chunk, $productId) {
                foreach ($chunk as $userId) {
                    $this->recompute((int)$userId, $productId);
                }
            });
        }
        return count($userIds);
    }

    public function recompute(int $userId, string $productId): array
    {
        $licences = $this->fetchAll("SELECT * FROM freemius_licenses WHERE freemius_user_id = ? AND product_id = ?", [$userId, $productId]);
        $subs = $this->fetchAll("SELECT * FROM freemius_subscriptions WHERE freemius_user_id = ? AND product_id = ?", [$userId, $productId]);
        $payments = $this->fetchAll("SELECT * FROM freemius_payments WHERE freemius_user_id = ? AND product_id = ?", [$userId, $productId]);
        $trials = $this->fetchAll("SELECT * FROM freemius_trials WHERE freemius_user_id = ? AND product_id = ?", [$userId, $productId]);

        $row = self::rollUp($licences, $subs, $payments, $trials, $this->now);
        $row += ['freemius_user_id' => $userId, 'product_id' => $productId, 'updated_at' => $this->stamp()];

        $cols = array_keys($row);
        $updates = implode(', ', array_map(fn($c) => "$c = excluded.$c",
            array_diff($cols, ['freemius_user_id', 'product_id'])));
        $this->db->prepare(
            'INSERT INTO licence_history (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')
             ON CONFLICT(freemius_user_id, product_id) DO UPDATE SET ' . $updates
        )->execute(array_values($row));

        return $row;
    }

    /**
     * Pure roll-up of one user's records for one product. Static so it can be tested
     * without a database.
     *
     * A trial licence counts as a purchase once the trial converted or the licence
     * has a payment (Freemius often leaves converted_at empty after a paid
     * conversion). Until then it's a trial, and doesn't count towards licence
     * status or tenure.
     */
    public static function rollUp(array $licences, array $subs, array $payments, array $trials, DateTimeImmutable $now): array
    {
        $paidLicences = [];
        foreach ($payments as $p) {
            if (($p['type'] ?? '') === 'payment' && !empty($p['license_id'])) {
                $paidLicences[(int)$p['license_id']] = true;
            }
        }
        $unconvertedTrialLicences = [];
        foreach ($trials as $t) {
            if (empty($t['converted_at']) && !empty($t['license_id']) && !isset($paidLicences[(int)$t['license_id']])) {
                $unconvertedTrialLicences[(int)$t['license_id']] = true;
            }
        }
        $subsByLicence = [];
        foreach ($subs as $s) {
            if (!empty($s['license_id'])) {
                $prev = $subsByLicence[(int)$s['license_id']] ?? null;
                if ($prev === null || ($s['created'] ?? '') > ($prev['created'] ?? '')) {
                    $subsByLicence[(int)$s['license_id']] = $s;
                }
            }
        }

        $nowTs = $now->getTimestamp();
        $paid = [];
        foreach ($licences as $l) {
            if (isset($unconvertedTrialLicences[(int)$l['license_id']])) {
                continue;
            }
            $start = self::ts($l['created']) ?? $nowTs;
            $expires = self::ts($l['expiration']);
            $sub = $subsByLicence[(int)$l['license_id']] ?? null;
            if (!empty($l['is_cancelled'])) {
                // Freemius has no cancelled date on a licence; use the subscription's,
                // else the licence's last update, but never later than its expiry
                $end = self::ts($sub['canceled_at'] ?? null) ?? self::ts($l['updated']) ?? $expires ?? $start;
                if ($expires !== null) {
                    $end = min($end, $expires);
                }
                $active = false;
            } else {
                $end = $expires; // null = lifetime
                $active = $expires === null || $expires > $nowTs;
            }
            $paid[] = ['l' => $l, 'sub' => $sub, 'start' => $start, 'end' => $end, 'active' => $active];
        }

        $renewals = 0;
        $lastPayment = null;
        foreach ($payments as $p) {
            if (($p['type'] ?? '') !== 'payment') {
                continue;
            }
            if (!empty($p['is_renewal'])) {
                $renewals++;
            }
            if ($lastPayment === null || $p['created'] > $lastPayment) {
                $lastPayment = $p['created'];
            }
        }

        $row = [
            'status' => 'never',
            'current_plan_id' => null,
            'billing' => null,
            'billing_cycle' => null,
            'first_licensed_at' => null,
            'current_expires_at' => null,
            'ended_at' => null,
            'days_licensed_total' => 0,
            'days_licensed_current' => 0,
            'renewal_count' => $renewals,
            'last_payment_at' => $lastPayment,
            'trialled' => $trials ? 1 : 0,
            'trial_converted' => ($trials && $paid) ? 1 : 0,
        ];
        if (!$paid) {
            return $row;
        }

        $row['first_licensed_at'] = self::fmt(min(array_column($paid, 'start')));

        // Tenure: union of licence intervals, open-ended ones running to now
        $intervals = array_map(fn($p) => [$p['start'], min($p['end'] ?? $nowTs, $nowTs)], $paid);
        usort($intervals, fn($a, $b) => $a[0] <=> $b[0]);
        $merged = [];
        foreach ($intervals as [$s, $e]) {
            if ($e < $s) {
                continue;
            }
            if ($merged && $s <= $merged[count($merged) - 1][1]) {
                $merged[count($merged) - 1][1] = max($merged[count($merged) - 1][1], $e);
            } else {
                $merged[] = [$s, $e];
            }
        }
        $row['days_licensed_total'] = (int)floor(array_sum(array_map(fn($m) => $m[1] - $m[0], $merged)) / 86400);

        $active = array_values(array_filter($paid, fn($p) => $p['active']));
        if ($active) {
            // Current licence: the one running longest (lifetime first), then the newest
            usort($active, fn($a, $b) => [$b['end'] ?? PHP_INT_MAX, $b['start']] <=> [$a['end'] ?? PHP_INT_MAX, $a['start']]);
            $current = $active[0];
            $row['status'] = 'active';
            $row['current_plan_id'] = self::intOrNullStatic($current['l']['plan_id']);
            $row['current_expires_at'] = $current['l']['expiration'];
            if ($current['end'] === null) {
                $row['billing'] = 'lifetime';
                $row['billing_cycle'] = 0;
            } else {
                $row['billing'] = ($current['sub'] && empty($current['sub']['canceled_at'])) ? 'renewing' : 'non_renewing';
                $row['billing_cycle'] = self::intOrNullStatic($current['sub']['billing_cycle'] ?? null);
            }
            $lastRun = $merged[count($merged) - 1];
            $row['days_licensed_current'] = (int)floor(($nowTs - $lastRun[0]) / 86400);
            return $row;
        }

        // Lapsed: describe the licence that ended last
        usort($paid, fn($a, $b) => [$b['end'], $b['start']] <=> [$a['end'], $a['start']]);
        $last = $paid[0];
        $row['status'] = !empty($last['l']['is_cancelled']) ? 'cancelled' : 'expired';
        $row['current_plan_id'] = self::intOrNullStatic($last['l']['plan_id']);
        $row['current_expires_at'] = $last['l']['expiration'];
        $row['ended_at'] = self::fmt($last['end']);
        $row['billing_cycle'] = self::intOrNullStatic($last['sub']['billing_cycle'] ?? null);
        return $row;
    }

    // ------------------------------------------------------------------
    // Product list snapshot and sync bookkeeping
    // ------------------------------------------------------------------

    public function replaceListSnapshot(string $productId, array $members): void
    {
        $this->transaction(function () use ($productId, $members) {
            $this->db->prepare("DELETE FROM product_list_members WHERE product_id = ?")->execute([$productId]);
            $stmt = $this->db->prepare("
                INSERT INTO product_list_members (product_id, listmonk_id, email, freemius_user_id, subscriber_status,
                                                  list_status, marketing_allowed, synced_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stamp = $this->stamp();
            foreach ($members as $m) {
                $email = isset($m['email']) ? strtolower(trim($m['email'])) : null;
                $stmt->execute([$productId, $m['listmonk_id'], $email, $m['freemius_user_id'], $m['subscriber_status'],
                    $m['list_status'], $m['marketing_allowed'], $stamp]);
            }
            $this->matchListMembers($productId);
        });
    }

    /**
     * Link each list member to a Freemius user: the freemius_user_id attribute when set,
     * else the Freemius user with the same email. Many Listmonk records predate the
     * attribute, and without this they all look like free users. When an email has
     * several Freemius users, prefer one with licence history for the product, then
     * the most recently seen install.
     */
    public function matchListMembers(string $productId): int
    {
        $stmt = $this->db->prepare("
            UPDATE product_list_members SET matched_user_id = COALESCE(freemius_user_id, (
                SELECT u.freemius_user_id FROM freemius_users u
                LEFT JOIN licence_history h ON h.freemius_user_id = u.freemius_user_id AND h.product_id = :product
                WHERE u.email = product_list_members.email
                ORDER BY (h.status IS NOT NULL AND (h.status != 'never' OR h.trialled = 1)) DESC,
                         (SELECT MAX(i.last_seen_at) FROM freemius_installs i
                          WHERE i.freemius_user_id = u.freemius_user_id AND i.product_id = :product) DESC,
                         u.freemius_user_id DESC
                LIMIT 1))
            WHERE product_id = :product
        ");
        $stmt->execute([':product' => $productId]);
        return $stmt->rowCount();
    }

    /**
     * Freemius users referenced by the product whose details are missing or older than $maxAgeDays
     */
    public function usersNeedingRefresh(string $productId, int $maxAgeDays): array
    {
        $cutoff = $this->now->modify("-$maxAgeDays days")->format('Y-m-d H:i:s');
        $stmt = $this->db->prepare("
            SELECT h.freemius_user_id FROM licence_history h
            LEFT JOIN freemius_users u ON u.freemius_user_id = h.freemius_user_id
            WHERE h.product_id = ? AND h.freemius_user_id > 0 AND (u.freemius_user_id IS NULL OR u.fetched_at < ?)
        ");
        $stmt->execute([$productId, $cutoff]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    public function startRun(string $productId, string $kind): array
    {
        // Resume an unfinished run of the same kind from its last committed page
        $stmt = $this->db->prepare("
            SELECT * FROM licence_sync_runs WHERE product_id = ? AND kind = ? AND status IN ('running', 'failed')
            ORDER BY id DESC LIMIT 1
        ");
        $stmt->execute([$productId, $kind]);
        if ($run = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $this->db->prepare("UPDATE licence_sync_runs SET status = 'running' WHERE id = ?")->execute([$run['id']]);
            $run['resumed'] = true;
            return $run;
        }
        $this->db->prepare("
            INSERT INTO licence_sync_runs (product_id, kind, cursor_offset, status, started_at) VALUES (?, ?, 0, 'running', ?)
        ")->execute([$productId, $kind, $this->stamp()]);
        return ['id' => (int)$this->db->lastInsertId(), 'cursor_offset' => 0, 'resumed' => false];
    }

    public function advanceRun(int $runId, int $offset): void
    {
        $this->db->prepare("UPDATE licence_sync_runs SET cursor_offset = ? WHERE id = ?")->execute([$offset, $runId]);
    }

    public function finishRun(int $runId, string $status, array $totals = []): void
    {
        $this->db->prepare("UPDATE licence_sync_runs SET status = ?, finished_at = ?, totals_json = ? WHERE id = ?")
            ->execute([$status, $this->stamp(), json_encode($totals), $runId]);
    }

    public function lastRuns(string $productId, int $limit = 10): array
    {
        return $this->fetchAll("SELECT * FROM licence_sync_runs WHERE product_id = ? ORDER BY id DESC LIMIT " . (int)$limit, [$productId]);
    }

    /**
     * What the reconcile blocklisted for a product, newest first
     */
    public function recentReconcileActions(string $productId, int $limit = 100): array
    {
        return $this->fetchAll("
            SELECT listmonk_id, email, action, reason, created_at FROM licence_reconcile_actions
            WHERE product_id = ? ORDER BY id DESC LIMIT " . (int)$limit, [$productId]);
    }

    // ------------------------------------------------------------------

    private function isKnownUser(int $userId): bool
    {
        $stmt = $this->db->prepare("SELECT 1 FROM freemius_users WHERE freemius_user_id = ?");
        $stmt->execute([$userId]);
        return (bool)$stmt->fetchColumn();
    }

    private function fetchAll(string $sql, array $params): array
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function stamp(): string
    {
        return $this->now->format('Y-m-d H:i:s');
    }

    private function intOrNull($v): ?int
    {
        return self::intOrNullStatic($v);
    }

    private static function intOrNullStatic($v): ?int
    {
        return ($v === null || $v === '') ? null : (int)$v;
    }

    private static function ts(?string $date): ?int
    {
        if ($date === null || $date === '') {
            return null;
        }
        $t = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $date, new DateTimeZone('UTC'));
        return $t ? $t->getTimestamp() : null;
    }

    private static function fmt(?int $ts): ?string
    {
        return $ts === null ? null : gmdate('Y-m-d H:i:s', $ts);
    }
}
