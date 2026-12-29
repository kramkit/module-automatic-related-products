<?php

declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Config\Backend;

use KramKit\AutomaticRelatedProducts\Model\Config\SkuLines;
use Magento\Framework\App\Config\Value;

class ExcludedSkus extends Value
{
    /**
     * @inheritdoc
     */
    public function beforeSave()
    {
        $this->setValue(implode("\n", (new SkuLines())->parse($this->getValue())));

        return parent::beforeSave();
    }
}
