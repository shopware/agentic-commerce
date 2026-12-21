<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\AgenticFiles\Fallback;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Seo\SeoUrlPlaceholderHandlerInterface;
use Shopware\Core\Framework\Adapter\Twig\TemplateFinder;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainCollection;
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
    private UcpConfig $config;

    private FallbackAgenticFileController $controller;

    protected function setUp(): void
    {
        $this->config = new UcpConfig(active: true);

        $repository = $this->createMock(UcpConfigRepositoryInterface::class);
        $repository->method('find')->willReturnCallback(fn (): UcpConfig => $this->config);

        $templateFinder = $this->createMock(TemplateFinder::class);
        $templateFinder->method('find')->willReturnArgument(0);

        $seoUrlPlaceholderHandler = $this->createMock(SeoUrlPlaceholderHandlerInterface::class);
        $seoUrlPlaceholderHandler->method('replace')->willReturnArgument(0);

        $router = $this->createMock(RouterInterface::class);
        $router->method('getRouteCollection')->willReturn(new RouteCollection());

        $twig = new Environment(new ArrayLoader([
            'files/agentic/llms.txt.twig' => 'llms.txt of {{ salesChannelFileContext.publisher ?? "a shop without domain" }}',
            'files/agentic/agents.md.twig' => '# AGENTS.md',
            'files/agentic/.well-known/ai-catalog.json.twig' => '{"catalog": []}',
        ]));

        $this->controller = new FallbackAgenticFileController(
            new UcpConfigService($repository, $this->createMock(LegacyConfigStoreInterface::class)),
            new FallbackAgenticFileRenderer(
                $twig,
                $templateFinder,
                $seoUrlPlaceholderHandler,
                $this->emptyRepository(new SalesChannelCollection()),
                $router,
                new SalesChannelBaseUrlResolver($this->emptyRepository(new SalesChannelDomainCollection())),
            ),
        );
    }

    /**
     * @param \Closure(FallbackAgenticFileController, SalesChannelContext): Response $serve
     */
    #[DataProvider('agenticFiles')]
    public function testItServesTheRenderedFileWithItsContentType(\Closure $serve, string $expectedBody, string $expectedContentType): void
    {
        $response = $serve($this->controller, $this->context());

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        static::assertSame($expectedBody, $response->getContent());
        static::assertSame($expectedContentType, $response->headers->get('Content-Type'));
    }

    /**
     * @return iterable<string, array{\Closure(FallbackAgenticFileController, SalesChannelContext): Response, string, string}>
     */
    public static function agenticFiles(): iterable
    {
        yield 'llms.txt is served as plain text' => [
            static fn (FallbackAgenticFileController $controller, SalesChannelContext $context): Response => $controller->llms($context),
            'llms.txt of a shop without domain',
            'text/plain; charset=utf-8',
        ];
        yield 'AGENTS.md is served as markdown' => [
            static fn (FallbackAgenticFileController $controller, SalesChannelContext $context): Response => $controller->agents($context),
            '# AGENTS.md',
            'text/markdown; charset=utf-8',
        ];
        yield 'the AI catalog is served as JSON' => [
            static fn (FallbackAgenticFileController $controller, SalesChannelContext $context): Response => $controller->aiCatalog($context),
            '{"catalog": []}',
            'application/json; charset=utf-8',
        ];
    }

    public function testItReturns404ForInactiveSalesChannels(): void
    {
        $this->config = new UcpConfig(active: false);

        $this->expectException(NotFoundHttpException::class);

        $this->controller->llms($this->context());
    }

    /**
     * @template TCollection of EntityCollection
     *
     * @param TCollection $collection
     *
     * @return EntityRepository<TCollection>
     */
    private function emptyRepository(EntityCollection $collection): EntityRepository
    {
        /** @var EntityRepository<TCollection>&MockObject $repository */
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('search')->willReturnCallback(
            static fn (Criteria $criteria, Context $context): EntitySearchResult => new EntitySearchResult(
                'empty',
                0,
                $collection,
                null,
                $criteria,
                $context,
            ),
        );

        return $repository;
    }

    private function context(): SalesChannelContext
    {
        $context = $this->createMock(SalesChannelContext::class);
        $context->method('getSalesChannel')->willReturn(new SalesChannelEntity());
        $context->method('getSalesChannelId')->willReturn(Uuid::randomHex());
        $context->method('getDomainId')->willReturn(null);
        $context->method('getContext')->willReturn(Context::createDefaultContext());

        return $context;
    }
}
