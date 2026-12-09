<?php

declare(strict_types=1);

namespace OCA\PaymosPayments\Controller;

use InvalidArgumentException;
use OCA\PaymosPayments\Service\ConfigService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * Admin-only Nextcloud controller for persisting Paymos Crypto Payments configuration.
 */
class SettingsController extends Controller
{
    public function __construct(
        string $appName,
        IRequest $request,
        private readonly ConfigService $configService,
        private readonly IUserSession $userSession,
        private readonly IGroupManager $groupManager,
        private readonly ?LoggerInterface $logger = null
    ) {
        parent::__construct($appName, $request);
    }

    /**
     * POST /apps/paymos_payments/settings
     */
    public function save(): DataResponse
    {
        $user = $this->userSession->getUser();
        if ($user === null || !$this->groupManager->isAdmin($user->getUID())) {
            return ProblemResponse::forbiddenAdmin();
        }

        $input = [];
        foreach ([
            'api_key',
            'api_secret',
            'project_id',
            'webhook_secret',
            'base_url',
            'webhook_tolerance',
            'clear_api_secret',
            'clear_webhook_secret',
        ] as $field) {
            $value = $this->request->getParam($field);
            if ($value !== null) {
                $input[$field] = $value;
            }
        }

        try {
            $this->configService->saveSettings($input);
        } catch (InvalidArgumentException $e) {
            $this->logger?->warning('Paymos settings validation failed', [
                'app' => $this->appName,
                'status' => Http::STATUS_BAD_REQUEST,
                'exception_class' => $e::class,
                'exception_code' => $e->getCode(),
            ]);

            return ProblemResponse::create(
                Http::STATUS_BAD_REQUEST,
                'invalid_settings',
                'Bad Request',
                'Invalid Paymos settings provided.'
            );
        }

        return new DataResponse($this->configService->getPublicSettings(), Http::STATUS_OK);
    }
}
