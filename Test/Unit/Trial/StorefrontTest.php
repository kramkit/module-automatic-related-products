<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Test\Unit\Trial;

use KramKit\AutomaticRelatedProducts\Model\Config\Settings;
use KramKit\AutomaticRelatedProducts\Model\Policy\Repository as Policies;
use KramKit\AutomaticRelatedProducts\Model\Recommender;
use KramKit\AutomaticRelatedProducts\Model\Selection;
use KramKit\AutomaticRelatedProducts\Model\StorefrontProducts;
use KramKit\AutomaticRelatedProducts\Model\Trial\Assignment;
use KramKit\AutomaticRelatedProducts\Model\Trial\Repository;
use KramKit\AutomaticRelatedProducts\Model\Trial\Storefront;
use Magento\Catalog\Model\Product;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

class StorefrontTest extends TestCase
{
    public function testDeniedConsentDoesNotReadAStoreOrTrial(): void
    {
        $trials = $this->createMock(Repository::class);
        $trials->expects(self::never())->method('find');
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->expects(self::never())->method('getStore');

        self::assertSame(
            ['active' => false, 'items' => []],
            $this->service($trials, $stores)->respond(['consent' => false], '')
        );
    }

    public function testTrialCannotBeReadFromADifferentStore(): void
    {
        $key = str_repeat('a', 64);
        $trials = $this->createMock(Repository::class);
        $trials->method('find')->with(13)->willReturn(['store_id' => 2, 'credential_hash' => hash('sha256', $key)]);
        $trials->expects(self::never())->method('enroll');

        $this->expectException(AuthorizationException::class);
        $this->service($trials, $this->stores())->respond(
            ['consent' => true, 'trial_id' => 13, 'action' => 'serve'],
            $key
        );
    }

    public function testServesAssignedSavedRevisionAndRecordsExposureSeparately(): void
    {
        $key = str_repeat('a', 64);
        $visitor = str_repeat('1', 64);
        $assignment = new Assignment();
        $token = $assignment->token($visitor, 'trial-salt');
        $control = ['rules' => [['attribute' => 'size']]];
        $treatment = ['rules' => [['attribute' => 'fit']]];
        $arm = $assignment->arm($token, 5000);
        $trials = $this->createMock(Repository::class);
        $trials->method('find')->with(13)->willReturn([
            'trial_id' => 13,
            'store_id' => 1,
            'credential_hash' => hash('sha256', $key),
            'assignment_salt' => 'trial-salt',
            'treatment_bps' => 5000,
            'control_revision' => 3,
            'treatment_revision' => 4
        ]);
        $trials->method('isEnrolling')->willReturn(true);
        $trials->expects(self::exactly(2))->method('enroll')->with(13, $token, $arm)->willReturn(true);
        $trials->expects(self::once())->method('expose')->with(13, $token)->willReturn(true);
        $policies = $this->createStub(Policies::class);
        $policies->method('get')->willReturnMap([[1, 3, ['policy' => $control]], [1, 4, ['policy' => $treatment]]]);
        $product = $this->createStub(Product::class);
        $item = $this->createStub(Product::class);
        $item->method('getSku')->willReturn('ACCESSORY');
        $sources = $this->createMock(StorefrontProducts::class);
        $sources->expects(self::exactly(2))->method('bySkus')->with(1, ['SOURCE'], array_merge(
            $control['rules'],
            $treatment['rules']
        ))->willReturn(['SOURCE' => $product]);
        $recommender = $this->createMock(Recommender::class);
        $recommender->expects(self::exactly(2))->method('select')
            ->with($product, false, $arm === 'treatment' ? $treatment : $control, [], null, false, true, true)
            ->willReturn(new Selection([$item]));
        $service = $this->service($trials, $this->stores(), $policies, $sources, $recommender);
        $request = [
            'trial_id' => 13,
            'consent' => true,
            'action' => 'serve',
            'visitor_key' => $visitor,
            'sku' => 'SOURCE'
        ];

        $response = $service->respond($request, $key);
        self::assertSame($response, $service->respond($request, $key));
        self::assertSame(['active' => true, 'items' => ['ACCESSORY'], 'attribution_token' => $token], $response);
        self::assertSame(['active' => true, 'exposed' => true], $service->respond([
            'trial_id' => 13,
            'consent' => true,
            'action' => 'expose',
            'attribution_token' => $token
        ], $key));
    }

    private function stores(): StoreManagerInterface
    {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn(1);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        return $stores;
    }

    private function service(
        Repository $trials,
        StoreManagerInterface $stores,
        ?Policies $policies = null,
        ?StorefrontProducts $sources = null,
        ?Recommender $recommender = null
    ): Storefront {
        $settings = $this->createStub(Settings::class);
        $settings->method('isEnabled')->willReturn(true);
        return new Storefront(
            new Assignment(),
            $trials,
            $stores,
            $settings,
            $policies ?? $this->createStub(Policies::class),
            $sources ?? $this->createStub(StorefrontProducts::class),
            $recommender ?? $this->createStub(Recommender::class)
        );
    }
}
