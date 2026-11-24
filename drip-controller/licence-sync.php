#!/usr/bin/env php
<?php
/**
 * Licence Sync (FA-27)
 *
 * Nightly pass over each Freemius product: stores licences, subscriptions, payments,
 * trials, users (email and marketing consent) and installs in SQLite, rolls them up
 * into licence_history, snapshots the product's Listmonk list and matches it to
 * Freemius users, then reconciles active licence holders with Listmonk.
 *
 * Usage:
 *   php licence-sync.php                    # All Freemius products that have a token
 *   php licence-sync.php --product=1330     # One product
 *   php licence-sync.php --skip-fetch       # Reuse stored Freemius data (recompute, snapshot, reconcile)
 *   php licence-sync.php --apply            # Reconcile writes to Listmonk (otherwise report only; the nightly cron applies)
 *
 * Environment variables:
 *   FREEMIUS_TOKEN_{product_id}      - Product-scope Freemius API bearer token
 *   LICENCE_RECONCILE_APPLY=true     - Same as --apply; =false forces report only, even with --apply
 *   LICENCE_BLOCKLIST_CAP=20         - Over this many blocklistings in one run, none are applied
 *
 * Each Freemius collection is paged with a resumable cursor: a run that fails part
 * way resumes from its last stored page next time. Records that arrive while a run
 * is suspended can shift offsets; the next full run picks them up.
 */

define('LOG_DIR', '/var/log/drip');
define('DATA_DIR', '/data');
define('LOCK_FILE', LOG_DIR . '/licence-sync.lock');
define('USER_REFRESH_DAYS', 7);

require_once __DIR__ . '/src/Logger.php';
require_once __DIR__ . '/src/ListmonkNotFoundException.php';
require_once __DIR__ . '/src/ListmonkClient.php';
require_once __DIR__ . '/src/LicenceReconciler.php';
require_once __DIR__ . '/shared/SequenceDatabase.php';
require_once __DIR__ . '/shared/FreemiusClient.php';
require_once __DIR__ . '/shared/LicenceHistory.php';

$options = getopt('', ['product:', 'skip-fetch', 'apply']);
$onlyProduct = $options['product'] ?? null;
$skipFetch = isset($options['skip-fetch']);
$apply = (isset($options['apply']) || getenv('LICENCE_RECONCILE_APPLY') === 'true')
    && getenv('LICENCE_RECONCILE_APPLY') !== 'false';

$logger = new Logger(LOG_DIR, getenv('LOG_LEVEL') ?: 'info');

$lock = fopen(LOCK_FILE, 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    $logger->warn('Licence sync already running, exiting');
    exit(0);
}

$db = new SequenceDatabase(DATA_DIR);
$history = new LicenceHistory($db);
$listmonk = new ListmonkClient();
$reconciler = new LicenceReconciler($db, $listmonk, $logger);

$products = array_filter($db->getProducts(), function ($p) use ($onlyProduct) {
    return ($p['type'] ?? 'freemius') === 'freemius' && ($onlyProduct === null || (string)$p['id'] === (string)$onlyProduct);
});

$failed = false;
foreach ($products as $product) {
    $productId = (string)$product['id'];
    if (!FreemiusClient::hasToken($productId)) {
        $logger->info("Licence sync: product $productId skipped, FREEMIUS_TOKEN_$productId not set");
        continue;
    }

    try {
        $totals = syncProduct($productId, $product, $history, $listmonk, $reconciler, $logger, $skipFetch, $apply);
        $logger->info("Licence sync: product $productId done " . json_encode($totals));
    } catch (Throwable $e) {
        $failed = true;
        $logger->error("Licence sync: product $productId failed: " . $e->getMessage());
    }
}

flock($lock, LOCK_UN);
exit($failed ? 1 : 0);

