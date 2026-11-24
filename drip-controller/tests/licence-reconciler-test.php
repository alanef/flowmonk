<?php
/**
 * LicenceReconciler guard tests (FA-27). No Listmonk or Freemius needed: a fake client
 * records every write. Fixture identities only (holderN@example.test).
 *
 *   php drip-controller/tests/licence-reconciler-test.php
 */

require_once __DIR__ . '/../src/Logger.php';
require_once __DIR__ . '/../src/ListmonkNotFoundException.php';
require_once __DIR__ . '/../src/ListmonkClient.php';
require_once __DIR__ . '/../src/LicenceReconciler.php';
require_once __DIR__ . '/../../shared/src/SequenceDatabase.php';

class FakeListmonk extends ListmonkClient
{
    public array $subs = [];
    public array $writes = [];

    public function __construct() {}
    public function getLists(): array { return [['id' => 3, 'optin' => 'single']]; }
    public function querySubscribers(string $query, int $page = 1, int $perPage = 100): array
    {
        $out = [];
        foreach ($this->subs as $s) {
            $key = str_contains($query, 'freemius_user_id') ? (string)($s['attribs']['freemius_user_id'] ?? '') : strtolower($s['email']);
            if ($key !== '' && str_contains($query, "'" . $key . "'")) {
                $out[] = $s;
            }
        }
        return ['data' => ['results' => $out]];
    }
    public function blocklistSubscriber(int $id): bool { $this->writes[] = ['blocklist', $id]; return true; }
    public function createSubscriber(string $email, string $name, array $attribs, array $listIds): array { $this->writes[] = ['create', $email]; return []; }
    public function updateSubscriber(int $id, array $attribs): bool { $this->writes[] = ['update', $id]; return true; }
    public function addSubscribersToList(array $subscriberIds, int $listId): array { $this->writes[] = ['add_to_list', $subscriberIds]; return []; }
    public function deleteSubscriber(int $subscriberId): bool { $this->writes[] = ['delete', $subscriberId]; return true; }
}

$failures = 0;
function check(string $name, bool $ok): void
{
    global $failures;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n";
    if (!$ok) $failures++;
}

/**
 * $noConsent holders on list 3 with consent false, plus fixed extras: one consenting
 * holder on the list, one blocklisted holder without consent, one unsubscribed holder
 * without consent.
 */
function scenario(int $noConsent): array
{
    $dir = sys_get_temp_dir() . '/fa27-test-' . bin2hex(random_bytes(4));
    $db = new SequenceDatabase($dir);
    $pdo = $db->getPdo();
    $fake = new FakeListmonk();
    $add = function (int $fid, ?int $consent, string $status = 'enabled', string $listStatus = 'confirmed') use ($pdo, $fake) {
        $email = "holder$fid@example.test";
        $pdo->prepare("INSERT INTO licence_history (freemius_user_id, product_id, status) VALUES (?, '1330', 'active')")->execute([$fid]);
        $pdo->prepare("INSERT INTO freemius_users (freemius_user_id, email, is_marketing_allowed) VALUES (?, ?, ?)")->execute([$fid, $email, $consent]);
        $fake->subs[] = ['id' => 1000 + $fid, 'email' => $email, 'status' => $status,
            'attribs' => ['freemius_user_id' => (string)$fid], 'lists' => [['id' => 3, 'subscription_status' => $listStatus]]];
    };
    for ($i = 1; $i <= $noConsent; $i++) $add($i, 0);
    $add(500, 1);
    $add(501, 0, 'blocklisted');
    $add(502, 0, 'enabled', 'unsubscribed');
    return [$db, $pdo, $fake, $dir];
}

function blocklisted(FakeListmonk $f): array
{
    return array_map(fn($w) => $w[1], array_values(array_filter($f->writes, fn($w) => $w[0] === 'blocklist')));
}

$logger = new Logger(sys_get_temp_dir() . '/fa27-test-logs', 'error');

// 1. Under the cap with apply: exactly the no-consent members are blocklisted and recorded
[$db, $pdo, $fake] = scenario(12);
$counts = (new LicenceReconciler($db, $fake, $logger))->reconcile('1330', 3, true);
$ids = blocklisted($fake);
sort($ids);
check('12 under the cap: 12 blocklisted', ($counts['blocklisted_no_consent'] ?? 0) === 12 && count($ids) === 12);
check('only no-consent holders blocklisted', $ids === range(1001, 1012));
check('consenting, blocklisted and unsubscribed holders untouched', !array_intersect($ids, [1500, 1501, 1502]));
check('no deletes, unsubscribes or other writes', count($fake->writes) === 12);
$rows = $pdo->query("SELECT listmonk_id, email, action, reason FROM licence_reconcile_actions ORDER BY listmonk_id")->fetchAll(PDO::FETCH_ASSOC);
check('each blocklisting recorded with reason', count($rows) === 12 && $rows[0]['email'] === 'holder1@example.test'
    && $rows[0]['action'] === 'blocklisted' && $rows[0]['reason'] === 'freemius_consent_false');

// 2. Exactly at the cap: applied
[$db, , $fake] = scenario(20);
(new LicenceReconciler($db, $fake, $logger))->reconcile('1330', 3, true);
check('20 at the cap: all 20 applied', count(blocklisted($fake)) === 20);

// 3. Over the cap: none applied, report only
[$db, $pdo, $fake] = scenario(21);
$counts = (new LicenceReconciler($db, $fake, $logger))->reconcile('1330', 3, true);
check('21 over the cap: none applied', blocklisted($fake) === [] && $fake->writes === []);
check('over the cap reported', ($counts['blocklist_cap_exceeded'] ?? 0) === 1 && ($counts['would_blocklist_no_consent'] ?? 0) === 21
    && !isset($counts['blocklisted_no_consent']));
check('over the cap: nothing recorded', (int)$pdo->query("SELECT COUNT(*) FROM licence_reconcile_actions")->fetchColumn() === 0);

// 4. Without apply: nothing written
[$db, , $fake] = scenario(5);
$counts = (new LicenceReconciler($db, $fake, $logger))->reconcile('1330', 3, false);
check('report only writes nothing', $fake->writes === [] && ($counts['would_blocklist_no_consent'] ?? 0) === 5);

// 5. Cap from env
putenv('LICENCE_BLOCKLIST_CAP=3');
[$db, , $fake] = scenario(4);
(new LicenceReconciler($db, $fake, $logger))->reconcile('1330', 3, true);
check('LICENCE_BLOCKLIST_CAP=3 stops 4', blocklisted($fake) === []);
putenv('LICENCE_BLOCKLIST_CAP');

echo $failures ? "\n$failures failed\n" : "\nAll passed\n";
exit($failures ? 1 : 0);
