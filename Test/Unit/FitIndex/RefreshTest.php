<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit\FitIndex;

use KramKit\AutomaticRelatedProducts\Model\FitIndex\Presence;
use KramKit\AutomaticRelatedProducts\Model\FitIndex\Refresh;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Zend_Db_Statement_Interface;

class RefreshTest extends TestCase
{
    public function testAnEmptyCatalogCanPublishCompleteCoverage(): void
    {
        $db = $this->database();
        $db->expects(self::once())->method('fetchOne')->willReturn(false);
        $db->expects(self::never())->method('insertOnDuplicate');
        $db->expects(self::once())->method('insertMultiple')->with(
            Presence::PAIRS,
            [['attribute_id' => 42, 'category_id' => 0, 'option_id' => 0]]
        );

        $this->refresh($db)->build([42]);
    }

    public function testInterruptedBaseScanCannotPublishCoverage(): void
    {
        $db = $this->database();
        $db->method('fetchOne')->willReturn('61');
        $db->method('fetchCol')->willReturn(['61']);
        $result = $this->createStub(Zend_Db_Statement_Interface::class);
        $result->method('fetch')->willReturn(['attribute_id' => 42, 'category_id' => 3, 'option_id' => 9], false);
        $db->method('query')->willReturn($result);
        $db->expects(self::once())->method('insertOnDuplicate')
            ->willThrowException(new RuntimeException('Could not persist the base scan.'));
        $db->expects(self::never())->method('insertMultiple');

        $this->expectExceptionMessage('Could not persist the base scan.');
        $this->refresh($db)->build([42]);
    }

    private function database(): AdapterInterface&MockObject
    {
        $query = $this->createStub(Select::class);
        foreach (['from', 'order', 'limit', 'distinct', 'joinInner', 'where'] as $method) {
            $query->method($method)->willReturnSelf();
        }
        $db = $this->createMock(AdapterInterface::class);
        $db->method('select')->willReturn($query);
        return $db;
    }

    private function refresh(AdapterInterface $db): Refresh
    {
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturnArgument(0);
        return new Refresh($resource);
    }
}
