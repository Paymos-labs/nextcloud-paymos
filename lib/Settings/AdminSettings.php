<?php

declare(strict_types=1);

namespace OCA\PaymosPayments\Settings;

use OCA\PaymosPayments\AppInfo\Application;
use OCA\PaymosPayments\Service\ConfigService;
use OCA\PaymosPayments\Service\PaymosClient;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IURLGenerator;
use OCP\Settings\ISettings;
use OCP\Util;

/**
 * Registers the Paymos Crypto Payments configuration panel in Nextcloud Admin Settings.
 */
class AdminSettings implements ISettings
{
    public function __construct(
        private readonly ConfigService $configService,
        private readonly IURLGenerator $urlGenerator
    ) {
    }

    public function getForm(): TemplateResponse
    {
        Util::addScript(Application::APP_ID, 'admin-settings');
        Util::addStyle(Application::APP_ID, 'admin-settings');

        $publicSettings = $this->configService->getPublicSettings();

        return new TemplateResponse(Application::APP_ID, 'admin', [
            'api_key' => $publicSettings['api_key'],
            'has_api_secret' => $publicSettings['has_api_secret'],
            'project_id' => $publicSettings['project_id'],
            'has_webhook_secret' => $publicSettings['has_webhook_secret'],
            'base_url' => $publicSettings['base_url'],
            'default_base_url' => PaymosClient::DEFAULT_BASE_URL,
            'webhook_tolerance' => $publicSettings['webhook_tolerance'],
            'environment' => $publicSettings['environment'],
            'webhook_url' => $this->urlGenerator->linkToRouteAbsolute(Application::APP_ID . '.webhook.receive'),
            'save_url' => $this->urlGenerator->linkToRoute(Application::APP_ID . '.settings.save'),
        ], '');
    }

    public function getSection(): string
    {
        return 'additional';
    }

    public function getPriority(): int
    {
        return 50;
    }
}
