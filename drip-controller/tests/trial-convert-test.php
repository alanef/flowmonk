<?php
/**
 * One-off trial clean-up tests (FA-30, trial-convert.php): payers left on the trial
 * path move to premium; other trial rows are re-anchored on the trial start.
 * Report mode changes nothing. Fixture identities only.
 *
 *   php drip-controller/tests/trial-convert-test.php
 */

$app = sys_get_temp_dir() . '/fa30c-test-app-' . bin2hex(random_bytes(4));
mkdir("$app/src", 0755, true);
mkdir("$app/shared", 0755, true);
foreach (glob(__DIR__ . '/../src/*.php') as $f) copy($f, "$app/src/" . basename($f));
foreach (glob(__DIR__ . '/../../shared/src/*.php') as $f) copy($f, "$app/shared/" . basename($f));
require_once "$app/src/Logger.php";
require_once "$app/shared/SequenceDatabase.php";
require_once "$app/src/SequenceManager.php";
require_once "$app/src/TrialConvert.php";

$failures = 0;
function check(string $name, bool $ok): void
{
    global $failures;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n";
    if (!$ok) $failures++;
}

$sequences = ['5065' => [
    'trial' => [
        ['stage' => 'trial_1', 'template_id' => 11, 'delay_days' => 0, 'subject' => 'T1'],
        ['stage' => 'trial_2', 'template_id' => 12, 'delay_days' => 3, 'subject' => 'T2'],
        ['stage' => 'trial_3', 'template_id' => 13, 'delay_days' => 11, 'subject' => 'T3'],
        ['stage' => 'trial_4', 'template_id' => 14, 'delay_days' => 13, 'subject' => 'T4'],
        ['stage' => 'trial_5', 'template_id' => 15, 'delay_days' => 3, 'subject' => 'T5'],
    ],
    'premium' => [
        ['stage' => 'premium_1', 'template_id' => 21, 'delay_days' => 0, 'subject' => 'P1'],
    ],
]];

function ago(string $s): string
{
    return (new DateTime('now', new DateTimeZone('UTC')))->modify(preg_replace('/(\d+)/', '-$1', $s))->format('Y-m-d\TH:i:s\Z');
}

$db = new SequenceDatabase(sys_get_temp_dir() . '/fa30c-test-' . bin2hex(random_bytes(4)));
$pdo = $db->getPdo();
$fid = 500;
function add(string $email, string $status, string $stage, ?string $started, ?string $next, ?string $licence = null, ?string $paidAgo = null): void
{
    global $db, $pdo, $fid;
    static $n = 0;
    $sub = $db->getOrCreateSubscriber($email, 4000 + (++$n));
    $db->initializeDrip((int)$sub['id'], '5065', $status, $stage, $next);
    $pdo->prepare("UPDATE subscriber_drips SET started_at = ? WHERE subscriber_id = ?")->execute([$started, $sub['id']]);
    if ($licence) {
        $fid++;
        $pdo->prepare("INSERT INTO freemius_users (freemius_user_id, email) VALUES (?, ?)")->execute([$fid, $email]);
        $pdo->prepare("INSERT INTO licence_history (freemius_user_id, product_id, status, last_payment_at) VALUES (?, '5065', ?, ?)")
            ->execute([$fid, $licence, $paidAgo ? ago($paidAgo) : null]);
    }
}
function row(string $email): array
{
    global $pdo;
    $st = $pdo->prepare("SELECT d.status, d.stage, d.next_send FROM subscriber_drips d JOIN subscribers s ON s.id = d.subscriber_id WHERE s.email = ?");
    $st->execute([$email]);
    return $st->fetch(PDO::FETCH_ASSOC);
}
function snapshot(): string
{
    global $pdo;
    return json_encode($pdo->query("SELECT subscriber_id, status, stage, next_send, started_at FROM subscriber_drips ORDER BY id")->fetchAll(PDO::FETCH_ASSOC));
}

add('paid-recent@example.test', 'trial', 'trial_4', ago('20 days'), ago('-24 days'), 'active', '3 days');
add('paid-old@example.test', 'trial', 'complete', ago('120 days'), null, 'active', '90 days');
add('paid-expired-stage@example.test', 'trial', 'expired', ago('60 days'), null, 'active', '40 days');
add('paid-stopped@example.test', 'trial', 'stopped', ago('60 days'), null, 'active', '40 days');
add('lapsed@example.test', 'trial', 'trial_3', ago('10 days'), ago('-30 days'), 'expired', '400 days');
add('stale@example.test', 'trial', 'trial_3', ago('20 days'), ago('-24 days'));
add('gone@example.test', 'trial', 'trial_5', ago('60 days'), ago('-14 days'));
add('free@example.test', 'free', 'free_1', ago('20 days'), ago('-1 day'));

$logger = new Logger(sys_get_temp_dir() . '/fa30c-test-logs', 'error');
$convert = new TrialConvert($db, new SequenceManager($sequences), $logger);

// Report mode
$before = snapshot();
$r = $convert->run(false);
check('report mode changes nothing', snapshot() === $before);
check('report counts recent and older converters', ($r['converted_to_premium_1'] ?? 0) === 1 && ($r['converted_no_email'] ?? 0) === 2);
check('report counts re-anchoring', ($r['reanchored'] ?? 0) === 1 && ($r['trial_skipped'] ?? 0) === 1 && ($r['trial_expired'] ?? 0) === 1);

// Apply
$r = $convert->run(true);
$p = row('paid-recent@example.test');
check('payer within 14 days moves to premium_1, due now', $p['status'] === 'premium' && $p['stage'] === 'premium_1'
    && abs((new DateTime($p['next_send']))->getTimestamp() - time()) < 3600);
$o = row('paid-old@example.test');
check('older payer moves to premium with no catch-up email', $o['status'] === 'premium' && $o['stage'] === 'complete' && $o['next_send'] === null);
check('payer whose trial expired is moved too', row('paid-expired-stage@example.test')['status'] === 'premium');
check('stopped (unsubscribed) row is never touched', row('paid-stopped@example.test') === ['status' => 'trial', 'stage' => 'stopped', 'next_send' => null]);
$l = row('lapsed@example.test');
check('lapsed licence stays on trial, re-anchored to day 14',
    $l['stage'] === 'trial_3' && abs((new DateTime($l['next_send']))->getTimestamp() - (new DateTime(ago('10 days')))->modify('+14 days')->getTimestamp()) < 3600);
check('stale trial step skips forward to trial_4', row('stale@example.test')['stage'] === 'trial_4');
check('trial with nothing left ahead expires', row('gone@example.test') === ['status' => 'trial', 'stage' => 'expired', 'next_send' => null]);
check('free rows are untouched', row('free@example.test')['stage'] === 'free_1');
$again = snapshot();
$convert->run(true);
check('a second apply changes nothing', snapshot() === $again);

exec('rm -rf ' . escapeshellarg(sys_get_temp_dir()) . '/fa30c-test-*');
echo $failures ? "\n$failures failed\n" : "\nAll passed\n";
exit($failures ? 1 : 0);
