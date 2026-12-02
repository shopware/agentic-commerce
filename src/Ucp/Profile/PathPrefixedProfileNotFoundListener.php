<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Profile;

use Shopware\Core\Framework\Log\Package;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelDomainResolver;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/** @internal */
#[Package('framework')]
final class PathPrefixedProfileNotFoundListener implements EventSubscriberInterface
{
    public function __construct(
        private readonly SalesChannelDomainResolver $domainResolver,
        private readonly UcpProfileLocator $profileLocator,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => 'onRequest',
        ];
    }

    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !self::isProfilePath($request->getPathInfo())) {
            return;
        }

        $requestDomain = $this->domainResolver->resolveByRequest($request);
        if (null === $requestDomain || null !== $this->profileLocator->profileUrl($requestDomain->baseUrl)) {
            return;
        }

        throw new NotFoundHttpException();
    }

    /**
     * The profile and its per-version variants (`/.well-known/ucp/2026-04-08`), which the SDK
     * serves for every version it ships.
     */
    private static function isProfilePath(string $path): bool
    {
        return UcpProfileLocator::PROFILE_PATH === $path || str_starts_with($path, UcpProfileLocator::PROFILE_PATH.'/');
    }
}
