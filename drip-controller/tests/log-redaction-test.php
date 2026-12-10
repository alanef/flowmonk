<?php
/**
 * Log reference tests: log lines name subscribers by id (sub#, lm#) or domain,
 * never by email address; log files are kept LOG_RETENTION_DAYS; the Logger
 * echoes to stdout only on a terminal. Fake Listmonk clients, temp SQLite,
 * fixture identities only.
 *
 *   php drip-controller/tests/log-redaction-test.php
 */

$app = sys_get_temp_dir() . '/logref-test-app-' . bin2hex(random_bytes(4));
mkdir("$app/src", 0755, true);
mkdir("$app/shared", 0755, true);
foreach (glob(__DIR__ . '/../src/*.php') as $f) copy($f, "$app/src/" . basename($f));
foreach (glob(__DIR__ . '/../../shared/src/*.php') as $f) copy($f, "$app/shared/" . basename($f));
require_once "$app/shared/LogRef.php";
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
const ADDRESS = LogRef::ADDRESS;

// 1. LogRef
check('ids give sub# and lm#', LogRef::subscriber(12, 345, 'a@example.test') === 'sub#12 lm#345');
check('listmonk id alone gives lm#', LogRef::subscriber(null, 345, 'a@example.test') === 'lm#345');
check('no ids gives the domain only', LogRef::subscriber(null, null, 'Someone@Mail.Example.test') === 'domain mail.example.test');
check('no ids and no address gives unknown', LogRef::subscriber(null, null, null) === 'domain unknown');
check('redact() keeps the domain only', LogRef::redact('API error: no such subscriber Some.One@Mail.Example.test (400)') === 'API error: no such subscriber [address at mail.example.test] (400)');
check('redact() leaves text without an address alone', LogRef::redact('sub#3 lm#4 sent') === 'sub#3 lm#4 sent');
check('row() reads subscriber_id, listmonk_id', LogRef::row(['subscriber_id' => '7', 'listmonk_id' => '8', 'email' => 'x@example.test']) === 'sub#7 lm#8');

// 2. Drips, dunning and webhooks run end to end; every log line is checked
class FakeListmonk extends ListmonkClient
{
    public array $sent = [];
    public function __construct() {}
    public function getSubscriber(int $id): array
    {
        return ['data' => ['status' => 'enabled', 'attribs' => ['marketing_allowed' => true],
            'lists' => [['id' => 7, 'subscription_status' => 'unconfirmed']]]];
    }
    public function isDoubleOptIn(int $listId): bool { return false; }
    public function sendTx(string $email, int $templateId, array $data = []): bool
    {
        $this->sent[] = "$email#$templateId";
        return !str_starts_with($email, 'fails@');
    }
    public function resendOptinConfirmation(int $subscriberId): bool { $this->sent[] = "optin#$subscriberId"; return true; }
    public function blocklistSubscriber(int $id): bool { $this->sent[] = "block#$id"; return true; }
    public function getLists(): array { return [['id' => 7, 'optin' => 'double']]; }
    public function getConfirmedSubscribersForLists(array $listIds): array { return []; }
    public function getUnconfirmedSubscribersForLists(array $listIds): array { return [6103 => [7]]; }
    public function delay(int $milliseconds = 100): void {}
}

$sequences = ['5065' => ['free' => [
    ['stage' => 'free_1', 'template_id' => 21, 'delay_days' => 0, 'subject' => 'F1'],
], 'trial' => [
    ['stage' => 'trial_1', 'template_id' => 11, 'delay_days' => 0, 'subject' => 'T1'],
    ['stage' => 'trial_2', 'template_id' => 12, 'delay_days' => 3, 'subject' => 'T2'],
]]];
$dir = sys_get_temp_dir() . '/logref-test-db-' . bin2hex(random_bytes(4));
$db = new SequenceDatabase($dir);
$pdo = new PDO("sqlite:$dir/drip-config.db");
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$logDir = sys_get_temp_dir() . '/logref-test-logs-' . bin2hex(random_bytes(4));
$logger = new Logger($logDir, 'debug');
$now = gmdate('Y-m-d\TH:i:s\Z', time() - 60);

foreach (['sends@example.test' => 6001, 'fails@example.test' => 6002] as $email => $lmId) {
    $sub = $db->getOrCreateSubscriber($email, $lmId);
    $db->initializeDrip((int)$sub['id'], '5065', 'trial', 'trial_1', $now);
}
$overdue = $db->getOrCreateSubscriber('overdue@example.test', 6003);
$db->initializeDrip((int)$overdue['id'], '5065', 'free', 'free_1', gmdate('Y-m-d\TH:i:s\Z', time() - 40 * 86400));
$fake = new FakeListmonk();
(new DripProcessor($fake, new SequenceManager($sequences, ['5065' => 7]), $db, $logger, false))->processDueDrips();
(new DripProcessor($fake, new SequenceManager($sequences, ['5065' => 7]), $db, $logger, true))->processDueDrips();

