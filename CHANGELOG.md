# Changelog

All notable changes to `paymos_payments` (Paymos Crypto Payments for Nextcloud) are documented in this file.

## 1.0.1

- Added official Paymos product screenshots and video walkthrough references to `appinfo/info.xml` for Nextcloud App Store publishing with official Nextcloud code-signing certificate.

## 1.0.0

- Initial release targeting Nextcloud 29, 30, and 31 on PHP 8.1–8.4 with zero external dependencies.
- Added canonical Paymos Merchant API client (`OCA\PaymosPayments\Service\PaymosClient`) supporting `POST /v1/invoices` (omitting `network` on fiat-priced invoices), `GET /v1/invoices`, `GET /v1/invoices/{id}`, `POST /v1/invoices/{id}/cancel` (requiring a 1–500 character reason), and `POST /v1/refunds` (`full` / `overpayment`).
- Added canonical HMAC-SHA256 request signing (`X-Request-Timestamp` and `Authorization: HMAC-SHA256`) and strict `https://` anti-SSRF base URL validation against `https://api.paymos.io`.
- Added fail-closed public webhook endpoint (`POST /apps/paymos_payments/webhook`) verifying `X-Webhook-Signature` (`t={unix},v1={hex}`) with dual-`v1` secret rotation and replay window checks, dispatching `OCA\PaymosPayments\Event\WebhookReceivedEvent`.
- Added Nextcloud Admin Settings panel (`OCA\PaymosPayments\Settings\AdminSettings`) with masked secret fields and admin-only settings and invoice controllers.
- Added standalone PHP CLI unit and SDK conformance test suite pinning official Paymos signing and webhook vectors.
