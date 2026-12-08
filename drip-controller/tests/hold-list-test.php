<?php
/**
 * Hold list tests (FA-31): FLOWMONK_HOLD keeps named domains and addresses out of
 * Listmonk and every send. Fake Listmonk clients, temp SQLite, fixture identities only.
 *
 *   php drip-controller/tests/hold-list-test.php
 */

$app = sys_get_temp_dir() . '/fa31-test-app-' . bin2hex(random_bytes(4));
mkdir("$app/src", 0755, true);
mkdir("$app/shared", 0755, true);
foreach (glob(__DIR__ . '/../src/*.php') as $f) copy($f, "$app/src/" . basename($f));
foreach (glob(__DIR__ . '/../../shared/src/*.php') as $f) copy($f, "$app/shared/" . basename($f));
require_once "$app/shared/HoldList.php";
require_once "$app/src/Logger.php";
require_once "$app/src/ListmonkNotFoundException.php";
require_once "$app/src/ListmonkClient.php";
require_once "$app/shared/SequenceDatabase.php";
require_once "$app/src/SequenceManager.php";
require_once "$app/src/DripProcessor.php";
require_once "$app/src/DunningProcessor.php";

$failures = 0;
function check(string $name, bool $ok): void
{
    global $failures;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n";
    if (!$ok) $failures++;
}

// 1. Matching
$h = new HoldList(" Held.Example.test, one@Other.example.test\n@third.example.test ");
check('domain matches, any case', $h->matches('Someone@HELD.example.test'));
check('subdomain of a held domain matches', $h->matches('a@mail.held.example.test'));
check('look-alike domain does not match', !$h->matches('a@notheld.example.test'));
check('parent of a held domain does not match', !$h->matches('a@example.test'));
check('held address matches exactly, any case', $h->matches('ONE@other.example.test'));
check('other address at that domain does not match', !$h->matches('two@other.example.test'));
check('leading @ is read as a domain', $h->matches('x@third.example.test'));
check('empty spec holds nothing', (new HoldList(''))->isEmpty() && !(new HoldList(null))->matches('a@held.example.test'));
check('domainOf gives the domain only', HoldList::domainOf('One@Held.Example.test') === 'held.example.test');
putenv('FLOWMONK_HOLD');
check('unset env holds nothing', HoldList::fromEnv()->isEmpty());

// 2. Drips: an existing row for a held address is stopped and never sent
class FakeHoldListmonk extends ListmonkClient
{
    public array $sent = [];
    public array $calls = [];
    public array $unconfirmed = [];
    public function __construct() {}
    public function getSubscriber(int $id): array
    {
        $this->calls[] = "get#$id";
        return ['data' => ['status' => 'enabled', 'attribs' => ['marketing_allowed' => true],
            'lists' => [['id' => 7, 'subscription_status' => 'unconfirmed']]]];
    }
    public function isDoubleOptIn(int $listId): bool { return false; }
    public function sendTx(string $email, int $templateId, array $data = []): bool { $this->sent[] = "$email#$templateId"; return true; }
    public function resendOptinConfirmation(int $subscriberId): bool { $this->sent[] = "optin#$subscriberId"; return true; }
    public function getLists(): array { return [['id' => 7, 'optin' => 'double']]; }
    public function getConfirmedSubscribersForLists(array $listIds): array { return []; }
    public function getUnconfirmedSubscribersForLists(array $listIds): array { return $this->unconfirmed; }
    public function delay(int $milliseconds = 100): void {}
}

$sequences = ['5065' => ['trial' => [
    ['stage' => 'trial_1', 'template_id' => 11, 'delay_days' => 0, 'subject' => 'T1'],
    ['stage' => 'trial_2', 'template_id' => 12, 'delay_days' => 3, 'subject' => 'T2'],
]]];
$dir = sys_get_temp_dir() . '/fa31-test-db-' . bin2hex(random_bytes(4));
$db = new SequenceDatabase($dir);
$pdo = new PDO("sqlite:$dir/drip-config.db");
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$logDir = sys_get_temp_dir() . '/fa31-test-logs-' . bin2hex(random_bytes(4));
$logger = new Logger($logDir, 'debug');
$now = gmdate('Y-m-d\TH:i:s\Z', time() - 60);

$n = 0;
function addDrip(string $email): int
{
    global $db, $now, $n;
    $sub = $db->getOrCreateSubscriber($email, 3000 + (++$n));
    $db->initializeDrip((int)$sub['id'], '5065', 'trial', 'trial_1', $now);
    return (int)$sub['id'];
}
function drip(string $email): array
{
    global $pdo;
    $st = $pdo->prepare("SELECT d.stage, d.next_send FROM subscriber_drips d JOIN subscribers s ON s.id = d.subscriber_id WHERE s.email = ?");
    $st->execute([$email]);
    return $st->fetch(PDO::FETCH_ASSOC);
}
function runDrips(FakeHoldListmonk $fake, bool $dryRun): array
{
    global $sequences, $db, $logger;
    return (new DripProcessor($fake, new SequenceManager($sequences, ['5065' => 7]), $db, $logger, $dryRun))->processDueDrips();
}