function syncProduct(string $productId, array $product, LicenceHistory $history, ListmonkClient $listmonk,
                     LicenceReconciler $reconciler, Logger $logger, bool $skipFetch, bool $apply): array
{
    $totals = [];
    $freemius = new FreemiusClient($productId);

    if (!$skipFetch) {
        foreach ($freemius->getPlans() as $plan) {
            $history->upsertPlan($productId, $plan);
        }

        $collections = [
            'licenses' => ['filter' => 'all'],
            'subscriptions' => [],
            'payments' => [],
            'trials' => [],
            'users' => ['fields' => 'id,email,first,last,is_marketing_allowed'],
            'installs' => ['filter' => 'all', 'fields' => 'id,user_id,is_active,is_uninstalled,is_premium,version,last_seen_at,created'],
        ];
        foreach ($collections as $collection => $params) {
            $totals[$collection] = fetchCollection($productId, $collection, $params, $freemius, $history, $logger);
        }
    }

    $totals['users_recomputed'] = $history->recomputeProduct($productId);

    // Licence holders missing from the users collection (e.g. deleted), refreshed weekly
    $refreshed = 0;
    foreach ($history->usersNeedingRefresh($productId, USER_REFRESH_DAYS) as $userId) {
        try {
            $history->upsertUser($freemius->getUser($userId));
            $refreshed++;
        } catch (RuntimeException $e) {
            $logger->warn("Licence sync: user refresh failed for Freemius user $userId: " . $e->getMessage());
        }
    }
    $totals['users_refreshed'] = $refreshed;

    $listId = isset($product['list_id']) ? (int)$product['list_id'] : 0;
    if ($listId > 0) {
        $totals['list_members'] = snapshotList($productId, $listId, $listmonk, $history);
        $totals['reconcile'] = $reconciler->reconcile($productId, $listId, $apply);
        $totals['reconcile_mode'] = $apply ? 'apply' : 'report';
    }

    $run = $history->startRun($productId, 'nightly');
    $history->finishRun((int)$run['id'], 'done', $totals);
    return $totals;
}

/**
 * Page one Freemius collection into SQLite, committing and recording the cursor per page
 */
function fetchCollection(string $productId, string $collection, array $params, FreemiusClient $freemius,
                         LicenceHistory $history, Logger $logger): int
{
    $upsert = [
        'licenses' => fn($r) => $history->upsertLicense($productId, $r),
        'subscriptions' => fn($r) => $history->upsertSubscription($productId, $r),
        'payments' => fn($r) => $history->upsertPayment($productId, $r),
        'trials' => fn($r) => $history->upsertTrial($productId, $r),
        'users' => fn($r) => $history->upsertUser($r),
        'installs' => fn($r) => $history->upsertInstall($productId, $r),
    ][$collection];

    $run = $history->startRun($productId, $collection);
    $offset = (int)$run['cursor_offset'];
    if ($run['resumed']) {
        $logger->info("Licence sync: resuming $collection for product $productId at offset $offset");
    }

    $stored = 0;
    try {
        while (true) {
            $records = $freemius->page($collection, $offset, $params);
            if (!$records) {
                break;
            }
            $history->transaction(function () use ($records, $upsert) {
                foreach ($records as $record) {
                    $upsert($record);
                }
            });
            $stored += count($records);
            $offset += FreemiusClient::PAGE_SIZE;
            $history->advanceRun((int)$run['id'], $offset);
        }
    } catch (Throwable $e) {
        $history->finishRun((int)$run['id'], 'failed', ['offset' => $offset, 'stored' => $stored]);
        throw $e;
    }

    $history->finishRun((int)$run['id'], 'done', ['stored' => $stored]);
    return $stored;
}

/**
 * Store who is on the product list, with their Listmonk status, for segment counts
 */
function snapshotList(string $productId, int $listId, ListmonkClient $listmonk, LicenceHistory $history): int
{
    $members = [];
    $page = 1;
    do {
        $data = $listmonk->getListMembersPage($listId, $page, 1000);
        foreach ($data['results'] ?? [] as $s) {
            $listStatus = null;
            foreach ($s['lists'] ?? [] as $l) {
                if ((int)$l['id'] === $listId) {
                    $listStatus = $l['subscription_status'];
                }
            }
            $fid = $s['attribs']['freemius_user_id'] ?? null;
            $marketing = $s['attribs']['marketing_allowed'] ?? null;
            $members[] = [
                'listmonk_id' => (int)$s['id'],
                'email' => $s['email'] ?? null,
                'freemius_user_id' => ($fid === null || $fid === '') ? null : (int)$fid,
                'subscriber_status' => $s['status'],
                'list_status' => $listStatus,
                'marketing_allowed' => $marketing === null ? null : (int)($marketing === true || $marketing === 'true'),
            ];
        }
        $page++;
    } while (count($members) < (int)($data['total'] ?? 0) && !empty($data['results']));

    $history->replaceListSnapshot($productId, $members);
    return count($members);
}
