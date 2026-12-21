<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\AgenticFiles;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Seo\SeoUrlPlaceholderHandlerInterface;
use Shopware\Core\Framework\Adapter\Twig\TemplateFinder;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainCollection;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainEntity;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Swag\AgenticCommerce\AgenticFiles\Fallback\FallbackAgenticFileController;
use Swag\AgenticCommerce\AgenticFiles\Fallback\FallbackAgenticFileRenderer;
use Swag\AgenticCommerce\AgenticFiles\SalesChannelBaseUrlResolver;
use Swag\AgenticCommerce\Ucp\Config\LegacyConfigStoreInterface;
use Swag\AgenticCommerce\Ucp\Config\UcpConfig;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigRepositoryInterface;
use Swag\AgenticCommerce\Ucp\Config\UcpConfigService;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouterInterface;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * @internal
 */
#[CoversClass(FallbackAgenticFileController::class)]
final class FallbackAgenticFileControllerTest extends TestCase
{
    /**
     * @param \Closure(FallbackAgenticFileController, SalesChannelContext): Response $action
     */
    #[DataProvider('fileProvider')]
    public function testItServesTheRenderedFileWithItsContentTypeForExposedSalesChannels(
        \Closure $action,
        string $expectedBody,
        string $expectedContentType,
    ): void {
        $response = $action($this->controller(new UcpConfig(active: true)), $this->context());

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        static::assertSame($expectedBody, $response->getContent());
        static::assertSame($expectedContentType, $response->headers->get('Content-Type'));
    }

    /**
     * @return iterable<string, array{\Closure(FallbackAgenticFileController, SalesChannelContext): Response, string, string}>
     */
    public static function fileProvider(): iterable
    {
        yield 'llms.txt' => [
            static fn (FallbackAgenticFileController $controller, SalesChannelContext $context): Response => $controller->llms($context),
            'llms for https://shop.example.com',
            'text/plain; charset=utf-8',
        ];

        yield 'agents.md' => [
            static fn (FallbackAgenticFileController $controller, SalesChannelContext $context): Response => $controller->agents($context),
            'agents for https://shop.example.com',
            'text/markdown; charset=utf-8',
        ];

        yield 'ai-catalog.json' => [
            static fn (FallbackAgenticFileController $controller, SalesChannelContext $context): Response => $controller->aiCatalog($context),
            '{"publisher":"shop.example.com"}',
            'application/json; charset=utf-8',
        ];
    }

    public function testItReturns404ForUnexposedSalesChannels(): void
    {
        $this->expectException(NotFoundHttpException::class);

        $this->controller(new UcpConfig(active: false))->llms($this->context());
    }

    private function controller(UcpConfig $config): FallbackAgenticFileController
    {
        return new FallbackAgenticFileController($this->configService($config), $this->renderer());
    }

    private function renderer(): FallbackAgenticFileRenderer
    {
        $twig = new Environment(new ArrayLoader([
            'files/agentic/llms.txt.twig' => 'llms for {{ salesChannelFileContext.baseUrl }}',
            'files/agentic/agents.md.twig' => 'agents for {{ salesChannelFileContext.baseUrl }}',
            'files/agentic/.well-known/ai-catalog.json.twig' => '{"publisher":"{{ salesChannelFileContext.publisher }}"}',
        ]));

        $templateFinder = $this->createMock(TemplateFinder::class);
        $templateFinder->method('find')->willReturnArgument(0);

        $seoUrlPlaceholderHandler = $this->createMock(SeoUrlPlaceholderHandlerInterface::class);
        $seoUrlPlaceholderHandler->method('replace')->willReturnArgument(0);

        $salesChannelRepository = $this->createMock(EntityRepository::class);
        $salesChannelRepository->method('search')->willReturnCallback(
            static fn (Criteria $criteria, Context $context): EntitySearchResult => new EntitySearchResult(
                'sales_channel',
                0,
                new SalesChannelCollection(),
                null,
                $criteria,
                $context,
            ),
        );

        $router = $this->createMock(RouterInterface::class);
        $router->method('getRouteCollection')->willReturn(new RouteCollection());

        // The context's sales channel already carries its domains, so the resolver never queries.
        $baseUrlResolver = new SalesChannelBaseUrlResolver($this->createMock(EntityRepository::class));

        return new FallbackAgenticFileRenderer(
            $twig,
            $templateFinder,
            $seoUrlPlaceholderHandler,
            $salesChannelRepository,
            $router,
            $baseUrlResolver,
        );
    }

    private function configService(UcpConfig $config): UcpConfigService
    {
        $repository = new class($config) implements UcpConfigRepositoryInterface {
            public function __construct(private UcpConfig $config)
            {
            }

            public function find(string $salesChannelId): UcpConfig
            {
                return $this->config;
            }

            public function findMany(array $salesChannelIds): array
            {
                return [];
            }

            public function save(string $salesChannelId, UcpConfig $config): void
            {
            }
        };

        return new UcpConfigService($repository, $this->createMock(LegacyConfigStoreInterface::class));
    }

    private function context(): SalesChannelContext
    {
        $salesChannelId = Uuid::randomHex();
        $domainId = Uuid::randomHex();

        $domain = new SalesChannelDomainEntity();
        $domain->setId($domainId);
        $domain->setSalesChannelId($salesChannelId);
        $domain->setLanguageId(Uuid::randomHex());
        $domain->setUrl('https://shop.example.com/');

        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId($salesChannelId);
        $salesChannel->setDomains(new SalesChannelDomainCollection([$domain]));

        $context = $this->createMock(SalesChannelContext::class);
        $context->method('getSalesChannel')->willReturn($salesChannel);
        $context->method('getSalesChannelId')->willReturn($salesChannelId);
        $context->method('getDomainId')->willReturn($domainId);
        $context->method('getContext')->willReturn(Context::createDefaultContext());

        return $context;
    }
}
