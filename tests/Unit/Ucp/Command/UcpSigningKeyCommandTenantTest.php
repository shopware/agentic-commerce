<?php

declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Command;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Swag\AgenticCommerce\System\SalesChannel\SalesChannelTypeClassification;
use Swag\AgenticCommerce\Tests\Unit\System\SalesChannel\Fixtures\StaticSalesChannelTypeResolver;
use Swag\AgenticCommerce\Tests\Unit\Ucp\Admin\SigningKey\InMemorySigningKeyRepository;
use Swag\AgenticCommerce\Ucp\Command\AbstractSalesChannelSigningKeyCommand;
use Swag\AgenticCommerce\Ucp\Command\SalesChannelResolver;
use Swag\AgenticCommerce\Ucp\Command\UcpSigningKeyDeleteCommand;
use Swag\AgenticCommerce\Ucp\Command\UcpSigningKeyGenerateCommand;
use Swag\AgenticCommerce\Ucp\Command\UcpSigningKeyListCommand;
use Swag\AgenticCommerce\Ucp\Command\UcpSigningKeyRetireCommand;
use Swag\AgenticCommerce\Ucp\Command\UcpSigningKeyShowPublicCommand;
use Swag\AgenticCommerce\Ucp\SalesChannel\SalesChannelViewProvider;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;
use Ucp\Sdk\Config\RuntimeConfig;
use Ucp\Sdk\Repository\Record\SigningKeyStatus;
use Ucp\Sdk\Security\DefaultSigningKeyManager;
use Ucp\Sdk\Symfony\Command\SigningKeyDeleteCommand;
use Ucp\Sdk\Symfony\Command\SigningKeyGenerateCommand;
use Ucp\Sdk\Symfony\Command\SigningKeyListCommand;
use Ucp\Sdk\Symfony\Command\SigningKeyRetireCommand;
use Ucp\Sdk\Symfony\Command\SigningKeyShowPublicCommand;

/**
 * Covers the sales channel the plugin's `ucp:signing-keys:*` commands resolve and hand to the
 * SDK commands as their tenant.
 *
 * @internal
 */
#[CoversClass(AbstractSalesChannelSigningKeyCommand::class)]
#[CoversClass(UcpSigningKeyGenerateCommand::class)]
#[CoversClass(UcpSigningKeyListCommand::class)]
#[CoversClass(UcpSigningKeyShowPublicCommand::class)]
#[CoversClass(UcpSigningKeyRetireCommand::class)]
#[CoversClass(UcpSigningKeyDeleteCommand::class)]
class UcpSigningKeyCommandTenantTest extends TestCase
{
    private const MUSIC_ID = '0191aaaaaaaa7000aaaaaaaaaaaaaaaa';
    private const STORE_ID = '0191bbbbbbbb7000bbbbbbbbbbbbbbbb';

    private InMemorySigningKeyRepository $repository;

    private DefaultSigningKeyManager $keyManager;

    private SalesChannelResolver $resolver;

    protected function setUp(): void
    {
        $this->repository = new InMemorySigningKeyRepository();
        $this->keyManager = new DefaultSigningKeyManager();

        $searchResult = $this->createMock(EntitySearchResult::class);
        $searchResult->method('getEntities')->willReturn(new SalesChannelCollection([
            $this->salesChannel(self::MUSIC_ID, 'Music'),
            $this->salesChannel(self::STORE_ID, 'Storefront'),
        ]));

        /** @var EntityRepository<SalesChannelCollection>&\PHPUnit\Framework\MockObject\MockObject $salesChannelRepository */
        $salesChannelRepository = $this->createMock(EntityRepository::class);
        $salesChannelRepository->method('search')->willReturn($searchResult);

        $this->resolver = new SalesChannelResolver(new SalesChannelViewProvider(
            $salesChannelRepository,
            new StaticSalesChannelTypeResolver(SalesChannelTypeClassification::Storefront),
        ));
    }

    public function testItResolvesTheSalesChannelByNameToTheTenant(): void
    {
        $status = (new CommandTester($this->generateCommand()))->execute(
            ['--sales-channel' => 'Music', '--kid' => 'k1'],
            ['interactive' => false],
        );

        static::assertSame(Command::SUCCESS, $status);
        static::assertNotNull(
            $this->repository->find('k1', self::MUSIC_ID),
            'The key must be stored under the resolved sales-channel id',
        );
        static::assertNull(
            $this->repository->find('k1', self::STORE_ID),
            'The key must not leak into another sales channel',
        );
        static::assertNull(
            $this->repository->find('k1'),
            'The key must not land in the default tenant',
        );
    }

    public function testItResolvesTheSalesChannelById(): void
    {
        $status = (new CommandTester($this->generateCommand()))->execute(
            ['--sales-channel' => self::STORE_ID, '--kid' => 'k1'],
            ['interactive' => false],
        );

        static::assertSame(Command::SUCCESS, $status);
        static::assertNotNull($this->repository->find('k1', self::STORE_ID));
    }

    public function testItPassesTheSdkOptionsThrough(): void
    {
        $status = (new CommandTester($this->generateCommand()))->execute(
            ['--sales-channel' => 'Music', '--kid' => 'k1', '--alg' => 'ES384'],
            ['interactive' => false],
        );

        static::assertSame(Command::SUCCESS, $status);
        static::assertSame('ES384', $this->repository->find('k1', self::MUSIC_ID)?->algorithm);
    }

