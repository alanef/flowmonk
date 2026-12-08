<?php
/**
 * FreelibGuard quota tests (FA-32): rejected submissions don't use up a genuine site's
 * budget; quotas per IP+site and per IP count accepted opt-ins only; a flood ceiling
 * bounds our work. Temp SQLite, fake DNS, fixture identities only.
 *
 *   php drip-controller/tests/freelib-guard-test.php
 */

$app = sys_get_temp_dir() . '/fa32-test-app-' . bin2hex(random_bytes(4));
mkdir("$app/src", 0755, true);
mkdir("$app/shared", 0755, true);
foreach (glob(__DIR__ . '/../../shared/src/*.php') as $f) copy($f, "$app/shared/" . basename($f));
foreach (['FreelibGuard.php', 'WebhookHandler.php', 'Listmonk.php', 'disposable-domains.txt'] as $f) {
    copy(__DIR__ . '/../../campaign-list-builder/src/' . $f, "$app/src/$f");
}
require_once "$app/shared/SequenceDatabase.php";
require_once "$app/src/FreelibGuard.php";

$failures = 0;
function check(string $name, bool $ok): void
{
    global $failures;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n";
    if (!$ok) $failures++;
}

foreach (['FREELIB_SITE_DAILY_LIMIT', 'FREELIB_IP_DAILY_LIMIT', 'FREELIB_FLOOD_DAILY_LIMIT', 'FLOWMONK_HOLD'] as $v) putenv($v);

$dnsCalls = 0;
$mx = function (string $domain) use (&$dnsCalls): ?array {
    $dnsCalls++;
    return $domain === 'nomx.example.test' ? [] : ['mx.' . $domain];
};
function freshDb(): SequenceDatabase
{
    $dir = sys_get_temp_dir() . '/fa32-db-' . bin2hex(random_bytes(4));
    mkdir($dir);
    return new SequenceDatabase($dir);
}
function guard(SequenceDatabase $db): FreelibGuard
{
    global $mx;
    return new FreelibGuard($db, ['throwaway.example.test' => true], $mx);
}
function rows(SequenceDatabase $db): int
{
    $p = new ReflectionProperty($db, 'db');
    $p->setAccessible(true);
    return (int)$p->getValue($db)->query("SELECT COUNT(*) FROM freelib_submissions")->fetchColumn();
}
$n = 0;
function fresh(): string { global $n; return 'person' . (++$n) . '@example.test'; }

const IP_A = '198.51.100.10';   // a shared host
const IP_B = '198.51.100.20';
const H = 'campaign.example.test';

// 1. Positive control: a genuine first opt-in is accepted
$db = freshDb();
check('positive control: genuine first opt-in is accepted',
    guard($db)->check('p1', fresh(), IP_A, H, 'https://victim.example.test') === 'accepted');

// 2. Co-tenant junk: rejected submissions don't use up the shared IP's budget
$db = freshDb();
$g = guard($db);
$junk = [];
for ($i = 0; $i < 20; $i++) $junk[] = $g->check('p1', 'not-an-address', IP_A, H, 'https://attacker.example.test');
for ($i = 0; $i < 10; $i++) $junk[] = $g->check('p1', "x$i@throwaway.example.test", IP_A, H, 'https://attacker.example.test');
for ($i = 0; $i < 10; $i++) $junk[] = $g->check('p1', 'noreply@example.test', IP_A, H, 'https://attacker.example.test');
for ($i = 0; $i < 10; $i++) $junk[] = $g->check('p1', "y$i@nomx.example.test", IP_A, H, 'https://attacker.example.test');
check('fixture: the 50 junk submissions were all rejected and recorded',
    !in_array('accepted', $junk, true) && rows($db) === 50);
check('co-tenant: after 50 junk submissions, a genuine opt-in from another site on that IP is accepted',
    $g->check('p1', fresh(), IP_A, H, 'https://victim.example.test') === 'accepted');
check('co-tenant: junk sent with the victim\'s own site URL doesn\'t use up its budget either',
    (function () use ($g) {
        for ($i = 0; $i < 30; $i++) $g->check('p1', 'bad', IP_A, H, 'https://victim.example.test');
        return $g->check('p1', fresh(), IP_A, H, 'https://victim.example.test') === 'accepted';
    })());

// 3. Per IP+site quota: the 6th accepted from one site in 24h is limited; other sites are not
$db = freshDb();
$g = guard($db);
$r = [];
for ($i = 0; $i < 6; $i++) $r[] = $g->check('p1', fresh(), IP_A, H, 'https://busy.example.test/');
check('site quota: 5 accepted, the 6th is ip_site_limited',
    array_count_values($r) === ['accepted' => 5, 'ip_site_limited' => 1]);
