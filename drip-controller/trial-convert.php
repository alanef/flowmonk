<?php
/**
 * FA-30 one-off trial clean-up. Report-only unless --apply.
 *
 *   docker exec drip-controller php /app/trial-convert.php           # counts, changes nothing
 *   docker exec drip-controller php /app/trial-convert.php --apply   # on Alan's go only
 *
 * Moves paying customers off the trial path and re-anchors the remaining trial drips
 * on the trial start (see src/TrialConvert.php). Run it after the live trial sequence
 * delays are corrected, because re-anchoring uses them. Prints counts only.
 */

define('LOG_DIR', '/var/log/drip');
define('DATA_DIR', '/data');

require_once __DIR__ . '/src/Logger.php';
require_once __DIR__ . '/shared/SequenceDatabase.php';
require_once __DIR__ . '/src/SequenceManager.php';
require_once __DIR__ . '/src/TrialConvert.php';

$apply = in_array('--apply', $argv, true);
$logger = new Logger(LOG_DIR, getenv('LOG_LEVEL') ?: 'info');
$db = new SequenceDatabase(DATA_DIR);
$counts = (new TrialConvert($db, SequenceManager::fromDatabase(DATA_DIR), $logger))->run($apply);

echo json_encode(['mode' => $apply ? 'apply' : 'report', 'counts' => $counts], JSON_PRETTY_PRINT) . "\n";
