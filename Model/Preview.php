<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model;

use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\StoreManagerInterface;

class Preview
{
    /**
     * @param State $state
     * @param StoreManagerInterface $stores
     * @param Emulation $emulation
     * @param PreviewReportFactory $reports
     */
    public function __construct(
        private readonly State $state,
        private readonly StoreManagerInterface $stores,
        private readonly Emulation $emulation,
        private readonly PreviewReportFactory $reports
    ) {
    }

    /**
     * Run with the requested storefront context and restore the caller’s area and store.
     *
     * @param string $storeCode
     * @param string $source
     * @param string|null $candidate
     * @param int $revision
     * @param string|null $selectedSku
     * @param int|null $variantAfter
     * @return array
     */
    public function run(
        string $storeCode,
        string $source,
        ?string $candidate,
        int $revision = 0,
        ?string $selectedSku = null,
        ?int $variantAfter = null
    ): array {
        $store = $this->stores->getStore($storeCode);
        if (!$store->getId() || !$store->getIsActive() || $store->getCode() !== $storeCode) {
            throw new LocalizedException(__('Choose an active store view by code.'));
        }
        if (trim($source) === '') {
            throw new LocalizedException(__('Enter a source SKU.'));
        }
        $render = function () use ($store, $source, $candidate, $revision, $selectedSku, $variantAfter): array {
            $this->emulation->startEnvironmentEmulation((int) $store->getId(), Area::AREA_FRONTEND, true);
            try {
                return $this->reports->create()->build(
                    (int) $store->getId(),
                    $source,
                    $candidate,
                    $revision,
                    $selectedSku,
                    $variantAfter
                );
            } finally {
                $this->emulation->stopEnvironmentEmulation();
            }
        };
        return $this->state->emulateAreaCode(Area::AREA_FRONTEND, $render);
    }
}
