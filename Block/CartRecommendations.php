<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Block;

use KramKit\AutomaticRelatedProducts\Model\Cart\CrossSells;
use KramKit\AutomaticRelatedProducts\Model\Config\Settings;
use Magento\Catalog\Block\Product\AbstractProduct;
use Magento\Catalog\Block\Product\Context;
use Magento\Catalog\Model\Product;
use Magento\Checkout\Model\Session;

class CartRecommendations extends AbstractProduct
{
    /** @var Product[]|null */
    private ?array $items = null;

    /**
     * @param Context $context
     * @param Session $session
     * @param CrossSells $crossSells
     * @param Settings $settings
     * @param array $data
     */
    public function __construct(
        Context $context,
        private readonly Session $session,
        private readonly CrossSells $crossSells,
        private readonly Settings $settings,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Use the current cart and avoid loading a quote while recommendations are disabled.
     *
     * @return Product[]
     */
    public function items(): array
    {
        if ($this->items !== null) {
            return $this->items;
        }
        $this->items = [];
        $storeId = (int) $this->_storeManager->getStore()->getId();
        if ($storeId && $this->settings->isEnabled($storeId)) {
            try {
                $this->items = $this->crossSells->select($this->session->getQuote(), $storeId);
            } catch (\Exception $error) {
                $this->_logger->error('Cart recommendation selection failed.', ['exception' => $error]);
            }
        }
        return $this->items;
    }

    /**
     * Return the store's configured heading.
     *
     * @return string
     */
    public function heading(): string
    {
        $title = $this->settings->title((int) $this->_storeManager->getStore()->getId());
        return $title !== '' ? $title : (string) __('You might also like');
    }
}
