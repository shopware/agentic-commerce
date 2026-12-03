<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Provider;

use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Ucp\Sdk\Error\ProtocolErrorCode;
use Ucp\Sdk\Error\UcpErrorCodeProviderInterface;

/**
 * A Shopware exception with a 4xx status, carried to the SDK under the UCP code that fits it.
 *
 * Shopware's store-api routes refuse a bad request with an `HttpExceptionInterface`, for example
 * `InvalidUuidException` for a product id that is not hex. The SDK knows nothing of those and
 * answers anything without a UCP code as `internal_error`, which hides the message and blames the
 * server for the caller's mistake. A 4xx message is written for the caller, so it is kept.
 *
 * A 5xx is not translated: its message is written for an operator, and the SDK's
 * `internal_error` is the right answer to it.
 *
 * @internal
 */
#[Package('framework')]
final class ShopwareRequestRejectedException extends \RuntimeException implements UcpErrorCodeProviderInterface
{
    private function __construct(
        string $message,
        private readonly ProtocolErrorCode $errorCode,
        \Throwable $previous,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /**
     * Runs a call into Shopware and translates a 4xx it throws.
     *
     * @template T
     *
     * @param \Closure(): T $call
     *
     * @return T
     */
    public static function guard(\Closure $call): mixed
    {
        try {
            return $call();
        } catch (HttpExceptionInterface $exception) {
            $status = $exception->getStatusCode();

            if ($status < 400 || $status >= 500) {
                throw $exception;
            }

            throw new self($exception->getMessage(), self::codeFor($status), $exception);
        }
    }

    public function ucpErrorCode(): string
    {
        return $this->errorCode->value;
    }

    private static function codeFor(int $status): ProtocolErrorCode
    {
        return match ($status) {
            Response::HTTP_NOT_FOUND => ProtocolErrorCode::NotFound,
            Response::HTTP_REQUEST_ENTITY_TOO_LARGE => ProtocolErrorCode::PayloadTooLarge,
            Response::HTTP_TOO_MANY_REQUESTS => ProtocolErrorCode::RateLimited,
            default => ProtocolErrorCode::InvalidRequest,
        };
    }
}