addDrip('prober@held.example.test');
addDrip('customer@example.test');

putenv('FLOWMONK_HOLD=held.example.test');
$fake = new FakeHoldListmonk();
runDrips($fake, true);
check('dry run: held row reported, not changed, nothing sent to it',
    drip('prober@held.example.test')['stage'] === 'trial_1' && !in_array('prober@held.example.test#11', $fake->sent, true));
check('dry run sends nothing at all', $fake->sent === []);

$fake = new FakeHoldListmonk();
runDrips($fake, false);
$p = drip('prober@held.example.test');
check('held row is stopped with no next send', $p['stage'] === 'stopped' && $p['next_send'] === null);
check('nothing is sent to the held address', !in_array('prober@held.example.test#11', $fake->sent, true));
check('a held row never reaches Listmonk', !in_array('get#3001', $fake->calls, true));
check('the customer is still sent trial_1', in_array('customer@example.test#11', $fake->sent, true));
$log = implode('', array_map('file_get_contents', glob("$logDir/*")));
check('drip logs carry the held domain, never the address',
    str_contains($log, 'held.example.test') && !str_contains($log, 'prober@held.example.test'));

putenv('FLOWMONK_HOLD');
addDrip('later@held.example.test');
$fake = new FakeHoldListmonk();
runDrips($fake, false);
check('with the hold unset, the same domain is sent as before', in_array('later@held.example.test#11', $fake->sent, true));

// 3. Dunning: no reminder to a held address; quiet until the normal day-21 expiry
putenv('FLOWMONK_HOLD=held.example.test');
$heldSub = $db->getOrCreateSubscriber('doi@held.example.test', 4101);
$custSub = $db->getOrCreateSubscriber('doi@example.test', 4102);
$started = gmdate('Y-m-d\TH:i:s\Z', time() - 3 * 86400);
foreach ([$heldSub, $custSub] as $s) {
    $db->getOrCreateDunning((int)$s['id'], 7, 'dunning_2', $now);
}
$pdo->prepare("UPDATE subscriber_dunning SET started_at = ?")->execute([$started]);
$newHeld = $db->getOrCreateSubscriber('new@held.example.test', 4103);

$fake = new FakeHoldListmonk();
$fake->unconfirmed = [4103 => [7]];
(new DunningProcessor($fake, $db, $logger, false))->processDunning();
$dn = fn(int $id) => $pdo->query("SELECT stage, next_reminder FROM subscriber_dunning WHERE subscriber_id = $id")->fetch(PDO::FETCH_ASSOC);
$h = $dn((int)$heldSub['id']);
check('no opt-in reminder to the held address', !in_array('optin#4101', $fake->sent, true));
check('held dunning goes quiet, expiring 21 days after it started',
    $h['stage'] === 'dunning_quiet' && abs(strtotime($h['next_reminder']) - (strtotime($started) + 21 * 86400)) < 5);
check('the customer still gets the reminder', in_array('optin#4102', $fake->sent, true));
$nh = $dn((int)$newHeld['id']);
check('a new held unconfirmed address starts quiet, with no reminders', $nh && $nh['stage'] === 'dunning_quiet' && !in_array('optin#4103', $fake->sent, true));
$log = implode('', array_map('file_get_contents', glob("$logDir/*")));
check('dunning logs carry the held domain, never the address', !str_contains($log, 'doi@held.example.test') && !str_contains($log, 'new@held.example.test'));

// 4. Webhook: a held Freemius event of any type never reaches Listmonk or a drip
require_once __DIR__ . '/../../campaign-list-builder/src/Listmonk.php';
require_once "$app/shared/HoldList.php";
class TrapListmonk extends Listmonk
{
    public int $calls = 0;
    public function __construct() {}
    public function findSubscriberByEmail(string $email): ?array { $this->calls++; return null; }
    public function createSubscriber(string $email, string $name = '', array $attribs = [], array $listIds = [], string $status = 'enabled'): array { $this->calls++; return ['id' => 5000]; }
    public function updateSubscriber(int $id, array $attribs, ?string $name = null, ?string $status = null): bool { $this->calls++; return true; }
    public function isDoubleOptIn(int $listId): bool { return false; }
    public function addSubscribersToList(array $subscriberIds, int $listId): array { $this->calls++; return []; }
}
copy(__DIR__ . '/../../campaign-list-builder/src/WebhookHandler.php', "$app/src/WebhookHandler.php");
require_once "$app/src/WebhookHandler.php";
$db->saveProductFull('5065', 'Fixture product', true, 7, 'freemius', 'fixture-secret');
$errLog = "$logDir/webhook.log";
ini_set('error_log', $errLog);
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REMOTE_ADDR'] = '192.0.2.1';
$_SERVER['HTTP_HOST'] = 'campaign.example.test';

