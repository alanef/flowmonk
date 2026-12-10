<?php
if (!class_exists('LogRef')) {
    // /app/shared in the image; shared/src when run from the repository (tests)
    $logRef = __DIR__ . '/../shared/LogRef.php';
    require_once is_file($logRef) ? $logRef : __DIR__ . '/../../shared/src/LogRef.php';
}
/**
 * Logger - Simple file-based logging with daily files, kept LOG_RETENTION_DAYS (14).
 *
 * Name subscribers with LogRef, never by email address.
 */

class Logger
{
    private string $logDir;
    private string $level;

    private const LEVELS = [
        'debug' => 0,
        'info' => 1,
        'warn' => 2,
        'error' => 3,
    ];

    public function __construct(string $logDir = '/var/log/drip', string $level = 'info')
    {
        $this->logDir = rtrim($logDir, '/');
        $this->level = strtolower($level);

        if (!is_dir($this->logDir)) {
            mkdir($this->logDir, 0755, true);
        }
    }

    /**
     * Log a debug message
     */
    public function debug(string $message, array $context = []): void
    {
        $this->log('debug', $message, $context);
    }

    /**
     * Log an info message
     */
    public function info(string $message, array $context = []): void
    {
        $this->log('info', $message, $context);
    }

    /**
     * Log a warning message
     */
    public function warn(string $message, array $context = []): void
    {
        $this->log('warn', $message, $context);
    }

    /**
     * Log an error message
     */
    public function error(string $message, array $context = []): void
    {
        $this->log('error', $message, $context);
    }

    /**
     * Write a log entry
     */
    private function log(string $level, string $message, array $context = []): void
    {
        // Check if we should log this level
        if (self::LEVELS[$level] < self::LEVELS[$this->level]) {
            return;
        }

        // Format context if provided
        if (!empty($context)) {
            $contextStr = json_encode($context, JSON_UNESCAPED_SLASHES);
            $message .= " $contextStr";
        }

        // Build log line
        $timestamp = date('Y-m-d H:i:s');
        $levelUpper = strtoupper($level);
        $line = "[$timestamp] $levelUpper: " . LogRef::redact($message) . "\n";

        // Write to daily log file
        $logFile = $this->logDir . '/drip-' . date('Y-m-d') . '.log';
        file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);

        // Also echo to stdout for manual runs. run-logged.sh (cron) sets
        // LOG_STDOUT=false: its stdout is a file, so echoing would write every line twice.
        if ($this->echoToStdout()) {
            echo $line;
        }
    }

    /** Echo log lines to stdout unless LOG_STDOUT=false. */
    private function echoToStdout(): bool
    {
        $setting = getenv('LOG_STDOUT');
        return $setting === false || $setting === '' || filter_var($setting, FILTER_VALIDATE_BOOLEAN);
    }

    /** Days log files are kept: LOG_RETENTION_DAYS, default 14, at least 1. */
    public static function retentionDays(): int
    {
        $days = trim((string)getenv('LOG_RETENTION_DAYS'));
        return ctype_digit($days) && (int)$days >= 1 ? (int)$days : 14;
    }

    /**
     * Delete log files older than N days (default LOG_RETENTION_DAYS): the daily
     * drip-*.log files, the dated cron-*.log and licence-sync-*.log files that
     * cron writes, and the old undated cron.log and licence-sync.log.
     */
    public function cleanOldLogs(?int $keepDays = null): int
    {
        $deleted = 0;
        $cutoff = time() - (($keepDays ?? self::retentionDays()) * 86400);

        $files = array_merge(
            glob($this->logDir . '/drip-*.log') ?: [],
            glob($this->logDir . '/cron-*.log') ?: [],
            glob($this->logDir . '/licence-sync-*.log') ?: [],
            // Undated files cron wrote before it switched to dated ones: nothing
            // appends to them now, so they go once they are older than the limit.
            glob($this->logDir . '/{cron,licence-sync}.log', GLOB_BRACE) ?: []
        );
        foreach ($files as $file) {
            if (filemtime($file) < $cutoff) {
                unlink($file);
                $deleted++;
            }
        }

        return $deleted;
    }

    /**
     * Get the current log file path
     */
    public function getCurrentLogFile(): string
    {
        return $this->logDir . '/drip-' . date('Y-m-d') . '.log';
    }
}
