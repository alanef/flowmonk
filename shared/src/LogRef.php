<?php
/**
 * LogRef: how log lines name a subscriber.
 *
 * Logs identify a subscriber by FlowMonk's SQLite subscriber id ("sub#12") and/or
 * the Listmonk subscriber id ("lm#345"). Where neither is known yet, only the
 * domain is given ("domain example.com"). A full email address is never returned.
 */

class LogRef
{
    public const ADDRESS = '/[A-Za-z0-9._%+\'-]+@((?:[A-Za-z0-9-]+\.)+[A-Za-z]{2,})/';
    public static function subscriber(?int $subscriberId = null, ?int $listmonkId = null, ?string $email = null): string
    {
        $parts = [];
        if ($subscriberId !== null && $subscriberId > 0) {
            $parts[] = 'sub#' . $subscriberId;
        }
        if ($listmonkId !== null && $listmonkId > 0) {
            $parts[] = 'lm#' . $listmonkId;
        }
        if ($parts) {
            return implode(' ', $parts);
        }
        return 'domain ' . self::domain($email);
    }

    /** Domain part of an address, lower-cased; "unknown" if there isn't one. */
    public static function domain(?string $email): string
    {
        $at = strrpos((string)$email, '@');
        $domain = $at === false ? '' : strtolower(trim(substr((string)$email, $at + 1)));
        return $domain !== '' ? $domain : 'unknown';
    }

    /**
     * Last line of defence, applied to every log line: any email address left in
     * the text (an API error message, say) becomes "[address at <domain>]".
     */
    public static function redact(string $text): string
    {
        return preg_replace_callback(self::ADDRESS, fn($m) => '[address at ' . strtolower($m[1]) . ']', $text) ?? $text;
    }

    /** Convenience for a row that carries subscriber_id / id, listmonk_id and email. */
    public static function row(array $row): string
    {
        $sub = $row['subscriber_id'] ?? null;
        $lm = $row['listmonk_id'] ?? null;
        return self::subscriber(
            $sub !== null ? (int)$sub : null,
            $lm !== null ? (int)$lm : null,
            $row['email'] ?? null
        );
    }
}