    public function testItAbortsWhenTheSalesChannelCannotBeResolved(): void
    {
        $this->expectException(RuntimeException::class);

        try {
            (new CommandTester($this->generateCommand()))->execute(
                ['--sales-channel' => 'does-not-exist', '--kid' => 'k1'],
                ['interactive' => false],
            );
        } finally {
            static::assertNull($this->repository->find('k1', self::MUSIC_ID));
            static::assertNull($this->repository->find('k1'));
        }
    }

    public function testItFallsBackToTheDefaultTenantWhenOmittedAndNonInteractive(): void
    {
        $status = (new CommandTester($this->generateCommand()))->execute(
            ['--kid' => 'k1'],
            ['interactive' => false],
        );

        static::assertSame(Command::SUCCESS, $status);
        static::assertNotNull(
            $this->repository->find('k1'),
            'Omitting --sales-channel targets the default tenant',
        );
        static::assertNull($this->repository->find('k1', self::MUSIC_ID));
    }

    public function testItOffersSalesChannelInPlaceOfTheSdkTenantOption(): void
    {
        $definition = $this->retireCommand()->getDefinition();

        static::assertTrue($definition->hasOption('sales-channel'));
        static::assertFalse($definition->hasOption('tenant'));
        static::assertTrue($definition->hasArgument('kid'));
        static::assertTrue($definition->hasOption('grace-seconds'));
    }

    public function testItRetiresTheKeyOfTheSalesChannelOnly(): void
    {
        $generate = new CommandTester($this->generateCommand());
        $generate->execute(['--sales-channel' => 'Music', '--kid' => 'shared'], ['interactive' => false]);
        $generate->execute(['--sales-channel' => 'Storefront', '--kid' => 'shared'], ['interactive' => false]);

        $status = (new CommandTester($this->retireCommand()))->execute(
            ['kid' => 'shared', '--sales-channel' => 'Music', '--grace-seconds' => '0'],
            ['interactive' => false],
        );

        static::assertSame(Command::SUCCESS, $status);
        static::assertSame(SigningKeyStatus::Retired, $this->repository->find('shared', self::MUSIC_ID)?->status);
        static::assertSame(SigningKeyStatus::Active, $this->repository->find('shared', self::STORE_ID)?->status);
    }

    public function testItDeletesTheKeyOfTheSalesChannelOnly(): void
    {
        $generate = new CommandTester($this->generateCommand());
        $generate->execute(['--sales-channel' => 'Music', '--kid' => 'shared'], ['interactive' => false]);
        $generate->execute(['--sales-channel' => 'Storefront', '--kid' => 'shared'], ['interactive' => false]);

        $command = new UcpSigningKeyDeleteCommand($this->resolver, new SigningKeyDeleteCommand($this->repository));
        $status = (new CommandTester($command))->execute(
            ['kid' => 'shared', '--sales-channel' => 'Music'],
            ['interactive' => false],
        );

        static::assertSame(Command::SUCCESS, $status);
        static::assertNull($this->repository->find('shared', self::MUSIC_ID));
        static::assertNotNull($this->repository->find('shared', self::STORE_ID));
    }

    public function testItListsTheKeysOfTheSalesChannelOnly(): void
    {
        $generate = new CommandTester($this->generateCommand());
        $generate->execute(['--sales-channel' => 'Music', '--kid' => 'music-key'], ['interactive' => false]);
        $generate->execute(['--sales-channel' => 'Storefront', '--kid' => 'store-key'], ['interactive' => false]);

        $list = new CommandTester(new UcpSigningKeyListCommand(
            $this->resolver,
            new SigningKeyListCommand($this->repository, $this->keyManager),
        ));
        $status = $list->execute(['--sales-channel' => 'Music'], ['interactive' => false]);

        static::assertSame(Command::SUCCESS, $status);
        static::assertStringContainsString('music-key', $list->getDisplay());
        static::assertStringNotContainsString('store-key', $list->getDisplay());
    }

    public function testItShowsThePublishedKeysOfTheSalesChannelOnly(): void
    {
        $generate = new CommandTester($this->generateCommand());
        $generate->execute(['--sales-channel' => 'Music', '--kid' => 'music-key'], ['interactive' => false]);
        $generate->execute(['--sales-channel' => 'Storefront', '--kid' => 'store-key'], ['interactive' => false]);

        $showPublic = new CommandTester(new UcpSigningKeyShowPublicCommand(
            $this->resolver,
            new SigningKeyShowPublicCommand($this->repository, $this->keyManager),
        ));
        $status = $showPublic->execute(['--sales-channel' => 'Music'], ['interactive' => false]);

        static::assertSame(Command::SUCCESS, $status);
        $published = json_decode($showPublic->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
        static::assertIsArray($published);
        static::assertSame(['music-key'], array_column($published['keys'], 'kid'));
    }

    private function generateCommand(): UcpSigningKeyGenerateCommand
    {
        return new UcpSigningKeyGenerateCommand(
            $this->resolver,
            new SigningKeyGenerateCommand($this->keyManager, $this->repository),
        );
    }

    private function retireCommand(): UcpSigningKeyRetireCommand
    {
        return new UcpSigningKeyRetireCommand(
            $this->resolver,
            new SigningKeyRetireCommand($this->repository, RuntimeConfig::builder('https://shop.example')->build()),
        );
    }

    private function salesChannel(string $id, string $name): SalesChannelEntity
    {
        $entity = new SalesChannelEntity();
        $entity->setId($id);
        $entity->setUniqueIdentifier($id);
        $entity->setName($name);
        $entity->setTypeId('0191cccccccc7000cccccccccccccccc');

        return $entity;
    }
}
