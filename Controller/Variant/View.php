<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Controller\Variant;

use KramKit\AutomaticRelatedProducts\Block\Recommendations;
use KramKit\AutomaticRelatedProducts\Model\Config\Settings;
use KramKit\AutomaticRelatedProducts\Model\StorefrontProducts;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\View\Result\LayoutFactory;
use Magento\Store\Model\StoreManagerInterface;

class View implements HttpGetActionInterface
{
    /**
     * @param RequestInterface $request
     * @param JsonFactory $results
     * @param StoreManagerInterface $stores
     * @param Settings $settings
     * @param StorefrontProducts $sources
     * @param LayoutFactory $layouts
     */
    public function __construct(
        private readonly RequestInterface $request,
        private readonly JsonFactory $results,
        private readonly StoreManagerInterface $stores,
        private readonly Settings $settings,
        private readonly StorefrontProducts $sources,
        private readonly LayoutFactory $layouts
    ) {
    }

    /**
     * Render only a verified pair in the request's own store and customer group.
     *
     * @return Json
     */
    public function execute(): Json
    {
        $result = $this->results->create();
        $result->setHeader('Cache-Control', 'no-store, private, max-age=0', true);
        $result->setHeader('Pragma', 'no-cache', true);
        $result->setHeader('X-Content-Type-Options', 'nosniff', true);
        $storeId = (int) $this->stores->getStore()->getId();
        $parent = $this->id('parent_id');
        $child = $this->id('selected_id');
        if (!$storeId || !$parent || !$child || $parent === $child || !$this->settings->variantsEnabled($storeId)) {
            return $result->setData(['html' => '']);
        }
        $source = $this->sources->bySelectionIds($storeId, $parent, $child);
        if (!$source) {
            return $result->setData(['html' => '']);
        }

        $block = $this->layouts->create()->getLayout()->getBlock('kramkit.variant.related');
        $html = $block instanceof Recommendations ? $block->setData('product', $source)->toHtml() : '';
        return $result->setData(['html' => trim($html)]);
    }

    /**
     * Reject partial casts, lists and values outside the catalog ID range.
     *
     * @param string $key
     * @return int
     */
    private function id(string $key): int
    {
        $value = $this->request->getParam($key);
        return is_string($value) && preg_match('/\A[1-9][0-9]{0,9}\z/', $value) && (int) $value <= 4294967295
            ? (int) $value : 0;
    }
}
