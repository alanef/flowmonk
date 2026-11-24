<?php
/**
 * Licence Reconciler (FA-27)
 *
 * Compares a product's active licence holders (licence_history) with Listmonk and,
 * with $apply, brings Listmonk into line:
 * - adds holders missing from Listmonk or from the product list, only when Freemius
 *   says they allow marketing, and only to a single opt-in list (no opt-in email);
 * - backfills freemius_user_id onto records that only match by email;
 * - blocklists holders on the product list whose Freemius consent isn't true
 *   (Listmonk is marketing-only; transactional email goes through Freemius).
 *
 * Never touches blocklisted subscribers or anyone unsubscribed from the list, and never
 * deletes or unsubscribes anyone. Blocklisting is capped per run (LICENCE_BLOCKLIST_CAP,
 * default 20): over the cap, none is applied. Each blocklisting is recorded with its reason
 * in licence_reconcile_actions (shown on the Segments page); the log gets counts only.
 */

class LicenceReconciler
{
    private PDO $db;
    private ListmonkClient $listmonk;
    private Logger $logger;

    public function __construct(SequenceDatabase $db, ListmonkClient $listmonk, Logger $logger)
    {
        $this->db = $db->getPdo();
        $this->listmonk = $listmonk;
        $this->logger = $logger;
    }

