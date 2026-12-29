<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit\PageCache;

use KramKit\AutomaticRelatedProducts\Model\Config\Settings;
use KramKit\AutomaticRelatedProducts\Model\PageCache\ScriptHashes;
use KramKit\AutomaticRelatedProducts\Model\PageCache\VariantPage;
use Magento\Csp\Model\Collector\DynamicCollector;
use Magento\Csp\Model\Collector\FetchPolicyMerger;
use Magento\Csp\Model\Policy\FetchPolicy;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\PageCache\Kernel;
use Magento\Framework\App\Request\Http as Request;
use Magento\Framework\App\Response\Http;
use Magento\Framework\Module\Manager;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

class VariantPageTest extends TestCase
{
    private const HTML = '<div class="kramkit-variant-shelf" data-variant-parent-id="9"></div>'
        . '<script>approved()</script><script>unregistered()</script>';
    private const PAGE = ['content' => self::HTML, 'status_code' => 200, 'headers' => [], 'context' => []];

    public function testRestoresOnlyApprovalsForThisPageOnSuccessfulHits(): void
    {
        $approved = $this->digest('approved()');
        $other = $this->digest('anotherPage()');
        $origin = new DynamicCollector(new FetchPolicyMerger());
        $origin->add(new FetchPolicy(
            'script-src',
            false,
            ['https://example.invalid'],
            ['https'],
            true,
            true,
            true,
            [],
            [$approved => 'sha256', $other => 'sha256'],
            true,
            true
        ));
        $origin->add(new FetchPolicy('style-src', false, hashValues: [$other => 'sha256']));
        $encoded = $this->page($origin)->serialize(self::PAGE);
        $entry = (new Json())->unserialize($encoded);
        self::assertSame([], $entry['headers']);
        self::assertSame(self::HTML, $entry['content']);
        self::assertStringNotContainsString('example.invalid', $encoded);
        $hit = new DynamicCollector(new FetchPolicyMerger());
        $reader = $this->page($hit, action: '__');
        self::assertSame(self::PAGE, $reader->unserialize($encoded));
        self::assertSame([], $hit->collect());
        $response = $this->createStub(Http::class);
        $kernel = $this->createStub(Kernel::class);
        self::assertSame($response, $reader->afterLoad($kernel, $response));
        $policies = $hit->collect();
        self::assertCount(1, $policies);
        self::assertSame('script-src', $policies[0]->getId());
        self::assertSame([$approved => 'sha256'], $policies[0]->getHashes());
        self::assertSame("'sha256-" . $approved . "'", $policies[0]->getValue());
    }

    public function testDoesNotTransferHashesAfterMissOrUnrelatedDecode(): void
    {
        $collector = new DynamicCollector(new FetchPolicyMerger());
        $reader = $this->page($collector);
        $kernel = $this->createStub(Kernel::class);
        $reader->unserialize($this->encoded());
        self::assertFalse($reader->afterLoad($kernel, false));
        $reader->afterLoad($kernel, $this->createStub(Http::class));
        $reader->unserialize($this->encoded());
        $reader->_resetState();
        $reader->afterLoad($kernel, $this->createStub(Http::class));
        $reader->unserialize($this->encoded());
        $other = ['status_code' => 200, 'content' => '<p>Other page</p>'];
        self::assertSame($other, $reader->unserialize($reader->serialize($other)));
        $reader->afterLoad($kernel, $this->createStub(Http::class));
        self::assertSame([], $collector->collect());
    }

    public function testStaleScopeLegacyPageAndControllerPolicyRequireRegeneration(): void
    {
        $collector = new DynamicCollector(new FetchPolicyMerger());
        $encoded = $this->encoded();
        self::assertFalse($this->page($collector, store: 4)->unserialize($encoded));
        self::assertFalse($this->page($collector, enabled: false)->unserialize($encoded));
        self::assertFalse($this->page($collector, override: true)->unserialize($encoded));
        self::assertFalse($this->page($collector)->unserialize((new Json())->serialize(self::PAGE)));
        $changed = str_replace('approved()', 'different()', $encoded);
        self::assertFalse($this->page($collector)->unserialize($changed));
        self::assertFalse($this->page($collector)->unserialize(str_replace('sha256', 'sha1', $encoded)));
        self::assertSame([], $collector->collect());
    }

