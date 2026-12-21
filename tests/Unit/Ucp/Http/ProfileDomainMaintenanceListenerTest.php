<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Http;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Routing\MaintenanceModeResolver;
use Shopware\Core\PlatformRequest;
use Shopware\Core\SalesChannelRequest;
use Swag\AgenticCommerce\Ucp\Http\ProfileDomainMaintenanceListener;
use Swag\AgenticCommerce\Ucp\Http\ProfileDomainRequestTransformer;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Ucp\Sdk\Error\RestErrorRenderer;

/**
 * @internal
 */
#[CoversClass(ProfileDomainMaintenanceListener::class)]
final class ProfileDomainMaintenanceListenerTest extends TestCase
{
    private ProfileDomainMaintenanceListener $listener;

    protected function setUp(): void
    {
        $this->listener = new ProfileDomainMaintenanceListener(new MaintenanceModeResolver(new EventDispatcher()), new RestErrorRenderer());
    }

    public function testAProfileDomainRequestOfASalesChannelInMaintenanceIsRefusedAsUnavailable(): void
    {
        $event = $this->event($this->profileDomainRequest(maintenance: true));

        $this->listener->onKernelRequest($event);

        $response = $event->getResponse();
        static::assertNotNull($response);
        static::assertSame(503, $response->getStatusCode());
        static::assertSame('service_unavailable', json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR)['code'] ?? null);
        static::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function testAProfileDomainRequestOfASalesChannelOutOfMaintenanceIsServed(): void
    {
        $event = $this->event($this->profileDomainRequest(maintenance: false));

        $this->listener->onKernelRequest($event);

        static::assertNull($event->getResponse());
    }

    public function testAClientOnTheMaintenanceAllowlistIsServed(): void
    {
        $event = $this->event($this->profileDomainRequest(maintenance: true, ipAllowlist: '["192.0.2.10"]', clientIp: '192.0.2.10'));

        $this->listener->onKernelRequest($event);

        static::assertNull($event->getResponse());
    }

    public function testARouteAllowedInMaintenanceIsServed(): void
    {
        $request = $this->profileDomainRequest(maintenance: true);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_IS_ALLOWED_IN_MAINTENANCE, true);
        $event = $this->event($request);

        $this->listener->onKernelRequest($event);

        static::assertNull($event->getResponse());
    }

    public function testARequestOfADomainIsLeftToTheStorefront(): void
    {
        $request = Request::create('https://shop.example/.well-known/ucp');
        $request->attributes->set(SalesChannelRequest::ATTRIBUTE_SALES_CHANNEL_MAINTENANCE, true);
        $event = $this->event($request);

        $this->listener->onKernelRequest($event);

        static::assertNull($event->getResponse());
    }

    private function profileDomainRequest(bool $maintenance, ?string $ipAllowlist = null, string $clientIp = '203.0.113.7'): Request
    {
        $request = Request::create('https://frontend.example/.well-known/ucp', server: ['REMOTE_ADDR' => $clientIp]);
        $request->attributes->set(ProfileDomainRequestTransformer::ATTRIBUTE_PROFILE_DOMAIN, true);
        $request->attributes->set(SalesChannelRequest::ATTRIBUTE_SALES_CHANNEL_MAINTENANCE, $maintenance);
        $request->attributes->set('sw-maintenance-ip-allowlist', $ipAllowlist);
        $request->attributes->set('sw-maintenance-ip-whitelist', $ipAllowlist);

        return $request;
    }

    private function event(Request $request): RequestEvent
    {
        return new RequestEvent($this->createMock(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
    }
}
