<?php

declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit\Policy;

use KramKit\AutomaticRelatedProducts\Model\Catalog;
use KramKit\AutomaticRelatedProducts\Model\Policy\Publisher;
use KramKit\AutomaticRelatedProducts\Model\Policy\Repository;
use Magento\Catalog\Api\Data\ProductAttributeInterface;
use Magento\Catalog\Api\ProductAttributeRepositoryInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PublisherTest extends TestCase
{
    private const STORE_ID = 4;
    private const ACTOR = 'operator';
    private const FIT_RULE = ['source' => '12', 'target' => '41', 'attribute' => 'filter_fit'];
    private const DEFAULT_RULE = ['source' => '*', 'target' => 'same', 'attribute' => ''];

    /**
     * A disabled target invalidates a queued release after the schedule has been saved.
     *
     * @return void
     */
    public function testActivationRechecksTheCurrentStoreCatalog(): void
    {
        $repository = $this->createMock(Repository::class);
        $repository->expects(self::once())->method('state')->with(self::STORE_ID)
            ->willReturn(['generation' => 8, 'scheduled_id' => 19, 'ends_at' => null]);
        $repository->expects(self::once())->method('get')->with(self::STORE_ID, 19)
            ->willReturn(['policy' => ['rules' => [self::FIT_RULE]]]);
        $repository->expects(self::never())->method('change');
        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::once())->method('activeCategories')->willReturn([12]);
        $attributes = $this->createMock(ProductAttributeRepositoryInterface::class);
        $attributes->expects(self::once())->method('get')->with('filter_fit')->willReturn($this->attribute('select'));

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('41');
        (new Publisher($repository, $catalog, $attributes, $this->stores()))->tick(self::STORE_ID, 8);
    }

    /**
     * Verify active store and rule validation before forwarding the requested revision and generation.
     *
     * @return void
     */
    public function testPublishesAValidatedRevisionInTheSelectedStore(): void
    {
        $response = ['generation' => 7, 'active_id' => 19];
        $repository = $this->createMock(Repository::class);
        $repository->expects(self::once())->method('get')
            ->with(self::STORE_ID, 19)
            ->willReturn(['policy' => ['rules' => [self::FIT_RULE, self::DEFAULT_RULE]]]);
        $repository->expects(self::once())->method('change')
            ->with(self::STORE_ID, 6, 'publish', 19, self::ACTOR, null, null)
            ->willReturn($response);

        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::once())->method('activeCategories')
            ->with(self::STORE_ID, [12, 41])->willReturn([12, 41]);
        $attributes = $this->createMock(ProductAttributeRepositoryInterface::class);
        $attributes->expects(self::once())->method('get')->with('filter_fit')->willReturn($this->attribute('select'));

        $publisher = new Publisher($repository, $catalog, $attributes, $this->stores());

        self::assertSame($response, $publisher->execute(self::STORE_ID, 6, 'publish', 19, self::ACTOR));
    }

    /**
     * Verify the public scheduling interface sends validated UTC timestamps to the repository.
     *
     * @return void
     */
    public function testSchedulesARevisionWithUtcBoundaries(): void
    {
        $repository = $this->createMock(Repository::class);
        $repository->method('get')->willReturn(['policy' => ['rules' => [self::DEFAULT_RULE]]]);
        $repository->expects(self::once())->method('change')
            ->with(self::STORE_ID, 6, 'schedule', 19, self::ACTOR, '2027-01-01 10:00:00', '2027-01-01 11:00:00')
            ->willReturn(['scheduled_id' => 19]);

        $publisher = new Publisher(
            $repository,
            $this->createStub(Catalog::class),
            $this->createStub(ProductAttributeRepositoryInterface::class),
            $this->stores()
        );

        self::assertSame(
            ['scheduled_id' => 19],
            $publisher->execute(self::STORE_ID, 6, 'schedule', 19, self::ACTOR, '2027-01-01T10:00', '2027-01-01T11:00')
        );
    }

    /**
     * Verify that an inactive store and invalid operation cannot change policy.
     *
     * @param bool $active
     * @param string $operation
     * @return void
     */
    #[DataProvider('invalidOperations')]
    public function testRejectsUnavailableOperationsBeforeReadingTheRevision(bool $active, string $operation): void
    {
        $repository = $this->createMock(Repository::class);
        $repository->expects(self::never())->method('get');
        $repository->expects(self::never())->method('change');
        $publisher = new Publisher(
            $repository,
            $this->createStub(Catalog::class),
            $this->createStub(ProductAttributeRepositoryInterface::class),
            $this->stores($active)
        );

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Choose an active store view and a valid publication operation');
        $publisher->execute(self::STORE_ID, 6, $operation, 19, self::ACTOR);
    }

    /**
     * Provide invalid combinations of an active store and publication operation.
     *
     * @return iterable
     */
    public static function invalidOperations(): iterable
    {
        yield 'inactive store' => [false, 'publish'];
        yield 'unknown operation' => [true, 'delete'];
    }

    /**
     * Verify validation failures for invalid source options and out-of-scope targets.
     *
     * @param string $input
     * @param string $message
     * @return void
     */
    #[DataProvider('invalidTargets')]
    public function testRejectsARevisionWithInvalidTargets(string $input, string $message): void
    {
        $repository = $this->createMock(Repository::class);
        $repository->method('get')->willReturn(['policy' => ['rules' => [self::FIT_RULE]]]);
        $repository->expects(self::never())->method('change');
        $catalog = $this->createStub(Catalog::class);
        $catalog->method('activeCategories')->willReturn([12]);
        $attributes = $this->createStub(ProductAttributeRepositoryInterface::class);
        $attributes->method('get')->willReturn($this->attribute($input));

        $publisher = new Publisher($repository, $catalog, $attributes, $this->stores());

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage($message);
        $publisher->execute(self::STORE_ID, 6, 'publish', 19, self::ACTOR);
    }

    /**
     * Provide a non-dropdown attribute and an unavailable category.
     *
     * @return iterable
     */
    public static function invalidTargets(): iterable
    {
        yield 'non-dropdown' => ['multiselect', 'Check the matching attribute filter_fit'];
        yield 'inactive category' => ['select', 'Check inactive or out-of-scope categories 41'];
    }

    /**
     * Verify that a calendar date which normalizes to another day is rejected.
     *
     * @return void
     */
    public function testRejectsAnInvalidScheduleDateWithoutSaving(): void
    {
        $repository = $this->createMock(Repository::class);
        $repository->method('get')->willReturn(['policy' => ['rules' => [self::DEFAULT_RULE]]]);
        $repository->expects(self::never())->method('change');
        $publisher = new Publisher(
            $repository,
            $this->createStub(Catalog::class),
            $this->createStub(ProductAttributeRepositoryInterface::class),
            $this->stores()
        );

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Use a UTC date and time');
        $publisher->execute(self::STORE_ID, 6, 'schedule', 19, self::ACTOR, '2027-02-30T10:00');
    }

    /**
     * Prepare a store resolver for the selected scope.
     *
     * @param bool $active
     * @return StoreManagerInterface
     */
    private function stores(bool $active = true): StoreManagerInterface
    {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getIsActive')->willReturn($active);
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->expects(self::once())->method('getStore')->with(self::STORE_ID)->willReturn($store);
        return $stores;
    }

    /**
     * Prepare an attribute with the supplied frontend input type.
     *
     * @param string $input
     * @return ProductAttributeInterface
     */
    private function attribute(string $input): ProductAttributeInterface
    {
        $attribute = $this->createStub(ProductAttributeInterface::class);
        $attribute->method('getIsUserDefined')->willReturn(true);
        $attribute->method('getFrontendInput')->willReturn($input);
        $attribute->method('getBackendType')->willReturn('int');
        $attribute->method('getAttributeCode')->willReturn('filter_fit');
        return $attribute;
    }
}
