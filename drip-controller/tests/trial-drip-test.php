<?php
/**
 * Trial drip tests (FA-30): anchored on the trial start, late steps never sent,
 * paying customers moved to premium instead of getting trial emails.
 * No Listmonk needed: a fake client records every send. Fixture identities only.
 *
 *   php drip-controller/tests/trial-drip-test.php
 */

$app = sys_get_temp_dir() . '/fa30-test-app-' . bin2hex(random_bytes(4));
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

class FakeTrialListmonk extends ListmonkClient
{
    public array $sent = [];
    public function __construct() {}
    public function getSubscriber(int $id): array
    {
        return ['data' => ['status' => 'enabled', 'attribs' => ['marketing_allowed' => true],
            'lists' => [['id' => 7, 'subscription_status' => 'confirmed']]]];
    }
    public function isDoubleOptIn(int $listId): bool { return false; }
    public function sendTx(string $email, int $templateId, array $data = []): bool { $this->sent[] = "$email#$templateId"; return true; }
    public function delay(int $milliseconds = 100): void {}
}

$failures = 0;
function check(string $name, bool $ok): void
{
    global $failures;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n";
    if (!$ok) $failures++;
}

// Trial gaps 0/3/11/13/3 = days 0/3/14/27/30 from the trial start
$sequences = ['5065' => [
    'free' => [
        ['stage' => 'free_1', 'template_id' => 1, 'delay_days' => 0, 'subject' => 'F1'],
        ['stage' => 'free_2', 'template_id' => 2, 'delay_days' => 3, 'subject' => 'F2'],
    ],
    'trial' => [
        ['stage' => 'trial_1', 'template_id' => 11, 'delay_days' => 0, 'subject' => 'T1'],
        ['stage' => 'trial_2', 'template_id' => 12, 'delay_days' => 3, 'subject' => 'T2'],
        ['stage' => 'trial_3', 'template_id' => 13, 'delay_days' => 11, 'subject' => 'T3'],
        ['stage' => 'trial_4', 'template_id' => 14, 'delay_days' => 13, 'subject' => 'T4'],
        ['stage' => 'trial_5', 'template_id' => 15, 'delay_days' => 3, 'subject' => 'T5'],
    ],
    'premium' => [
        ['stage' => 'premium_1', 'template_id' => 21, 'delay_days' => 0, 'subject' => 'P1'],
        ['stage' => 'premium_2', 'template_id' => 22, 'delay_days' => 5, 'subject' => 'P2'],
    ],
]];
$logger = new Logger(sys_get_temp_dir() . '/fa30-test-logs', 'error');

function utc(string $modify): DateTime
{
    return (new DateTime('now', new DateTimeZone('UTC')))->modify($modify);
}
function iso(DateTime $d): string
{
    return $d->format('Y-m-d\TH:i:s\Z');
}

function freshDb(): array
{
    $db = new SequenceDatabase(sys_get_temp_dir() . '/fa30-test-' . bin2hex(random_bytes(4)));
    return [$db, $db->getPdo()];
}

/** A drip for $email: $status/$stage, started $startedAgo ago, next send $nextSend (DateTime modifier) */
function drip(SequenceDatabase $db, string $email, string $status, string $stage, ?string $startedAgo, string $nextSend): int
{
    static $n = 0;
    $sub = $db->getOrCreateSubscriber($email, 3000 + (++$n));
    $db->initializeDrip((int)$sub['id'], '5065', $status, $stage, iso(utc($nextSend)));
    $pdo = $db->getPdo();
    $started = $startedAgo === null ? null : iso(utc(preg_replace('/(\d+)/', '-$1', $startedAgo)));
    $pdo->prepare("UPDATE subscriber_drips SET started_at = ? WHERE subscriber_id = ?")->execute([$started, $sub['id']]);
    return (int)$sub['id'];
}

