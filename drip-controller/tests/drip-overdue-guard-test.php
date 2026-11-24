<?php
/**
 * Drip overdue guard tests (FA-28). No Listmonk needed: a fake client records every send.
 * Fixture identities only (dripN@example.test).
 *
 *   php drip-controller/tests/drip-overdue-guard-test.php
 */

// The classes expect the container layout (/app/src next to /app/shared), so mirror it
$app = sys_get_temp_dir() . '/fa28-test-app-' . bin2hex(random_bytes(4));
mkdir("$app/src", 0755, true);
mkdir("$app/shared", 0755, true);
foreach (glob(__DIR__ . '/../src/*.php') as $f) copy($f, "$app/src/" . basename($f));
foreach (glob(__DIR__ . '/../../shared/src/*.php') as $f) copy($f, "$app/shared/" . basename($f));
require_once "$app/src/Logger.php";
require_once "$app/src/ListmonkNotFoundException.php";
require_once "$app/src/ListmonkClient.php";
require_once "$app/shared/SequenceDatabase.php";
require_once "$app/src/SequenceManager.php";
require_once "$app/src/DripProcessor.php";

class FakeDripListmonk extends ListmonkClient
{
    public array $sent = [];
    public function __construct() {}
    public function getSubscriber(int $id): array
    {
        return ['data' => ['status' => 'enabled', 'attribs' => ['marketing_allowed' => true],
            'lists' => [['id' => 3, 'subscription_status' => 'confirmed']]]];
    }
    public function isDoubleOptIn(int $listId): bool { return false; }
    public function sendTx(string $email, int $templateId, array $data = []): bool { $this->sent[] = $email; return true; }
    public function delay(int $milliseconds = 100): void {}
}

$failures = 0;
function check(string $name, bool $ok): void
{
    global $failures;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n";
    if (!$ok) $failures++;
}

$sequences = ['1330' => ['free' => [
    ['stage' => 'free_1', 'template_id' => 1, 'delay_days' => 0, 'subject' => 'One'],
    ['stage' => 'free_2', 'template_id' => 2, 'delay_days' => 3, 'subject' => 'Two'],
]]];
$logger = new Logger(sys_get_temp_dir() . '/fa28-test-logs', 'error');

/** One drip per entry in $daysOverdue, each due that many days ago */
function setup(array $daysOverdue): array
{
    $db = new SequenceDatabase(sys_get_temp_dir() . '/fa28-test-' . bin2hex(random_bytes(4)));
    foreach ($daysOverdue as $i => $days) {
        $sub = $db->getOrCreateSubscriber("drip$i@example.test", 2000 + $i);
        $due = (new DateTime('now', new DateTimeZone('UTC')))->modify("-$days days")->modify('-1 minute')->format('Y-m-d\TH:i:s\Z');
        $db->initializeDrip((int)$sub['id'], '1330', 'free', 'free_1', $due);
    }
    return [$db, $db->getPdo()];
}

function run(SequenceDatabase $db, FakeDripListmonk $fake, bool $dryRun = false): array
{
    global $sequences, $logger;
    return (new DripProcessor($fake, new SequenceManager($sequences, ['1330' => 3]), $db, $logger, $dryRun))->processDueDrips();
}

function stage(PDO $pdo, string $email): array
{
    $st = $pdo->prepare("SELECT d.stage, d.next_send FROM subscriber_drips d JOIN subscribers s ON s.id = d.subscriber_id WHERE s.email = ?");
    $st->execute([$email]);
    return $st->fetch(PDO::FETCH_ASSOC);
}

// 1. 400 days overdue: nothing sent, expired
[$db, $pdo] = setup([400]);
$fake = new FakeDripListmonk();
$r = run($db, $fake);
check('400 days overdue sends nothing', $fake->sent === []);
$row = stage($pdo, 'drip0@example.test');
check('400 days overdue becomes expired with no next send', $row['stage'] === 'expired' && $row['next_send'] === null);
check('expired is counted', ($r['expired'] ?? 0) === 1 && $r['sent'] === 0);
run($db, $fake);
check('expired row stays unsent across a second run', $fake->sent === [] && stage($pdo, 'drip0@example.test')['stage'] === 'expired');

// 2. Within the limit still sends; just over the limit expires
[$db, $pdo] = setup([0, 13, 15]);
$fake = new FakeDripListmonk();
$r = run($db, $fake);
sort($fake->sent);
check('0 and 13 days overdue send', $fake->sent === ['drip0@example.test', 'drip1@example.test']);
check('15 days overdue expires', stage($pdo, 'drip2@example.test')['stage'] === 'expired' && ($r['expired'] ?? 0) === 1);
check('sent rows advance normally', stage($pdo, 'drip1@example.test')['stage'] === 'free_2');

// 3. Cap per run
[$db, $pdo] = setup(array_fill(0, 60, 1));
$fake = new FakeDripListmonk();
$r = run($db, $fake);
check('60 due: 50 sent this run', count($fake->sent) === 50 && $r['sent'] === 50);
check('10 deferred and counted', ($r['deferred'] ?? 0) === 10);
$left = (int)$pdo->query("SELECT COUNT(*) FROM subscriber_drips WHERE stage = 'free_1'")->fetchColumn();
check('deferred rows stay due', $left === 10);
$fake2 = new FakeDripListmonk();
run($db, $fake2);
check('deferred rows send on the next run', count($fake2->sent) === 10);

// 4. Env overrides
putenv('DRIP_MAX_OVERDUE_DAYS=2');
putenv('DRIP_MAX_SENDS_PER_RUN=1');
[$db, $pdo] = setup([1, 1, 3]);
$fake = new FakeDripListmonk();
$r = run($db, $fake);
check('env limits: 1 sent, 1 deferred, 1 expired', count($fake->sent) === 1 && ($r['deferred'] ?? 0) === 1 && ($r['expired'] ?? 0) === 1);
putenv('DRIP_MAX_OVERDUE_DAYS');
putenv('DRIP_MAX_SENDS_PER_RUN');

// 5. Dry run changes nothing
[$db, $pdo] = setup([400, 1]);
$fake = new FakeDripListmonk();
$r = run($db, $fake, true);
check('dry run sends nothing', $fake->sent === []);
check('dry run leaves the overdue row as it was', stage($pdo, 'drip0@example.test')['stage'] === 'free_1');
check('dry run still reports what would expire', ($r['expired'] ?? 0) === 1);

exec('rm -rf ' . escapeshellarg(sys_get_temp_dir()) . '/fa28-test-*');
echo $failures ? "\n$failures failed\n" : "\nAll passed\n";
exit($failures ? 1 : 0);
