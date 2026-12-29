<?php

declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit\Policy;

use KramKit\AutomaticRelatedProducts\Model\Policy\Normalizer;
use KramKit\AutomaticRelatedProducts\Model\Policy\Repository;
use KramKit\AutomaticRelatedProducts\Model\Policy\Transitions;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Stdlib\DateTime\DateTime;
use PHPUnit\Framework\TestCase;

class RepositoryTest extends TestCase
{
    /**
     * Verify stale forms and cron jobs cannot change a newer generation or invalidate cache.
     *
     * @return void
     */
    public function testRejectsStaleGenerationAfterAcquiringTheRowLock(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::once())->method('beginTransaction');
        $connection->expects(self::once())->method('rollBack');
        $connection->expects(self::never())->method('update');
        $connection->expects(self::never())->method('insert');
        $connection->expects(self::never())->method('commit');
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $events = $this->createMock(ManagerInterface::class);
        $events->expects(self::never())->method('dispatch');

        $repository = $this->getMockBuilder(Repository::class)
            ->setConstructorArgs([
                $resource,
                new Json(),
                $this->createStub(Normalizer::class),
                new Transitions(),
                $this->createStub(DateTime::class),
                $events,
            ])
            ->onlyMethods(['state'])
            ->getMock();
        $repository->expects(self::once())->method('state')
            ->with(4, true)->willReturn(['generation' => 7] + Transitions::EMPTY_STATE);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('The live policy changed. Refresh and compare again.');
        $repository->change(4, 6, 'publish', 19, 'operator');
    }
}
