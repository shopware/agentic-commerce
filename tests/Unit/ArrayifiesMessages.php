<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit;

use Ucp\Sdk\Domain\Common\Message;

/**
 * A message as the members a test compares, in the order the specification lists them.
 *
 * @internal
 */
trait ArrayifiesMessages
{
    /**
     * @return array<string, string>|null
     */
    private static function messageArray(?Message $message): ?array
    {
        if (null === $message) {
            return null;
        }

        return array_filter([
            'type' => $message->type->value,
            'content' => $message->content,
            'severity' => $message->severity?->value,
            'code' => $message->code,
            'path' => $message->path,
        ], static fn (?string $member): bool => null !== $member);
    }
}
