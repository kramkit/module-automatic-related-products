<?php

declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Signals;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

class Config
{
    public const MIN_ORDERS = 3;
    private const PATH = 'kramkit_related/general/';

    /**
     * @param ScopeConfigInterface $config
     */
    public function __construct(private readonly ScopeConfigInterface $config)
    {
    }

    /**
     * Check whether a storefront opted in to order aggregation.
     *
     * @param int $storeId
     * @return bool
     */
    public function enabled(int $storeId): bool
    {
        return $storeId > 0
            && $this->config->isSetFlag(self::PATH . 'signals_enabled', ScopeInterface::SCOPE_STORE, $storeId);
    }

    /**
     * Resolve the store threshold and enforce the minimum independently of Admin validation.
     *
     * @param int $storeId
     * @return int
     */
    public function minOrders(int $storeId): int
    {
        $value = (int) $this->config->getValue(self::PATH . 'min_orders', ScopeInterface::SCOPE_STORE, $storeId);
        return min(4294967295, max(self::MIN_ORDERS, $value));
    }
}
