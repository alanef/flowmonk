<?php
if (!class_exists('LogRef')) {
    require_once __DIR__ . '/../shared/LogRef.php'; // /var/www/html/shared in the image
}
/**
 * Webhook Handler
 *
 * Handles incoming product webhooks from Freemius and Freelib products.
 * FA-16: Uses SQLite for subscriber state management, Listmonk for list membership only.
 *
 * Note: Webhook payload uses 'plugin_id' field (from Freemius) but internally we treat
 * these as products. Variable names like $productId match internal terminology.
 *
 * Part of FA-4 epic: Consolidate Freemius webhook processing into email-helpers
 */

class WebhookHandler
{
    private SequenceDatabase $db;
    private Listmonk $listmonk;
    private bool $dryRun;

    public function __construct(SequenceDatabase $db, Listmonk $listmonk, bool $dryRun = false)
    {
        $this->db = $db;
        $this->listmonk = $listmonk;
        $this->dryRun = $dryRun;
    }

    /**
     * Handle incoming webhook request. $rawPayload is for tests; live requests read
     * the request body.
     */
    public function handle(?string $rawPayload = null): void
    {
        // Only accept POST requests
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->respond(405, ['error' => 'Method not allowed']);
            return;
        }

        // Get raw payload and signature header
        $payload = $rawPayload ?? file_get_contents('php://input');
        $signature = $_SERVER['HTTP_X_SIGNATURE'] ?? '';
        $clientIp = $this->getClientIp();
        $host = strtolower(preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? ''));
        $timestamp = date('c');

        // Parse payload
        $data = json_decode($payload, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $this->log('warning', "Invalid JSON payload from $clientIp");
            $this->respond(400, ['error' => 'Invalid JSON payload']);
            return;
        }

        // Extract product_id (called plugin_id in Freemius webhook payload)
        $productId = $data['plugin_id'] ?? null;
        if (empty($productId)) {
            $this->log('warning', "Missing plugin_id from $clientIp");
            $this->respond(400, ['error' => 'Missing plugin_id']);
            return;
        }

        // Log incoming webhook
        $eventType = $data['type'] ?? 'unknown';
        $this->log('info', "Webhook received: product=$productId, event=$eventType, ip=$clientIp, host=$host");

        // Look up product in database
        $product = $this->db->getProductById($productId);
        if (!$product) {
            $this->log('warning', "Unknown product_id: $productId from $clientIp");
            $this->respond(400, ['error' => 'Unknown plugin_id', 'plugin_id' => $productId]);
            return;
        }

        // Verify based on product type
        $productType = $product['type'] ?? 'freemius';

        if ($productType === 'freemius') {
            // HMAC verification required. FA-27: the secret lives in FREEMIUS_HMAC_{id};
            // the products table copy is a fallback until every product has moved
            $secret = getenv("FREEMIUS_HMAC_$productId") ?: ($product['hmac_secret'] ?? '');

            if (empty($secret)) {
                $this->log('error', "No HMAC secret configured for freemius product $productId");
                $this->respond(500, ['error' => 'HMAC secret not configured for this product']);
                return;
            }

            if (empty($signature)) {
                $this->log('warning', "Missing X-Signature header for freemius product $productId from $clientIp");
                $this->respond(401, ['error' => 'Missing signature']);
                return;
            }

            // Calculate expected signature
            $calculated = hash_hmac('sha256', $payload, $secret);

            // Timing-safe comparison
            if (!hash_equals($calculated, $signature)) {
                $this->log('warning', "HMAC verification failed for product $productId from $clientIp");
                $this->respond(401, ['error' => 'Invalid signature']);
                return;
            }

            $this->log('debug', "HMAC verification passed for product $productId");
        } else {
            // freelib/other: no HMAC possible (the plugin code is public), so submissions
            // are screened by FreelibGuard below instead
            $this->log('debug', "Product $productId ($productType) validated by existence");
        }
        $isFreelib = $productType !== 'freemius';

        // Webhook verified - transform payload
        $this->log('info', "Webhook verified: product=$productId, type=$productType, event=$eventType");

        // FA-27: licence history. Failures are logged, never allowed to fail the webhook
        if (!$isFreelib && !$this->dryRun) {
            try {
                require_once __DIR__ . '/../shared/LicenceHistory.php';
                if ((new LicenceHistory($this->db))->applyWebhook((string)$productId, $data)) {
                    $this->log('info', "Licence history updated: product=$productId, event=$eventType");
                }
            } catch (Throwable $e) {
                $this->log('error', "Licence history update failed: product=$productId, event=$eventType: " . $e->getMessage());
            }
        }

        // FA-31: held addresses and domains (FLOWMONK_HOLD) never reach Listmonk or a
        // drip, whatever the event or product type. Logs carry the domain only. Freelib
        // gets the same response as every other freelib outcome; Freemius gets a 200
        $user = $data['objects']['user'] ?? null;
        if ($this->holdList()->matches($user['email'] ?? null)) {
            $domain = HoldList::domainOf($user['email'] ?? null);
            $this->log('info', "Webhook held: product=$productId, type=$productType, event=$eventType, domain=$domain");
            if ($isFreelib) {
                $this->respondFreelibAccepted();
                return;
            }
            $this->respond(200, [
                'success' => true,
                'skipped' => true,
                'message' => 'Webhook skipped',
                'plugin_id' => $productId,
                'event_type' => $eventType
            ]);
            return;
        }

        // Check if webhook has user data with email - skip if not
        $user = $data['objects']['user'] ?? null;
        if ($isFreelib && !$this->dryRun) {
            // Same response for every outcome, so a scripter can't tell what was accepted
            $siteUrl = $data['objects']['install']['url'] ?? null;
            $outcome = $this->getFreelibGuard()->check($productId, (string)($user['email'] ?? ''), $clientIp, $host, is_string($siteUrl) ? $siteUrl : null);
            if ($outcome !== 'accepted') {
                $this->log('info', "Freelib submission dropped: product=$productId, reason=$outcome, ip=$clientIp, host=$host");
                $this->respondFreelibAccepted();
                return;
            }
        }

        if (empty($user) || empty($user['email'])) {
            $this->log('info', "Skipping webhook: no user email data (event=$eventType, product=$productId)");
            $this->respond(200, [
                'success' => true,
                'skipped' => true,
                'message' => 'Webhook skipped: no user email data',
                'plugin_id' => $productId,
                'event_type' => $eventType
            ]);
            return;
        }

        // Transform to subscriber format
        $transformed = $this->transformPayload($data, $productId);

        if ($this->dryRun) {
            $this->log('debug', "[DRY-RUN] Would process webhook for product $productId");
            $this->respond(200, [
                'success' => true,
                'dry_run' => true,
                'message' => 'Webhook verified and transformed (dry run - not processed)',
                'plugin_id' => $productId,
                'product_type' => $productType,
                'event_type' => $eventType,
                'transformed' => $transformed
            ]);
            return;
        }

        // FA-16: Create/update subscriber in SQLite and Listmonk
        try {
            $result = $this->processSubscriber($transformed, $productId, $eventType, $isFreelib);

            if ($isFreelib) {
                $this->respondFreelibAccepted();
                return;
            }

            $this->respond(200, [
                'success' => true,
                'message' => 'Webhook processed successfully',
                'plugin_id' => $productId,
                'product_type' => $productType,
                'event_type' => $eventType,
                'action' => $result['action'],
                'subscriber_id' => $result['subscriber_id'],
                'listmonk_id' => $result['listmonk_id'] ?? null
            ]);
        } catch (Exception $e) {
            $this->log('error', "Failed to process subscriber: " . $e->getMessage());
            $this->respond(500, [
                'error' => 'Failed to process subscriber',
                'message' => $e->getMessage(),
                'plugin_id' => $productId,
                'event_type' => $eventType
            ]);
        }
    }

    /**
     * Process subscriber in SQLite and Listmonk
     * FA-16: SQLite is source of truth for drip state, Listmonk for list membership
     */
    private function processSubscriber(array $transformed, string $productId, string $eventType, bool $isFreelib = false): array
    {
        $email = $transformed['email'];
        $name = $transformed['name'];
        $listmonkAttribs = $transformed['listmonk_attribs']; // Minimal attribs for Listmonk
        $listId = $transformed['list_id'];
        $status = $transformed['status'];
        $isActive = $transformed['is_active'];
        $shouldInitDrip = $transformed['init_drip'];

        $this->log('debug', "Processing subscriber, domain " . LogRef::domain($email));

        // 1. Find or create subscriber in Listmonk (for list membership)
        $listmonkId = null;
        $action = 'created';
        $existing = $this->listmonk->findSubscriberByEmail($email);

        if ($existing) {
            $listmonkId = $existing['id'];
            $action = 'updated';
            $this->log('debug', "Found existing subscriber lm#$listmonkId");

            // FA-16: Only update Listmonk if something actually changed AND safe to update
            // Avoid updateSubscriber calls which can trigger DOI re-confirmation emails
            $existingAttribs = $existing['attribs'] ?? [];
            $existingName = $existing['name'] ?? '';
            $existingStatus = $existing['status'] ?? 'enabled';

            // Blocklisted addresses (unsubscribed, or never confirmed and timed out of
            // dunning) act as a suppression list: a freelib opt-in must not re-add them
            if ($isFreelib && $existingStatus === 'blocklisted') {
                $this->log('info', "[" . LogRef::subscriber(null, $listmonkId !== null ? (int)$listmonkId : null, $email) . "] Freelib opt-in for blocklisted subscriber - suppressed");
                return [
                    'action' => 'suppressed',
                    'subscriber_id' => null,
                    'listmonk_id' => $listmonkId
                ];
            }

            // Check if marketing_allowed changed
            $existingMarketingAllowed = $existingAttribs['marketing_allowed'] ?? false;
            $newMarketingAllowed = $listmonkAttribs['marketing_allowed'] ?? false;
            $existingMarketingBool = ($existingMarketingAllowed === true || $existingMarketingAllowed === 'true');
            $newMarketingBool = ($newMarketingAllowed === true || $newMarketingAllowed === 'true');
            $marketingChanged = ($existingMarketingBool !== $newMarketingBool);

            // Determine if Listmonk status should change based on marketing_allowed
            // Logic:
            // - If Freemius marketing = false → always blocklist
            // - If Freemius marketing = true AND previous attribute was false → re-enable (Freemius re-opt-in)
            // - If Freemius marketing = true AND previous attribute was true/not set → don't change (respect Listmonk unsubscribe)
            $newStatus = null;
            if (!$newMarketingBool) {
                // Freemius opt-out: always blocklist
                if ($existingStatus !== 'blocklisted') {
                    $newStatus = 'blocklisted';
                    $this->log('info', "[" . LogRef::subscriber(null, $listmonkId !== null ? (int)$listmonkId : null, $email) . "] Freemius marketing=false, blocklisting subscriber");
                }
            } elseif ($newMarketingBool && !$existingMarketingBool && $existingStatus === 'blocklisted') {
                // Freemius re-opt-in: previous attribute was false, now true → re-enable
                $newStatus = 'enabled';
                $this->log('info', "[" . LogRef::subscriber(null, $listmonkId !== null ? (int)$listmonkId : null, $email) . "] Freemius marketing re-opt-in, re-enabling subscriber");
            }
            // If marketing=true but previous was also true/not set, don't change status
            // This respects any Listmonk-side unsubscribe

            // Check if name changed
            $nameChanged = ($existingName !== $name && !empty($name));

            $needsUpdate = $marketingChanged || $nameChanged || $newStatus !== null;

            if ($needsUpdate) {
                // Something changed - check if safe to update
                $isSafeToUpdate = true;

                if ($listId) {
                    $isDoubleOptIn = $this->listmonk->isDoubleOptIn($listId);
                    if ($isDoubleOptIn) {
                        // Check subscriber's status on this list
                        $subStatus = $this->getSubscriptionStatus($existing, $listId);
                        if ($subStatus === 'unconfirmed') {
                            $isSafeToUpdate = false;
                            $this->log('info', "[" . LogRef::subscriber(null, $listmonkId !== null ? (int)$listmonkId : null, $email) . "] Skipping Listmonk update: DOI list + unconfirmed (would trigger re-confirmation)");
                        }
                    }
                }

                if ($isSafeToUpdate) {
                    $changes = [];
                    if ($marketingChanged) $changes[] = "marketing_allowed: $existingMarketingBool -> $newMarketingBool";
                    if ($nameChanged) $changes[] = "name changed";
                    if ($newStatus) $changes[] = "status: $existingStatus -> $newStatus";
                    $this->log('info', "[" . LogRef::subscriber(null, $listmonkId !== null ? (int)$listmonkId : null, $email) . "] Updating Listmonk: " . implode(', ', $changes));
                    $this->listmonk->updateSubscriber($listmonkId, $listmonkAttribs, $name, $newStatus);
                }
            } else {
                $this->log('debug', "[" . LogRef::subscriber(null, $listmonkId !== null ? (int)$listmonkId : null, $email) . "] No changes detected, skipping Listmonk update");
            }

            // Add to list if not already a member
            if ($listId && !$this->listmonk->isSubscriberInList($existing, $listId)) {
                $this->log('debug', "Adding subscriber $listmonkId to list $listId");
                $this->listmonk->addSubscribersToList([$listmonkId], $listId);
            }
        } else {
            // Create new subscriber in Listmonk
            // Set initial status based on marketing_allowed
            $newMarketingAllowed = $listmonkAttribs['marketing_allowed'] ?? false;
            $newMarketingBool = ($newMarketingAllowed === true || $newMarketingAllowed === 'true');
            $initialStatus = $newMarketingBool ? 'enabled' : 'blocklisted';

            $this->log('info', "Creating new subscriber, domain " . LogRef::domain($email) . " (status: $initialStatus)");
            $listIds = $listId ? [$listId] : [];
            $newSubscriber = $this->listmonk->createSubscriber($email, $name, $listmonkAttribs, $listIds, $initialStatus);
            $listmonkId = $newSubscriber['id'] ?? null;
        }

        // 2. Create/update subscriber in SQLite
        $subscriber = $this->db->getOrCreateSubscriber($email, $listmonkId);
        $subscriberId = (int)$subscriber['id'];

        $this->log('debug', "SQLite subscriber ID: $subscriberId, Listmonk ID: $listmonkId");

        // 3. Initialize or update drip state in SQLite
        $existingDrip = $shouldInitDrip ? $this->db->getDrip($subscriberId, $productId) : null;
        if ($shouldInitDrip && $existingDrip) {
            $shouldInitDrip = self::decideDripInit($eventType, $status, $existingDrip['status'] ?? null);
        }
        if ($shouldInitDrip) {
            $firstStage = $status . '_1'; // e.g., 'free_1', 'trial_1', 'premium_1'
            $nextSend = (new DateTime('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');

            $this->db->initializeDrip($subscriberId, $productId, $status, $firstStage, $nextSend);
            $this->log('info', "[" . LogRef::subscriber($subscriberId, $listmonkId !== null ? (int)$listmonkId : null, $email) . "] Initialized drip for product $productId: status=$status, stage=$firstStage");
        } else {
            // Just update the existing drip record with new event/status
            $existingDrip = $this->db->getDrip($subscriberId, $productId);
            if ($existingDrip) {
                $updates = [
                    'last_event' => $eventType,
                    'is_active' => $isActive ? 1 : 0,
                ];

                // Handle uninstall - mark as inactive but don't stop drip
                if ($eventType === 'install.uninstalled') {
                    $updates['is_active'] = 0;
                }

                $this->db->updateDrip((int)$existingDrip['id'], $updates);
                $this->log('debug', "[" . LogRef::subscriber($subscriberId, $listmonkId !== null ? (int)$listmonkId : null, $email) . "] Updated drip for product $productId: event=$eventType");
            } else {
                // No existing drip and not initializing - create one anyway for tracking
                $this->db->getOrCreateDrip($subscriberId, $productId, $status);
                $this->log('debug', "[" . LogRef::subscriber($subscriberId, $listmonkId !== null ? (int)$listmonkId : null, $email) . "] Created tracking drip for product $productId (no sequence)");
            }
        }

        return [
            'action' => $action,
            'subscriber_id' => $subscriberId,
            'listmonk_id' => $listmonkId
        ];
    }

    /**
     * Transform webhook payload
     * FA-16: Separates SQLite state from Listmonk attributes
     */
    private function transformPayload(array $data, string $productId): array
    {
        $user = $data['objects']['user'] ?? [];
        $install = $data['objects']['install'] ?? [];
        $eventType = $data['type'] ?? 'unknown';

        // Extract user info
        $email = $user['email'] ?? null;
        $firstName = $user['first'] ?? '';
        $lastName = $user['last'] ?? '';
        $name = trim("$firstName $lastName");
        $marketingAllowed = $user['is_marketing_allowed'] ?? false;
        $freemiusUserId = $user['id'] ?? null;

        // Extract install info
        $country = $install['country_code'] ?? null;
        $isActive = $install['is_active'] ?? true;

        // Determine status (free, trial, premium). FA-30: an active licence in
        // licence_history (updated from this webhook just before) means premium
        $licenceStatus = $freemiusUserId ? $this->db->licenceStatus((int)$freemiusUserId, (string)$productId) : null;
        $status = self::resolveStatus($install, $licenceStatus);

        // Whether this event could start a sequence; processSubscriber decides against the existing drip
        $shouldInitDrip = self::decideDripInit($eventType, $status, null);

        // Minimal attributes for Listmonk (only what's needed there)
        $listmonkAttribs = [
            'marketing_allowed' => $marketingAllowed,
        ];

        // Add freemius user ID if present (for cross-referencing)
        if ($freemiusUserId) {
            $listmonkAttribs['freemius_user_id'] = $freemiusUserId;
        }

        // Add country if present
        if ($country) {
            $listmonkAttribs['country'] = $country;
        }

        return [
            'email' => $email,
            'name' => $name,
            'listmonk_attribs' => $listmonkAttribs,
            'list_id' => $this->db->getProductById($productId)['list_id'] ?? null,
            'status' => $status,
            'is_active' => $isActive,
            'init_drip' => $shouldInitDrip,
        ];
    }

    /**
     * FA-30: subscriber status. An active licence in licence_history wins, since a
     * converted card trial's install can still carry trial_plan_id.
     */
    public static function resolveStatus(array $install, ?string $licenceStatus): string
    {
        return $licenceStatus === 'active' ? 'premium' : self::determineStatus($install);
    }

    /**
     * Determine subscriber status based on install data
     */
    private static function determineStatus(array $install): string
    {
        // Check for trial first
        if (!empty($install['trial_plan_id'])) {
            return 'trial';
        }

        // Check for premium (has license)
        if (!empty($install['is_premium']) && !empty($install['license_id'])) {
            return 'premium';
        }

        return 'free';
    }

    /**
     * Check if event type indicates a status change
     */
    public static function isStatusChangeEvent(string $eventType): bool
    {
        $statusChangeEvents = [
            'license.created',
            'license.activated',
            'license.extended',
            'license.cancelled',
            'license.expired',
            'license.refunded',
            'payment.created',
            'install.trial.started',
            'install.trial_started', // FA-30: the old, wrong name, kept in case it was ever sent
            'subscription.created',
            'subscription.cancelled',
        ];
        return in_array($eventType, $statusChangeEvents);
    }

    /**
     * Whether this event starts a sequence. A new install always does. A status event
     * only does when the status actually changes (FA-30: a licence event mid-trial used
     * to restart trial_1 and reset started_at).
     */
    public static function decideDripInit(string $eventType, string $status, ?string $existingStatus): bool
    {
        if ($eventType === 'install.installed') {
            return true;
        }
        return self::isStatusChangeEvent($eventType) && $status !== $existingStatus;
    }

    /**
     * Get subscriber's subscription status for a specific list
     */
    private function getSubscriptionStatus(array $subscriber, int $listId): ?string
    {
        $lists = $subscriber['lists'] ?? [];
        foreach ($lists as $list) {
            if (($list['id'] ?? null) === $listId) {
                return $list['subscription_status'] ?? null;
            }
        }
        return null;
    }

    /**
     * Uniform freelib response: identical for accepted, dropped and suppressed submissions
     */
    private function respondFreelibAccepted(): void
    {
        $this->respond(200, ['success' => true]);
    }

    private function holdList(): HoldList
    {
        require_once __DIR__ . '/../shared/HoldList.php';
        return HoldList::fromEnv();
    }

    protected function getFreelibGuard(): FreelibGuard
    {
        require_once __DIR__ . '/FreelibGuard.php';
        return new FreelibGuard($this->db);
    }

    /**
     * Client IP. Behind Coolify's Traefik, REMOTE_ADDR is the proxy; Traefik discards
     * untrusted X-Forwarded-For and appends the real peer, so the last entry is used.
     * Forwarded headers are only trusted when the direct peer is a private address.
     */
    private function getClientIp(): string
    {
        $remote = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        $isPrivatePeer = filter_var($remote, FILTER_VALIDATE_IP)
            && !filter_var($remote, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        if ($isPrivatePeer) {
            $forwarded = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '';
            if ($forwarded !== '') {
                $parts = array_map('trim', explode(',', $forwarded));
                $last = end($parts);
                if (filter_var($last, FILTER_VALIDATE_IP)) {
                    return $last;
                }
            }
            $realIp = trim($_SERVER['HTTP_X_REAL_IP'] ?? '');
            if (filter_var($realIp, FILTER_VALIDATE_IP)) {
                return $realIp;
            }
        }
        return $remote;
    }

    /**
     * Send JSON response
     */
    private function respond(int $statusCode, array $data): void
    {
        http_response_code($statusCode);
        header('Content-Type: application/json');
        echo json_encode($data);
    }

    /**
     * Log message
     */
    private function log(string $level, string $message): void
    {
        $timestamp = date('Y-m-d H:i:s');
        $prefix = strtoupper($level);
        error_log("[$timestamp] [$prefix] [WebhookHandler] " . LogRef::redact($message));
    }
}