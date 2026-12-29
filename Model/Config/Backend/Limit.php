<?php

declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Config\Backend;

use KramKit\AutomaticRelatedProducts\Model\Config\ProductLimit;
use Magento\Framework\App\Config\Value;
use Magento\Framework\Exception\LocalizedException;

class Limit extends Value
{
    /**
     * @inheritdoc
     */
    public function beforeSave()
    {
        $limit = (new ProductLimit())->parse($this->getValue());
        if ($limit === null) {
            throw new LocalizedException(__('Product Limit must be a whole number from 1 to 12.'));
        }
        $this->setValue((string) $limit);

        return parent::beforeSave();
    }
}
