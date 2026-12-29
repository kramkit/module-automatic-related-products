<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model;

use Magento\Catalog\Model\Product;

class Selection
{
    /**
     * @param Product[] $items
     * @param list<array<string,mixed>> $steps
     * @param int[] $categories
     * @param int[] $manualIds
     * @param string[] $excludedSkus
     */
    public function __construct(
        public readonly array $items = [],
        public readonly array $steps = [],
        public readonly array $categories = [],
        public readonly array $manualIds = [],
        public readonly array $excludedSkus = []
    ) {
    }
}