    public function testNoncesNeverEnterTheCacheRecordOrTheHitCollector(): void
    {
        $collector = new DynamicCollector(new FetchPolicyMerger());
        $collector->add(new FetchPolicy('script-src', false, nonceValues: ['test-token']));
        $encoded = $this->page($collector)->serialize(self::PAGE);
        self::assertStringNotContainsString('test-token', $encoded);
        $hit = new DynamicCollector(new FetchPolicyMerger());
        self::assertFalse($this->page($hit)->unserialize($encoded));
        self::assertSame([], $hit->collect());
    }

    public function testUnrelatedPagesAndDisabledCspRetainNativeEncoding(): void
    {
        $collector = new DynamicCollector(new FetchPolicyMerger());
        $json = new Json();
        foreach ([
            ['content' => '<script>approved()</script>', 'status_code' => 200],
            ['status_code' => 404] + self::PAGE,
            ['unrelated' => 1]
        ] as $data) {
            self::assertSame($json->serialize($data), $this->page($collector)->serialize($data));
        }
        self::assertSame($json->serialize(self::PAGE), $this->page($collector, action: 'cms_page_view')
            ->serialize(self::PAGE));
        $disabled = $this->page($collector, csp: false);
        self::assertSame($json->serialize(self::PAGE), $disabled->serialize(self::PAGE));
        self::assertSame(self::PAGE, $disabled->unserialize($json->serialize(self::PAGE)));
    }

    public function testCanonicalDigestLengthsAndAlgorithmNames(): void
    {
        $scripts = new ScriptHashes();
        foreach (['sha256', 'sha384', 'sha512'] as $algorithm) {
            $digest = $this->digest('approved()', $algorithm);
            self::assertTrue($scripts->valid([$digest => $algorithm]));
            self::assertFalse($scripts->valid([$digest . "\n" => $algorithm]));
            self::assertFalse($scripts->valid([$digest => 'sha1']));
            self::assertFalse($scripts->valid([$digest => [$algorithm]]));
        }
        self::assertFalse($scripts->valid([$this->digest('approved()') => 'sha512']));
        self::assertFalse($scripts->valid(['bad' => 'sha256']));
        self::assertFalse($scripts->valid(['sha256']));
    }

    private function digest(string $body, string $algorithm = 'sha256'): string
    {
        return base64_encode(hash($algorithm, $body, true));
    }

    private function encoded(): string
    {
        $origin = new DynamicCollector(new FetchPolicyMerger());
        $origin->add(new FetchPolicy('script-src', false, hashValues: [$this->digest('approved()') => 'sha256']));
        return $this->page($origin)->serialize(self::PAGE);
    }

    private function page(
        DynamicCollector $collector,
        int $store = 3,
        bool $enabled = true,
        bool $override = false,
        bool $csp = true,
        string $action = 'catalog_product_view'
    ): VariantPage {
        $request = $this->createStub(Request::class);
        $request->method('getFullActionName')->willReturn($action);
        $view = $this->createStub(StoreInterface::class);
        $view->method('getId')->willReturn($store);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($view);
        $modules = $this->createStub(Manager::class);
        $modules->method('isEnabled')->willReturn($csp);
        $settings = $this->createStub(Settings::class);
        $settings->method('variantsEnabled')->willReturn($enabled);
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('getValue')->willReturn($override ? ['report_only' => 0] : null);
        return new VariantPage(
            new Json(),
            $request,
            $stores,
            $modules,
            $config,
            $settings,
            $collector,
            new ScriptHashes()
        );
    }
}
