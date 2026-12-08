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
        private readonly IGroupManager $groupManager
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
            return new DataResponse(['error' => 'Administrator privileges are required.'], Http::STATUS_FORBIDDEN);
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
            return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
        }

        return new DataResponse($this->configService->getPublicSettings(), Http::STATUS_OK);
    }
}