check('site quota: ip_site_limited rows don\'t spill over: another site on the same IP is accepted',
    (function () use ($g) {
        for ($i = 0; $i < 10; $i++) $g->check('p1', fresh(), IP_A, H, 'https://busy.example.test');
        return $g->check('p1', fresh(), IP_A, H, 'https://quiet.example.test') === 'accepted';
    })());
check('site quota: site key ignores case, path and trailing dot',
    $g->check('p1', fresh(), IP_A, H, 'HTTP://Busy.Example.Test./blog') === 'ip_site_limited');
check('site quota: the same site behind another IP has its own budget',
    $g->check('p1', fresh(), IP_B, H, 'https://busy.example.test') === 'accepted');

// 4. Per IP backstop: 20 accepted across sites, then ip_limited
$db = freshDb();
$g = guard($db);
$r = [];
for ($i = 0; $i < 21; $i++) $r[] = $g->check('p1', fresh(), IP_A, H, "https://site$i.example.test");
check('IP backstop: 20 accepted across 21 sites, the 21st is ip_limited',
    array_count_values($r) === ['accepted' => 20, 'ip_limited' => 1]);
check('IP backstop: another IP is unaffected',
    $g->check('p1', fresh(), IP_B, H, 'https://site0.example.test') === 'accepted');

// 5. Flood ceiling: 200 of any outcome, then flood_ceiling, unrecorded and with no DNS
$db = freshDb();
$g = guard($db);
for ($i = 0; $i < 200; $i++) $g->check('p1', 'bad', IP_A, H, 'https://x.example.test');
$before = rows($db);
$dnsBefore = $dnsCalls;
$out = $g->check('p1', fresh(), IP_A, H, 'https://victim.example.test');
check('flood ceiling: after 200 submissions of any outcome, the next is flood_ceiling',
    $out === 'flood_ceiling');
check('flood ceiling: submissions over it are not recorded and cost no DNS lookup',
    rows($db) === $before && $dnsCalls === $dnsBefore);
check('flood ceiling: another IP is unaffected',
    $g->check('p1', fresh(), IP_B, H, 'https://victim.example.test') === 'accepted');

// 6. Cheap checks come before DNS
$db = freshDb();
$g = guard($db);
$dnsBefore = $dnsCalls;
$g->check('p1', 'bad', IP_A, H, 'https://x.example.test');
$g->check('p1', 'admin@example.test', IP_A, H, 'https://x.example.test');
$g->check('p1', 'a@throwaway.example.test', IP_A, H, 'https://x.example.test');
$g->check('p1', 'a@example.test', IP_A, H, 'javascript:alert(1)');
$dup = fresh();
$g->check('p1', $dup, IP_A, H, 'https://x.example.test');
$dnsMid = $dnsCalls;
check('duplicate within 30 days is rejected', $g->check('p1', $dup, IP_A, H, 'https://x.example.test') === 'duplicate');
check('invalid, role, disposable, bad site URL and duplicate cost no DNS lookup (only the accepted one did)',
    $dnsMid - $dnsBefore === 1 && $dnsCalls === $dnsMid);

// 7. Existing rules still hold
$db = freshDb();
$g = guard($db);
check('role address rejected', $g->check('p1', 'webmaster@example.test', IP_A, H, 'https://x.example.test') === 'role_address');
check('disposable domain rejected', $g->check('p1', 'a@sub.throwaway.example.test', IP_A, H, 'https://x.example.test') === 'disposable');
check('no-MX domain rejected', $g->check('p1', 'a@nomx.example.test', IP_A, H, 'https://x.example.test') === 'no_mx');
check('malformed site URL is invalid', $g->check('p1', fresh(), IP_A, H, 'ftp://x.example.test') === 'invalid'
    && $g->check('p1', fresh(), IP_A, H, 'https://bad host/') === 'invalid');
check('missing site URL (older plugin builds) is accepted in its own bucket', $g->check('p1', fresh(), IP_A, H, null) === 'accepted');

