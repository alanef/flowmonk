<?php
/**
 * Freemius API Client (FA-27)
 *
 * Read-only access to one Freemius product with its product-scope bearer token,
 * taken from the FREEMIUS_TOKEN_{product_id} environment variable. The token is
 * never logged or included in exception messages.
 */

class FreemiusClient
{
    private const BASE_URL = 'https://api.freemius.com/v1';
    public const PAGE_SIZE = 50;

    private string $productId;
    private string $token;
    private int $maxRetries;

    public function __construct(string $productId, ?string $token = null, int $maxRetries = 5)
    {
        $this->productId = $productId;
        $this->token = $token ?? (getenv("FREEMIUS_TOKEN_$productId") ?: '');
        $this->maxRetries = $maxRetries;

        if ($this->token === '') {
            throw new RuntimeException("FREEMIUS_TOKEN_$productId is not set");
        }
    }

    public static function hasToken(string $productId): bool
    {
        return (getenv("FREEMIUS_TOKEN_$productId") ?: '') !== '';
    }

    /**
     * One page of a product collection, e.g. licenses, subscriptions, payments, trials.
     * Freemius can return a short page before the end of a collection (payments do),
     * so callers must page until an empty result, not until a short one.
     */
    public function page(string $collection, int $offset, array $params = []): array
    {
        $query = http_build_query($params + ['count' => self::PAGE_SIZE, 'offset' => $offset]);
        return $this->request("products/{$this->productId}/$collection.json?$query")[$collection] ?? [];
    }

    public function getUser(int $userId): array
    {
        return $this->request("products/{$this->productId}/users/$userId.json");
    }

    public function getPlans(): array
    {
        return $this->request("products/{$this->productId}/plans.json")['plans'] ?? [];
    }

    private function request(string $path): array
    {
        $url = self::BASE_URL . '/' . $path;
        $endpoint = strtok($path, '?');

        for ($attempt = 1; $attempt <= $this->maxRetries; $attempt++) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 60,
                CURLOPT_HTTPHEADER => [
                    'Authorization: Bearer ' . $this->token,
                    'Accept: application/json',
                    'User-Agent: FlowMonk/1 (+https://fullworks.net)',
                ],
            ]);
            $response = curl_exec($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            $retryable = $response === false || $httpCode === 429 || $httpCode >= 500;
            if ($retryable && $attempt < $this->maxRetries) {
                sleep(min(2 ** $attempt, 30));
                continue;
            }
            if ($response === false) {
                throw new RuntimeException("Freemius request failed: $endpoint");
            }
            if ($httpCode >= 400) {
                throw new RuntimeException("Freemius API error ($httpCode): $endpoint");
            }

            $decoded = json_decode($response, true);
            if (!is_array($decoded)) {
                throw new RuntimeException("Freemius returned invalid JSON: $endpoint");
            }
            return $decoded;
        }

        throw new RuntimeException("Freemius request failed after {$this->maxRetries} attempts: $endpoint");
    }

}
