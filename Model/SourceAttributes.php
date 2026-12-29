<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model;

use Magento\Catalog\Api\ProductAttributeRepositoryInterface;
use Magento\Framework\Exception\NoSuchEntityException;

class SourceAttributes
{
    /**
     * @param ProductAttributeRepositoryInterface $attributes
     */
    public function __construct(private readonly ProductAttributeRepositoryInterface $attributes)
    {
    }

    /**
     * Find the merchant dropdowns needed by the supplied recommendation rules.
     *
     * @param array $rules
     * @return list<string>
     */
    public function forRules(array $rules): array
    {
        return $this->supportedCodes(array_column($rules, 'attribute'));
    }

    /**
     * Use the same support checks when loading sources and reading their option values.
     *
     * @param string[] $codes
     * @return list<string>
     */
    public function supportedCodes(array $codes): array
    {
        $dropdowns = [];
        foreach (array_unique(array_filter($codes)) as $code) {
            try {
                $attribute = $this->attributes->get($code);
            } catch (NoSuchEntityException) {
                continue;
            }
            if ($attribute->getIsUserDefined() && $attribute->getFrontendInput() === 'select'
                && $attribute->getBackendType() === 'int' && $attribute->getAttributeCode() === $code
            ) {
                $dropdowns[] = $code;
            }
        }
        return $dropdowns;
    }
}
