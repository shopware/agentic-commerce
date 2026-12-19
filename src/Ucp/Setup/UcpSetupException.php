<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Setup;

use Shopware\Core\Framework\HttpException;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\Response;

/** @internal */
#[Package('framework')]
final class UcpSetupException extends HttpException
{
    public const INVALID_PAYLOAD = 'SWAG_AGENTIC_COMMERCE__UCP_SETUP_INVALID_PAYLOAD';
    public const TOO_MANY_SALES_CHANNELS = 'SWAG_AGENTIC_COMMERCE__UCP_SETUP_TOO_MANY_SALES_CHANNELS';

    public static function invalidPayload(string $reason): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::INVALID_PAYLOAD,
            'Invalid setup request: {{ reason }}.',
            ['reason' => $reason],
        );
    }

    public static function tooManySalesChannels(int $max): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::TOO_MANY_SALES_CHANNELS,
            'At most {{ max }} sales channels can be prepared in one request.',
            ['max' => $max],
        );
    }
}
