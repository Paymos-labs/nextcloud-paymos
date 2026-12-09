# Paymos Crypto Payments for Nextcloud

[![CI](https://github.com/Paymos-labs/nextcloud-paymos/actions/workflows/ci.yml/badge.svg)](https://github.com/Paymos-labs/nextcloud-paymos/actions/workflows/ci.yml)

Official [Paymos](https://paymos.io) payment integration app (`paymos_payments`) for **Nextcloud 29, 30, and 31** (PHP 8.1–8.4, zero external dependencies).

Paymos is a custodial crypto payment processor accepting **5 assets** — 4 stablecoins (`USDT`, `USDC`, `USD1`, `DAI`) and 1 gold-backed asset (`XAUT`) — across **13 mainnet deposit networks** (`TRC20`, `ERC20`, `BEP20`, `POLYGON`, `ARBITRUM`, `OPTIMISM`, `BASE`, `TON`, `AVAX`, `SOL`, `NEAR`, `PLASMA`, `SUI`) and **11 withdrawal networks** (`NEAR` and `SUI` are deposit-only).

## Features

- **Zero external dependencies:** Pure PHP 8.1+ using `ext-curl` (HTTPS-only, strict TLS verification, redirects disabled) with a native PHP stream fallback and Nextcloud `OCP` interfaces.
- **Single canonical endpoint:** Uses `https://api.paymos.io` for both Sandbox (`pk_test_*` / `rk_test_*`) and Production (`pk_live_*` / `rk_live_*`), with strict `https://` base URL validation rejecting cleartext HTTP, localhost, private/loopback/link-local/reserved IPs, userinfo, query/fragment, and non-root paths.
- **Canonical HMAC-SHA256 signing:** Signs requests with `X-Request-Timestamp` and `Authorization: HMAC-SHA256 {api_key}:{base64}` over `{timestamp}\n{METHOD}\n{path}\n{query}\n{body_hash}` (with empty string `""` for body-less requests).
- **Admin-only invoice & refund routes:** Create, list, inspect, and cancel invoices (`POST /v1/invoices`, `GET /v1/invoices`, `GET /v1/invoices/{id}`, `POST /v1/invoices/{id}/cancel`) and initiate server-calculated refunds (`POST /v1/refunds`). Fiat-priced invoices automatically omit `network`.
- **Fail-closed webhook receiver & event bus:** Verifies `X-Webhook-Signature` (`t={unix},v1={hex}`) against raw request bytes before JSON decoding, supports dual-`v1` secret rotation with constant-time comparison (`hash_equals`) and bounded replay protection (`0..86400s`, default `300s`), and dispatches `OCA\PaymosPayments\Event\WebhookReceivedEvent` on Nextcloud's event dispatcher.
- **Pricing & custody model:** Standard 1.0% processing fee on settled incoming transfers (configurable 0%–100% pass-through to the payer), no Paymos withdrawal commission (subsidised network fee only), unified per-asset merchant balances kept separately in the Paymos double-entry ledger, and automated AML/KYT screening in Production.

## Installation

### From Nextcloud App Store

1. Open **Apps** in Nextcloud as an administrator.
2. Search for **Paymos Crypto Payments** (`paymos_payments`) under **Integration**.
3. Click **Download and enable**.

### Manual Installation

```bash
cd /path/to/nextcloud/custom_apps
git clone https://github.com/Paymos-labs/nextcloud-paymos.git paymos_payments
sudo -u www-data php /path/to/nextcloud/occ app:enable paymos_payments
```

## Configuration

1. Open **Administration settings → Additional settings → Paymos Crypto Payments**.
2. Enter your **Payment API Key** (`pk_test_*` for Sandbox or `pk_live_*` for Production), **Payment API Secret**, **Project ID**, and **Webhook Signing Secret** (`whsec_*`).
3. Leave **API Base URL** set to `https://api.paymos.io`.
4. Copy the displayed **Nextcloud Webhook Endpoint URL** (`https://your-nextcloud.example.com/apps/paymos_payments/webhook`) into **Paymos Dashboard → Developers → Webhooks**.

Stored secrets (`api_secret` and `webhook_secret`) are masked and never echoed back into HTML or JSON responses.

## Nextcloud App Routes

All merchant operations under `/apps/paymos_payments/v1/*` require Nextcloud administrator authentication and CSRF verification:

| Method | Nextcloud Route | Controller Action | Upstream Paymos API |
| --- | --- | --- | --- |
| `POST` | `/apps/paymos_payments/v1/invoices` | `invoice#create` | `POST /v1/invoices` |
| `GET` | `/apps/paymos_payments/v1/invoices` | `invoice#index` | `GET /v1/invoices` |
| `GET` | `/apps/paymos_payments/v1/invoices/{id}` | `invoice#show` | `GET /v1/invoices/{id}` |
| `POST` | `/apps/paymos_payments/v1/invoices/{id}/cancel` | `invoice#cancel` | `POST /v1/invoices/{id}/cancel` |
| `POST` | `/apps/paymos_payments/v1/refunds` | `invoice#refund` | `POST /v1/refunds` |
| `POST` | `/apps/paymos_payments/settings` | `settings#save` | Local `OCP\IAppConfig` |
| `POST` | `/apps/paymos_payments/webhook` | `webhook#receive` | Public signed Paymos webhook |

### Error Responses (RFC 9457)

All error responses from `paymos_payments` endpoints return canonical Paymos RFC 9457 Problem Details with `Content-Type: application/problem+json; charset=utf-8`, `X-Content-Type-Options: nosniff`, and `Cache-Control: no-store`. Raw exception messages, internal paths, and secrets are never echoed in HTTP error bodies:

```json
{
  "type": "https://paymos.io/docs/errors/codes#invalid_invoice_request",
  "title": "Bad Request",
  "status": 400,
  "detail": "Invalid invoice request parameters.",
  "code": "invalid_invoice_request"
}
```

## Subscribing to Verified Webhooks in Another Nextcloud App

Register a listener for `OCA\PaymosPayments\Event\WebhookReceivedEvent` in your app's `Application::register()`:

```php
use OCA\PaymosPayments\Event\WebhookReceivedEvent;
use OCP\AppFramework\Bootstrap\IRegistrationContext;

public function register(IRegistrationContext $context): void
{
    $context->registerEventListener(
        WebhookReceivedEvent::class,
        YourPaymentEventListener::class
    );
}
```

Inside your listener, inspect `$event->getEventId()`, `$event->getEventType()` (for example `invoice.paid`, `invoice.paid_over`, `invoice.expired`, `withdrawal.completed`), `$event->getData()`, and `$event->getRawBody()`.

## Development & Testing

Run syntax lint and the standalone unit and conformance test suite (PHP 8.1+):

```bash
find appinfo lib templates tests -name '*.php' -exec php -l {} +
php tests/Unit/PaymosClientTest.php
```

## Documentation & Links

- Website: https://paymos.io
- Overview: https://paymos.io/docs/overview
- Server SDKs & Signing: https://paymos.io/docs/server-sdks
- Webhooks: https://paymos.io/docs/webhooks
- Privacy Policy: https://paymos.io/privacy
- Source & Issues: https://github.com/Paymos-labs/nextcloud-paymos

## License

MIT License © 2026 Paymos Labs. See [LICENSE](LICENSE).
