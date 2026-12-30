<?php

declare(strict_types=1);

namespace OCA\PaymosPayments\Controller;

use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;

/**
 * Factory for canonical Paymos RFC 9457 Problem Details HTTP responses
 * (`application/problem+json; charset=utf-8`).
 *
 * Every detail string passed to this helper MUST be a static, caller-safe
 * description; raw exception messages, stack traces, and upstream payloads
 * are never returned in HTTP error responses.
 */
final class ProblemResponse
{
    public const CONTENT_TYPE = 'application/problem+json; charset=utf-8';

    public const TYPE_PREFIX = 'https://paymos.io/docs/errors/codes#';

    public static function create(
        int $status,
        string $code,
        string $title,
        string $detail
    ): DataResponse {
        $response = new DataResponse(
            [
                'type' => self::TYPE_PREFIX . $code,
                'title' => $title,
                'status' => $status,
                'detail' => $detail,
                'code' => $code,
            ],
            $status
        );

        $response->addHeader('Content-Type', self::CONTENT_TYPE);
        $response->addHeader('X-Content-Type-Options', 'nosniff');
        $response->addHeader('Cache-Control', 'no-store');

        return $response;
    }

    public static function forbiddenAdmin(): DataResponse
    {
        return self::create(
            Http::STATUS_FORBIDDEN,
            'admin_required',
            'Forbidden',
            'Administrator privileges are required.'
        );
    }

    public static function titleForStatus(int $status): string
    {
        return match ($status) {
            400 => 'Bad Request',
            401 => 'Unauthorized',
            403 => 'Forbidden',
            404 => 'Not Found',
            405 => 'Method Not Allowed',
            409 => 'Conflict',
            413 => 'Payload Too Large',
            422 => 'Unprocessable Entity',
            429 => 'Too Many Requests',
            500 => 'Internal Server Error',
            502 => 'Bad Gateway',
            503 => 'Service Unavailable',
            504 => 'Gateway Timeout',
            default => $status >= 500 ? 'Upstream Service Error' : 'Request Failed',
        };
    }
}
