<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Setup;

use KramKit\AutomaticRelatedProducts\Model\Catalog;
use KramKit\AutomaticRelatedProducts\Model\CategoryRange;
use KramKit\AutomaticRelatedProducts\Model\Policy\Normalizer;
use KramKit\AutomaticRelatedProducts\Model\SourceAttributes;
use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;

class Proposal
{
    /**
     * @param Catalog $catalog
     * @param SourceAttributes $attributes
     * @param Normalizer $normalizer
     * @param CategoryRepositoryInterface $categories
     * @param CategoryRange $assignments
     */
    public function __construct(
        private readonly Catalog $catalog,
        private readonly SourceAttributes $attributes,
        private readonly Normalizer $normalizer,
        private readonly CategoryRepositoryInterface $categories,
        private readonly CategoryRange $assignments
    ) {
    }

    /**
     * Add the requested strict mapping, require fit on an existing generic row, or replace a broken reference.
     *
     * @param int $storeId
     * @param array $policy
     * @param string $source
     * @param string $target
     * @param string $attribute
     * @param int $repairRule
     * @return array
     */
    public function build(
        int $storeId,
        array $policy,
        string $source,
        string $target,
        string $attribute,
        int $repairRule = 0
    ): array {
        $mapping = $this->normalizer->normalize(['rules' => [
            ['source' => $source, 'target' => $target, 'attribute' => $attribute]
        ]])['rules'][0];

        ['source' => $source, 'target' => $target, 'attribute' => $attribute] = $mapping;
        if ((!$repairRule && $source === '*')
            || $attribute === ''
            || !$this->attributes->supportedCodes([$attribute])
        ) {
            throw new LocalizedException(
                __('Choose a source category and a supported dropdown shared by the products.')
            );
        }
        $ids = array_values(array_unique(array_filter([(int) $source, (int) $target])));
        if (array_diff($ids, $this->catalog->activeCategories($storeId, $ids))) {
            throw new LocalizedException(__('Choose active source and target categories under this storefront root.'));
        }

        $generic = [];
        $present = null;
        foreach ($policy['rules'] as $index => $row) {
            if ($index + 1 === $repairRule || $row['target'] !== $target) {
                continue;
            }
            if ($row['source'] !== $source) {
                if (($row['source'] === '*' || $source === '*')
                    && $row['attribute'] !== '' && $row['attribute'] !== $attribute
                ) {
                    throw new LocalizedException(
                        __('Rule %1 requires a different dropdown for an overlapping mapping.', $index + 1)
                    );
                }
                continue;
            }
            if ($row['attribute'] === '') {
                $generic[] = $index;
            } elseif ($row['attribute'] === $attribute && !$repairRule) {
                $present ??= $index;
            } else {
                throw new LocalizedException(
                    __(
                        'Rule %1 already has a required match for this mapping. Check both rules in the editor.',
                        $index + 1
                    )
                );
            }
        }
        if ($present !== null) {
            return ['policy' => $policy, 'change' => 'unchanged', 'rule' => $present + 1];
        }
        if ($repairRule) {
            $old = $policy['rules'][$repairRule - 1] ?? null;
            if (!$old) {
                throw new LocalizedException(__('Choose a rule number from the compatibility worklist.'));
            }
            $this->validateRepair($storeId, $old, $mapping);
            $policy['rules'][$repairRule - 1] = array_replace($old, $mapping);
            $change = 'repair_reference';
            $rule = $repairRule;
        } elseif ($generic) {
            if (count($generic) > 1) {
                throw new LocalizedException(
                    __('Several generic rules share this mapping. Check them in the rules editor.')
                );
            }
            $index = $generic[0];
            $policy['rules'][$index]['attribute'] = $attribute;
            $change = 'require_fit';
            $rule = $index + 1;
        } else {
            array_unshift($policy['rules'], $mapping);
            $change = 'add_mapping';
            $rule = 1;
        }
        return ['policy' => $this->normalizer->normalize($policy), 'change' => $change, 'rule' => $rule];
    }

    /**
     * Preserve healthy references and continue to protect products in the old target from generic results.
     *
     * @param int $storeId
     * @param array $old
     * @param array $mapping
     * @return void
     */
    private function validateRepair(int $storeId, array $old, array $mapping): void
    {
        $oldIds = array_values(array_unique(array_filter([(int) $old['source'], (int) $old['target']])));
        $active = $this->catalog->activeCategories($storeId, $oldIds);
        $brokenSource = (int) $old['source'] && !in_array((int) $old['source'], $active, true);
        $brokenTarget = (int) $old['target'] && !in_array((int) $old['target'], $active, true);
        $brokenAttribute = $old['attribute'] !== '' && !$this->attributes->supportedCodes([$old['attribute']]);
        if (!$brokenSource && !$brokenTarget && !$brokenAttribute) {
            throw new LocalizedException(__('Choose a rule with an unavailable category or unsupported attribute.'));
        }
        if ((!$brokenSource && $old['source'] !== $mapping['source'])
            || (!$brokenTarget && $old['target'] !== $mapping['target'])
            || (!$brokenAttribute && $old['attribute'] !== '' && $old['attribute'] !== $mapping['attribute'])
        ) {
            throw new LocalizedException(
                __('Keep all available category references and the supported dropdown in the repair.')
            );
        }
        if ($brokenSource && $mapping['source'] === '*') {
            throw new LocalizedException(__('Replace an unavailable source with one specific category.'));
        }
        if ($brokenTarget && $mapping['target'] === 'same') {
            throw new LocalizedException(__('Replace an unavailable target with one specific category.'));
        }
        if ($brokenTarget && $old['attribute'] !== '') {
            try {
                $this->categories->get((int) $old['target'], $storeId);
            } catch (NoSuchEntityException) {
                if (!$this->assignments->read([(int) $old['target']], true, null, 1)) {
                    return;
                }
            }
            throw new LocalizedException(
                __('This target still exists and may protect products in other categories. Check it in Catalog.')
            );
        }
    }
}
