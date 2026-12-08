<?php

declare(strict_types=1);

namespace OCA\PaymosPayments\AppInfo;

use OCA\PaymosPayments\Service\ConfigService;
use OCA\PaymosPayments\Service\PaymosClient;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\IAppConfig;

/**
 * Nextcloud application bootstrap for Paymos Crypto Payments (`paymos_payments`).
 */
class Application extends App implements IBootstrap
{
    public const APP_ID = 'paymos_payments';

    /**
     * @param array<string, mixed> $urlParams
     */
    public function __construct(array $urlParams = [])
    {
        parent::__construct(self::APP_ID, $urlParams);
    }

    public function register(IRegistrationContext $context): void
    {
        $context->registerService(
            ConfigService::class,
            static function (object $container): ConfigService {
                /** @var IAppConfig $appConfig */
                $appConfig = $container->get(IAppConfig::class);

                return new ConfigService($appConfig);
            }
        );

        // Non-shared factory so fresh credentials/baseUrl are read per request/resolution.
        $context->registerService(
            PaymosClient::class,
            static function (object $container): PaymosClient {
                /** @var ConfigService $configService */
                $configService = $container->get(ConfigService::class);

                return $configService->createClient();
            },
            false
        );
    }

    public function boot(IBootContext $context): void
    {
    }
}
