<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit\FitIndex;

use KramKit\AutomaticRelatedProducts\Model\FitIndex\Presence;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Adapter\TableNotFoundException;
use Magento\Framework\DB\Platform\Quote;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Select\ColumnsRenderer;
use Magento\Framework\DB\Select\FromRenderer;
use Magento\Framework\DB\Select\LimitRenderer;
use Magento\Framework\DB\Select\SelectRenderer;
use Magento\Framework\DB\Select\UnionRenderer;
use Magento\Framework\DB\Select\WhereRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class PresenceTest extends TestCase
{
    public static function classifications(): array
    {
        return [
            'no index hit, sized' => [['42'], false, Presence::COMMON],
            'no index hit, sparse' => [[], false, Presence::SMALL],
            'small, confirmed empty' => [['0'], true, Presence::ABSENT],
            'large, confirmed empty' => [['0', '42'], true, Presence::ABSENT],
            'late change on common option' => [['42', '0'], false, Presence::COMMON],
            'late change on rare option' => [['0'], false, Presence::SMALL],
        ];
    }

    #[DataProvider('classifications')]
    public function testReadsSizeAndCoverageTogether(array $flags, bool $empty, string $expected): void
    {
        $db = $this->database();
        $db->expects(self::once())->method('fetchCol')->willReturnCallback(
            static function (Select $query) use ($flags): array {
                $sql = $query->assemble();
                self::assertStringContainsString('UNION ALL', $sql);
                self::assertStringContainsString('LIMIT 1 OFFSET 1536', $sql);
                self::assertStringContainsString('NOT EXISTS', $sql);
                self::assertStringNotContainsString('shop_kramkit_related_fit_cl', $sql);
                return $flags;
            }
        );
        $db->expects(in_array('0', $flags, true) ? self::once() : self::never())
            ->method('fetchOne')->willReturn($empty ? 42 : false);
        $size = $db->select()->from('options', ['attribute_id'])->limit(1, 1536);
        self::assertSame($expected, $this->presence($db)->classify(42, 9, [3], $size));
    }

    public function testMissingTableCanNeverCertifyAbsence(): void
    {
        $db = $this->database();
        $probe = $db->select()->from('options', ['attribute_id'])->limit(1, 1536);
        $db->expects(self::once())->method('fetchCol')->willThrowException(new TableNotFoundException('Missing'));
        $db->expects(self::once())->method('fetchOne')->with($probe)->willReturn(42);
        self::assertSame(Presence::COMMON, $this->presence($db)->classify(42, 9, [3], $probe));
    }

    public static function invalidLookups(): array
    {
        return [
            'unknown attribute' => [0, 9, [3]],
            'unknown option' => [42, 0, [3]],
            'no categories' => [42, 9, []],
        ];
    }

    #[DataProvider('invalidLookups')]
    public function testInvalidLookupsSkipTheIndex(int $attribute, int $option, array $categories): void
    {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects(self::never())->method('getConnection');

        self::assertFalse((new Presence($resource))->absent($attribute, $option, $categories));
    }

    public function testKnownPairOrUnindexedAttributeFallsBackAfterOneRead(): void
    {
        $db = $this->database();
        $db->expects(self::once())->method('fetchOne')->willReturnCallback(static function (Select $query): bool {
            $sql = $query->assemble();
            self::assertStringContainsString('NOT EXISTS', $sql);
            self::assertStringContainsString("option_id = '9'", $sql);
            self::assertStringNotContainsString('_cl', $sql);
            self::assertStringNotContainsString('mview_state', $sql);
            return false;
        });

        self::assertFalse($this->presence($db)->absent(42, 9, [3]));
    }

    public static function missingTables(): array
    {
        return [
            'coverage table missing' => [1],
            'queue removed after coverage read' => [2],
        ];
    }

    #[DataProvider('missingTables')]
    public function testMissingIndexTableFallsBackToLiveLookup(int $failedRead): void
    {
        $db = $this->database();
        $calls = $this->exactly($failedRead);
        $db->expects($calls)->method('fetchOne')->willReturnCallback(
            static function () use ($calls, $failedRead): int {
                if ($calls->numberOfInvocations() === $failedRead) {
                    throw new TableNotFoundException('Index table is missing.');
                }
                return 42;
            }
        );

        self::assertFalse($this->presence($db)->absent(42, 9, [3]));
    }

    public static function proofs(): array
    {
        return [
            'database certified absence' => [42, true],
            'database could not certify absence' => [false, false],
        ];
    }

    #[DataProvider('proofs')]
    public function testAbsenceRequiresCoverageStateQueueAndPairChecksTogether(int|false $proof, bool $absent): void
    {
        $db = $this->database();
        $queries = [];
        $db->expects(self::exactly(2))->method('fetchOne')->willReturnCallback(
            static function (Select $query) use (&$queries, $proof): int|false {
                $queries[] = $query->assemble();
                return count($queries) === 1 ? 42 : $proof;
            }
        );

        self::assertSame($absent, $this->presence($db)->absent(42, 9, [3, 5]));
        $snapshot = $queries[1];
        self::assertStringContainsString('coverage.attribute_id = \'42\'', $snapshot);
        self::assertStringContainsString('coverage.category_id = 0 AND coverage.option_id = 0', $snapshot);
        self::assertMatchesRegularExpression(
            '/\bEXISTS \(\(SELECT .* FROM `shop_mview_state`.*mode = \'enabled\'.*status = \'idle\'/',
            $snapshot
        );
        self::assertMatchesRegularExpression(
            '/\bNOT EXISTS \(\(SELECT .* FROM `shop_kramkit_related_fit_cl` LIMIT 1 OFFSET 256\)\)/',
            $snapshot
        );
        self::assertStringContainsString('LIMIT 256', $snapshot);
        self::assertStringContainsString('v.entity_id = pending.entity_id', $snapshot);
        self::assertStringContainsString('c.product_id = pending.entity_id', $snapshot);
        self::assertStringContainsString('v.store_id = 0', $snapshot);
        self::assertMatchesRegularExpression(
            '/\bNOT EXISTS \(\(SELECT .* FROM `shop_kramkit_related_fit_pair`'
            . '.*attribute_id = \'42\'.*option_id = \'9\'.*category_id IN \(\'3\', \'5\'\)/',
            $snapshot
        );
    }

    private function database(): Mysql&MockObject
    {
        $db = $this->getMockBuilder(Mysql::class)->disableOriginalConstructor()
            ->onlyMethods(['_connect', '_quote', 'fetchOne', 'fetchCol', 'select'])->getMock();
        $db->method('_quote')->willReturnCallback(static fn ($value): string => "'" . $value . "'");
        $quote = new Quote();
        $renderer = new SelectRenderer([
            ['part' => Select::COLUMNS, 'sort' => 10, 'renderer' => new ColumnsRenderer($quote)],
            ['part' => Select::FROM, 'sort' => 20, 'renderer' => new FromRenderer($quote)],
            ['part' => Select::WHERE, 'sort' => 30, 'renderer' => new WhereRenderer()],
            ['part' => Select::UNION, 'sort' => 35, 'renderer' => new UnionRenderer()],
            ['part' => Select::LIMIT_COUNT, 'sort' => 40, 'renderer' => new LimitRenderer()],
        ]);
        $db->method('select')->willReturnCallback(static fn (): Select => new Select($db, $renderer));
        return $db;
    }

    private function presence(Mysql $db): Presence
    {
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturnCallback(static fn (string $table): string => 'shop_' . $table);
        return new Presence($resource);
    }
}