$remind = $db->getOrCreateSubscriber('remind@example.test', 6101);
$expire = $db->getOrCreateSubscriber('expire@example.test', 6102);
$db->getOrCreateSubscriber('initiate@example.test', 6103);
$db->getOrCreateDunning((int)$remind['id'], 7, 'dunning_2', $now);
$db->getOrCreateDunning((int)$expire['id'], 7, 'dunning_blocklist', $now);
(new DunningProcessor($fake, $db, $logger, false))->processDunning();

check('positive control: the fixtures were processed (drip sent, failed, reminded, expired)',
    in_array('sends@example.test#11', $fake->sent, true) && in_array('fails@example.test#11', $fake->sent, true)
    && in_array('optin#6101', $fake->sent, true) && in_array('block#6102', $fake->sent, true));

$log = implode('', array_map('file_get_contents', glob("$logDir/drip-*.log")));
check('positive control: drip and dunning lines name subscribers by id',
    preg_match('/\[sub#\d+ lm#6001\]/', $log) && preg_match('/\[sub#\d+ lm#6003\] Expiring product/', $log) && preg_match('/\[sub#\d+ lm#6002\]/', $log)
    && preg_match('/\[sub#\d+ lm#6101\]/', $log) && preg_match('/\[sub#\d+ lm#6102\]/', $log)
    && preg_match('/\[sub#\d+ lm#6103\]/', $log));
preg_match_all(ADDRESS, $log, $m);
check('no drip or dunning log line carries an address (found ' . count($m[0]) . ')', $m[0] === []);
// The redaction net would hide a call site that logs an address; these paths must never need it
check('no drip or dunning call site needed the redaction net', !str_contains($log, '[address at '));

// Webhook: new subscriber, then an update for the same one
require_once __DIR__ . '/../../campaign-list-builder/src/Listmonk.php';
class FakeWebhookListmonk extends Listmonk
{
    public ?array $existing = null;
    public function __construct() {}
    public function findSubscriberByEmail(string $email): ?array { return $this->existing; }
    public function createSubscriber(string $email, string $name = '', array $attribs = [], array $listIds = [], string $status = 'enabled'): array { return ['id' => 7001]; }
    public function updateSubscriber(int $id, array $attribs, ?string $name = null, ?string $status = null): bool { return true; }
    public function isDoubleOptIn(int $listId): bool { return false; }
    public function addSubscribersToList(array $subscriberIds, int $listId): array { return []; }
}
copy(__DIR__ . '/../../campaign-list-builder/src/WebhookHandler.php', "$app/src/WebhookHandler.php");
require_once "$app/src/WebhookHandler.php";
$db->saveProductFull('5065', 'Fixture product', true, 7, 'freemius', 'fixture-secret');
$errLog = "$logDir/webhook.log";
ini_set('error_log', $errLog);
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REMOTE_ADDR'] = '192.0.2.1';
$_SERVER['HTTP_HOST'] = 'campaign.example.test';
function webhook(FakeWebhookListmonk $lm, string $type, string $email, bool $marketing = true): array
{
    global $db;
    $payload = json_encode(['plugin_id' => '5065', 'type' => $type, 'objects' => [
        'user' => ['id' => 9201, 'email' => $email, 'first' => 'Fixture', 'is_marketing_allowed' => $marketing],
        'install' => ['trial_plan_id' => 1],
    ]]);
    $_SERVER['HTTP_X_SIGNATURE'] = hash_hmac('sha256', $payload, 'fixture-secret');
    ob_start();
    (new WebhookHandler($db, $lm))->handle($payload);
    return json_decode(ob_get_clean(), true) ?: [];
}
$lm = new FakeWebhookListmonk();
$r1 = webhook($lm, 'install.trial.started', 'hook@example.test');
$lm->existing = ['id' => 7001, 'status' => 'enabled', 'name' => 'Oldname Fixture', 'attribs' => ['marketing_allowed' => true], 'lists' => [['id' => 7, 'subscription_status' => 'confirmed']]];
$r2 = webhook($lm, 'install.installed', 'hook@example.test', false);
$wlog = (string)@file_get_contents($errLog);
check('positive control: webhooks succeeded and logged the subscriber by id',
    ($r1['success'] ?? false) && ($r2['success'] ?? false) && str_contains($wlog, 'lm#7001') && str_contains($wlog, 'sub#'));
preg_match_all(ADDRESS, $wlog, $m);
check('no webhook log line carries an address (found ' . count($m[0]) . ')', $m[0] === []);
check('no webhook call site needed the redaction net', !str_contains($wlog, '[address at '));
check('a name change is logged without the names', str_contains($wlog, 'name changed') && !str_contains($wlog, 'Oldname'));
$hookLog = new ReflectionMethod(WebhookHandler::class, 'log');
$hookLog->setAccessible(true);
$hookLog->invoke((new ReflectionClass(WebhookHandler::class))->newInstanceWithoutConstructor(), 'error', 'Listmonk error: stray@example.test');
check('the webhook log redacts an address that reaches it (positive control on the net)',
    str_contains((string)file_get_contents($errLog), '[address at example.test]') && !str_contains((string)file_get_contents($errLog), 'stray@'));
