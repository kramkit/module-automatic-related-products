<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Block\Adminhtml;

use KramKit\AutomaticRelatedProducts\Model\Audit\Coverage;
use KramKit\AutomaticRelatedProducts\Model\Config\Settings;
use KramKit\AutomaticRelatedProducts\Model\Policy\Repository;
use KramKit\AutomaticRelatedProducts\Model\Signals\Ranking;
use Magento\Backend\Block\Template\Context;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory as Categories;
use Magento\Catalog\Model\ResourceModel\Product\Attribute\CollectionFactory as Attributes;

class Policies extends Preview
{
    /**
     * @param Context $context
     * @param Repository $repository
     * @param Settings $settings
     * @param Categories $categories
     * @param Attributes $attributes
     * @param Ranking $ranking
     * @param array $data
     */
    public function __construct(
        Context $context,
        private readonly Repository $repository,
        private readonly Settings $settings,
        private readonly Categories $categories,
        private readonly Attributes $attributes,
        private readonly Ranking $ranking,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Keep editorial access separate from publication access.
     *
     * @return bool
     */
    public function canPublish(): bool
    {
        return $this->_authorization->isAllowed('KramKit_AutomaticRelatedProducts::publish');
    }

    /**
     * Load the selected snapshot and the current store status.
     *
     * @param int $storeId
     * @param int $revisionId
     * @return array
     */
    public function details(int $storeId, int $revisionId): array
    {
        $state = $this->repository->state($storeId);
        $revision = $revisionId ? $this->repository->get($storeId, $revisionId) : null;
        return [
            'state' => $state,
            'enabled' => $this->settings->isEnabled($storeId),
            'revisions' => $this->repository->recent($storeId),
            'history' => $this->repository->history($storeId),
            'policy' => $revision['policy'] ?? $this->settings->policy($storeId),
            'signals' => $this->ranking->status($storeId)
        ];
    }

    /**
     * Use the saved limits for the rows in this comparison, independently of unsaved form changes.
     *
     * @param int $storeId
     * @param int $proposedLimit
     * @param array $rows
     * @return array
     */
    public function coverage(int $storeId, int $proposedLimit, array $rows): array
    {
        $coverage = new Coverage();
        $coverage->add($rows);
        return $coverage->summary($this->settings->limit($storeId), $proposedLimit);
    }

    /**
     * Return a bounded path picker. Larger stores can also enter IDs directly.
     *
     * @param int $storeId
     * @return array
     */
    public function categories(int $storeId): array
    {
        $root = (int) $this->_storeManager->getStore($storeId)->getRootCategoryId();
        $categories = $this->categories->create()->setStoreId($storeId)
            ->addAttributeToFilter('path', ['like' => '1/' . $root . '/%'])
            ->addAttributeToFilter('is_active', 1)
            ->addAttributeToSelect('name')->addAttributeToSort('path', 'ASC')->setPageSize(1000);
        $paths = [];
        $names = [];
        foreach ($categories as $category) {
            $paths[$category->getId()] = array_slice(explode('/', $category->getPath()), 2);
            $names[$category->getId()] = $category->getName();
        }
        foreach ($paths as $id => $parts) {
            $paths[$id] = implode(' / ', array_map(static fn ($key) => $names[$key] ?? $key, $parts));
        }
        return $paths;
    }

    /**
     * List merchant dropdowns supported by the compatibility check.
     *
     * @return array
     */
    public function attributes(): array
    {
        $options = [];
        $attributes = $this->attributes->create()
            ->addFieldToFilter('is_user_defined', 1)->addFieldToFilter('frontend_input', 'select')
            ->addFieldToFilter('backend_type', 'int')->setOrder('attribute_code', 'ASC')->setPageSize(500);
        foreach ($attributes as $attribute) {
            $options[$attribute->getAttributeCode()] = $attribute->getDefaultFrontendLabel();
        }
        return $options;
    }
}
