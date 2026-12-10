<?php
/**
 * Webhook trial status tests (FA-30): event names, licence-based status, and no
 * restart of a sequence when an event doesn't change the status.
 *
 *   php drip-controller/tests/webhook-trial-status-test.php
 */

require_once __DIR__ . '/../../shared/src/LogRef.php';
require_once __DIR__ . '/../../campaign-list-builder/src/WebhookHandler.php';

$failures = 0;
function check(string $name, bool $ok): void
{
    global $failures;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n";
    if (!$ok) $failures++;
}

$trialInstall = ['trial_plan_id' => 42, 'is_premium' => true, 'license_id' => 7];
$premiumInstall = ['is_premium' => true, 'license_id' => 7];

// Status: an active licence in licence_history wins over the install's trial flag
check('trial install with an active licence is premium', WebhookHandler::resolveStatus($trialInstall, 'active') === 'premium');
check('trial install with no licence history is trial', WebhookHandler::resolveStatus($trialInstall, null) === 'trial');
check('trial install with an expired licence is trial', WebhookHandler::resolveStatus($trialInstall, 'expired') === 'trial');
check('premium install is premium', WebhookHandler::resolveStatus($premiumInstall, null) === 'premium');
check('plain install is free', WebhookHandler::resolveStatus([], null) === 'free');

// Events that can change the status
foreach (['install.trial.started', 'install.trial_started', 'payment.created', 'license.extended', 'license.created'] as $e) {
    check("$e is a status event", WebhookHandler::isStatusChangeEvent($e));
}
check('install.updated is not a status event', !WebhookHandler::isStatusChangeEvent('install.updated'));

// When to (re)start a sequence
check('trial starts for a free subscriber', WebhookHandler::decideDripInit('install.trial.started', 'trial', 'free'));
check('payment during a trial moves to premium', WebhookHandler::decideDripInit('payment.created', 'premium', 'trial'));
check('licence event mid-trial does not restart the trial', !WebhookHandler::decideDripInit('license.created', 'trial', 'trial'));
check('licence extension for a premium drip does not restart it', !WebhookHandler::decideDripInit('license.extended', 'premium', 'premium'));
check('status event with no drip yet starts one', WebhookHandler::decideDripInit('license.created', 'trial', null));
check('install.installed still starts a sequence', WebhookHandler::decideDripInit('install.installed', 'free', 'free'));
check('install.updated starts nothing', !WebhookHandler::decideDripInit('install.updated', 'premium', 'trial'));

// End to end through transformPayload and processSubscriber, with a fake Listmonk
// and a temp SQLite DB, so the wiring is tested and not just the static rules
require_once __DIR__ . '/../../campaign-list-builder/src/Listmonk.php';
require_once __DIR__ . '/../../shared/src/SequenceDatabase.php';

class FakeWebhookListmonk extends Listmonk
{
    public function __construct() {}
    public function findSubscriberByEmail(string $email): ?array { return null; }
    public function createSubscriber(string $email, string $name = '', array $attribs = [], array $listIds = [], string $status = 'enabled'): array
    {
        static $id = 900;
        return ['id' => ++$id];
    }
}

$dir = sys_get_temp_dir() . '/fa30w-test-' . bin2hex(random_bytes(4));
$db = new SequenceDatabase($dir);
$pdo = $db->getPdo();
$handler = new WebhookHandler($db, new FakeWebhookListmonk());
$transform = (new ReflectionClass($handler))->getMethod('transformPayload');
$transform->setAccessible(true);
$process = (new ReflectionClass($handler))->getMethod('processSubscriber');
$process->setAccessible(true);

function deliver(string $type, int $userId, string $email, array $install): void
{
    global $handler, $transform, $process;
    $data = ['type' => $type, 'objects' => ['user' => ['id' => $userId, 'email' => $email, 'is_marketing_allowed' => true], 'install' => $install]];
    $process->invoke($handler, $transform->invoke($handler, $data, '5065'), '5065', $type);
}
function dripOf(string $email): ?array
{
    global $pdo;
    $st = $pdo->prepare("SELECT d.status, d.stage, d.started_at FROM subscriber_drips d JOIN subscribers s ON s.id = d.subscriber_id WHERE s.email = ? AND d.product_id = '5065'");
    $st->execute([$email]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}
function setDrip(string $email, string $stage, string $startedAt): void
{
    global $pdo;
    $pdo->prepare("UPDATE subscriber_drips SET stage = ?, started_at = ? WHERE subscriber_id = (SELECT id FROM subscribers WHERE email = ?)")
        ->execute([$stage, $startedAt, $email]);
}

$old = '2026-11-01T00:00:00Z';
deliver('install.trial.started', 701, 'trialler@example.test', $trialInstall);
$d = dripOf('trialler@example.test');
check('webhook: install.trial.started starts the trial sequence', $d && $d['status'] === 'trial' && $d['stage'] === 'trial_1');
setDrip('trialler@example.test', 'trial_3', $old);
deliver('license.created', 701, 'trialler@example.test', $trialInstall);
$d = dripOf('trialler@example.test');
check('webhook: licence event mid-trial leaves the trial where it was', $d['stage'] === 'trial_3' && $d['started_at'] === $old);
$pdo->prepare("INSERT INTO licence_history (freemius_user_id, product_id, status) VALUES (701, '5065', 'active')")->execute();
deliver('payment.created', 701, 'trialler@example.test', $trialInstall);
$d = dripOf('trialler@example.test');
check('webhook: payment with an active licence moves the drip to premium_1', $d['status'] === 'premium' && $d['stage'] === 'premium_1');
setDrip('trialler@example.test', 'premium_2', $old);
deliver('license.extended', 701, 'trialler@example.test', $trialInstall);
check('webhook: licence extension for a premium drip does not restart it', dripOf('trialler@example.test')['stage'] === 'premium_2');

exec('rm -rf ' . escapeshellarg($dir));
echo $failures ? "\n$failures failed\n" : "\nAll passed\n";
exit($failures ? 1 : 0);
