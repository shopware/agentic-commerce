<?php

declare(strict_types=1);

namespace Swag\AgenticCommerce\Tests\Unit\Ucp\Gateway;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Swag\AgenticCommerce\Ucp\Gateway\FulfillmentSelection;
use Ucp\Sdk\Domain\Common\Message;
use Ucp\Sdk\Error\MessageSeverity;

/** @internal */
#[CoversClass(FulfillmentSelection::class)]
final class FulfillmentSelectionTest extends TestCase
{
    private const ADDRESS = ['street_address' => '1 Test Street', 'address_locality' => 'London', 'postal_code' => 'SW1A 1AA', 'address_country' => 'GB'];

    /**
     * @var list<string>
     */
    private array $offeredOptions = ['standard', 'express'];

    private int $optionLookups = 0;

    #[Test]
    public function testARequestWithoutFulfillmentSelectsNothing(): void
    {
        $selection = $this->read(null, 'dest_home');

        self::assertNull($selection->shippingMethodId);
        self::assertFalse($selection->carriesDestination());
        self::assertSame([], $selection->rejections);
    }

    #[Test]
    public function testAnOfferedOptionSelectsItsShippingMethod(): void
    {
        $selection = $this->read(['methods' => [['id' => 'shipping', 'line_item_ids' => ['shirt'], 'groups' => [['id' => 'shipping', 'selected_option_id' => 'express']]]]], 'dest_home');

        self::assertSame('express', $selection->shippingMethodId);
        self::assertSame([], $selection->rejections);
    }

    #[Test]
    public function testTheOptionsArePricedOnlyWhenTheRequestSelectsOne(): void
    {
        $this->read(['methods' => [['type' => 'shipping', 'destinations' => [self::ADDRESS]]]], null);

        self::assertSame(0, $this->optionLookups);
    }

    #[Test]
    public function testAnOptionTheCheckoutDoesNotOfferIsRejectedAtItsPath(): void
    {
        $selection = $this->read(['methods' => [['id' => 'shipping', 'groups' => [['id' => 'shipping', 'selected_option_id' => 'drone']]]]], 'dest_home');

        self::assertNull($selection->shippingMethodId);
        self::assertFalse($selection->rejectsDestination);
        self::assertSame(['$.fulfillment.methods[0].groups[0].selected_option_id'], $this->paths($selection->rejections));
        self::assertSame(FulfillmentSelection::REJECTION_CODE, $selection->rejections[0]->code);
        self::assertSame(MessageSeverity::Recoverable, $selection->rejections[0]->severity);
    }

    #[Test]
    public function testASubmittedAddressCarriesTheIdThePlatformGaveIt(): void
    {
        $selection = $this->read(['methods' => [['type' => 'shipping', 'destinations' => [['id' => 'dest_office'] + self::ADDRESS]]]], null);

        self::assertTrue($selection->carriesDestination());
        self::assertSame('dest_office', $selection->destinationId);
    }

    #[Test]
    public function testTheSelectedOneOfSeveralSubmittedAddressesIsTheDestination(): void
    {
        $selection = $this->read(['methods' => [[
            'type' => 'shipping',
            'selected_destination_id' => 'dest_office',
            'destinations' => [['id' => 'dest_home'] + self::ADDRESS, ['id' => 'dest_office'] + self::ADDRESS],
        ]]], null);

        self::assertSame('dest_office', $selection->destinationId);
        self::assertSame([], $selection->rejections);
    }

    #[Test]
    public function testASubmittedAddressWithoutAnIdCarriesNone(): void
    {
        $selection = $this->read(['methods' => [['type' => 'shipping', 'destinations' => [self::ADDRESS]]]], 'dest_home');

        self::assertTrue($selection->carriesDestination());
        self::assertNull($selection->destinationId);
    }

    #[Test]
    public function testSelectingTheCurrentDestinationIsAccepted(): void
    {
        $selection = $this->read(['methods' => [['id' => 'shipping', 'selected_destination_id' => 'dest_home']]], 'dest_home');

        self::assertSame([], $selection->rejections);
        self::assertFalse($selection->carriesDestination());
    }

