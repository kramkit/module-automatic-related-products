<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit;

use KramKit\AutomaticRelatedProducts\Console\Command\VerifyPool;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Framework\HTTP\Client\CurlFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

class VerifyPoolTest extends TestCase
{
    private const OPTIONS = [
        '--endpoint' => 'https://origin.example.com/graphql',
        '--source' => 'MACHINE',
        '--expected' => 'FILTER'
    ];

    public function testRefusesCleartextExternalOriginsAndCredentials(): void
    {
        $factory = $this->createMock(CurlFactory::class);
        $factory->expects(self::never())->method('create');
        $tester = new CommandTester(new VerifyPool($factory));
        foreach ([
            'http://store.example.com/graphql',
            'https://user@store.example.com/graphql',
            'https://store.example.com/graphql?',
            'https://store.example.com/graphql#fragment',
            'http://127.example.com/graphql'
        ] as $url) {
            self::assertSame(2, $tester->execute(['--endpoint' => $url] + self::OPTIONS));
        }
    }

    public static function startupFailures(): array
    {
        return [
            [502, 'Gateway error'],
            [200, '{"data":{"kramkitRelatedProducts":[]},"errors":[{"message":"Partial"}]}'],
            [200, '{"data":{"kramkitRelatedProducts":{}}}'],
            [200, '{"data":{"kramkitRelatedProducts":[{"sku":"FILTER"}]}}']
        ];
    }

    #[DataProvider('startupFailures')]
    public function testStartupFailureStopsBeforeSecondRequest(int $status, string $body): void
    {
        $client = $this->createStub(Curl::class);
        $client->method('getStatus')->willReturn($status);
        $client->method('getBody')->willReturn($body);
        $factory = $this->createMock(CurlFactory::class);
        $factory->expects(self::once())->method('create')->willReturn($client);
        self::assertSame(1, (new CommandTester(new VerifyPool($factory)))->execute(self::OPTIONS));
    }

    public static function populatedResults(): array
    {
        return [
            [10, 'EUR', 0],
            [0, 'USD', 0],
            ['10', 'EUR', 1],
            [-1, 'EUR', 1],
            [10, '', 1]
        ];
    }

    #[DataProvider('populatedResults')]
    public function testRequiresARealResultAfterAnEmptyLookup(int|string $price, string $currency, int $exit): void
    {
        $client = $this->createMock(Curl::class);
        $client->expects(self::exactly(2))->method('post');
        $client->method('getStatus')->willReturn(200);
        $client->method('getBody')->willReturn(
            '{"data":{"kramkitRelatedProducts":[]}}',
            '{"data":{"kramkitRelatedProducts":[{"sku":"FILTER","name":"Air Filter",'
            . '"price_range":{"minimum_price":{"final_price":'
            . json_encode(['value' => $price, 'currency' => $currency]) . '}}}]}}'
        );
        $factory = $this->createStub(CurlFactory::class);
        $factory->method('create')->willReturn($client);
        self::assertSame($exit, (new CommandTester(new VerifyPool($factory)))->execute(self::OPTIONS));
    }
}
