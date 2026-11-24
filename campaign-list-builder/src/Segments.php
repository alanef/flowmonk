<?php
/**
 * Licence Segments (FA-27)
 *
 * Segments of a product list by Freemius licence history, from the nightly
 * product_list_members snapshot joined to licence_history. A subscriber is
 * emailable when enabled in Listmonk, not unsubscribed from the list, and allowing
 * marketing: Freemius consent where FlowMonk has it, else the Listmonk attribute.
 * Members are linked to Freemius by the freemius_user_id attribute or, failing that,
 * by email (matched_user_id, set by the nightly snapshot).
 *
 * Usage filter: $seenDays limits a segment to people with an active, not uninstalled
 * install of the product that checked in with Freemius within that many days. It is
 * the best available sign that someone still uses the plugin.
 *
 * Samples split a segment into random groups of equal size plus a hold-out, from
 * a stored seed. Each group becomes a Listmonk campaign list; the hold-out is
 * stored only in SQLite so it can't be mailed.
 */

class Segments
{
    public const DEFINITIONS = [
        'active_renewing' => ['label' => 'Active, renewing', 'by_plan' => true],
        'active_lifetime' => ['label' => 'Active, lifetime', 'by_plan' => true],
        'active_non_renewing' => ['label' => 'Active, not renewing', 'by_plan' => true],
        'lapsed_recent' => ['label' => 'Lapsed in the last 12 months', 'by_plan' => true],
        'lapsed_long' => ['label' => 'Lapsed more than 12 months ago', 'by_plan' => true],
        'trial_never_bought' => ['label' => 'Trialled, never bought', 'by_plan' => false],
        'free_never_licensed' => ['label' => 'Free, never licensed', 'by_plan' => false],
    ];

    private PDO $db;
    private Listmonk $listmonk;

    public function __construct(SequenceDatabase $db, Listmonk $listmonk)
    {
        $this->db = $db->getPdo();
        $this->listmonk = $listmonk;
    }

    private function segmentCase(): string
    {
        return "CASE
            WHEN lh.status = 'active' AND lh.billing = 'renewing' THEN 'active_renewing'
            WHEN lh.status = 'active' AND lh.billing = 'lifetime' THEN 'active_lifetime'
            WHEN lh.status = 'active' THEN 'active_non_renewing'
            WHEN lh.status IN ('expired', 'cancelled') AND lh.ended_at >= :cutoff THEN 'lapsed_recent'
            WHEN lh.status IN ('expired', 'cancelled') THEN 'lapsed_long'
            WHEN lh.trialled = 1 THEN 'trial_never_bought'
            ELSE 'free_never_licensed'
        END";
    }

