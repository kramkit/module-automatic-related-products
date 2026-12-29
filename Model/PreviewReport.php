<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model;

use KramKit\AutomaticRelatedProducts\Model\Config\Settings;
use KramKit\AutomaticRelatedProducts\Model\Policy\Repository;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

class PreviewReport
{
    /**
     * @param ProductRepositoryInterface $products
     * @param Recommender $recommender
     * @param Explanation $explanation
     * @param Settings $settings
     * @param StoreManagerInterface $stores
     * @param Repository $revisions
     * @param StorefrontProducts $storefront
     * @param PreviewVariants $variants
     */
    public function __construct(
        private readonly ProductRepositoryInterface $products,
        private readonly Recommender $recommender,
        private readonly Explanation $explanation,
        private readonly Settings $settings,
        private readonly StoreManagerInterface $stores,
        private readonly Repository $revisions,
        private readonly StorefrontProducts $storefront,
        private readonly PreviewVariants $variants
    ) {
    }

    /**
     * Describe the selection and optionally inspect a missing SKU.
     *
     * @param int $storeId
     * @param string $sku
     * @param string|null $why
     * @param int $revision
     * @param string|null $selectedSku
     * @param int|null $variantAfter
     * @return array
     */
    public function build(
        int $storeId,
        string $sku,
        ?string $why,
        int $revision = 0,
        ?string $selectedSku = null,
        ?int $variantAfter = null
    ): array {
        $store = $this->stores->getStore($storeId);
        $source = $this->products->get($sku, false, $storeId);
        $websiteId = (int) $store->getWebsiteId();
        if (!in_array($websiteId, array_map('intval', $source->getWebsiteIds()), true)) {
            throw new LocalizedException(__('The source product is not assigned to this website.'));
        }
        $configurable = $source->getTypeId() === Configurable::TYPE_CODE;
        if ($selectedSku !== null && !$configurable) {
            throw new LocalizedException(__('Enter the configurable parent SKU in the Source SKU field.'));
        }
        $policy = $revision ? $this->revisions->get($storeId, $revision)['policy'] : $this->settings->policy($storeId);
        $report = [
            'store' => $store->getCode(),
            'enabled' => $this->settings->isEnabled($storeId),
            'source' => $source->getSku(),
            'revision' => $revision ?: $this->revisions->state($storeId)['active_id'],
            'limit' => $policy['limit'],
            'selected' => [],
            'steps' => []
        ];
        if ($configurable && $variantAfter !== null) {
            $report['variants'] = $this->variants->inspect(
                $source,
                $websiteId,
                $policy['rules'],
                $selectedSku,
                $variantAfter
            );
            $report['variants']['currency'] = $store->getBaseCurrencyCode();
        }
        if ($selectedSku !== null) {
            $source = $this->storefront->bySelections(
                $storeId,
                [['sku' => $sku, 'selected_sku' => $selectedSku]],
                $policy['rules']
            )[0] ?? null;
            $report['selected_sku'] = $selectedSku;
            $report['source_eligible'] = $source !== null;
            if ($source === null) {
                return $report;
            }
        }

        $selection = $this->recommender->select($source, true, $policy);
        $report['selected'] = array_map(
            static fn (Product $item): string => (string) $item->getSku(),
            $selection->items
        );
        $report['steps'] = $selection->steps;
        if ((new PriceBand())->needed($selection->steps)) {
            $report['price_currency'] = $store->getBaseCurrencyCode();
        }
        if ($why !== null && $why === $selectedSku) {
            $report['candidate'] = ['sku' => $why, 'reason' => 'selected_variant'];
        } elseif ($why !== null) {
            $report['candidate'] = $this->explanation->inspect(
                $selection,
                $source,
                $this->products->get($why, false, $storeId)
            );
        }
        return $report;
    }
}
