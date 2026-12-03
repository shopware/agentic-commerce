<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Swag\AgenticCommerce\Ucp\Negotiation\VersionNegotiationCounter;
use Symfony\Component\HttpKernel\KernelEvents;
use Ucp\Sdk\Enum\VersionNegotiationOutcome;
use Ucp\Sdk\Event\VersionNegotiationObservedEvent;

/** @internal */
#[CoversClass(VersionNegotiationCounter::class)]
final class VersionNegotiationCounterTest extends TestCase
{
    #[Test]
    public function testItWritesOneRecordPerDistinctObservationAtTerminate(): void
    {
        $logger = new CollectingLogger();
        $counter = new VersionNegotiationCounter($logger);

        $counter->onVersionNegotiationObserved(new VersionNegotiationObservedEvent('2026-04-08', '2026-08-25', VersionNegotiationOutcome::Rejected, 'request-id'));
        $counter->onVersionNegotiationObserved(new VersionNegotiationObservedEvent('2026-04-08', '2026-08-25', VersionNegotiationOutcome::Rejected, 'request-id'));
        $counter->onVersionNegotiationObserved(new VersionNegotiationObservedEvent('2026-08-25', '2026-08-25', VersionNegotiationOutcome::Accepted, 'request-id'));

        $counter->flush();

        self::assertCount(2, $logger->records);
        self::assertSame('info', $logger->records[0]['level']);
        self::assertSame(VersionNegotiationCounter::LOG_MESSAGE, $logger->records[0]['message']);
        self::assertSame([
            'observed_version' => '2026-04-08',
            'served_version' => '2026-08-25',
            'outcome' => 'rejected',
            'count' => 2,
        ], $logger->records[0]['context']);
        self::assertSame([
            'observed_version' => '2026-08-25',
            'served_version' => '2026-08-25',
            'outcome' => 'accepted',
            'count' => 1,
        ], $logger->records[1]['context']);

        $counter->flush();

        self::assertCount(2, $logger->records, 'Flushing resets the counters; nothing is written twice.');
    }

    /**
     * Its own test on purpose. Asserting that the recorder is empty narrows the property to
     * `array{}` for the rest of the method, and PHPStan cannot see `flush()` refilling it, so
     * keeping this in the test above made every later offset read an analysis error.
     */
    #[Test]
    public function testNothingIsWrittenBeforeTheRequestTerminates(): void
    {
        $logger = new CollectingLogger();
        $counter = new VersionNegotiationCounter($logger);

        $counter->onVersionNegotiationObserved(new VersionNegotiationObservedEvent('2026-04-08', '2026-08-25', VersionNegotiationOutcome::Rejected, 'request-id'));

        self::assertSame([], $logger->records);
    }

    #[Test]
    public function testItCountsAcrossRequestsWithoutRecordingTheRequest(): void
    {
        $logger = new CollectingLogger();
        $counter = new VersionNegotiationCounter($logger);

        $counter->onVersionNegotiationObserved(new VersionNegotiationObservedEvent('2026-08-25', '2026-08-25', VersionNegotiationOutcome::Accepted, 'request-4711'));
        $counter->onVersionNegotiationObserved(new VersionNegotiationObservedEvent('2026-08-25', '2026-08-25', VersionNegotiationOutcome::Accepted, 'request-4712'));
        $counter->flush();

        self::assertCount(1, $logger->records);
        self::assertSame(2, $logger->records[0]['context']['count']);
        self::assertStringNotContainsString('request-', json_encode($logger->records, \JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function testItListensToTheSdkEventAndFlushesOnKernelTerminate(): void
    {
        self::assertSame([
            VersionNegotiationObservedEvent::class => 'onVersionNegotiationObserved',
            KernelEvents::TERMINATE => 'flush',
        ], VersionNegotiationCounter::getSubscribedEvents());
    }
}
