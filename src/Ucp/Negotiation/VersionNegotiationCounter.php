<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Negotiation;

use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Ucp\Sdk\Event\VersionNegotiationObservedEvent;

/**
 * Counts which UCP versions the agents talking to this shop actually speak.
 *
 * Whether refusing a version costs a shop traffic depends on which version the *agents* pin, and
 * no public source records that; the only place it can be seen is here, on every request, where
 * the SDK reports the version the agent named, the version the route serves and whether it was
 * accepted. This listener keeps that from being thrown away. The SDK's version-support policy is
 * revisited on these counts (SDK `docs/ucp-version-support-policy.md`).
 *
 * Counters only: no request content and nothing identifying the agent is recorded. Counts are
 * accumulated per request and written as one log record per distinct (observed version, served
 * version, outcome) at kernel terminate, at `info` level on the `ucp_negotiation` channel. A
 * production monolog setup that keeps only errors drops them; `docs/ucp-version-support.md` shows
 * the handler that keeps them.
 *
 * @internal
 */
#[Package('framework')]
final class VersionNegotiationCounter implements EventSubscriberInterface
{
    public const LOG_MESSAGE = 'UCP version negotiation observed';

    /**
     * @var array<string, array{observed_version: string, served_version: string, outcome: string, count: int}>
     */
    private array $counters = [];

    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            VersionNegotiationObservedEvent::class => 'onVersionNegotiationObserved',
            KernelEvents::TERMINATE => 'flush',
        ];
    }

    public function onVersionNegotiationObserved(VersionNegotiationObservedEvent $event): void
    {
        $key = implode('|', [$event->requestedVersion, $event->servedVersion, $event->outcome->value]);

        $this->counters[$key] ??= [
            'observed_version' => $event->requestedVersion,
            'served_version' => $event->servedVersion,
            'outcome' => $event->outcome->value,
            'count' => 0,
        ];
        ++$this->counters[$key]['count'];
    }

    public function flush(): void
    {
        foreach ($this->counters as $counter) {
            $this->logger->info(self::LOG_MESSAGE, $counter);
        }

        $this->counters = [];
    }
}
