<?php

declare(strict_types=1);

namespace OCA\PaymosPayments\Controller;

use Closure;
use InvalidArgumentException;
use OCA\PaymosPayments\Service\ConfigService;
use OCA\PaymosPayments\Service\PaymosClient;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserSession;
use RuntimeException;

/**
 * Admin-only Nextcloud controller exposing Paymos invoice and refund operations.
 *
 * Intentionally omits #[NoAdminRequired], #[NoCSRFRequired], and #[PublicPage] so
 * Nextcloud enforces administrator authentication and CSRF verification, paired with
 * an explicit defense-in-depth admin group check. PaymosClient is created lazily inside
 * each action's try block after guardAdmin().
 */
class InvoiceController extends Controller
{
    public function __construct(
        string $appName,
        IRequest $request,
        private readonly ConfigService $configService,
        private readonly IUserSession $userSession,
        private readonly IGroupManager $groupManager,
        private readonly ?Closure $clientFactory = null
    ) {
        parent::__construct($appName, $request);
    }

    /**
     * POST /apps/paymos_payments/v1/invoices
     */
    public function create(): DataResponse
    {
        $forbidden = $this->guardAdmin();
        if ($forbidden !== null) {
            return $forbidden;
        }

        try {
            $params = [
                'amount' => $this->request->getParam('amount'),
            ];

            $currency = $this->request->getParam('currency');
            if ($currency !== null) {
                $params['currency'] = $currency;
            }

            $externalOrderId = $this->request->getParam('external_order_id');
            if ($externalOrderId === null) {
                $externalOrderId = $this->request->getParam('externalOrderId');
            }
            $params['external_order_id'] = $externalOrderId;

            foreach (['project_id', 'network', 'client_id', 'customer_fee_percent', 'products'] as $optionalKey) {
                $value = $this->request->getParam($optionalKey);
                if ($value !== null) {
                    $params[$optionalKey] = $value;
                }
            }

            $client = $this->resolveClient();
            $invoice = $client->createInvoice($params);
            $status = $client->getLastStatusCode() === Http::STATUS_OK
                ? Http::STATUS_OK
                : Http::STATUS_CREATED;

            return new DataResponse($invoice, $status);
        } catch (InvalidArgumentException $e) {
            return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
        } catch (RuntimeException $e) {
            return $this->upstreamErrorResponse($e);
        }
    }

    /**
     * GET /apps/paymos_payments/v1/invoices
     */
    public function index(): DataResponse
    {
        $forbidden = $this->guardAdmin();
        if ($forbidden !== null) {
            return $forbidden;
        }

        try {
            $filters = [];
            foreach (['project_id', 'status', 'external_order_id', 'cursor', 'limit', 'created_from', 'created_to'] as $key) {
                $value = $this->request->getParam($key);
                if ($value !== null) {
                    $filters[$key] = $value;
                }
            }

            $result = $this->resolveClient()->listInvoices($filters);

            return new DataResponse($result, Http::STATUS_OK);
        } catch (InvalidArgumentException $e) {
            return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
        } catch (RuntimeException $e) {
            return $this->upstreamErrorResponse($e);
        }
    }

    /**
     * GET /apps/paymos_payments/v1/invoices/{id}
     */
    public function show(string $id): DataResponse
    {
        $forbidden = $this->guardAdmin();
        if ($forbidden !== null) {
            return $forbidden;
        }

        try {
            $invoice = $this->resolveClient()->getInvoice($id);

            return new DataResponse($invoice, Http::STATUS_OK);
        } catch (InvalidArgumentException $e) {
            return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
        } catch (RuntimeException $e) {
            return $this->upstreamErrorResponse($e);
        }
    }

    /**
     * POST /apps/paymos_payments/v1/invoices/{id}/cancel
     */
    public function cancel(string $id): DataResponse
    {
        $forbidden = $this->guardAdmin();
        if ($forbidden !== null) {
            return $forbidden;
        }

        try {
            $reason = $this->request->getParam('reason');
            if (!is_string($reason)) {
                throw new InvalidArgumentException('Invoice cancel requires a non-empty string reason (1-500 UTF-16 code units).');
            }

            $cancelled = $this->resolveClient()->cancelInvoice($id, $reason);

            return new DataResponse($cancelled, Http::STATUS_OK);
        } catch (InvalidArgumentException $e) {
            return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
        } catch (RuntimeException $e) {
            return $this->upstreamErrorResponse($e);
        }
    }

    /**
     * POST /apps/paymos_payments/v1/refunds
     */
    public function refund(): DataResponse
    {
        $forbidden = $this->guardAdmin();
        if ($forbidden !== null) {
            return $forbidden;
        }

        try {
            $invoiceId = $this->request->getParam('invoice_id');
            $mode = $this->request->getParam('mode');
            $externalOrderId = $this->request->getParam('external_order_id');

            if (!is_string($invoiceId) || !is_string($mode) || !is_string($externalOrderId)) {
                throw new InvalidArgumentException(
                    'Refund requires string invoice_id, mode ("full" or "overpayment"), and non-empty external_order_id.'
                );
            }

            $client = $this->resolveClient();
            $refund = $client->createRefund($invoiceId, $mode, $externalOrderId);
            $status = $client->getLastStatusCode() === Http::STATUS_OK
                ? Http::STATUS_OK
                : Http::STATUS_CREATED;

            return new DataResponse($refund, $status);
        } catch (InvalidArgumentException $e) {
            return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
        } catch (RuntimeException $e) {
            return $this->upstreamErrorResponse($e);
        }
    }

    private function guardAdmin(): ?DataResponse
    {
        $user = $this->userSession->getUser();
        if ($user === null || !$this->groupManager->isAdmin($user->getUID())) {
            return new DataResponse(['error' => 'Administrator privileges are required.'], Http::STATUS_FORBIDDEN);
        }

        return null;
    }

    private function resolveClient(): PaymosClient
    {
        if ($this->clientFactory !== null) {
            /** @var PaymosClient $client */
            $client = ($this->clientFactory)();

            return $client;
        }

        return $this->configService->createClient();
    }

    private function upstreamErrorResponse(RuntimeException $e): DataResponse
    {
        $code = $e->getCode();
        $status = ($code >= 400 && $code <= 599) ? $code : Http::STATUS_BAD_GATEWAY;

        return new DataResponse(['error' => $e->getMessage()], $status);
    }
}