/** A Freemius user with that email and a licence_history row for 5065 */
function licence(PDO $pdo, string $email, string $status, ?string $lastPaymentAgo = '2 days'): void
{
    static $fid = 900;
    $fid++;
    $pdo->prepare("INSERT INTO freemius_users (freemius_user_id, email) VALUES (?, ?)")->execute([$fid, strtoupper($email)]);
    $pdo->prepare("INSERT INTO licence_history (freemius_user_id, product_id, status, last_payment_at, updated_at) VALUES (?, '5065', ?, ?, ?)")
        ->execute([$fid, $status, $lastPaymentAgo ? iso(utc(preg_replace('/(\d+)/', '-$1', $lastPaymentAgo))) : null, iso(utc('now'))]);
}

function run(SequenceDatabase $db, FakeTrialListmonk $fake, bool $dryRun = false): array
{
    global $sequences, $logger;
    return (new DripProcessor($fake, new SequenceManager($sequences, ['5065' => 7]), $db, $logger, $dryRun))->processDueDrips();
}

function row(PDO $pdo, string $email): array
{
    $st = $pdo->prepare("SELECT d.status, d.stage, d.next_send FROM subscriber_drips d JOIN subscribers s ON s.id = d.subscriber_id WHERE s.email = ?");
    $st->execute([$email]);
    return $st->fetch(PDO::FETCH_ASSOC);
}

/** Whole hours between a stored next_send and a DateTime */
function hoursFrom(?string $nextSend, DateTime $expected): ?float
{
    return $nextSend === null ? null : abs((new DateTime($nextSend))->getTimestamp() - $expected->getTimestamp()) / 3600;
}

// 1. The step after a send is anchored on the trial start, not on the send time
[$db, $pdo] = freshDb();
// trial_2 (day 3) goes out 20 hours late, inside the grace: trial_3 stays on day 14,
// 20 hours earlier than now + 11 days
drip($db, 't1@example.test', 'trial', 'trial_2', '3 days 20 hours', '-1 minute');
$fake = new FakeTrialListmonk();
run($db, $fake);
check('trial step inside the grace sends', $fake->sent === ['t1@example.test#12']);
$r1 = row($pdo, 't1@example.test');
check('next trial step is anchored on the trial start (day 14), not now + 11',
    $r1['stage'] === 'trial_3' && hoursFrom($r1['next_send'], utc('-3 days -20 hours')->modify('+14 days')) < 1);

// 2. Old gap-based next_send earlier than the anchored day: wait for the anchor
[$db, $pdo] = freshDb();
drip($db, 't2@example.test', 'trial', 'trial_3', '10 days', '-1 minute');
$fake = new FakeTrialListmonk();
$r = run($db, $fake);
$r2 = row($pdo, 't2@example.test');
check('trial step not yet due on its anchored day is not sent', $fake->sent === []);
check('it is rescheduled to its anchored day', $r2['stage'] === 'trial_3' && hoursFrom($r2['next_send'], utc('-10 days')->modify('+14 days')) < 1);

// 3. Stale trial step: skip forward to the next step still ahead, send nothing
[$db, $pdo] = freshDb();
drip($db, 't3@example.test', 'trial', 'trial_3', '20 days', '-1 minute');
$fake = new FakeTrialListmonk();
$r = run($db, $fake);
$r3 = row($pdo, 't3@example.test');
check('trial step 6 days past its anchored day is not sent', $fake->sent === []);
check('it skips forward to trial_4 on day 27', $r3['stage'] === 'trial_4' && hoursFrom($r3['next_send'], utc('-20 days')->modify('+27 days')) < 1);
check('the skip is counted', ($r['trial_skipped'] ?? 0) === 1);

// 4. Every remaining step stale: expired, nothing sent
[$db, $pdo] = freshDb();
drip($db, 't4@example.test', 'trial', 'trial_4', '40 days', '-1 minute');
$fake = new FakeTrialListmonk();
run($db, $fake);
$r4 = row($pdo, 't4@example.test');
check('trial with no step left ahead sends nothing', $fake->sent === []);
check('it becomes expired with no next send', $r4['stage'] === 'expired' && $r4['next_send'] === null);

