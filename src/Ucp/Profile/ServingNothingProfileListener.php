<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Profile;

use Shopware\Core\Framework\Log\Package;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigService;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelDomainResolver;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Serves `/.well-known/ucp` for a sales channel whose UCP config serves nothing -- UCP switched off,
 * every capability unticked, or no available transport -- as a profile with empty `services`,
 * `capabilities` and `payment_handlers` registries.
 *
 * The SDK's runtime configuration cannot express "serves nothing" (it refuses an empty transport
 * list and reads an empty capability list as "serve everything"), so the resolver refuses such a
 * channel and the SDK's discovery controller would answer `404 endpoint_not_found`. This replaces
 * that controller for the primary profile only; the per-version leaf profiles are not advertised by
 * an empty profile and stay refused.
 *
 * @internal
 */
#[Package('framework')]
final class ServingNothingProfileListener implements EventSubscriberInterface
{
    public const PRIMARY_DISCOVERY_ROUTE = 'ucp_discovery_primary';

    public function __construct(
        private readonly SalesChannelDomainResolver $domainResolver,
        private readonly UcpConfigService $configService,
        private readonly ProfilePreviewBuilder $profiles,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // Late, so every other controller listener has run against the SDK's controller first.
            KernelEvents::CONTROLLER => ['onController', -1000],
        ];
    }

    public function onController(ControllerEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || self::PRIMARY_DISCOVERY_ROUTE !== $request->attributes->get('_route')) {
            return;
        }

        $channel = $this->domainResolver->resolveByRequest($request);
        if (null === $channel) {
            return;
        }

        $document = $this->profiles->servingNothing($this->configService->getConfig($channel->salesChannelId), $channel->baseUrl, $channel->salesChannelId);
        if (null === $document) {
            return;
        }

        $body = json_encode($document, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);

        $event->setController(static fn (): Response => new Response($body, Response::HTTP_OK, ['Content-Type' => 'application/json']));
    }
}
