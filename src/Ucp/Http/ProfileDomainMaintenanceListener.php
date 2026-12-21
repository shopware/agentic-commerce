<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Ucp\Http;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\MaintenanceModeResolver;
use Shopware\Core\PlatformRequest;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Ucp\Sdk\Error\ProtocolErrorCatalog;
use Ucp\Sdk\Error\ProtocolErrorCode;
use Ucp\Sdk\Error\RestErrorRenderer;
use Ucp\Sdk\Error\UcpProtocolException;
use Ucp\Sdk\Symfony\Bridge\SymfonyHttpBridge;

/**
 * A profile domain does not serve the Storefront's maintenance page, so its UCP routes answer `503`.
 *
 * @see docs/shopware-version-differences.md
 *
 * @internal
 */
#[Package('framework')]
final class ProfileDomainMaintenanceListener
{
    // After the router sets `allow_maintenance`, before the Storefront's maintenance redirect at 0.
    public const PRIORITY = 16;

    public function __construct(
        private readonly MaintenanceModeResolver $maintenanceModeResolver,
        private readonly RestErrorRenderer $errors,
    ) {
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (true !== $request->attributes->get(ProfileDomainRequestTransformer::ATTRIBUTE_PROFILE_DOMAIN)
            || $request->attributes->getBoolean(PlatformRequest::ATTRIBUTE_IS_ALLOWED_IN_MAINTENANCE)
            || !$this->maintenanceModeResolver->isMaintenanceRequest($request)) {
            return;
        }

        $response = SymfonyHttpBridge::toSymfonyResponse(
            $this->errors->render(ProtocolErrorCatalog::resolve(new UcpProtocolException(ProtocolErrorCode::ServiceUnavailable))),
        );
        $response->headers->set('Cache-Control', 'no-store');
        $event->setResponse($response);
    }
}