// 5. Inside the 24h grace still sends
[$db, $pdo] = freshDb();
drip($db, 't5@example.test', 'trial', 'trial_3', '14 days 2 hours', '-1 minute');
$fake = new FakeTrialListmonk();
run($db, $fake);
check('trial step 2 hours past its anchored day sends', $fake->sent === ['t5@example.test#13']);

// 6. Paying customer: no trial email, moved to premium_1
[$db, $pdo] = freshDb();
drip($db, 't6@example.test', 'trial', 'trial_3', '14 days', '-1 minute');
licence($pdo, 't6@example.test', 'active');
$fake = new FakeTrialListmonk();
$r = run($db, $fake);
$r6 = row($pdo, 't6@example.test');
check('paying customer gets no trial email', $fake->sent === []);
check('paying customer moves to premium_1, due now', $r6['status'] === 'premium' && $r6['stage'] === 'premium_1'
    && hoursFrom($r6['next_send'], utc('now')) < 1);
check('conversion is counted', ($r['converted'] ?? 0) === 1);
run($db, $fake);
check('next run sends premium_1', $fake->sent === ['t6@example.test#21']);

// 7. An expired licence is not a conversion
[$db, $pdo] = freshDb();
drip($db, 't7@example.test', 'trial', 'trial_3', '14 days', '-1 minute');
licence($pdo, 't7@example.test', 'expired');
$fake = new FakeTrialListmonk();
run($db, $fake);
check('expired licence: trial step still sends', $fake->sent === ['t7@example.test#13']);

// 8. Conversion beats FA-28 expiry
[$db, $pdo] = freshDb();
drip($db, 't8@example.test', 'trial', 'trial_5', '430 days', '-400 days');
licence($pdo, 't8@example.test', 'active');
$fake = new FakeTrialListmonk();
run($db, $fake);
check('400-day-overdue trial row of a payer is converted, not expired', row($pdo, 't8@example.test')['stage'] === 'premium_1' && $fake->sent === []);

// 9. Free sequence timing is unchanged (gap from now)
[$db, $pdo] = freshDb();
drip($db, 'f9@example.test', 'free', 'free_1', '30 days', '-1 minute');
$fake = new FakeTrialListmonk();
run($db, $fake);
$r9 = row($pdo, 'f9@example.test');
check('free step sends', $fake->sent === ['f9@example.test#1']);
check('free next step is now + 3 days', $r9['stage'] === 'free_2' && hoursFrom($r9['next_send'], utc('+3 days')) < 1);

// 10. No started_at: previous behaviour (send, gap from now)
[$db, $pdo] = freshDb();
drip($db, 't10@example.test', 'trial', 'trial_3', null, '-1 minute');
$fake = new FakeTrialListmonk();
run($db, $fake);
$r10 = row($pdo, 't10@example.test');
check('trial without started_at sends as before', $fake->sent === ['t10@example.test#13']);
check('and schedules the next step by gap', hoursFrom($r10['next_send'], utc('+13 days')) < 1);

// 11. Dry run changes nothing but reports
[$db, $pdo] = freshDb();
drip($db, 'd1@example.test', 'trial', 'trial_3', '14 days', '-1 minute');
licence($pdo, 'd1@example.test', 'active');
drip($db, 'd2@example.test', 'trial', 'trial_3', '20 days', '-1 minute');
$fake = new FakeTrialListmonk();
$r = run($db, $fake, true);
check('dry run sends nothing', $fake->sent === []);
check('dry run leaves rows as they were', row($pdo, 'd1@example.test')['stage'] === 'trial_3' && row($pdo, 'd2@example.test')['stage'] === 'trial_3');
check('dry run reports the conversion and the skip', ($r['converted'] ?? 0) === 1 && ($r['trial_skipped'] ?? 0) === 1);

exec('rm -rf ' . escapeshellarg(sys_get_temp_dir()) . '/fa30-test-*');
echo $failures ? "\n$failures failed\n" : "\nAll passed\n";
exit($failures ? 1 : 0);
