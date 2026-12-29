<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Block;

use KramKit\AutomaticRelatedProducts\Model\Config\Settings;
use KramKit\AutomaticRelatedProducts\Model\Recommender;
use KramKit\AutomaticRelatedProducts\Model\Selection;
use Magento\Catalog\Block\Product\AbstractProduct;
use Magento\Catalog\Block\Product\Context;
use Magento\Catalog\Model\Category;
use Magento\Catalog\Model\Product;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Framework\DataObject\IdentityInterface;

class Recommendations extends AbstractProduct implements IdentityInterface
{
    public const CACHE_TAG = 'kramkit_related';

    /** @var Selection|null */
    private ?Selection $selection = null;

    /**
     * @param Context $context
     * @param Recommender $recommender
     * @param Settings $settings
     * @param array $data
     */
    public function __construct(
        Context $context,
        private readonly Recommender $recommender,
        private readonly Settings $settings,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Read the merchant title or use the translated default.
     *
     * @return string
     */
    public function heading(): string
    {
        $title = $this->settings->title((int) $this->getProduct()->getStoreId());
        return $title !== '' ? $title : (string) __('You might also like');
    }

    /**
     * Keep the shared product page independent of the shopper's choice.
     *
     * @return bool
     */
    public function waitsForVariant(): bool
    {
        $product = $this->getProduct();
        return $product && $product->getTypeId() === Configurable::TYPE_CODE
            && ($this->getTemplate() === 'KramKit_AutomaticRelatedProducts::recommendations.phtml'
                || $this->getData('variant_selection'))
            && !$this->getData('variant_fragment')
            && $this->settings->variantsEnabled((int) $product->getStoreId());
    }

    /**
     * Return the configurable axes needed to distinguish a partial choice from a complete one.
     *
     * @return int[]
     */
    public function variantAttributeIds(): array
    {
        $product = $this->getProduct();
        $type = $product?->getTypeInstance();
        $ids = [];
        if ($type instanceof Configurable) {
            foreach ($type->getConfigurableAttributes($product) as $attribute) {
                $ids[] = (int) $attribute->getAttributeId();
            }
        }
        return $ids;
    }

    /**
     * Return the current store's public variant fragment URL.
     *
     * @return string
     */
    public function variantUrl(): string
    {
        return $this->getUrl('kramkit_related/variant/view', ['_nosid' => true]);
    }

    /**
     * Return only public parent metadata. Magento's own widget supplies the selection.
     *
     * @return string
     */
    public function variantInit(): string
    {
        return json_encode([
            'KramKit_AutomaticRelatedProducts/js/variant-shelf' => [
                'parentId' => (int) $this->getProduct()->getId(),
                'url' => $this->variantUrl()
            ]
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * Share one selection between rendering and cache tagging.
     *
     * @return Product[]
     */
    public function items(): array
    {
        if ($this->selection === null) {
            $product = $this->getProduct();
            try {
                $this->selection = $product && !$this->waitsForVariant()
                    ? $this->recommender->select($product, withExplanation: false)
                    : new Selection();
            } catch (\Exception $error) {
                $this->_logger->error('Related product selection failed.', ['exception' => $error]);
                $this->selection = new Selection();
            }
        }
        return $this->selection->items;
    }

    /**
     * Tag even an empty shelf so a later configuration change reaches cached pages.
     *
     * @return string[]
     */
    public function getIdentities(): array
    {
        $tags = [self::CACHE_TAG];
        foreach ($this->items() as $product) {
            array_push($tags, ...$product->getIdentities());
        }
        foreach ($this->selection->categories as $id) {
            $tags[] = Category::CACHE_TAG . '_' . $id;
        }
        return array_values(array_unique($tags));
    }
}