function webhook(TrapListmonk $lm, string $type, string $email): array
{
    global $db;
    $payload = json_encode(['plugin_id' => '5065', 'type' => $type, 'objects' => [
        'user' => ['id' => 9101, 'email' => $email, 'is_marketing_allowed' => true],
        'install' => ['trial_plan_id' => 1],
    ]]);
    $_SERVER['HTTP_X_SIGNATURE'] = hash_hmac('sha256', $payload, 'fixture-secret');
    ob_start();
    (new WebhookHandler($db, $lm))->handle($payload);
    return json_decode(ob_get_clean(), true) ?: [];
}
function subscriberExists(string $email): bool
{
    global $pdo;
    $st = $pdo->prepare("SELECT COUNT(*) FROM subscribers WHERE email = ?");
    $st->execute([$email]);
    return (int)$st->fetchColumn() > 0;
}

foreach (['install.trial.started', 'install.installed', 'license.cancelled', 'install.trial.cancelled', 'license.expired'] as $type) {
    $lm = new TrapListmonk();
    $r = webhook($lm, $type, 'Prober2@Held.example.test');
    check("webhook $type for a held address: 200 success, no Listmonk call, no subscriber",
        ($r['success'] ?? false) === true && $lm->calls === 0 && !subscriberExists('prober2@held.example.test') && !subscriberExists('Prober2@Held.example.test'));
}
$lm = new TrapListmonk();
$r = webhook($lm, 'install.trial.started', 'fresh@example.test');
check('webhook for anyone else still creates the subscriber and drip (positive control)',
    ($r['success'] ?? false) === true && $lm->calls > 0 && subscriberExists('fresh@example.test'));
// FA-27 builds only: licence history is still recorded for a held address
if (file_exists("$app/shared/LicenceHistory.php")) {
    $payload = json_encode(['plugin_id' => '5065', 'type' => 'license.cancelled', 'objects' => [
        'user' => ['id' => 9102, 'email' => 'licensed@held.example.test', 'is_marketing_allowed' => true],
        'license' => ['id' => 8801, 'user_id' => 9102, 'plan_id' => 1, 'pricing_id' => 1, 'quota' => 1],
    ]]);
    $_SERVER['HTTP_X_SIGNATURE'] = hash_hmac('sha256', $payload, 'fixture-secret');
    $lm = new TrapListmonk();
    ob_start();
    (new WebhookHandler($db, $lm))->handle($payload);
    ob_end_clean();
    $lic = (int)$pdo->query("SELECT COUNT(*) FROM freemius_licenses WHERE license_id = 8801")->fetchColumn();
    check('held address: licence history still recorded, nothing else touched',
        $lic === 1 && $lm->calls === 0 && !subscriberExists('licensed@held.example.test'));
}
// Freelib: a held opt-in gets the same {"success":true} as every freelib outcome,
// before FreelibGuard, with no Listmonk call and no subscriber
copy(__DIR__ . '/../../campaign-list-builder/src/FreelibGuard.php', "$app/src/FreelibGuard.php");
copy(__DIR__ . '/../../campaign-list-builder/src/disposable-domains.txt', "$app/src/disposable-domains.txt");
$db->saveProductFull('swegts-fixture', 'Fixture free plugin', true, 8, 'freelib', null);
function freelib(TrapListmonk $lm, string $email): string
{
    global $db;
    unset($_SERVER['HTTP_X_SIGNATURE']);
    $payload = json_encode(['plugin_id' => 'swegts-fixture', 'type' => 'install.installed', 'objects' => [
        'user' => ['email' => $email, 'is_marketing_allowed' => true],
    ]]);
    ob_start();
    (new WebhookHandler($db, $lm))->handle($payload);
    return ob_get_clean();
}
$submissions = fn() => (int)$pdo->query("SELECT COUNT(*) FROM freelib_submissions")->fetchColumn();
$before = $submissions();
$lm = new TrapListmonk();
$out = freelib($lm, 'Optin@Held.example.test');
check('freelib held opt-in: same {"success":true} response, no Listmonk call, no subscriber',
    $out === '{"success":true}' && $lm->calls === 0 && !subscriberExists('optin@held.example.test') && !subscriberExists('Optin@Held.example.test'));
check('freelib held opt-in stops before FreelibGuard (nothing recorded)', $submissions() === $before);
$lm = new TrapListmonk();
$out = freelib($lm, 'optin@example.test');
check('freelib opt-in for anyone else still reaches FreelibGuard (positive control, same path)',
    $out === '{"success":true}' && $submissions() === $before + 1);

$wlog = file_get_contents($errLog);
check('webhook logs carry the held domain, never the address',
    str_contains($wlog, 'domain=held.example.test') && !stripos($wlog, 'prober2@') && !stripos($wlog, 'licensed@') && !stripos($wlog, 'optin@held'));
putenv('FLOWMONK_HOLD');
$lm = new TrapListmonk();
webhook($lm, 'install.trial.started', 'third@held.example.test');
check('with the hold unset, the webhook handles that domain as before', $lm->calls > 0 && subscriberExists('third@held.example.test'));

exec('rm -rf ' . escapeshellarg($app) . ' ' . escapeshellarg($dir) . ' ' . escapeshellarg($logDir));
echo $failures ? "\n$failures failed\n" : "\nAll passed\n";
exit($failures ? 1 : 0);
