<?php
declare(strict_types=1);

namespace KramKit\AutomaticRelatedProducts\Model\Policy;

use KramKit\AutomaticRelatedProducts\Model\Catalog;
use Magento\Catalog\Api\ProductAttributeRepositoryInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

class Publisher
{
    /**
     * @param Repository $repository
     * @param Catalog $catalog
     * @param ProductAttributeRepositoryInterface $attributes
     * @param StoreManagerInterface $stores
     */
    public function __construct(
        private readonly Repository $repository,
        private readonly Catalog $catalog,
        private readonly ProductAttributeRepositoryInterface $attributes,
        private readonly StoreManagerInterface $stores
    ) {
    }

    /**
     * Apply the same checks for Admin and operator releases.
     *
     * @param int $storeId
     * @param int $generation
     * @param string $operation
     * @param int $revision
     * @param string $actor
     * @param string|null $starts
     * @param string|null $ends
     * @return array
     */
    public function execute(
        int $storeId,
        int $generation,
        string $operation,
        int $revision,
        string $actor,
        ?string $starts = null,
        ?string $ends = null
    ): array {
        if (!$storeId || !$this->stores->getStore($storeId)->getIsActive()
            || !in_array($operation, ['publish', 'rollback', 'inherit', 'schedule', 'cancel'], true)
        ) {
            throw new LocalizedException(__('Choose an active store view and a valid publication operation.'));
        }
        if ($operation === 'schedule' || $operation === 'publish') {
            $policy = $this->repository->get($storeId, $revision)['policy'];
            $this->validateTargets($storeId, $policy['rules']);
        }
        return $this->repository->change(
            $storeId,
            $generation,
            $operation,
            $revision,
            $actor,
            $operation === 'schedule' ? $this->utc($starts) : null,
            $operation === 'schedule' ? $this->utc($ends) : null
        );
    }

    /**
     * Revalidate a queued revision against the current catalog before a scheduled activation.
     *
     * @param int $storeId
     * @param int $generation
     * @return void
     */
    public function tick(int $storeId, int $generation): void
    {
        $state = $this->repository->state($storeId);
        if ($state['generation'] !== $generation) {
            return;
        }
        if ($state['scheduled_id'] && (!$state['ends_at'] || $state['ends_at'] > gmdate('Y-m-d H:i:s'))) {
            if (!$this->stores->getStore($storeId)->getIsActive()) {
                return;
            }
            $policy = $this->repository->get($storeId, $state['scheduled_id'])['policy'];
            $this->validateTargets($storeId, $policy['rules']);
        }
        $this->repository->change($storeId, $generation, 'tick', 0, 'cron');
    }

    /**
     * Require active in-scope categories and supported attributes before activation.
     *
     * @param int $storeId
     * @param array $rules
     * @return void
     */
    private function validateTargets(int $storeId, array $rules): void
    {
        $required = [];
        foreach ($rules as $rule) {
            foreach (['source', 'target'] as $field) {
                if ((int) $rule[$field]) {
                    $required[] = (int) $rule[$field];
                }
            }
            if ($rule['attribute'] !== '') {
                $attribute = $this->attributes->get($rule['attribute']);
                if (!$attribute->getIsUserDefined() || $attribute->getFrontendInput() !== 'select'
                    || $attribute->getBackendType() !== 'int' || $attribute->getAttributeCode() !== $rule['attribute']
                ) {
                    throw new LocalizedException(__('Check the matching attribute %1.', $rule['attribute']));
                }
            }
        }
        $missing = array_diff($required, $this->catalog->activeCategories($storeId, $required));
        if ($missing) {
            throw new LocalizedException(__('Check inactive or out-of-scope categories %1.', implode(', ', $missing)));
        }
    }

    /**
     * Parse an exact minute in UTC without accepting calendar overflow.
     *
     * @param string|null $input
     * @return string|null
     */
    private function utc(?string $input): ?string
    {
        if ($input === '' || $input === null) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $input, new \DateTimeZone('UTC'));
        if (!$date || $date->format('Y-m-d\TH:i') !== $input) {
            throw new LocalizedException(__('Use a UTC date and time in YYYY-MM-DDTHH:MM format.'));
        }
        return $date->format('Y-m-d H:i:s');
    }
}
