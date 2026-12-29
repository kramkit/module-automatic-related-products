<?php

declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit\Config;

use KramKit\AutomaticRelatedProducts\Model\Config\RuleRows;
use KramKit\AutomaticRelatedProducts\Model\Config\Settings;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SettingsTest extends TestCase
{
    public function testUsesStoreScopedSettingsAndPreservesSkuText(): void
    {
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->expects(self::once())
            ->method('isSetFlag')
            ->with('kramkit_related/general/enabled', ScopeInterface::SCOPE_STORE, 17)
            ->willReturn(true);
        $config->method('getValue')->willReturnMap([
            ['kramkit_related/general/title', ScopeInterface::SCOPE_STORE, 17, ' Suggestions assorties '],
            ['kramkit_related/general/limit', ScopeInterface::SCOPE_STORE, 17, '12'],
            [
                'kramkit_related/general/excluded_skus',
                ScopeInterface::SCOPE_STORE,
                17,
                "  Café-01\r\n0\n SKU-2 \rCafé-01\n\n",
            ],
        ]);
        $settings = new Settings($config, new RuleRows(new Json()));

        self::assertTrue($settings->isEnabled(17));
        self::assertSame('Suggestions assorties', $settings->title(17));
        self::assertSame(12, $settings->limit(17));
        self::assertSame(['Café-01', '0', 'SKU-2'], $settings->excludedSkus(17));
    }

    public function testUsesDefaultsWhenConfigurationIsEmpty(): void
    {
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('isSetFlag')->willReturn(false);
        $config->method('getValue')->willReturn(null);
        $settings = new Settings($config, new RuleRows(new Json()));

        self::assertFalse($settings->isEnabled(3));
        self::assertSame('', $settings->title(3));
        self::assertSame(4, $settings->limit(3));
        self::assertSame([], $settings->excludedSkus(3));
        self::assertSame([['source' => '*', 'target' => 'same', 'attribute' => '']], $settings->rules(3));
    }

    public function testReadsRuleRowsInTheirSavedOrder(): void
    {
        $json = new Json();
        $first = ['source' => '71', 'target' => '84', 'attribute' => 'material'];
        $second = ['source' => '*', 'target' => 'same', 'attribute' => ''];
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->expects(self::once())->method('getValue')
            ->with('kramkit_related/general/rules', ScopeInterface::SCOPE_STORE, 9)
            ->willReturn($json->serialize(['row_2' => $first, '__empty' => '', 'row_1' => $second]));
        $settings = new Settings($config, new RuleRows($json));

        self::assertSame([$first, $second], $settings->rules(9));
    }

    #[DataProvider('malformedSkuLines')]
    public function testRejectsMalformedExcludedSkus(mixed $value): void
    {
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('getValue')->willReturn($value);
        $settings = new Settings($config, new RuleRows(new Json()));

        $this->expectException(LocalizedException::class);
        $settings->excludedSkus(9);
    }

    public static function malformedSkuLines(): array
    {
        return [
            'too many nonblank lines' => [str_repeat("SKU-001\n", 201)],
            'too many characters' => [str_repeat('é', 65)],
            'control character' => ["SKU\x00-001"],
            'array input' => [['SKU-001']],
        ];
    }

    #[DataProvider('malformedRules')]
    public function testRejectsMalformedStoredRules(mixed $value): void
    {
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('getValue')->willReturn($value);
        $settings = new Settings($config, new RuleRows(new Json()));

        $this->expectException(LocalizedException::class);
        $settings->rules(9);
    }

    public static function malformedRules(): array
    {
        return [
            'invalid JSON' => ['[{"source"'],
            'scalar JSON' => ['null'],
            'source as a number' => ['[{"source":23,"target":"same","attribute":""}]'],
            'leading zero' => ['[{"source":"023","target":"same","attribute":""}]'],
            'zero category' => ['[{"source":"0","target":"same","attribute":""}]'],
            'out-of-range category' => ['[{"source":"*","target":"4294967296","attribute":""}]'],
            'unknown key' => ['[{"source":"*","target":"same","attribute":"","extra":""}]'],
            'missing key' => ['[{"source":"*","target":"same"}]'],
            'non-scalar key value' => ['[{"source":"*","target":"same","attribute":[]}]'],
            'invalid attribute code' => ['[{"source":"*","target":"same","attribute":"display-color"}]'],
        ];
    }
}
