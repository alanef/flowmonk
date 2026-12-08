<?php
/**
 * Hold list (FA-31): domains and addresses FlowMonk must never add to Listmonk or
 * email, read from FLOWMONK_HOLD (comma or whitespace separated, set in Coolify).
 *
 * - Empty or unset: holds nothing.
 * - Case-insensitive.
 * - An entry with an "@" and a local part is an address and matches exactly.
 * - Any other entry is a domain (a leading "@" or "." is ignored) and matches that
 *   domain or a subdomain of it: example.com holds a@example.com and
 *   a@mail.example.com, never a@badexample.com.
 *
 * Log with domainOf(), never the address.
 */

class HoldList
{
    /** @var array<string, true> */
    private array $addresses = [];
    /** @var array<string, true> */
    private array $domains = [];

    public function __construct(?string $spec)
    {
        foreach (preg_split('/[\s,;]+/', strtolower((string)$spec), -1, PREG_SPLIT_NO_EMPTY) as $entry) {
            $at = strpos($entry, '@');
            if ($at !== false && $at > 0) {
                $this->addresses[$entry] = true;
                continue;
            }
            $domain = ltrim($entry, '@.');
            if ($domain !== '') {
                $this->domains[$domain] = true;
            }
        }
    }

    public static function fromEnv(): self
    {
        $spec = getenv('FLOWMONK_HOLD');
        return new self($spec === false ? null : $spec);
    }

    public function isEmpty(): bool
    {
        return !$this->addresses && !$this->domains;
    }

    public function matches(?string $email): bool
    {
        $email = strtolower(trim((string)$email));
        if ($email === '' || $this->isEmpty()) {
            return false;
        }
        if (isset($this->addresses[$email])) {
            return true;
        }
        $domain = self::domainOf($email);
        while ($domain !== '') {
            if (isset($this->domains[$domain])) {
                return true;
            }
            $dot = strpos($domain, '.');
            $domain = $dot === false ? '' : substr($domain, $dot + 1);
        }
        return false;
    }

    /** The domain part only, lower case, for logs */
    public static function domainOf(?string $email): string
    {
        $email = strtolower(trim((string)$email));
        $at = strrpos($email, '@');
        return $at === false ? '' : substr($email, $at + 1);
    }
}
