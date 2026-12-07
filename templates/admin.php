<?php

declare(strict_types=1);

/**
 * Admin settings template for Paymos Crypto Payments (`paymos_payments`).
 *
 * Stored secrets (`api_secret` and `webhook_secret`) are never rendered into HTML.
 *
 * @var array<string, mixed> $_
 */
$e = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

$apiKey = $e($_['api_key'] ?? '');
$hasApiSecret = !empty($_['has_api_secret']);
$projectId = $e($_['project_id'] ?? '');
$hasWebhookSecret = !empty($_['has_webhook_secret']);
$baseUrl = $e($_['base_url'] ?? 'https://api.paymos.io');
$defaultBaseUrl = $e($_['default_base_url'] ?? 'https://api.paymos.io');
$webhookTolerance = $e((string) ($_['webhook_tolerance'] ?? 300));
$environment = $e($_['environment'] ?? 'unconfigured');
$webhookUrl = $e($_['webhook_url'] ?? '');
$saveUrl = $e($_['save_url'] ?? '');
?>
<div id="paymos-payments-settings" class="section paymos-settings">
    <h2>Paymos Crypto Payments</h2>
    <p class="settings-hint">
        Configure your <a href="https://paymos.io" target="_blank" rel="noopener noreferrer">Paymos</a>
        custodial crypto payment credentials. Sandbox (<code>pk_test_*</code>) and Production
        (<code>pk_live_*</code>) share the single canonical endpoint <code>https://api.paymos.io</code>.
        Active mode: <strong id="paymos-env-badge"><?php echo $environment; ?></strong>.
    </p>

    <form id="paymos-settings-form" action="<?php echo $saveUrl; ?>" method="post" autocomplete="off">
        <div class="paymos-field">
            <label for="paymos_api_key">Payment API Key</label>
            <input
                type="text"
                id="paymos_api_key"
                name="api_key"
                value="<?php echo $apiKey; ?>"
                placeholder="pk_test_... or pk_live_..."
                autocomplete="off"
            />
        </div>

        <div class="paymos-field">
            <label for="paymos_api_secret">
                Payment API Secret
                <?php if ($hasApiSecret): ?>
                    <span class="paymos-badge">Configured</span>
                <?php endif; ?>
            </label>
            <input
                type="password"
                id="paymos_api_secret"
                name="api_secret"
                value=""
                placeholder="<?php echo $hasApiSecret ? 'Configured — leave blank to keep existing secret' : 'Enter your Paymos API secret'; ?>"
                autocomplete="new-password"
            />
        </div>

        <div class="paymos-field">
            <label for="paymos_project_id">Project ID</label>
            <input
                type="text"
                id="paymos_project_id"
                name="project_id"
                value="<?php echo $projectId; ?>"
                placeholder="prj_..."
                autocomplete="off"
            />
        </div>

        <div class="paymos-field">
            <label for="paymos_webhook_secret">
                Webhook Signing Secret
                <?php if ($hasWebhookSecret): ?>
                    <span class="paymos-badge">Configured</span>
                <?php endif; ?>
            </label>
            <input
                type="password"
                id="paymos_webhook_secret"
                name="webhook_secret"
                value=""
                placeholder="<?php echo $hasWebhookSecret ? 'Configured — leave blank to keep existing secret' : 'whsec_...'; ?>"
                autocomplete="new-password"
            />
        </div>

        <div class="paymos-field">
            <label for="paymos_base_url">API Base URL</label>
            <input
                type="url"
                id="paymos_base_url"
                name="base_url"
                value="<?php echo $baseUrl; ?>"
                placeholder="<?php echo $defaultBaseUrl; ?>"
                required
            />
            <span class="paymos-hint">Must be a public <code>https://</code> root URL (default: <code>https://api.paymos.io</code>).</span>
        </div>

        <div class="paymos-field">
            <label for="paymos_webhook_tolerance">Webhook Replay Window (seconds)</label>
            <input
                type="number"
                id="paymos_webhook_tolerance"
                name="webhook_tolerance"
                value="<?php echo $webhookTolerance; ?>"
                min="0"
                max="86400"
                step="1"
            />
            <span class="paymos-hint">Allowed clock skew for <code>X-Webhook-Signature</code> timestamps (0–86400, default 300).</span>
        </div>

        <div class="paymos-field">
            <label for="paymos_webhook_url">Nextcloud Webhook Endpoint URL</label>
            <div class="paymos-inline">
                <input
                    type="text"
                    id="paymos_webhook_url"
                    value="<?php echo $webhookUrl; ?>"
                    readonly
                />
                <button type="button" id="paymos-copy-webhook" class="button">Copy</button>
            </div>
            <span class="paymos-hint">
                Configure this URL in Paymos Dashboard &rarr; Developers &rarr; Webhooks.
                See <a href="https://paymos.io/docs/webhooks" target="_blank" rel="noopener noreferrer">Webhook Docs</a>.
            </span>
        </div>

        <div class="paymos-actions">
            <button type="submit" id="paymos-save-btn" class="primary">Save settings</button>
            <span id="paymos-settings-status" role="status" aria-live="polite"></span>
        </div>
    </form>
</div>
