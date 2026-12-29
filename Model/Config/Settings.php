<?php

declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Config;

use KramKit\AutomaticRelatedProducts\Model\Policy\Repository;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

class Settings
{
    private const PATH = 'kramkit_related/general/';
    private const DEFAULT_LIMIT = 4;

    /**
     * @param ScopeConfigInterface $config
     * @param RuleRows $ruleRows
     * @param Repository|null $revisions
     */
    public function __construct(
        private readonly ScopeConfigInterface $config,
        private readonly RuleRows $ruleRows,
        private readonly ?Repository $revisions = null
    ) {
    }

    /**
     * Check whether automatic recommendations are enabled for the store view.
     *
     * @param int $storeId
     * @return bool
     */
    public function isEnabled(int $storeId): bool
    {
        return $this->config->isSetFlag(self::PATH . 'enabled', ScopeInterface::SCOPE_STORE, $storeId);
    }

    /**
     * Check the store opt-in for variant matching on product pages and in cart recommendations.
     *
     * @param int $storeId
     * @return bool
     */
    public function variantsEnabled(int $storeId): bool
    {
        return $this->isEnabled($storeId)
            && $this->config->isSetFlag(self::PATH . 'variants_enabled', ScopeInterface::SCOPE_STORE, $storeId);
    }

    /**
     * Check the store's opt-in for short-lived empty category and dropdown matches.
     *
     * @param int $storeId
     * @return bool
     */
    public function reuseEmptyMatches(int $storeId): bool
    {
        return $this->config->isSetFlag(self::PATH . 'reuse_empty', ScopeInterface::SCOPE_STORE, $storeId);
    }

    /**
     * Read the merchant-defined title for the store view.
     *
     * @param int $storeId
     * @return string
     */
    public function title(int $storeId): string
    {
        $value = $this->revisions?->active($storeId)['title'] ?? $this->value('title', $storeId);
        return is_string($value) ? trim($value) : '';
    }

    /**
     * Resolve the product display limit for the store view.
     *
     * @param int $storeId
     * @return int
     */
    public function limit(int $storeId): int
    {
        return $this->revisions?->active($storeId)['limit']
            ?? (new ProductLimit())->parse($this->value('limit', $storeId)) ?? self::DEFAULT_LIMIT;
    }

    /**
     * Read the excluded SKUs in their configured order.
     *
     * @param int $storeId
     * @return list<string>
     */
    public function excludedSkus(int $storeId): array
    {
        return $this->revisions?->active($storeId)['excluded_skus']
            ?? (new SkuLines())->parse($this->value('excluded_skus', $storeId));
    }

    /**
     * Read the ordered recommendation rules or use the implicit same-category rule.
     *
     * @param int $storeId
     * @return list<array{source: string, target: string, attribute: string,
     *     min_price_percent?: string, max_price_percent?: string}>
     */
    public function rules(int $storeId): array
    {
        return $this->revisions?->active($storeId)['rules']
            ?? $this->ruleRows->fromConfig($this->value('rules', $storeId))
            ?: [['source' => '*', 'target' => 'same', 'attribute' => '']];
    }

    /**
     * Get the complete effective selection policy without overriding the storefront switch.
     *
     * @param int $storeId
     * @return array
     */
    public function policy(int $storeId): array
    {
        return $this->revisions?->active($storeId) ?? [
            'title' => $this->title($storeId),
            'limit' => $this->limit($storeId),
            'rules' => $this->rules($storeId),
            'excluded_skus' => $this->excludedSkus($storeId),
            'pins' => [],
            'order' => 'newest'
        ];
    }

    /**
     * Read a configuration field with Magento store scope inheritance.
     *
     * @param string $field
     * @param int $storeId
     * @return mixed
     */
    private function value(string $field, int $storeId): mixed
    {
        return $this->config->getValue(self::PATH . $field, ScopeInterface::SCOPE_STORE, $storeId);
    }
}