// 8. Env overrides, with fallback on junk values
$db = freshDb();
putenv('FREELIB_SITE_DAILY_LIMIT=2');
putenv('FREELIB_IP_DAILY_LIMIT=abc');
putenv('FREELIB_FLOOD_DAILY_LIMIT=3');
$g = guard($db);
$r = [];
for ($i = 0; $i < 3; $i++) $r[] = $g->check('p1', fresh(), IP_A, H, 'https://env.example.test');
check('env: FREELIB_SITE_DAILY_LIMIT=2 allows 2 per site', $r === ['accepted', 'accepted', 'ip_site_limited']);
check('env: FREELIB_FLOOD_DAILY_LIMIT=3 stops the 4th of any outcome', $g->check('p1', fresh(), IP_A, H, 'https://other.example.test') === 'flood_ceiling');
foreach (['FREELIB_SITE_DAILY_LIMIT', 'FREELIB_IP_DAILY_LIMIT', 'FREELIB_FLOOD_DAILY_LIMIT'] as $v) putenv($v);
$db = freshDb();
putenv('FREELIB_IP_DAILY_LIMIT=0');
$g = guard($db);
check('env: a non-positive or non-numeric limit falls back to the default', $g->check('p1', fresh(), IP_A, H, 'https://x.example.test') === 'accepted');
putenv('FREELIB_IP_DAILY_LIMIT');

// 9. Through the webhook: every outcome gives the identical response; logs name the reason, not the address
require_once "$app/src/Listmonk.php";
class QuietListmonk extends Listmonk
{
    public function __construct() {}
    public function findSubscriberByEmail(string $email): ?array { return null; }
    public function createSubscriber(string $email, string $name = '', array $attribs = [], array $listIds = [], string $status = 'enabled'): array { return ['id' => 6000]; }
    public function updateSubscriber(int $id, array $attribs, ?string $name = null, ?string $status = null): bool { return true; }
    public function isDoubleOptIn(int $listId): bool { return true; }
    public function addSubscribersToList(array $subscriberIds, int $listId): array { return []; }
}
require_once "$app/src/WebhookHandler.php";
class FakeDnsWebhookHandler extends WebhookHandler
{
    protected function getFreelibGuard(): FreelibGuard
    {
        $p = new ReflectionProperty(WebhookHandler::class, 'db');
        $p->setAccessible(true);
        return guard($p->getValue($this));
    }
}
$db = freshDb();
$db->saveProductFull('swegts-fixture', 'Fixture free plugin', true, 8, 'freelib', null);
$errLog = sys_get_temp_dir() . "/fa32-webhook-" . bin2hex(random_bytes(4)) . ".log";
ini_set('error_log', $errLog);
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REMOTE_ADDR'] = '203.0.113.5';
$_SERVER['HTTP_HOST'] = 'campaign.example.test';
putenv('FREELIB_FLOOD_DAILY_LIMIT=7'); // 7 recorded below, so the next two hit the ceiling
function optin(SequenceDatabase $db, string $email, string $site): string
{
    $payload = json_encode(['plugin_id' => 'swegts-fixture', 'type' => 'install.installed', 'objects' => [
        'user' => ['email' => $email, 'is_marketing_allowed' => true],
        'install' => ['url' => $site],
    ]]);
    ob_start();
    (new FakeDnsWebhookHandler($db, new QuietListmonk()))->handle($payload);
    return ob_get_clean();
}
$bodies = [];
$bodies['accepted'] = optin($db, 'reader1@example.test', 'https://one.example.test');
$bodies['invalid'] = optin($db, 'nope', 'https://one.example.test');
for ($i = 2; $i <= 6; $i++) $last = optin($db, "reader$i@example.test", 'https://one.example.test');
$bodies['ip_site_limited'] = $last;
$bodies['flood_ceiling'] = optin($db, 'reader9@example.test', 'https://two.example.test');
$bodies['flood_ceiling2'] = optin($db, 'reader10@example.test', 'https://two.example.test');
putenv('FREELIB_FLOOD_DAILY_LIMIT');
check('webhook: accepted, invalid, ip_site_limited and flood_ceiling all return the identical body',
    count(array_unique($bodies)) === 1 && $bodies['accepted'] === '{"success":true}');
$wlog = (string)@file_get_contents($errLog);
check('webhook: each rejection reason is logged distinctly',
    str_contains($wlog, 'reason=invalid') && str_contains($wlog, 'reason=ip_site_limited') && str_contains($wlog, 'reason=flood_ceiling'));
check('webhook: rejection log lines never carry the address',
    !preg_match('/reader\d+@|nope/', implode("\n", array_filter(explode("\n", $wlog), fn($l) => str_contains($l, 'Freelib submission dropped')))));

exec("rm -rf " . escapeshellarg($app)); @unlink($errLog);
echo $failures === 0 ? "All passed\n" : "$failures failed\n";
exit($failures === 0 ? 0 : 1);
