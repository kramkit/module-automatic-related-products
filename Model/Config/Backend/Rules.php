<?php

declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Config\Backend;

use KramKit\AutomaticRelatedProducts\Model\Config\RuleRows;
use Magento\Config\Model\Config\Backend\Serialized\ArraySerialized;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Registry;
use Magento\Framework\Serialize\Serializer\Json;

class Rules extends ArraySerialized
{
    /**
     * @param Context $context
     * @param Registry $registry
     * @param ScopeConfigInterface $config
     * @param TypeListInterface $cacheTypeList
     * @param Json $json
     * @param RuleRows $ruleRows
     * @param AbstractResource|null $resource
     * @param AbstractDb|null $resourceCollection
     * @param array $data
     */
    public function __construct(
        Context $context,
        Registry $registry,
        ScopeConfigInterface $config,
        TypeListInterface $cacheTypeList,
        Json $json,
        private readonly RuleRows $ruleRows,
        ?AbstractResource $resource = null,
        ?AbstractDb $resourceCollection = null,
        array $data = []
    ) {
        parent::__construct($context, $registry, $config, $cacheTypeList, $resource, $resourceCollection, $data, $json);
    }

    /**
     * @inheritdoc
     */
    public function beforeSave()
    {
        $this->setValue($this->ruleRows->normalize($this->getValue()));

        return parent::beforeSave();
    }

    /**
     * @inheritdoc
     */
    protected function _afterLoad(): void
    {
        try {
            $rules = $this->ruleRows->fromConfig($this->getValue());
        } catch (LocalizedException $exception) {
            $this->_logger->warning($exception->getMessage(), ['path' => $this->getPath()]);
            $rules = [];
        }

        // FieldArray uses these row keys as HTML IDs and CSS selectors.
        $rows = [];
        foreach ($rules as $index => $rule) {
            $rows['_rule_' . $index] = $rule;
        }
        $this->setValue($rows);
    }
}