    public function reconcile(string $productId, int $listId, bool $apply): array
    {
        $stmt = $this->db->prepare("
            SELECT h.freemius_user_id, u.email, u.first_name, u.last_name, u.is_marketing_allowed,
                   u.freemius_user_id IS NOT NULL AS user_known
            FROM licence_history h
            LEFT JOIN freemius_users u ON u.freemius_user_id = h.freemius_user_id
            WHERE h.product_id = ? AND h.status = 'active'
        ");
        $stmt->execute([$productId]);
        $holders = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $byFid = $this->lookup(array_column($holders, 'freemius_user_id'), "subscribers.attribs->>'freemius_user_id'", 'fid');
        $emails = array_values(array_filter(array_column($holders, 'email')));
        $byEmail = $this->lookup($emails, 'LOWER(subscribers.email)', 'email');

        $doiLists = [];
        foreach ($this->listmonk->getLists() as $list) {
            if (($list['optin'] ?? 'single') === 'double') {
                $doiLists[(int)$list['id']] = true;
            }
        }
        $listIsDoi = isset($doiLists[$listId]);

        $counts = ['active_holders' => count($holders)];
        $count = function (string $key) use (&$counts) {
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        };
        $toBlocklist = [];

        foreach ($holders as $h) {
            $fid = (string)$h['freemius_user_id'];
            $consent = $h['is_marketing_allowed'] === null ? null : (bool)$h['is_marketing_allowed'];
            $email = $h['email'] ?? '';

            $matches = $byFid[$fid] ?? [];
            if (count($matches) > 1) {
                $count('note_duplicate_freemius_user_id');
            }
            $sub = $matches[0] ?? null;
            $matchedBy = $sub ? 'fid' : null;
            if (!$sub && $email !== '' && isset($byEmail[$email])) {
                $sub = $byEmail[$email][0];
                $matchedBy = 'email';
            }

            if (!$sub) {
                if ($email === '') {
                    $count($h['user_known'] ? 'absent_no_email' : 'absent_user_not_fetched');
                } elseif ($consent !== true) {
                    $count('absent_no_consent');
                } elseif ($listIsDoi) {
                    $count('absent_consent_skipped_doi_list');
                } elseif ($apply) {
                    $this->guard(fn() => $this->listmonk->createSubscriber(
                        $email,
                        trim(($h['first_name'] ?? '') . ' ' . ($h['last_name'] ?? '')) ?: strstr($email, '@', true),
                        ['marketing_allowed' => true, 'freemius_user_id' => $fid],
                        [$listId]
                    ), 'added', 'add_failed', $count);
                } else {
                    $count('would_add');
                }
                continue;
            }

            $count("matched_by_$matchedBy");
            $status = $sub['status'] ?? 'enabled';
            $listStatus = null;
            $unconfirmedDoi = false;
            foreach ($sub['lists'] ?? [] as $l) {
                if ((int)$l['id'] === $listId) {
                    $listStatus = $l['subscription_status'];
                }
                if (isset($doiLists[(int)$l['id']]) && $l['subscription_status'] === 'unconfirmed') {
                    $unconfirmedDoi = true;
                }
            }

            if ($status === 'blocklisted') {
                $count('blocklisted_left_alone');
                continue;
            }
            if ($listStatus === 'unsubscribed') {
                $count('unsubscribed_left_alone');
                continue;
            }

            // Backfill the Freemius ID onto records found by email. A full PUT can resend
            // a double opt-in confirmation, so pending DOI subscriptions are skipped.
            if ($matchedBy === 'email' && empty($sub['attribs']['freemius_user_id'])) {
                if ($unconfirmedDoi) {
                    $count('backfill_skipped_unconfirmed_doi');
                } elseif ($apply) {
                    $this->guard(fn() => $this->listmonk->updateSubscriber((int)$sub['id'], ['freemius_user_id' => $fid]),
                        'backfilled_freemius_user_id', 'backfill_failed', $count);
                } else {
                    $count('would_backfill_freemius_user_id');
                }
            }

            if ($consent !== true) {
                if (!$h['user_known']) {
                    $count('consent_unknown_user_not_fetched');
                } elseif ($listStatus !== null) {
                    $toBlocklist[] = [
                        'id' => (int)$sub['id'],
                        'email' => $sub['email'] ?? $email,
                        'reason' => $consent === false ? 'freemius_consent_false' : 'freemius_consent_unknown',
                    ];
                } else {
                    $count('not_on_list_no_consent');
                }
                continue;
            }

            if ($listStatus === null) {
                if ($listIsDoi) {
                    $count('not_on_list_skipped_doi_list');
                } elseif ($apply) {
                    $this->guard(fn() => $this->listmonk->addSubscribersToList([(int)$sub['id']], $listId),
                        'added_to_list', 'add_to_list_failed', $count);
                } else {
                    $count('would_add_to_list');
                }
                continue;
            }

            $count("on_list_$listStatus");
        }

        $this->applyBlocklist($productId, $toBlocklist, $apply, $count);

        ksort($counts);
        return $counts;
    }

    /**
     * Blocklist list members without Freemius consent. Blocklist only: never deletes or
     * unsubscribes, and only ever receives people whose consent is not true. Over the cap
     * nothing is applied, since a sudden batch that size points to a Freemius or API fault
     * rather than real consent changes. Each blocklisting is recorded with its reason.
     */
    private function applyBlocklist(string $productId, array $toBlocklist, bool $apply, callable $count): void
    {
        $n = count($toBlocklist);
        if ($n === 0) {
            return;
        }
        if (!$apply) {
            for ($i = 0; $i < $n; $i++) {
                $count('would_blocklist_no_consent');
            }
            return;
        }
        $cap = self::blocklistCap();
        if ($n > $cap) {
            for ($i = 0; $i < $n; $i++) {
                $count('would_blocklist_no_consent');
            }
            $count('blocklist_cap_exceeded');
            $this->logger->warn("Reconcile: $n would be blocklisted for product $productId, over the cap of $cap; none applied");
            return;
        }

        $record = $this->db->prepare("
            INSERT INTO licence_reconcile_actions (product_id, listmonk_id, email, action, reason, created_at)
            VALUES (?, ?, ?, 'blocklisted', ?, ?)
        ");
        foreach ($toBlocklist as $b) {
            try {
                $this->listmonk->blocklistSubscriber($b['id']);
                $record->execute([$productId, $b['id'], $b['email'], $b['reason'], date('c')]);
                $count('blocklisted_no_consent');
            } catch (Exception $e) {
                $count('blocklist_failed');
                $this->logger->warn("Reconcile: blocklist failed for Listmonk subscriber {$b['id']}: " . $e->getMessage());
            }
        }
    }

    /**
     * Most blocklistings one nightly run may apply (LICENCE_BLOCKLIST_CAP, default 20)
     */
    public static function blocklistCap(): int
    {
        $cap = getenv('LICENCE_BLOCKLIST_CAP');
        return ($cap !== false && ctype_digit($cap)) ? (int)$cap : 20;
    }

    /**
     * Listmonk subscribers whose $column is in $values, grouped by that value
     */
    private function lookup(array $values, string $column, string $kind): array
    {
        $found = [];
        foreach (array_chunk(array_unique(array_map('strval', $values)), 200) as $chunk) {
            $in = implode(',', array_map(fn($v) => "'" . str_replace("'", "''", $v) . "'", $chunk));
            $result = $this->listmonk->querySubscribers("$column IN ($in)", 1, 1000);
            foreach ($result['data']['results'] ?? [] as $s) {
                $key = $kind === 'fid' ? (string)($s['attribs']['freemius_user_id'] ?? '') : strtolower($s['email']);
                $found[$key][] = $s;
            }
        }
        return $found;
    }

    private function guard(callable $write, string $ok, string $failed, callable $count): void
    {
        try {
            $write();
            $count($ok);
        } catch (Exception $e) {
            $count($failed);
            $this->logger->warn("Reconcile: $failed: " . $e->getMessage());
        }
    }
}