$netLogger = new Logger("$logDir/net", 'info');
$netLogger->error('Failed: API error (400): unknown recipient stray@example.test');
check('the Logger redacts an address that reaches it (positive control on the net)',
    str_contains(implode('', array_map('file_get_contents', glob("$logDir/net/drip-*.log"))), '[address at example.test]'));

// 3. Sweep: every log call in the shipped code, including paths not run above
$offenders = [];
$files = array_merge(glob(__DIR__ . '/../src/*.php'), glob(__DIR__ . '/../*.php'),
    glob(__DIR__ . '/../../campaign-list-builder/src/*.php'), glob(__DIR__ . '/../../shared/src/*.php'));
foreach ($files as $f) {
    foreach (file($f) as $i => $line) {
        if (!preg_match('/(->(debug|info|warn|warning|error)\(|\$this->log\(|error_log\()/', $line)) continue;
        if (preg_match('/\$(email|singleEmail|to|address|recipient|name|existingName)\b|\[\'(email|name|first|last)\'\]|json_encode\(\$(data|payload|transformed|subscriber|drip|dunning|row)\b/', $line) && !preg_match('/LogRef::|domainOf\(/', $line)) {
            $offenders[] = basename($f) . ':' . ($i + 1);
        }
    }
}
check('no log call interpolates an address variable (' . implode(', ', $offenders) . ')', $offenders === []);

// 4. Retention: drip-, cron- and licence-sync- files older than the limit go
$rdir = "$logDir/retention";
$rlog = new Logger($rdir, 'info');
$old = time() - 20 * 86400;
$recent = time() - 5 * 86400;
foreach (['drip-old.log', 'cron-old.log', 'licence-sync-old.log', 'cron.log', 'licence-sync.log'] as $f) { touch("$rdir/$f", $old); }
foreach (['drip-new.log', 'cron-new.log', 'licence-sync-new.log', 'other-old.txt'] as $f) { touch("$rdir/$f", $f === 'other-old.txt' ? $old : $recent); }
putenv('LOG_RETENTION_DAYS');
check('retention defaults to 14 days', Logger::retentionDays() === 14);
$deleted = $rlog->cleanOldLogs();
$left = array_map('basename', glob("$rdir/*"));
sort($left);
check("default retention removes the old dated and undated logs only (deleted $deleted)",
    $deleted === 5 && $left === ['cron-new.log', 'drip-new.log', 'licence-sync-new.log', 'other-old.txt']);
putenv('LOG_RETENTION_DAYS=3');
check('LOG_RETENTION_DAYS=3 is read', Logger::retentionDays() === 3);
check('LOG_RETENTION_DAYS=3 removes the five-day-old logs too', $rlog->cleanOldLogs() === 3);
putenv('LOG_RETENTION_DAYS=0');
check('LOG_RETENTION_DAYS=0 falls back to the default', Logger::retentionDays() === 14);
putenv('LOG_RETENTION_DAYS=abc');
check('LOG_RETENTION_DAYS=abc falls back to the default, not 1 day', Logger::retentionDays() === 14);
putenv('LOG_RETENTION_DAYS');

// 5. Stdout echo: on for manual runs (even piped, as docker exec without -t is),
// off under run-logged.sh, the cron wrapper
$child = 'require ' . var_export("$app/src/Logger.php", true) . '; (new Logger(' . var_export("$logDir/child", true) . ', "info"))->info("child line");';
$run = fn(string $env) => (string)shell_exec($env . ' ' . escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($child) . ' | cat');
check('a manual run echoes to stdout, even piped', str_contains($run('env -u LOG_STDOUT'), 'child line'));
check('LOG_STDOUT=false does not echo', !str_contains($run('LOG_STDOUT=false'), 'child line'));
$wrapper = file_get_contents(__DIR__ . '/../run-logged.sh');
check('the cron wrapper sets LOG_STDOUT=false on the job', (bool)preg_match('/LOG_STDOUT=false exec php/', $wrapper));
$crontab = file_get_contents(__DIR__ . '/../entrypoint.sh') . file_get_contents(__DIR__ . '/../Dockerfile');
preg_match_all('#\* \* \* .*#', $crontab, $cronLines);
check('every crontab line runs through run-logged.sh (' . count($cronLines[0]) . ' lines)',
    count($cronLines[0]) >= 3 && count(array_filter($cronLines[0], fn($l) => !str_contains($l, '/app/run-logged.sh'))) === 0);
check('the line is still written to the log file', str_contains(implode('', array_map('file_get_contents', glob("$logDir/child/drip-*.log"))), 'child line'));

exec('rm -rf ' . escapeshellarg($app) . ' ' . escapeshellarg($dir) . ' ' . escapeshellarg($logDir));
echo $failures ? "\n$failures failed\n" : "\nAll passed\n";
exit($failures ? 1 : 0);