    private function emailableExpr(): string
    {
        return "(pm.subscriber_status = 'enabled'
            AND pm.list_status IN ('unconfirmed', 'confirmed')
            AND COALESCE(fu.is_marketing_allowed, pm.marketing_allowed) = 1)";
    }

    private function fromClause(?int $seenDays): string
    {
        $sql = "FROM product_list_members pm
            LEFT JOIN licence_history lh ON lh.freemius_user_id = pm.matched_user_id AND lh.product_id = pm.product_id
            LEFT JOIN freemius_users fu ON fu.freemius_user_id = pm.matched_user_id
            WHERE pm.product_id = :product";
        if ($seenDays !== null) {
            $sql .= " AND EXISTS (SELECT 1 FROM freemius_installs fi
                WHERE fi.freemius_user_id = pm.matched_user_id AND fi.product_id = pm.product_id
                  AND fi.is_active = 1 AND fi.is_uninstalled = 0 AND fi.last_seen_at >= :seen)";
        }
        return $sql;
    }

    private function params(string $productId, ?int $seenDays): array
    {
        $utc = new DateTimeZone('UTC');
        $params = [':product' => $productId, ':cutoff' => (new DateTimeImmutable('-12 months', $utc))->format('Y-m-d H:i:s')];
        if ($seenDays !== null) {
            $params[':seen'] = (new DateTimeImmutable("-$seenDays days", $utc))->format('Y-m-d H:i:s');
        }
        return $params;
    }

    private static function checkSeenDays(?int $seenDays): void
    {
        if ($seenDays !== null && $seenDays < 1) {
            throw new InvalidArgumentException('Seen within must be at least 1 day');
        }
    }

    /**
     * Counts per segment and plan, total and emailable, with snapshot age
     */
    public function counts(string $productId, ?int $seenDays = null): array
    {
        self::checkSeenDays($seenDays);
        $stmt = $this->db->prepare("
            SELECT {$this->segmentCase()} AS segment, lh.current_plan_id AS plan_id,
                   COUNT(*) AS total, SUM({$this->emailableExpr()}) AS emailable
            {$this->fromClause($seenDays)}
            GROUP BY segment, plan_id
        ");
        $stmt->execute($this->params($productId, $seenDays));

        $plans = [];
        $planStmt = $this->db->prepare("SELECT plan_id, title, name FROM freemius_plans WHERE product_id = ?");
        $planStmt->execute([$productId]);
        foreach ($planStmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $plans[(int)$p['plan_id']] = $p['title'] ?: $p['name'];
        }

        $segments = [];
        foreach (self::DEFINITIONS as $key => $def) {
            $segments[$key] = ['key' => $key, 'label' => $def['label'], 'total' => 0, 'emailable' => 0, 'plans' => []];
        }
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $seg = &$segments[$row['segment']];
            $seg['total'] += (int)$row['total'];
            $seg['emailable'] += (int)$row['emailable'];
            if (self::DEFINITIONS[$row['segment']]['by_plan'] && $row['plan_id'] !== null) {
                $seg['plans'][] = [
                    'plan_id' => (int)$row['plan_id'],
                    'plan' => $plans[(int)$row['plan_id']] ?? ('Legacy plan ' . $row['plan_id']),
                    'total' => (int)$row['total'],
                    'emailable' => (int)$row['emailable'],
                ];
            }
            unset($seg);
        }

        $synced = $this->db->prepare("SELECT MAX(synced_at) FROM product_list_members WHERE product_id = ?");
        $synced->execute([$productId]);

        $installs = $this->db->prepare("SELECT MAX(synced_at) FROM freemius_installs WHERE product_id = ?");
        $installs->execute([$productId]);

        return [
            'segments' => array_values($segments),
            'snapshot_at' => $synced->fetchColumn() ?: null,
            'installs_synced_at' => $installs->fetchColumn() ?: null,
            'seen_days' => $seenDays,
        ];
    }

    /**
     * Emailable Listmonk IDs in a segment, optionally one plan
     */
    public function emailableIds(string $productId, string $segment, ?int $planId = null, ?int $seenDays = null): array
    {
        if (!isset(self::DEFINITIONS[$segment])) {
            throw new InvalidArgumentException("Unknown segment: $segment");
        }
        self::checkSeenDays($seenDays);
        $sql = "SELECT pm.listmonk_id {$this->fromClause($seenDays)}
                AND {$this->segmentCase()} = :segment AND {$this->emailableExpr()}";
        $params = $this->params($productId, $seenDays) + [':segment' => $segment];
        if ($planId !== null) {
            $sql .= " AND lh.current_plan_id = :plan";
            $params[':plan'] = $planId;
        }
        $stmt = $this->db->prepare($sql . " ORDER BY pm.listmonk_id");
        $stmt->execute($params);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Re-check candidates against Listmonk now, since the snapshot can be a day old
     */
    private function stillEmailable(array $ids, int $listId): array
    {
        $ok = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $result = $this->listmonk->getSubscribers('subscribers.id IN (' . implode(',', $chunk) . ')', 1, 1000);
            foreach ($result['data']['results'] ?? [] as $s) {
                if (($s['status'] ?? '') !== 'enabled') {
                    continue;
                }
                foreach ($s['lists'] ?? [] as $l) {
                    if ((int)$l['id'] === $listId && $l['subscription_status'] !== 'unsubscribed') {
                        $ok[] = (int)$s['id'];
                    }
                }
            }
        }
        sort($ok);
        return $ok;
    }

    /**
     * Draw $groupCount groups of $groupSize plus a hold-out of $holdoutSize from a segment.
     * The same seed and pool always give the same groups.
     */
    public function createSample(string $productId, int $listId, string $segment, ?int $planId, string $name,
                                 int $groupCount, int $groupSize, int $holdoutSize, ?int $seed = null,
                                 ?int $seenDays = null): array
    {
        if ($groupCount < 1 || $groupCount > 10 || $groupSize < 1 || $holdoutSize < 0) {
            throw new InvalidArgumentException('Groups must be 1 to 10, group size at least 1, hold-out 0 or more');
        }
        $name = trim($name);
        if ($name === '') {
            throw new InvalidArgumentException('Name is required');
        }

        $pool = $this->stillEmailable($this->emailableIds($productId, $segment, $planId, $seenDays), $listId);
        $needed = $groupCount * $groupSize + $holdoutSize;
        if (count($pool) < $needed) {
            throw new RuntimeException("Segment has " . count($pool) . " emailable subscribers; this sample needs $needed");
        }

        $seed = $seed ?? random_int(1, PHP_INT_MAX >> 1);
        $randomizer = new \Random\Randomizer(new \Random\Engine\Mt19937($seed));
        $shuffled = $randomizer->shuffleArray($pool);

        $groups = [];
        for ($g = 0; $g < $groupCount; $g++) {
            $groups[chr(65 + $g)] = array_slice($shuffled, $g * $groupSize, $groupSize);
        }
        $holdout = array_slice($shuffled, $groupCount * $groupSize, $holdoutSize);

        // Create the Listmonk lists first; if one fails, nothing is recorded
        $lists = [];
        foreach ($groups as $label => $ids) {
            $created = $this->listmonk->createList("$name - $label");
            $listIdNew = (int)($created['data']['id'] ?? 0);
            if (!$listIdNew) {
                throw new RuntimeException("Could not create list for group $label");
            }
            $this->listmonk->addSubscribersToList($ids, $listIdNew);
            $lists[$label] = $listIdNew;
        }

        $this->db->beginTransaction();
        try {
            $this->db->prepare("
                INSERT INTO segment_samples (product_id, segment, plan_id, name, seed, group_count, group_size,
                                             holdout_size, seen_days, pool_size, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ")->execute([$productId, $segment, $planId, $name, $seed, $groupCount, $groupSize, $holdoutSize,
                $seenDays, count($pool), gmdate('Y-m-d H:i:s')]);
            $sampleId = (int)$this->db->lastInsertId();

            $insert = $this->db->prepare("
                INSERT INTO segment_sample_members (sample_id, group_label, listmonk_id, listmonk_list_id) VALUES (?, ?, ?, ?)
            ");
            foreach ($groups as $label => $ids) {
                foreach ($ids as $id) {
                    $insert->execute([$sampleId, $label, $id, $lists[$label]]);
                }
            }
            foreach ($holdout as $id) {
                $insert->execute([$sampleId, 'holdout', $id, null]);
            }
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        return [
            'sample_id' => $sampleId,
            'seed' => $seed,
            'pool_size' => count($pool),
            'groups' => array_map(fn($label) => ['label' => $label, 'list_id' => $lists[$label], 'size' => count($groups[$label])], array_keys($groups)),
            'holdout_size' => count($holdout),
        ];
    }

    public function samples(string $productId): array
    {
        $stmt = $this->db->prepare("
            SELECT s.*, GROUP_CONCAT(DISTINCT m.group_label || ':' || COALESCE(m.listmonk_list_id, '')) AS group_lists
            FROM segment_samples s
            LEFT JOIN segment_sample_members m ON m.sample_id = s.id
            WHERE s.product_id = ?
            GROUP BY s.id ORDER BY s.id DESC
        ");
        $stmt->execute([$productId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