    #[Test]
    public function testTheAddressIsReadFromTheSelectedDestinationOnly(): void
    {
        $office = ['id' => 'dest_office', 'street_address' => '2 Office Road'] + self::ADDRESS;
        $selection = $this->read(['methods' => [[
            'type' => 'shipping',
            'selected_destination_id' => 'dest_office',
            'destinations' => [['id' => 'dest_home'] + self::ADDRESS, $office],
        ]]], null);

        self::assertSame(['methods' => [['type' => 'shipping', 'destinations' => [$office]]]], $selection->addressSource());
    }

    #[Test]
    public function testSelectingTheCurrentDestinationKeepsItAndLeavesANewOneUnused(): void
    {
        $selection = $this->read(['methods' => [[
            'id' => 'shipping',
            'selected_destination_id' => 'dest_home',
            'destinations' => [['id' => 'dest_new'] + self::ADDRESS],
        ]]], 'dest_home');

        self::assertSame([], $selection->rejections);
        self::assertFalse($selection->carriesDestination());
        self::assertNull($selection->destinationId);
        self::assertNull($selection->addressSource());
    }

    #[Test]
    public function testAFirstDestinationReferencingTheCurrentOneKeepsItWithoutASelection(): void
    {
        $selection = $this->read(['methods' => [['type' => 'shipping', 'destinations' => [['id' => 'dest_home'], ['id' => 'dest_new'] + self::ADDRESS]]]], 'dest_home');

        self::assertSame([], $selection->rejections);
        self::assertFalse($selection->carriesDestination());
        self::assertNull($selection->addressSource());
    }

    #[Test]
    public function testARejectedDestinationGivesNoAddress(): void
    {
        $selection = $this->read(['methods' => [['type' => 'shipping', 'selected_destination_id' => 'dest_elsewhere', 'destinations' => [self::ADDRESS]]]], null);

        self::assertNull($selection->addressSource());
    }

    #[Test]
    public function testTheShopwareShapedShippingAddressIsStillPassedOn(): void
    {
        $legacy = ['street' => '1 Test Street', 'zipcode' => 'SW1A 1AA', 'city' => 'London'];

        self::assertSame(['shipping_address' => $legacy], $this->read(['shipping_address' => $legacy], null)->addressSource());
    }

    #[Test]
    public function testAnUnknownSelectedDestinationIsRejectedAtItsPath(): void
    {
        $selection = $this->read(['methods' => [['type' => 'shipping', 'selected_destination_id' => 'dest_elsewhere', 'destinations' => [self::ADDRESS]]]], 'dest_home');

        self::assertTrue($selection->rejectsDestination);
        self::assertSame(['$.fulfillment.methods[0].selected_destination_id'], $this->paths($selection->rejections));
    }

    #[Test]
    public function testADestinationReferencedByAnUnknownIdIsRejectedAtItsPath(): void
    {
        $selection = $this->read(['methods' => [['type' => 'shipping', 'destinations' => [['id' => 'dest_saved']]]]], 'dest_home');

        self::assertTrue($selection->rejectsDestination);
        self::assertSame(['$.fulfillment.methods[0].destinations[0].id'], $this->paths($selection->rejections));
    }

    #[Test]
    public function testASelectionOnAMethodTheCheckoutDoesNotOfferIsRejected(): void
    {
        $selection = $this->read(['methods' => [['type' => 'pickup', 'selected_destination_id' => 'dest_home', 'groups' => [['id' => 'pickup', 'selected_option_id' => 'standard']]]]], 'dest_home');

        self::assertSame([
            '$.fulfillment.methods[0].selected_destination_id',
            '$.fulfillment.methods[0].groups[0].selected_option_id',
        ], $this->paths($selection->rejections));
    }

    /**
     * @param array<string, mixed>|null $fulfillment
     */
    private function read(?array $fulfillment, ?string $currentDestinationId): FulfillmentSelection
    {
        return FulfillmentSelection::read($fulfillment, $currentDestinationId, function (): array {
            ++$this->optionLookups;

            return $this->offeredOptions;
        });
    }

    /**
     * @param list<Message> $messages
     *
     * @return list<string|null>
     */
    private function paths(array $messages): array
    {
        return array_map(static fn (Message $message): ?string => $message->path, $messages);
    }
}
