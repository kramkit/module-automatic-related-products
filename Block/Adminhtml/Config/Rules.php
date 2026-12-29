<?php

declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Block\Adminhtml\Config;

use Magento\Config\Block\System\Config\Form\Field\FieldArray\AbstractFieldArray;
use Magento\Framework\DataObject;

class Rules extends AbstractFieldArray
{
    /**
     * @inheritdoc
     */
    protected function _prepareToRender(): void
    {
        $this->addColumn('source', ['label' => __('Source Category'), 'class' => 'input-text required-entry']);
        $this->addColumn('target', ['label' => __('Target Category'), 'class' => 'input-text required-entry']);
        $this->addColumn('attribute', ['label' => __('Matching Attribute Code')]);
        $this->addColumn('min_price_percent', ['label' => __('Minimum Price (% of Source)')]);
        $this->addColumn('max_price_percent', ['label' => __('Maximum Price (% of Source)')]);
        $this->_addButtonLabel = __('Add Rule');
    }

    /**
     * @inheritdoc
     */
    protected function _prepareArrayRow(DataObject $row): void
    {
        $row->addData([
            'min_price_percent' => $row->getData('min_price_percent') ?? '',
            'max_price_percent' => $row->getData('max_price_percent') ?? ''
        ]);
    }
}
