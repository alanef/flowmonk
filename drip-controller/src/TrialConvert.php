<?php
/**
 * One-off trial clean-up (FA-30), run by trial-convert.php after the deploy.
 *
 * 1. Paying customers still on the trial path (status 'trial' with an active
 *    licence_history row, at a trial stage, 'complete' or 'expired') move to premium.
 *    If they paid within TRIAL_CONVERT_RECENT_DAYS (14), they start premium_1 now;
 *    if longer ago, they become premium with no catch-up email.
 * 2. Every other trial row with a start date is re-anchored on the trial start, the
 *    same rule DripProcessor uses: wait for the step's day, or skip a step more than
 *    TRIAL_STEP_GRACE_HOURS (24) past it, or expire if no step is left ahead.
 *
 * Never touches stopped, deleted, error or non-trial rows. Report mode (apply = false)
 * changes nothing. Returns counts only.
 */

class TrialConvert
{
    private SequenceDatabase $db;
    private PDO $pdo;
    private SequenceManager $sequences;
    private Logger $logger;

    public function __construct(SequenceDatabase $db, SequenceManager $sequences, Logger $logger)
    {
        $this->db = $db;
        $this->pdo = $db->getPdo();
        $this->sequences = $sequences;
        $this->logger = $logger;
    }

    public function run(bool $apply): array
    {
        $counts = [];
        $count = function (string $key) use (&$counts) {
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        };
        $now = new DateTime('now', new DateTimeZone('UTC'));
        $nowIso = $now->format('Y-m-d\TH:i:s\Z');
        $recentDays = self::envInt('TRIAL_CONVERT_RECENT_DAYS', 14);
        $recentSince = (clone $now)->modify("-$recentDays days");
        $graceHours = self::envInt('TRIAL_STEP_GRACE_HOURS', 24);
        $cutoff = (clone $now)->modify("-$graceHours hours");

        $rows = $this->pdo->query("
            SELECT d.id, d.product_id, d.stage, d.next_send, d.started_at,
                   (SELECT MAX(h.last_payment_at)
                    FROM freemius_users u
                    JOIN licence_history h ON h.freemius_user_id = u.freemius_user_id
                                          AND h.product_id = d.product_id AND h.status = 'active'
                    WHERE LOWER(u.email) = LOWER(s.email)) AS last_payment_at,
                   EXISTS (SELECT 1
                    FROM freemius_users u
                    JOIN licence_history h ON h.freemius_user_id = u.freemius_user_id
                                          AND h.product_id = d.product_id AND h.status = 'active'
                    WHERE LOWER(u.email) = LOWER(s.email)) AS paying
            FROM subscriber_drips d
            JOIN subscribers s ON s.id = d.subscriber_id
            WHERE d.status = 'trial'
            ORDER BY d.id
        ")->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as $d) {
            $id = (int)$d['id'];
            $productId = (string)$d['product_id'];
            $stage = (string)$d['stage'];
            $onTrialStep = $this->sequences->isTrialStage($productId, $stage);

            if ($d['paying'] && ($onTrialStep || in_array($stage, ['complete', 'expired'], true))) {
                $first = $this->sequences->getFirstStep($productId, 'premium');
                $paid = $d['last_payment_at'] ? new DateTime($d['last_payment_at']) : null;
                if ($first && $paid && $paid >= $recentSince) {
                    $count('converted_to_premium_1');
                    $updates = ['status' => 'premium', 'stage' => $first['stage'], 'next_send' => $nowIso, 'started_at' => $nowIso, 'failures' => 0];
                } else {
                    $count('converted_no_email');
                    $updates = ['status' => 'premium', 'stage' => 'complete', 'next_send' => null];
                }
                if ($apply) {
                    $this->db->updateDrip($id, $updates);
                }
                continue;
            }

            if (!$onTrialStep || empty($d['started_at']) || $d['next_send'] === null) {
                continue;
            }
            $due = $this->sequences->anchoredDueAt($productId, $stage, $d['started_at']);
            if ($due === null) {
                continue;
            }
            if ($due >= $cutoff) {
                $dueIso = $due->format('Y-m-d\TH:i:s\Z');
                $current = new DateTime($d['next_send']);
                if (abs($current->getTimestamp() - $due->getTimestamp()) < 60) {
                    $count('already_anchored');
                    continue;
                }
                $count('reanchored');
                $updates = ['next_send' => $dueIso];
            } else {
                $later = $this->sequences->nextStepWithin($productId, $stage, $d['started_at'], $cutoff);
                if ($later) {
                    $count('trial_skipped');
                    $updates = ['stage' => $later['stage'], 'next_send' => $later['due']->format('Y-m-d\TH:i:s\Z')];
                } else {
                    $count('trial_expired');
                    $updates = ['stage' => 'expired', 'next_send' => null];
                }
            }
            if ($apply) {
                $this->db->updateDrip($id, $updates);
            }
        }

        ksort($counts);
        $this->logger->info('Trial convert ' . ($apply ? 'applied' : 'report') . ': ' . json_encode($counts));
        return $counts;
    }

    private static function envInt(string $name, int $default): int
    {
        $v = getenv($name);
        return ($v !== false && ctype_digit($v)) ? (int)$v : $default;
    }
}
