<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Block;

use Magento\Catalog\Block\Product\AbstractProduct;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Type;
use Magento\Framework\App\ActionInterface;

class Purchase extends AbstractProduct
{
    /**
     * A fragment URL is a JSON endpoint. Let Magento validate the browser referrer on a normal form POST.
     *
     * @param Product $item
     * @return string
     */
    public function addUrl(Product $item): string
    {
        $params = $this->getData('variant_fragment') ? [ActionInterface::PARAM_NAME_URL_ENCODED => null] : [];
        return $this->getAddToCartUrl($item, $params);
    }

    /**
     * Show a single-item form only when the entire purchase decision is available on the shelf.
     *
     * @param Product $item
     * @return bool
     */
    public function canAdd(Product $item): bool
    {
        return $item->getTypeId() === Type::TYPE_SIMPLE
            && !$item->getData('required_options')
            && !$item->getData('has_options')
            && $item->getTypeInstance()->isPossibleBuyFromList($item)
            && $item->isSaleable();
    }
}
