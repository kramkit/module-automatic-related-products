<?php

declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit\Config;

use KramKit\AutomaticRelatedProducts\Model\Config\Backend\ExcludedSkus;
use KramKit\AutomaticRelatedProducts\Model\Config\Backend\Limit;
use KramKit\AutomaticRelatedProducts\Model\Config\Backend\Rules;
use KramKit\AutomaticRelatedProducts\Model\Config\RuleRows;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\Context;
use Magento\Framework\Registry;
use Magento\Framework\Serialize\Serializer\Json;
use PHPUnit\Framework\TestCase;

class BackendTest extends TestCase
{
    public function testSerializesRulesAndBuildsSafeAdminRowIds(): void
    {
        $backend = $this->rulesBackend();
        $backend->setValue([
            '_20_0' => ['source' => ' 28 ', 'target' => '45', 'attribute' => ' color '],
            '_10_0' => ['source' => '*', 'target' => 'same', 'attribute' => ''],
            '__empty' => '',
        ]);
        $backend->beforeSave();
        self::assertSame(
            '[{"source":"28","target":"45","attribute":"color"},{"source":"*","target":"same","attribute":""}]',
            $backend->getValue()
        );

        $backend->afterLoad();
        self::assertSame([
            '_rule_0' => ['source' => '28', 'target' => '45', 'attribute' => 'color'],
            '_rule_1' => ['source' => '*', 'target' => 'same', 'attribute' => ''],
        ], $backend->getValue());
    }

    public function testSerializesEmptyTableSoItCanOverrideInheritedRules(): void
    {
        $backend = $this->rulesBackend();
        $backend->setValue(['__empty' => '']);
        $backend->beforeSave();

        self::assertSame('[]', $backend->getValue());
    }

    public function testRejectsDuplicateSubmissionAfterTrimmingFields(): void
    {
        $backend = $this->rulesBackend();
        $backend->setValue([
            ['source' => '*', 'target' => 'same', 'attribute' => 'color'],
            ['source' => ' * ', 'target' => 'same', 'attribute' => 'color '],
        ]);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Rule 2 duplicates rule 1.');
        $backend->beforeSave();
    }

    public function testEnforcesMaximumRuleCount(): void
    {
        $backend = $this->rulesBackend();
        $rows = [];
        for ($category = 1; $category <= 9; $category++) {
            $rows[] = ['source' => (string) $category, 'target' => 'same', 'attribute' => ''];
        }
        $backend->setValue($rows);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('no more than 8');
        $backend->beforeSave();
    }

    public function testRejectsOutOfRangeProductLimit(): void
    {
        $backend = new Limit(
            $this->context(),
            $this->createStub(Registry::class),
            $this->createStub(ScopeConfigInterface::class),
            $this->createStub(TypeListInterface::class)
        );
        $backend->setValue('13');

        $this->expectException(LocalizedException::class);
        $backend->beforeSave();
    }

    public function testRejectsMoreThanTwoHundredNonblankExcludedSkuLines(): void
    {
        $backend = new ExcludedSkus(
            $this->context(),
            $this->createStub(Registry::class),
            $this->createStub(ScopeConfigInterface::class),
            $this->createStub(TypeListInterface::class)
        );
        $backend->setValue(str_repeat(" Café-01 \r\n \n", 201));

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('no more than 200');
        $backend->beforeSave();
    }

    private function rulesBackend(): Rules
    {
        $json = new Json();
        return new Rules(
            $this->context(),
            $this->createStub(Registry::class),
            $this->createStub(ScopeConfigInterface::class),
            $this->createStub(TypeListInterface::class),
            $json,
            new RuleRows($json)
        );
    }

    private function context(): Context
    {
        $context = $this->createStub(Context::class);
        $context->method('getEventDispatcher')->willReturn($this->createStub(ManagerInterface::class));
        return $context;
    }
}
