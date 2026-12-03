<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Swag\AgenticCommerce\Tests\Unit\Ucp\Admin\SigningKey\InMemorySigningKeyRepository;
use Swag\AgenticCommerce\Ucp\Admin\SigningKey\SigningKeyAlgorithm;
use Swag\AgenticCommerce\Ucp\Admin\SigningKey\UcpSigningKeyException;
use Swag\AgenticCommerce\Ucp\Admin\SigningKey\UcpSigningKeyService;
use Ucp\Sdk\Repository\Record\SigningKeyRecord;
use Ucp\Sdk\Repository\Record\SigningKeyStatus;
use Ucp\Sdk\Security\DefaultSigningKeyManager;

/** @internal */
final class UcpSigningKeyServiceTest extends TestCase
{
    private InMemorySigningKeyRepository $repository;

    private UcpSigningKeyService $service;

    protected function setUp(): void
    {
        $this->repository = new InMemorySigningKeyRepository();
        $this->service = new UcpSigningKeyService($this->repository, new DefaultSigningKeyManager());
    }

    #[Test]
    public function testItDeletesOnlyTheRequestedKey(): void
    {
        $this->service->create(null, 'active-key');
        $this->service->create(null, 'other-key');

        self::assertTrue($this->service->delete(null, 'active-key'));
        self::assertNull($this->repository->find('active-key'));
        self::assertNotNull($this->repository->find('other-key'));
    }

    #[Test]
    public function testItReportsAKeyThatIsNotThereAsNotDeleted(): void
    {
        self::assertFalse($this->service->delete(null, 'missing'));
    }

    #[Test]
    public function testItScopesKeysBySalesChannel(): void
    {
        $this->service->create('sales-channel-a', 'shared-kid');
        $this->service->create('sales-channel-b', 'shared-kid');

        self::assertCount(1, $this->service->all('sales-channel-a'));
        self::assertCount(1, $this->service->all('sales-channel-b'));
        self::assertSame([], $this->service->all());
        self::assertTrue($this->service->delete('sales-channel-a', 'shared-kid'));
        self::assertSame([], $this->service->all('sales-channel-a'));
        self::assertCount(1, $this->service->all('sales-channel-b'));
    }

    #[Test]
    public function testItStoresACreatedKeyAsActiveWithItsCurve(): void
    {
        $result = $this->service->create('sales-channel-a', 'new-key', 'ES384');

        $stored = $this->repository->find('new-key', 'sales-channel-a');
        self::assertNotNull($stored);
        self::assertSame('ES384', $stored->algorithm);
        self::assertSame('EC', $stored->keyType);
        self::assertSame('P-384', $stored->curve);
        self::assertSame(SigningKeyStatus::Active, $stored->status);
        self::assertNotNull($stored->createdAt);

        self::assertSame('active', $result['status']);
        self::assertSame(gmdate('c', $stored->createdAt), $result['createdAt']);
        self::assertIsArray($result['publicKey']);
        self::assertSame('new-key', $result['publicKey']['kid']);
        self::assertArrayNotHasKey('d', $result['publicKey']);
    }

    #[Test]
    public function testItListsKeysWithIsoDatesAndThePublicJwk(): void
    {
        $this->service->create('sales-channel-a', 'listed-key');
        $stored = $this->repository->find('listed-key', 'sales-channel-a');
        self::assertNotNull($stored);

        [$listed] = $this->service->all('sales-channel-a');

        self::assertSame('listed-key', $listed['kid']);
        self::assertSame('ES256', $listed['algorithm']);
        self::assertSame('active', $listed['status']);
        self::assertSame('P-256', $listed['curve']);
        self::assertSame(gmdate('c', (int) $stored->createdAt), $listed['createdAt']);
        self::assertNull($listed['retireAt']);
        self::assertIsArray($listed['publicKey']);
        self::assertSame('listed-key', $listed['publicKey']['kid']);
    }

    #[Test]
    public function testItListsAKeyOfAnUnknownAlgorithmWithoutAPublicKey(): void
    {
        $this->repository->save(new SigningKeyRecord('legacy', 'public', 'private', 'RS256'), 'sales-channel-a');

        [$listed] = $this->service->all('sales-channel-a');

        self::assertSame('legacy', $listed['kid']);
        self::assertNull($listed['publicKey']);
    }

    #[Test]
    public function testItRetiresAKeyAtOnce(): void
    {
        $this->service->create('sales-channel-a', 'old-key');
        $before = time();

        self::assertTrue($this->service->retire('sales-channel-a', 'old-key'));

        $stored = $this->repository->find('old-key', 'sales-channel-a');
        self::assertNotNull($stored);
        self::assertSame(SigningKeyStatus::Retired, $stored->status);
        self::assertNotNull($stored->retireAt);
        self::assertGreaterThanOrEqual($before, $stored->retireAt);
        self::assertSame([], $this->repository->active('sales-channel-a'));
    }

    #[Test]
    public function testItReportsAKeyThatIsNotThereAsNotRetired(): void
    {
        $this->service->create('sales-channel-a', 'old-key');

        self::assertFalse($this->service->retire('sales-channel-b', 'old-key'));
        self::assertSame(SigningKeyStatus::Active, $this->repository->find('old-key', 'sales-channel-a')?->status);
    }

    #[Test]
    #[DataProvider('supportedAlgorithmProvider')]
    public function testItCreatesKeysForSupportedAlgorithms(string $algorithm): void
    {
        $result = $this->service->create(null, 'valid-kid', $algorithm);

        self::assertSame('valid-kid', $result['kid']);
        self::assertSame($algorithm, $result['algorithm']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function supportedAlgorithmProvider(): iterable
    {
        yield 'ES256' => ['ES256'];
        yield 'ES384' => ['ES384'];
    }

    #[Test]
    #[DataProvider('unsupportedAlgorithmProvider')]
    public function testItRejectsUnsupportedAlgorithms(string $algorithm): void
    {
        $this->expectExceptionObject(UcpSigningKeyException::invalidAlgorithm($algorithm, SigningKeyAlgorithm::values()));

        $this->service->create(null, 'valid-kid', $algorithm);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unsupportedAlgorithmProvider(): iterable
    {
        yield 'RS256' => ['RS256'];
        yield 'ES512' => ['ES512'];
        yield 'empty' => [''];
        yield 'nonsense' => ['nonsense'];
    }

    #[Test]
    public function testItAcceptsAValidCustomKid(): void
    {
        $result = $this->service->create(null, 'my.key-01');

        self::assertSame('my.key-01', $result['kid']);
    }

    #[Test]
    public function testItGeneratesADefaultKidWhenNoneIsProvided(): void
    {
        $result = $this->service->create(null);

        self::assertIsString($result['kid']);
        self::assertMatchesRegularExpression('/^key-\d{14}$/', $result['kid']);
    }

    #[Test]
    #[DataProvider('invalidKidProvider')]
    public function testItRejectsInvalidKids(string $kid): void
    {
        $this->expectExceptionObject(UcpSigningKeyException::invalidKid(
            'only letters, digits, dot, underscore and hyphen are allowed, with a maximum length of 64 characters',
        ));

        $this->service->create(null, $kid);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidKidProvider(): iterable
    {
        yield 'path traversal' => ['../foo'];
        yield 'slash' => ['foo/bar'];
        yield 'space' => ['foo bar'];
        yield 'special char' => ['foo@bar'];
        yield 'too long' => [str_repeat('a', 65)];
    }
}
