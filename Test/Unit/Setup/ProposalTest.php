<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit\Setup;

use KramKit\AutomaticRelatedProducts\Model\Catalog;
use KramKit\AutomaticRelatedProducts\Model\CategoryRange;
use KramKit\AutomaticRelatedProducts\Model\Config\ProductLimit;
use KramKit\AutomaticRelatedProducts\Model\Config\RuleRows;
use KramKit\AutomaticRelatedProducts\Model\Config\SkuLines;
use KramKit\AutomaticRelatedProducts\Model\Policy\Normalizer;
use KramKit\AutomaticRelatedProducts\Model\RulePlanner;
use KramKit\AutomaticRelatedProducts\Model\Setup\Proposal;
use KramKit\AutomaticRelatedProducts\Model\SourceAttributes;
use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Api\Data\CategoryInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Serialize\Serializer\Json;
use PHPUnit\Framework\TestCase;

class ProposalTest extends TestCase
{
    public function testNarrowingKeepsPriceBandsAndEarlierFitGuards(): void
    {
        $existingFit = $this->rule('4', '8', 'voltage');
        $generic = $this->rule('4', '6') + ['min_price_percent' => '0', 'max_price_percent' => '80'];
        $policy = ['rules' => [$existingFit, $generic], 'pins' => ['Café-01'], 'order' => 'price_asc'];
        $proposal = $this->proposals()->build(2, $policy, '4', '6', 'series');

        self::assertSame('require_fit', $proposal['change']);
        self::assertSame(2, $proposal['rule']);
        self::assertSame($existingFit, $proposal['policy']['rules'][0]);
        self::assertSame(array_replace($generic, ['attribute' => 'series']), $proposal['policy']['rules'][1]);
        self::assertSame(['Café-01'], $proposal['policy']['pins']);
        self::assertSame('price_asc', $proposal['policy']['order']);
    }

    public function testAddedFitGuardsAgainstGenericFallback(): void
    {
        $generic = $this->rule('*', 'same');
        $proposal = $this->proposals()->build(2, ['rules' => [$generic]], '4', '6', 'series');
        self::assertSame('add_mapping', $proposal['change']);
        self::assertSame([$this->rule('4', '6', 'series'), $generic], $proposal['policy']['rules']);

        $steps = (new RulePlanner())->plan($proposal['policy']['rules'], [4], [4, 6], ['series' => null]);
        self::assertSame('missing_source_option', $steps[0]['status']);
        self::assertSame([6], $steps[1]['reserved']);
        self::assertSame([4], $steps[1]['category_ids']);
    }

    public function testConflictingDropdownCannotReplaceAnExistingFitGuard(): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('already has a required match');
        $this->proposals()->build(2, ['rules' => [$this->rule('4', '6', 'voltage')]], '4', '6', 'series');
    }

    public function testRepairKeepsHealthyReferencesAndPriceBand(): void
    {
        $old = $this->rule('4', '6', 'unavailable') + ['max_price_percent' => '75'];
        $proposal = $this->proposals()->build(2, ['rules' => [$old]], '4', '6', 'series', 1);
        self::assertSame('repair_reference', $proposal['change']);
        self::assertSame(array_replace($old, ['attribute' => 'series']), $proposal['policy']['rules'][0]);
    }

    public function testDeletedTargetCanBeReplacedWithExplicitScopedCategory(): void
    {
        $categories = $this->createMock(CategoryRepositoryInterface::class);
        $categories->expects(self::once())->method('get')->with(99, 2)->willThrowException(
            new NoSuchEntityException(__('Unavailable category.'))
        );
        $proposal = $this->proposals($categories)->build(
            2,
            ['rules' => [$this->rule('4', '99', 'series')]],
            '4',
            '6',
            'series',
            1
        );
        self::assertSame('repair_reference', $proposal['change']);
        self::assertSame([$this->rule('4', '6', 'series')], $proposal['policy']['rules']);
    }

    public function testUnavailableTargetStillGuardingAssignmentsCannotBeReplaced(): void
    {
        $categories = $this->createMock(CategoryRepositoryInterface::class);
        $categories->expects(self::once())->method('get')->with(99, 2)->willReturn(
            $this->createStub(CategoryInterface::class)
        );
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('may protect products in other categories');
        $this->proposals($categories)->build(
            2,
            ['rules' => [$this->rule('4', '99', 'series')]],
            '4',
            '6',
            'series',
            1
        );
    }

    public function testBrokenSourceCannotBecomeAnySource(): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Replace an unavailable source with one specific category');
        $this->proposals()->build(
            2,
            ['rules' => [$this->rule('99', '6', 'series')]],
            '*',
            '6',
            'series',
            1
        );
    }

    public function testAConflictingWildcardGuardRemainsInForce(): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('different dropdown for an overlapping mapping');
        $this->proposals()->build(2, ['rules' => [$this->rule('*', '6', 'voltage')]], '4', '6', 'series');
    }

    private function proposals(?CategoryRepositoryInterface $categories = null): Proposal
    {
        $catalog = $this->createStub(Catalog::class);
        $catalog->method('activeCategories')->willReturnCallback(
            static fn (int $store, array $ids): array => array_values(array_diff($ids, [99]))
        );
        $attributes = $this->createStub(SourceAttributes::class);
        $attributes->method('supportedCodes')->willReturnCallback(
            static fn (array $codes): array => array_values(array_intersect($codes, ['series', 'voltage']))
        );
        return new Proposal(
            $catalog,
            $attributes,
            new Normalizer(new RuleRows(new Json()), new SkuLines(), new ProductLimit()),
            $categories ?? $this->createStub(CategoryRepositoryInterface::class),
            $this->createStub(CategoryRange::class)
        );
    }

    private function rule(string $source, string $target, string $attribute = ''): array
    {
        return ['source' => $source, 'target' => $target, 'attribute' => $attribute];
    }
}
